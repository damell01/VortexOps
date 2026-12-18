<?php

namespace Tests\Feature\FileHub;

use App\Filament\Pages\FileHub;
use App\FileHub\FileHubAccess;
use App\FileHub\FileHubThumbnails;
use App\Models\FileHubDocument;
use App\Models\FileHubRecentView;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Opening a file shows it in a centered viewer, and the grid stays light:
 * cards use small thumbnails that load as they scroll in, the full file is
 * only requested once the viewer is open, and the preview routes let the
 * browser reuse what it already has for the same version, after checking
 * access every time.
 */
class FileHubViewerTest extends TestCase
{
    use FileHubTestHelpers;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpFileHub();
        $this->enableAdminModules([...\App\Support\AdminModules::enabledSlugs(), 'files']);
    }

    private function png(int $w = 1200, int $h = 800): string
    {
        $img = imagecreatetruecolor($w, $h);
        imagefill($img, 0, 0, imagecolorallocate($img, 120, 60, 200));
        ob_start();
        imagepng($img);

        return (string) ob_get_clean();
    }

    private function pdf(): string
    {
        return "%PDF-1.4\n%%EOF\n";
    }

    public function test_opening_a_file_shows_a_centered_viewer_with_name_download_and_close(): void
    {
        $company = $this->folder('Company');
        $doc = $this->file($company, 'stage-map.png', $this->png());

        $page = Livewire::actingAs($this->owner)->withQueryParams(['folder' => $company->id])->test(FileHub::class)
            ->call('openDocument', $doc->id)
            ->assertSet('detailTab', 'preview');
        $dom = $this->dom($page->html());
        $x = new \DOMXPath($dom);

        $viewer = $x->query('//section[contains(@class, "vxfh-viewer") and @role="dialog" and @aria-modal="true"]')->item(0);
        $this->assertNotNull($viewer, 'The file opens in the centered viewer dialog');
        $this->assertSame(0, $x->query('//*[contains(@class, "vxfh-drawer")]')->length, 'No side drawer any more');
        $this->assertStringContainsString('stage-map.png', $x->query('.//h2[@id="vxfh-viewer-title"]', $viewer)->item(0)?->textContent ?? '');
        $this->assertSame(1, $x->query('.//button[@aria-label="Close" and contains(@class, "vxfh-viewer-close")]', $viewer)->length);

        // Download in the header is a plain browser download (PR 679).
        $download = $x->query('.//header//a[contains(@href, "/download")]', $viewer)->item(0);
        $this->assertNotNull($download);
        $this->assertTrue($download->hasAttribute('download'));
        $this->assertTrue($download->hasAttribute('data-no-spa'));
        $this->assertFalse($download->hasAttribute('wire:click'));

        // The image is this exact version, lazily decoded, sized by the viewer, not by a side panel.
        $img = $x->query('.//div[contains(@class, "vxfh-image-stage")]/img', $viewer)->item(0);
        $this->assertNotNull($img);
        $this->assertSame('lazy', $img->getAttribute('loading'));
        $this->assertSame('async', $img->getAttribute('decoding'));
        $this->assertStringContainsString('/inline', $img->getAttribute('src'));
        $this->assertStringContainsString('version='.$doc->current_version_id, html_entity_decode($img->getAttribute('src')));

        // Info is closed until asked for; the preview stays in the middle when it opens.
        $this->assertSame(0, $x->query('//aside[contains(@class, "vxfh-viewer-info")]')->length);
        $this->assertSame(1, $x->query('//button[contains(@class, "vxfh-viewer-info-btn")]')->length);

        foreach (['details' => 'Owner', 'versions' => 'v1', 'activity' => 'Document created', 'access' => 'Change access'] as $tab => $text) {
            $html = $page->call('setDetailTab', $tab)->assertSee($text)->html();
            $x = new \DOMXPath($this->dom($html));
            $this->assertSame(1, $x->query('//aside[contains(@class, "vxfh-viewer-info")]')->length, "$tab opens the info panel");
            $this->assertSame(1, $x->query('//div[contains(@class, "vxfh-image-stage")]/img')->length, "the preview stays while $tab is open");
        }

        $page->call('setDetailTab', 'preview')->call('closeDocument')->assertSet('doc', null)->assertDontSeeHtml('vxfh-viewer');
    }

    public function test_the_viewer_still_hides_access_from_people_who_cannot_change_it(): void
    {
        $company = $this->folder('Company');
        $this->grant($company, ['streamer' => ['view' => true]]);
        $doc = $this->file($company, 'run-of-show.pdf', $this->pdf());

        $html = Livewire::actingAs($this->streamer)->withQueryParams(['folder' => $company->id])->test(FileHub::class)
            ->call('openDocument', $doc->id)
            ->call('setDetailTab', 'details')
            ->assertDontSeeHtml("setDetailTab('access')")
            ->html();

        // View-only: no download link anywhere in the viewer.
        $this->assertStringNotContainsString(route('file-hub.download', $doc->id), $html);
    }

    public function test_nothing_heavy_loads_until_a_file_is_opened(): void
    {
        $company = $this->folder('Company');
        $image = $this->file($company, 'banner.png', $this->png());
        $pdf = $this->file($company, 'guide.pdf', $this->pdf());

        $page = Livewire::actingAs($this->owner)->withQueryParams(['folder' => $company->id])->test(FileHub::class)->call('setView', 'grid');
        $html = $page->html();
        $x = new \DOMXPath($this->dom($html));

        // Cards ask for a small thumbnail of the current version, only as they scroll into view; never the file itself.
        $thumbs = $x->query('//div[contains(@class, "vxfh-thumb")]/img');
        $this->assertSame(1, $thumbs->length, 'Only the image gets a picture; the PDF card shows its icon');
        $thumb = $thumbs->item(0);
        $this->assertSame('lazy', $thumb->getAttribute('loading'));
        $this->assertSame('async', $thumb->getAttribute('decoding'));
        $this->assertSame(route('file-hub.thumb', ['document' => $image->id, 'version' => $image->current_version_id]), html_entity_decode($thumb->getAttribute('src')));
        $this->assertStringNotContainsString('/inline', $html);
        $this->assertSame(0, $x->query('//iframe | //video | //canvas | //embed | //object')->length);
        $this->assertStringNotContainsString('fileHubPdf', $html);

        // The PDF viewer (and its request for the file) exists only once the PDF is opened.
        $html = $page->call('openDocument', $pdf->id)->html();
        $this->assertStringContainsString('fileHubPdf(', $html);
        $this->assertStringContainsString('version='.$pdf->current_version_id, html_entity_decode($html));
    }

    public function test_the_inline_route_answers_304_for_the_same_version_after_checking_access(): void
    {
        $company = $this->folder('Company');
        $this->grant($company, ['streamer' => ['view' => true]]);
        $doc = $this->file($company, 'guide.pdf', $this->pdf());
        $url = route('file-hub.inline', ['document' => $doc->id, 'version' => $doc->current_version_id]);

        $first = $this->actingAs($this->streamer)->get($url)->assertOk();
        $etag = (string) $first->headers->get('ETag');
        $this->assertNotSame('', $etag);
        $this->assertStringContainsString('private', (string) $first->headers->get('Cache-Control'));
        $this->assertStringContainsString('no-cache', (string) $first->headers->get('Cache-Control'));
        $this->assertStringNotContainsString('public', (string) $first->headers->get('Cache-Control'));
        $this->assertNotNull($first->headers->get('Last-Modified'));
        $this->assertSame('nosniff', $first->headers->get('X-Content-Type-Options'));
        $this->assertSame($this->pdf(), $first->streamedContent());

        // Same version again: an empty 304, no file sent.
        $again = $this->actingAs($this->streamer)->get($url, ['If-None-Match' => $etag]);
        $again->assertStatus(304);
        $this->assertSame('', (string) $again->getContent());
        $this->assertSame($etag, $again->headers->get('ETag'));

        // Someone without access gets 404 even with the right ETag: access is checked before the cache.
        $this->actingAs($this->fulfillment)->get($url, ['If-None-Match' => $etag])->assertNotFound();

        // Access taken away: the browser's revalidation is refused too.
        $this->grant($company, ['streamer' => []]);
        $this->actingAs($this->streamer)->get($url, ['If-None-Match' => $etag])->assertNotFound();

        // A new version is a different ETag, so nobody keeps seeing the old one.
        $this->hub->replaceVersion($this->owner, $doc->fresh(), UploadedFile::fake()->createWithContent('guide.pdf', "%PDF-1.4\n% v2\n%%EOF\n"));
        FileHubAccess::flush();
        $doc = $doc->fresh();
        $current = $this->actingAs($this->owner)->get(route('file-hub.inline', ['document' => $doc->id]), ['If-None-Match' => $etag])->assertOk();
        $this->assertNotSame($etag, $current->headers->get('ETag'));

        // Downloads stay uncached.
        $this->assertStringContainsString('no-store', (string) $this->actingAs($this->owner)->get(route('file-hub.download', $doc->id))->headers->get('Cache-Control'));
    }

    public function test_the_thumbnail_route_serves_a_small_picture_with_the_same_access_checks(): void
    {
        $this->assertTrue(FileHubThumbnails::available(), 'GD is needed for thumbnails');
        $company = $this->folder('Company');
        $this->grant($company, ['streamer' => ['view' => true]]);
        $doc = $this->file($company, 'banner.png', $this->png(2400, 1600));
        $pdf = $this->file($company, 'guide.pdf', $this->pdf());
        $url = route('file-hub.thumb', ['document' => $doc->id, 'version' => $doc->current_version_id]);

        $response = $this->actingAs($this->streamer)->get($url)->assertOk();
        $bytes = $response->streamedContent();
        $size = getimagesizefromstring($bytes);
        $this->assertNotFalse($size);
        $this->assertLessThanOrEqual(FileHubThumbnails::SIZE, max($size[0], $size[1]));
        $this->assertSame(FileHubThumbnails::SIZE, $size[0]);
        $this->assertStringStartsWith('image/', (string) $response->headers->get('Content-Type'));
        $this->assertLessThan(strlen($this->png(2400, 1600)), strlen($bytes));
        $this->assertStringContainsString('no-cache', (string) $response->headers->get('Cache-Control'));
        $this->assertCount(1, Storage::disk('file_hub')->allFiles('thumbs'), 'Made once and kept');

        // Showing a card is not opening the document.
        $this->assertFalse(FileHubRecentView::where('user_id', $this->streamer->id)->where('document_id', $doc->id)->exists());

        $this->actingAs($this->streamer)->get($url, ['If-None-Match' => (string) $response->headers->get('ETag')])->assertStatus(304);
        $this->actingAs($this->fulfillment)->get($url)->assertNotFound();
        $this->actingAs($this->fulfillment)->get($url, ['If-None-Match' => (string) $response->headers->get('ETag')])->assertNotFound();
        $this->actingAs($this->owner)->get(route('file-hub.thumb', ['document' => $pdf->id]))->assertNotFound();
        // A version id from another document is refused.
        $this->actingAs($this->owner)->get(route('file-hub.thumb', ['document' => $doc->id, 'version' => $pdf->current_version_id]))->assertNotFound();
    }

    public function test_viewer_markup_uses_no_browser_dialogs(): void
    {
        foreach (['file-hub-detail', 'file-hub-picker'] as $partial) {
            $blade = file_get_contents(resource_path("views/filament/pages/partials/{$partial}.blade.php"));
            $this->assertDoesNotMatchRegularExpression('/\b(confirm|alert|prompt)\s*\(/', $blade, $partial);
        }
    }

    private function dom(string $html): \DOMDocument
    {
        $dom = new \DOMDocument();
        $previous = libxml_use_internal_errors(true);
        $dom->loadHTML('<?xml encoding="utf-8"?>'.$html);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        return $dom;
    }
}
