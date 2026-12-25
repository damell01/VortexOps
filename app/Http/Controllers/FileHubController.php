<?php

namespace App\Http\Controllers;

use App\Filament\Pages\FileHub;
use App\FileHub\FileHubAccess;
use App\FileHub\FileHubException;
use App\FileHub\FileHubService;
use App\FileHub\FileHubThumbnails;
use App\FileHub\FileTypes;
use App\Models\FileHubDocument;
use App\Models\FileHubVersion;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The only way a File Hub file leaves the server. Every request checks the
 * signed-in person's access to that exact document; anything they cannot
 * open answers 404, so guessing ids reveals nothing.
 */
class FileHubController extends Controller
{
    public function __construct(private readonly FileHubService $files) {}

    public function download(Request $request, int $document): StreamedResponse
    {
        $this->ensureModuleAccess();
        $user = $request->user();
        $doc = $this->viewable($document);
        abort_unless(FileHubAccess::for($user)->document($doc)->download, 404);

        $version = $this->version($doc, $request->integer('version') ?: null);
        $this->files->recordDownload($user, $doc, $version);

        return $this->stream($doc, $version, 'attachment');
    }

    /**
     * For the in-app viewers (PDF, images). Never for types a browser could run.
     *
     * Access is checked on every request, before anything else. The browser may
     * keep the bytes but must ask again each time (no-cache); when it already
     * has this exact version it gets an empty 304 instead of the whole file.
     */
    public function inline(Request $request, int $document): Response
    {
        $this->ensureModuleAccess();
        $user = $request->user();
        $doc = $this->viewable($document);
        $version = $this->version($doc, $request->integer('version') ?: null);

        $ext = strtolower((string) $version->extension);
        abort_unless($ext === 'pdf' || in_array($ext, FileTypes::INLINE_IMAGES, true), 404);

        $this->files->recordView($user, $doc);

        if ($unchanged = $this->notModified($request, $version, 'inline')) return $unchanged;

        return $this->revalidate($this->stream($doc, $version, 'inline'), $version, 'inline');
    }

    /**
     * A small picture of an image document for its card in the grid, so the
     * grid never pulls whole files. Same access check and caching as inline;
     * it does not count as opening the document.
     */
    public function thumb(Request $request, int $document, FileHubThumbnails $thumbnails): Response
    {
        $this->ensureModuleAccess();
        $doc = $this->viewable($document);
        $version = $this->version($doc, $request->integer('version') ?: null);
        abort_unless(in_array(strtolower((string) $version->extension), FileTypes::INLINE_IMAGES, true), 404);

        if ($unchanged = $this->notModified($request, $version, 'thumb')) return $unchanged;

        $thumb = $thumbnails->for($version);
        if (! $thumb) {
            // No thumbnail could be made (no GD, or a huge or broken image): a small
            // original stands in, anything else answers 404 and the card keeps its icon.
            abort_unless(! FileHubThumbnails::available() && (int) $version->size <= 2 * 1024 * 1024, 404);

            return $this->revalidate($this->stream($doc, $version, 'inline'), $version, 'thumb');
        }

        $disk = Storage::disk($version->disk);

        return $this->revalidate(response()->stream(function () use ($disk, $thumb) {
            $stream = $disk->readStream($thumb['path']);
            fpassthru($stream);
            if (is_resource($stream)) fclose($stream);
        }, 200, [
            'Content-Type' => $thumb['mime'],
            'Content-Length' => (string) $disk->size($thumb['path']),
            'Content-Disposition' => 'inline',
            'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => "default-src 'none'; sandbox",
            'Cross-Origin-Resource-Policy' => 'same-origin',
        ]), $version, 'thumb');
    }

    public function upload(Request $request): JsonResponse
    {
        $this->ensureModuleAccess();
        $request->validate([
            // Empty = the top level, outside any folder (the service allows that for admins only).
            'folder_id' => ['nullable', 'integer'],
            'file' => ['required', 'file', 'max:'.(max(1, (int) config('filehub.max_upload_mb', 50)) * 1024)],
            // Who can see it, from the upload dialog. The service checks the person may choose this.
            'access' => ['nullable', 'array'],
            'access.mode' => ['nullable', 'string', 'in:inherit,admins,custom'],
            'access.roles' => ['nullable', 'array', 'max:50'],
            'access.roles.*' => ['nullable', 'string', 'in:,view,download,upload,manage'],
            'access.users' => ['nullable', 'array', 'max:500'],
            'access.users.*' => ['nullable', 'string', 'in:,view,download,upload,manage'],
        ], ['file.max' => 'Files can be at most '.config('filehub.max_upload_mb', 50).' MB.', 'file.uploaded' => 'The upload didn\'t finish. The file may be larger than the server allows.']);

        try {
            $folderId = $request->filled('folder_id') ? $request->integer('folder_id') : null;
            $choice = $request->has('access') ? (array) $request->input('access') : null;
            $doc = $this->files->upload($request->user(), $folderId, $request->file('file'), choice: $choice);
        } catch (FileHubException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(['id' => $doc->id, 'name' => $doc->name]);
    }

    public function replace(Request $request, int $document): JsonResponse
    {
        $this->ensureModuleAccess();
        $request->validate([
            'file' => ['required', 'file', 'max:'.(max(1, (int) config('filehub.max_upload_mb', 50)) * 1024)],
            'note' => ['nullable', 'string', 'max:500'],
        ]);

        // A document they can't open answers 404 like every other file route.
        $doc = $this->viewable($document);

        try {
            $version = $this->files->replaceVersion($request->user(), $doc, $request->file('file'), $request->string('note')->toString());
        } catch (FileHubException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(['id' => $doc->id, 'version' => $version->version_number]);
    }

    /** Several documents in one zip. Anything the person cannot download is left out and listed. */
    public function zip(Request $request): Response
    {
        $this->ensureModuleAccess();
        $data = $request->validate(['ids' => ['required', 'array', 'max:200'], 'ids.*' => ['integer']]);
        $user = $request->user();
        $access = FileHubAccess::for($user);

        $docs = $access->documentQuery(true)->whereIn('id', $data['ids'])->with('currentVersion')->get()
            ->filter(fn (FileHubDocument $d) => $access->document($d)->download && $d->currentVersion);
        abort_if($docs->isEmpty(), 404);

        $tmp = tempnam(sys_get_temp_dir(), 'fhzip');
        $zip = new \ZipArchive();
        abort_unless($zip->open($tmp, \ZipArchive::OVERWRITE) === true, 500);

        $used = [];
        $skipped = count($data['ids']) - $docs->count();
        foreach ($docs as $doc) {
            $version = $doc->currentVersion;
            $name = $this->uniqueZipName($doc->name, $used);
            $path = Storage::disk($version->disk)->path($version->path);
            if (! is_file($path)) { $skipped++; continue; }
            $zip->addFile($path, $name);
            $this->files->recordDownload($user, $doc, $version, 'bulk');
        }
        if ($skipped > 0) $zip->setArchiveComment($skipped.' selected item(s) were left out because you can\'t download them.');
        $zip->close();

        return response()->download($tmp, 'File Hub '.now()->format('Y-m-d His').'.zip', [
            'Content-Type' => 'application/zip',
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ])->deleteFileAfterSend();
    }

    // ── Internals ──────────────────────────────────────────────────────

    private function ensureModuleAccess(): void
    {
        abort_unless(FileHub::canAccess(), 404);
    }

    private function viewable(int $id): FileHubDocument
    {
        try {
            return $this->files->findDocument(request()->user(), $id);
        } catch (FileHubException) {
            abort(404);
        }
    }

    private function version(FileHubDocument $doc, ?int $versionId): FileHubVersion
    {
        $version = FileHubVersion::where('document_id', $doc->id)->find($versionId ?? $doc->current_version_id);
        abort_unless($version, 404);

        return $version;
    }

    /** A version's bytes never change, so its id and checksum name them exactly. */
    private function etag(FileHubVersion $version, string $kind): string
    {
        return '"fh-'.$kind.'-'.$version->id.'-'.substr((string) $version->checksum, 0, 16).'"';
    }

    /** An empty 304 when the browser already holds this exact version. Only ever called after the access check. */
    private function notModified(Request $request, FileHubVersion $version, string $kind): ?Response
    {
        $response = $this->revalidate(new Response(), $version, $kind);

        return $response->isNotModified($request) ? $response : null;
    }

    /**
     * Private to this person's browser, kept, but checked with the server on
     * every use, so a change of access applies at once.
     */
    private function revalidate(Response $response, FileHubVersion $version, string $kind): Response
    {
        $response->headers->set('Cache-Control', 'private, no-cache');
        $response->setEtag(trim($this->etag($version, $kind), '"'));
        if ($version->created_at) $response->setLastModified($version->created_at);
        $response->headers->set('Vary', 'Cookie');

        return $response;
    }

    private function stream(FileHubDocument $doc, FileHubVersion $version, string $disposition): StreamedResponse
    {
        $disk = Storage::disk($version->disk);
        abort_unless($disk->exists($version->path), 404);

        $name = $doc->name;
        if ($version->id !== $doc->current_version_id) {
            $name = pathinfo($name, PATHINFO_FILENAME).' (v'.$version->version_number.')'.($version->extension ? '.'.$version->extension : '');
        }
        $fallback = preg_replace('/[^\x20-\x7E]|["\\\\%\/]/', '_', $name) ?: 'download';

        return response()->stream(function () use ($disk, $version) {
            $stream = $disk->readStream($version->path);
            fpassthru($stream);
            if (is_resource($stream)) fclose($stream);
        }, 200, [
            'Content-Type' => FileTypes::serveMime($version->extension),
            'Content-Length' => (string) $disk->size($version->path),
            'Content-Disposition' => HeaderUtils::makeDisposition($disposition, $name, $fallback),
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store',
            // Even if a browser decided to render it, nothing in it could run.
            'Content-Security-Policy' => "default-src 'none'; img-src 'self' data:; style-src 'unsafe-inline'; plugin-types application/pdf; sandbox",
            'Cross-Origin-Resource-Policy' => 'same-origin',
        ]);
    }

    private function uniqueZipName(string $name, array &$used): string
    {
        $candidate = $name;
        $i = 2;
        while (isset($used[mb_strtolower($candidate)])) {
            $ext = pathinfo($name, PATHINFO_EXTENSION);
            $candidate = pathinfo($name, PATHINFO_FILENAME).' ('.$i++.')'.($ext ? '.'.$ext : '');
        }
        $used[mb_strtolower($candidate)] = true;

        return $candidate;
    }
}
