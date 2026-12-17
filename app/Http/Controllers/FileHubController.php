<?php

namespace App\Http\Controllers;

use App\Filament\Pages\FileHub;
use App\FileHub\FileHubAccess;
use App\FileHub\FileHubException;
use App\FileHub\FileHubService;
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

    /** For the in-app viewers (PDF, images, text). Never for types a browser could run. */
    public function inline(Request $request, int $document): StreamedResponse
    {
        $this->ensureModuleAccess();
        $user = $request->user();
        $doc = $this->viewable($document);
        $version = $this->version($doc, $request->integer('version') ?: null);

        $ext = strtolower((string) $version->extension);
        abort_unless($ext === 'pdf' || in_array($ext, FileTypes::INLINE_IMAGES, true), 404);

        $this->files->recordView($user, $doc);

        return $this->stream($doc, $version, 'inline');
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
