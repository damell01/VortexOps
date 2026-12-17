<?php

namespace App\FileHub;

use App\Models\FileHubVersion;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use PhpOffice\PhpSpreadsheet\IOFactory;

/**
 * Builds read-only previews on the server. Nothing from a file is ever
 * echoed as HTML: spreadsheets and CSVs come back as plain cell strings,
 * Word documents as a small list of typed blocks (heading, paragraph, list
 * item, table) that the view escapes, and text as a plain string.
 *
 * Callers must already have checked that the person can view the document.
 *
 * @phpstan-type Preview array{type: string, message?: string, sheets?: list<array{name: string, rows: list<list<string>>, truncated: bool}>, blocks?: list<array<string, mixed>>, text?: string, truncated?: bool}
 */
final class FileHubPreview
{
    /** @return Preview */
    public function for(FileHubVersion $version): array
    {
        $ext = strtolower((string) $version->extension);
        $kind = FileTypes::kind($ext);

        if ($ext === 'pdf') return ['type' => 'pdf'];
        if ($kind === 'image') {
            return in_array($ext, FileTypes::INLINE_IMAGES, true)
                ? ['type' => 'image']
                : $this->none('This image type can\'t be shown here. Download it to open it.');
        }
        if (! FileTypes::previewable($ext)) {
            return $this->none('There\'s no preview for this kind of file. Download it to open it.');
        }

        $maxBytes = (int) config('filehub.preview.max_parse_mb', 15) * 1024 * 1024;
        if ((int) $version->size > $maxBytes) {
            return $this->none('This file is too large to preview. Download it to open it.');
        }

        // A failure is not cached, so a fix or a retry can still show the preview.
        try {
            return Cache::remember('file-hub:preview:v3:'.$version->id.':'.$version->checksum, now()->addHours(6), function () use ($version, $kind, $ext) {
                $path = Storage::disk($version->disk)->path($version->path);
                if (! is_file($path)) throw new \RuntimeException('File Hub object missing for version '.$version->id);

                return match (true) {
                    $kind === 'spreadsheet' => $this->spreadsheet($path, $ext),
                    $kind === 'csv' => $this->csv($path, $ext === 'tsv' ? "\t" : null),
                    $ext === 'docx' => $this->docx($path),
                    $kind === 'text' => $this->text($path, $ext),
                    default => $this->none('There\'s no preview for this kind of file.'),
                };
            });
        } catch (\Throwable $e) {
            report($e);

            return $this->none('This file couldn\'t be read for a preview. Download it to open it.');
        }
    }

    // ── Spreadsheets ───────────────────────────────────────────────────

    private function spreadsheet(string $path, string $ext): array
    {
        $maxRows = (int) config('filehub.preview.max_rows', 500);
        $maxCols = (int) config('filehub.preview.max_cols', 40);
        $maxSheets = (int) config('filehub.preview.max_sheets', 12);

        $reader = IOFactory::createReader(match ($ext) { 'xls' => 'Xls', 'ods' => 'Ods', default => 'Xlsx' });
        $reader->setReadDataOnly(true);
        if (method_exists($reader, 'setReadEmptyCells')) $reader->setReadEmptyCells(false);

        $names = $reader->listWorksheetNames($path);
        $sheets = [];
        foreach (array_slice($names, 0, $maxSheets) as $name) {
            $reader->setLoadSheetsOnly([$name]);
            $reader->setReadFilter(new class($maxRows + 1, $maxCols) implements \PhpOffice\PhpSpreadsheet\Reader\IReadFilter {
                public function __construct(private int $rows, private int $cols) {}
                public function readCell($columnAddress, $row, $worksheetName = ''): bool
                {
                    return $row <= $this->rows && \PhpOffice\PhpSpreadsheet\Cell\Coordinate::columnIndexFromString($columnAddress) <= $this->cols;
                }
            });
            $book = $reader->load($path);
            $sheet = $book->getActiveSheet();
            $highRow = min($sheet->getHighestDataRow(), $maxRows + 1);
            $highCol = min(\PhpOffice\PhpSpreadsheet\Cell\Coordinate::columnIndexFromString($sheet->getHighestDataColumn()), $maxCols);

            $rows = [];
            for ($r = 1; $r <= min($highRow, $maxRows); $r++) {
                $row = [];
                for ($c = 1; $c <= $highCol; $c++) {
                    $cell = $sheet->getCell([$c, $r]);
                    // Formulas are never calculated here: show the value Excel saved.
                    $value = $cell->isFormula() ? $cell->getOldCalculatedValue() : $cell->getFormattedValue();
                    $row[] = $this->cellString($value);
                }
                $rows[] = $row;
            }
            $sheets[] = ['name' => $this->clean((string) $name, 80), 'rows' => $this->trimEmpty($rows), 'truncated' => $highRow > $maxRows];
            $book->disconnectWorksheets();
            unset($book);
        }

        return ['type' => 'table', 'sheets' => $sheets, 'more_sheets' => max(0, count($names) - $maxSheets)];
    }

    private function csv(string $path, ?string $delimiter): array
    {
        $maxRows = (int) config('filehub.preview.max_rows', 500);
        $maxCols = (int) config('filehub.preview.max_cols', 40);

        $handle = fopen($path, 'rb');
        $first = (string) fgets($handle);
        rewind($handle);
        $delimiter ??= collect([',', ';', "\t", '|'])->sortByDesc(fn ($d) => substr_count($first, $d))->first();

        $rows = [];
        $truncated = false;
        while (($row = fgetcsv($handle, null, $delimiter, '"', '')) !== false) {
            if (count($rows) >= $maxRows) { $truncated = true; break; }
            $rows[] = array_map(fn ($v) => $this->cellString($this->utf8((string) $v)), array_slice($row, 0, $maxCols));
        }
        fclose($handle);

        return ['type' => 'table', 'sheets' => [['name' => 'Sheet', 'rows' => $this->trimEmpty($rows), 'truncated' => $truncated]], 'more_sheets' => 0];
    }

    // ── Word (.docx) ───────────────────────────────────────────────────

    /**
     * Reads word/document.xml directly. Only text, headings, lists, bold or
     * italic runs and simple tables come through. Images, fields, macros and
     * embedded objects are dropped.
     */
    private function docx(string $path): array
    {
        $zip = new \ZipArchive();
        if ($zip->open($path, \ZipArchive::RDONLY) !== true) return $this->none('This Word file couldn\'t be opened.');

        $stat = $zip->statName('word/document.xml');
        // A tiny zip that expands to something huge is refused, not unpacked.
        if (! $stat || $stat['size'] > 25 * 1024 * 1024) { $zip->close(); return $this->none('This Word file is too large to preview.'); }
        $xml = $zip->getFromName('word/document.xml');
        $zip->close();
        if ($xml === false) return $this->none('This Word file couldn\'t be read.');

        $dom = new \DOMDocument();
        $previous = libxml_use_internal_errors(true);
        // No network, no entity expansion, no DTD loading.
        $ok = $dom->loadXML($xml, LIBXML_NONET | LIBXML_COMPACT);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
        if (! $ok) return $this->none('This Word file couldn\'t be read.');
        if ($dom->doctype) return $this->none('This Word file couldn\'t be read.');

        $xp = new \DOMXPath($dom);
        $xp->registerNamespace('w', 'http://schemas.openxmlformats.org/wordprocessingml/2006/main');
        $body = $xp->query('/w:document/w:body')->item(0);
        if (! $body) return $this->none('This Word file is empty.');

        $blocks = [];
        $chars = 0;
        $limit = (int) config('filehub.preview.max_text_kb', 512) * 1024;
        foreach ($body->childNodes as $node) {
            if ($chars > $limit) { $blocks[] = ['type' => 'more']; break; }
            if (! $node instanceof \DOMElement) continue;
            if ($node->localName === 'p') {
                $block = $this->docxParagraph($xp, $node);
                if ($block) { $blocks[] = $block; $chars += mb_strlen(collect($block['runs'])->pluck('text')->join('')); }
            } elseif ($node->localName === 'tbl') {
                $rows = [];
                foreach ($xp->query('w:tr', $node) as $tr) {
                    $cells = [];
                    foreach ($xp->query('w:tc', $tr) as $tc) {
                        $text = [];
                        foreach ($xp->query('w:p', $tc) as $p) $text[] = $this->docxText($xp, $p);
                        $cells[] = $this->clean(implode("\n", array_filter($text, 'strlen')), 2000);
                    }
                    $rows[] = array_slice($cells, 0, 30);
                    if (count($rows) >= 300) break;
                }
                if ($rows) { $blocks[] = ['type' => 'table', 'rows' => $rows]; $chars += strlen(json_encode($rows)); }
            }
        }

        return ['type' => 'document', 'blocks' => $this->mergeLists($blocks)];
    }

    private function docxParagraph(\DOMXPath $xp, \DOMElement $p): ?array
    {
        $style = strtolower((string) $xp->evaluate('string(w:pPr/w:pStyle/@w:val)', $p));
        $isList = $xp->query('w:pPr/w:numPr', $p)->length > 0 || str_contains($style, 'list');

        $runs = [];
        foreach ($xp->query('.//w:r[not(ancestor::w:del)]', $p) as $r) {
            $text = '';
            foreach ($r->childNodes as $child) {
                if (! $child instanceof \DOMElement) continue;
                $text .= match ($child->localName) { 't' => $child->textContent, 'tab' => "\t", 'br', 'cr' => "\n", default => '' };
            }
            if ($text === '') continue;
            $runs[] = [
                'text' => $this->clean($text, 20000),
                'bold' => $xp->query('w:rPr/w:b[not(@w:val="0") and not(@w:val="false")]', $r)->length > 0,
                'italic' => $xp->query('w:rPr/w:i[not(@w:val="0") and not(@w:val="false")]', $r)->length > 0,
                'underline' => $xp->query('w:rPr/w:u[not(@w:val="none")]', $r)->length > 0,
            ];
        }
        if (! $runs) return ['type' => 'p', 'runs' => []];

        $level = null;
        if (preg_match('/^(heading|berschrift|titre)\s*([1-6])$/', $style, $m)) $level = (int) $m[2];
        elseif ($style === 'title') $level = 1;
        elseif ($style === 'subtitle') $level = 2;

        return match (true) {
            $level !== null => ['type' => 'h', 'level' => min(4, $level), 'runs' => $runs],
            $isList => ['type' => 'li', 'runs' => $runs],
            default => ['type' => 'p', 'runs' => $runs],
        };
    }

    private function docxText(\DOMXPath $xp, \DOMElement $p): string
    {
        $text = '';
        foreach ($xp->query('.//w:t[not(ancestor::w:del)]|.//w:tab', $p) as $n) $text .= $n->localName === 'tab' ? "\t" : $n->textContent;

        return $text;
    }

    /** Groups consecutive list items and collapses runs of empty paragraphs. */
    private function mergeLists(array $blocks): array
    {
        $out = [];
        foreach ($blocks as $block) {
            $last = array_key_last($out);
            if ($block['type'] === 'li') {
                if ($last !== null && $out[$last]['type'] === 'ul') { $out[$last]['items'][] = $block['runs']; continue; }
                $out[] = ['type' => 'ul', 'items' => [$block['runs']]];
                continue;
            }
            if ($block['type'] === 'p' && ! $block['runs'] && ($last === null || ($out[$last]['type'] === 'p' && ! $out[$last]['runs']))) continue;
            $out[] = $block;
        }

        return $out;
    }

    // ── Text ───────────────────────────────────────────────────────────

    private function text(string $path, string $ext): array
    {
        $limit = (int) config('filehub.preview.max_text_kb', 512) * 1024;
        $handle = fopen($path, 'rb');
        $raw = (string) fread($handle, $limit + 1);
        fclose($handle);

        $truncated = strlen($raw) > $limit;
        $text = $this->utf8(substr($raw, 0, $limit));

        if ($ext === 'json' && ! $truncated) {
            $decoded = json_decode($text, true, 64);
            if (json_last_error() === JSON_ERROR_NONE) {
                $text = (string) json_encode($decoded, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            }
        }

        return ['type' => 'text', 'text' => $this->clean($text, $limit, keepNewlines: true), 'truncated' => $truncated, 'markdown' => $ext === 'md'];
    }

    // ── Helpers ────────────────────────────────────────────────────────

    private function none(string $message): array
    {
        return ['type' => 'none', 'message' => $message];
    }

    private function cellString(mixed $value): string
    {
        if ($value === null) return '';
        if (is_bool($value)) return $value ? 'TRUE' : 'FALSE';
        if (is_float($value)) $value = rtrim(rtrim(number_format($value, 6, '.', ''), '0'), '.');

        return $this->clean((string) $value, 500);
    }

    private function utf8(string $value): string
    {
        if (str_starts_with($value, "\xEF\xBB\xBF")) $value = substr($value, 3);
        if (mb_check_encoding($value, 'UTF-8')) return $value;

        return mb_convert_encoding($value, 'UTF-8', 'Windows-1252');
    }

    /** Strips control characters (keeps tabs and, optionally, newlines) and caps the length. */
    private function clean(string $value, int $max, bool $keepNewlines = false): string
    {
        $value = (string) preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $value);
        if (! $keepNewlines) $value = str_replace("\r", '', $value);

        return mb_strlen($value) > $max ? mb_substr($value, 0, $max).'…' : $value;
    }

    /** @param list<list<string>> $rows */
    private function trimEmpty(array $rows): array
    {
        while ($rows && collect(end($rows))->every(fn ($v) => $v === '')) array_pop($rows);
        if (! $rows) return [];
        $width = 0;
        foreach ($rows as $row) {
            for ($i = count($row) - 1; $i >= 0; $i--) if ($row[$i] !== '') { $width = max($width, $i + 1); break; }
        }

        return array_map(fn ($row) => array_pad(array_slice($row, 0, $width), $width, ''), $rows);
    }
}
