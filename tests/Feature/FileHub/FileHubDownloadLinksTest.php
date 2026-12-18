<?php

namespace Tests\Feature\FileHub;

use App\Filament\Pages\FileHub;
use App\FileHub\FileHubAccess;
use App\Models\FileHubDocument;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Downloading froze the page: spa-links.js sent the plain download link through
 * Livewire.navigate, which fetched the whole file as text and swapped it in as
 * the page. Every download control must be a real browser download: a link to
 * the download route with `download` (and `data-no-spa`), never a Livewire
 * action, and nothing on it or around it that runs a Livewire call or opens an
 * overlay when it is clicked.
 */
class FileHubDownloadLinksTest extends TestCase
{
    use FileHubTestHelpers;
    use RefreshDatabase;

    /** Attributes that would take the click away from the browser's own download. */
    private const CLICK_TAKERS = ['wire:click', 'wire:navigate', 'x-navigate', 'x-on:click', '@click', 'onclick', 'target'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpFileHub();
        $this->enableAdminModules([...\App\Support\AdminModules::enabledSlugs(), 'files']);
    }

    public function test_download_route_streams_an_attachment_for_someone_with_download_rights(): void
    {
        $company = $this->folder('Company');
        $this->grant($company, ['streamer' => ['view' => true, 'download' => true]]);
        $doc = $this->file($company, 'notes.txt', 'first');
        $old = $doc->currentVersion;
        $this->hub->replaceVersion($this->owner, $doc->fresh(), UploadedFile::fake()->createWithContent('notes.txt', 'second'));
        FileHubAccess::flush();

        $response = $this->actingAs($this->streamer)->get(route('file-hub.download', $doc->id))->assertOk();
        $this->assertStringStartsWith('attachment;', (string) $response->headers->get('Content-Disposition'));
        $this->assertSame('second', $response->streamedContent());
        $this->assertDatabaseHas('activity_log', ['log_name' => 'file_hub', 'event' => 'downloaded', 'subject_id' => $doc->id, 'causer_id' => $this->streamer->id]);

        // An earlier version from Versions downloads the same way, under its own name.
        $response = $this->actingAs($this->streamer)->get(route('file-hub.download', ['document' => $doc->id, 'version' => $old->id]))->assertOk();
        $this->assertStringStartsWith('attachment;', (string) $response->headers->get('Content-Disposition'));
        $this->assertStringContainsString('(v1)', (string) $response->headers->get('Content-Disposition'));
        $this->assertSame('first', $response->streamedContent());
    }

    public function test_view_only_people_are_refused_the_download(): void
    {
        $company = $this->folder('Company');
        $this->grant($company, ['streamer' => ['view' => true]]);
        $doc = $this->file($company, 'notes.txt', 'secret');

        // The route answers 404 (not 403) for anything the person can't download,
        // as for every File Hub file route, so ids reveal nothing.
        $response = $this->actingAs($this->streamer)->get(route('file-hub.download', $doc->id))->assertNotFound();
        $this->assertStringNotContainsString('secret', (string) $response->getContent());
        $this->assertDatabaseMissing('activity_log', ['log_name' => 'file_hub', 'event' => 'downloaded', 'subject_id' => $doc->id]);
    }

    public function test_every_download_control_is_a_plain_browser_download_link(): void
    {
        $company = $this->folder('Company');
        $doc = $this->file($company, 'bundle.zip', $this->zip('a.txt'));
        $this->hub->replaceVersion($this->owner, $doc->fresh(), UploadedFile::fake()->createWithContent('bundle.zip', $this->zip('b.txt')));
        FileHubAccess::flush();
        $doc = $doc->fresh();

        $page = Livewire::actingAs($this->owner)->withQueryParams(['folder' => $company->id])->test(FileHub::class);

        // Grid card menu (also opened by right-click) and list row menu.
        $this->assertDownloadLinks($page->call('setView', 'grid')->html(), $doc, 1);
        $this->assertDownloadLinks($page->call('setView', 'list')->html(), $doc, 1);

        // Drawer: header button plus the no-preview card's button.
        $page->call('openDocument', $doc->id)->call('setDetailTab', 'preview');
        $this->assertDownloadLinks($page->html(), $doc, 3);

        // Versions: one link per version, the earlier one carrying ?version=.
        $page->call('setDetailTab', 'versions');
        $html = $page->html();
        $this->assertDownloadLinks($html, $doc, 4);
        $this->assertCount(2, array_filter($this->downloadLinks($html, $doc), fn (\DOMElement $a) => str_contains($a->getAttribute('href'), 'version=')));
    }

    public function test_the_page_has_no_livewire_download_action(): void
    {
        $actions = array_map(fn (\ReflectionMethod $m) => strtolower($m->getName()), (new \ReflectionClass(FileHub::class))->getMethods(\ReflectionMethod::IS_PUBLIC));

        $this->assertSame([], array_values(array_filter($actions, fn (string $name) => str_contains($name, 'download'))));
    }

    public function test_spa_links_and_the_navigation_loader_leave_download_links_to_the_browser(): void
    {
        $spa = file_get_contents(resource_path('js/spa-links.js'));
        $this->assertStringContainsString("hasAttribute('download')", $spa);
        $this->assertStringContainsString("hasAttribute('data-no-spa')", $spa);

        $app = file_get_contents(resource_path('js/app.js'));
        $this->assertStringContainsString("link.hasAttribute('download')", $app);
    }

    public function test_spa_links_leaves_every_admin_download_url_to_the_browser(): void
    {
        $spa = file_get_contents(resource_path('js/spa-links.js'));

        // The rule is a regex constant that navigableUrl() checks before it hands a link to Livewire.navigate.
        $this->assertMatchesRegularExpression('#const DOWNLOAD_SEGMENT = /(.+)/i;#', $spa);
        preg_match('#const DOWNLOAD_SEGMENT = /(.+)/i;#', $spa, $m);
        $this->assertStringContainsString('if (DOWNLOAD_SEGMENT.test(url.pathname)) return null;', $spa);
        $navigable = substr($spa, strpos($spa, 'function navigableUrl'));
        $this->assertLessThan(strpos($navigable, 'return url.href'), strpos($navigable, 'DOWNLOAD_SEGMENT.test'));

        $pattern = '#'.$m[1].'#i';
        foreach (['/admin/file-hub/documents/12/download', '/admin/file-hub/download-zip', '/admin/reports/7/downloads/3', '/admin/Download'] as $path) {
            $this->assertSame(1, preg_match($pattern, $path), "$path should be left to the browser");
        }
        foreach (['/admin', '/admin/file-hub', '/admin/file-hub/documents/12/inline', '/admin/my-downloads-page', '/admin/reports'] as $path) {
            $this->assertSame(0, preg_match($pattern, $path), "$path is a page and should still navigate in place");
        }
    }

    private function assertDownloadLinks(string $html, FileHubDocument $doc, int $atLeast): void
    {
        $links = $this->downloadLinks($html, $doc);
        $this->assertGreaterThanOrEqual($atLeast, count($links), 'Expected download links for '.$doc->name);

        foreach ($links as $link) {
            $where = $link->getAttribute('href');
            $this->assertSame('a', strtolower($link->nodeName), $where);
            $this->assertTrue($this->has($link, 'download'), "$where has no download attribute");
            $this->assertTrue($this->has($link, 'data-no-spa'), "$where has no data-no-spa attribute");
            foreach (self::CLICK_TAKERS as $attribute) {
                $this->assertFalse($this->has($link, $attribute), "$where has $attribute");
            }

            // Nothing it sits in runs a Livewire call when the click bubbles up.
            for ($node = $link->parentNode; $node instanceof \DOMElement; $node = $node->parentNode) {
                $this->assertFalse($this->has($node, 'wire:click'), "$where sits inside an element with wire:click");
            }
        }
    }

    /** @return list<\DOMElement> every element whose href points at this document's download route */
    private function downloadLinks(string $html, FileHubDocument $doc): array
    {
        $dom = new \DOMDocument();
        $previous = libxml_use_internal_errors(true);
        $dom->loadHTML('<?xml encoding="utf-8"?>'.$html);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        $base = route('file-hub.download', $doc->id);
        $found = [];
        foreach ((new \DOMXPath($dom))->query('//*[@href]') as $el) {
            $href = html_entity_decode($el->getAttribute('href'));
            if ($href === $base || str_starts_with($href, $base.'?')) $found[] = $el;
        }

        return $found;
    }

    private function zip(string $entry): string
    {
        $path = tempnam(sys_get_temp_dir(), 'fhz');
        $zip = new \ZipArchive();
        $zip->open($path, \ZipArchive::OVERWRITE);
        $zip->addFromString($entry, 'x');
        $zip->close();
        $bytes = file_get_contents($path);
        @unlink($path);

        return $bytes;
    }

    private function has(\DOMElement $el, string $name): bool
    {
        foreach ($el->attributes as $attribute) {
            if (strtolower($attribute->nodeName) === $name) return true;
        }

        return false;
    }
}
