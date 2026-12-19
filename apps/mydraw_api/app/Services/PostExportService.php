<?php

namespace App\Services;

use App\Exceptions\ApiException;
use App\Models\Gallery;
use App\Models\Post;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use ZipArchive;

class PostExportService
{
    public function __construct(
        private readonly ImageExportMetadataStripper $metadataStripper,
    ) {
    }

    public function exportImages(Request $request, int $postId): BinaryFileResponse
    {
        $this->ensureAuthenticatedAdmin($request);

        $post = Post::query()->find($postId);
        if (!$post) {
            throw new ApiException(404, 'Not found.', ['error' => 'not_found']);
        }

        $images = $this->resolveExportImages($post, $request->input('gallery_ids', []));
        $stripMetadata = $this->requestBoolean($request, 'strip_metadata');
        $stripPrompts = !$stripMetadata && $this->requestBoolean($request, 'strip_prompts');
        $stripPlatformBannedWords = !$stripMetadata && !$stripPrompts
            && $this->requestBoolean($request, 'strip_platform_banned_words', true);

        $disk = Storage::disk('s3');
        $tmpRoot = storage_path('app/tmp/post-export');
        if (!is_dir($tmpRoot) && !mkdir($tmpRoot, 0775, true) && !is_dir($tmpRoot)) {
            throw new ApiException(500, 'Failed to prepare export.', ['error' => 'export_tmp_failed']);
        }

        $stagingDir = $tmpRoot . '/' . Str::uuid()->toString();
        if (!mkdir($stagingDir, 0775, true) && !is_dir($stagingDir)) {
            throw new ApiException(500, 'Failed to prepare export.', ['error' => 'export_staging_failed']);
        }

        $usedNames = [];
        try {
            foreach ($images as $index => $image) {
                $key = $image->object_key;
                if (!$key || !$disk->exists($key)) {
                    throw new ApiException(
                        422,
                        'One or more original image files are missing.',
                        ['error' => 'original_missing', 'gallery_id' => $image->id],
                    );
                }

                $entryName = $this->uniqueArchiveEntryName(
                    (string) $key,
                    (int) $image->position,
                    $index + 1,
                    $usedNames,
                );
                $targetPath = $stagingDir . DIRECTORY_SEPARATOR . $entryName;
                $binary = $disk->get($key);
                if ($stripMetadata) {
                    $binary = $this->metadataStripper->strip($binary);
                } elseif ($stripPrompts) {
                    $binary = $this->metadataStripper->stripPrompts($binary);
                } elseif ($stripPlatformBannedWords) {
                    $binary = $this->metadataStripper->stripPlatformBannedWords($binary);
                }
                file_put_contents($targetPath, $binary);
            }

            $downloadName = $this->downloadFilename($post);
            $archivePath = $tmpRoot . '/' . Str::uuid()->toString() . '.zip';
            $this->createZipArchive($stagingDir, $archivePath);

            return response()->download($archivePath, $downloadName, [
                'Content-Type' => 'application/zip',
            ])->deleteFileAfterSend(true);
        } catch (ApiException $e) {
            throw $e;
        } catch (\Throwable $e) {
            Log::error('post-export/failed', [
                'post_id'   => $post->id,
                'exception' => get_class($e),
                'message'   => $e->getMessage(),
            ]);
            throw new ApiException(500, 'Export failed.', ['error' => 'export_failed']);
        } finally {
            $this->deleteDirectory($stagingDir);
        }
    }

    /**
     * @param  mixed  $galleryIds
     * @return \Illuminate\Support\Collection<int, Gallery>
     */
    private function resolveExportImages(Post $post, mixed $galleryIds)
    {
        if (!is_array($galleryIds) || count($galleryIds) < 1) {
            throw new ApiException(
                422,
                'Select at least one image to export.',
                ['error' => 'gallery_ids_required'],
            );
        }

        $ids = array_values(array_unique(array_map('intval', $galleryIds)));
        $ids = array_values(array_filter($ids, static fn (int $id): bool => $id > 0));
        if ($ids === []) {
            throw new ApiException(
                422,
                'Select at least one image to export.',
                ['error' => 'gallery_ids_invalid'],
            );
        }

        $images = Gallery::query()
            ->where('post_id', $post->id)
            ->whereIn('id', $ids)
            ->orderBy('position')
            ->orderBy('id')
            ->get();

        if ($images->count() !== count($ids)) {
            throw new ApiException(
                422,
                'One or more images do not belong to this post.',
                ['error' => 'gallery_ids_mismatch'],
            );
        }

        return $images;
    }

    private function createZipArchive(string $stagingDir, string $archivePath): void
    {
        $zip = new ZipArchive();
        if ($zip->open($archivePath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new ApiException(500, 'Failed to create archive.', ['error' => 'export_archive_failed']);
        }

        foreach (scandir($stagingDir) ?: [] as $name) {
            if ($name === '.' || $name === '..') {
                continue;
            }
            $fullPath = $stagingDir . DIRECTORY_SEPARATOR . $name;
            if (!is_file($fullPath)) {
                continue;
            }
            $zip->addFile($fullPath, $name);
        }

        $zip->close();
    }

    /**
     * @param  array<string, true>  $usedNames
     */
    private function uniqueArchiveEntryName(
        string $objectKey,
        int $position,
        int $sequence,
        array &$usedNames,
    ): string {
        $base = basename($objectKey);
        if ($base === '' || $base === '.' || $base === '..') {
            $base = 'image-' . $sequence . '.bin';
        }

        $prefix = sprintf('%03d-', max(1, $position > 0 ? $position : $sequence));
        $candidate = $prefix . $base;
        $stem = pathinfo($candidate, PATHINFO_FILENAME);
        $ext = pathinfo($candidate, PATHINFO_EXTENSION);
        $suffix = $ext !== '' ? '.' . $ext : '';
        $n = 1;

        while (isset($usedNames[$candidate])) {
            $candidate = $stem . '-' . $n . $suffix;
            $n++;
        }

        $usedNames[$candidate] = true;

        return $candidate;
    }

    private function downloadFilename(Post $post): string
    {
        $slug = Str::slug((string) ($post->title ?? 'post'), '-');
        if ($slug === '') {
            $slug = 'post-' . $post->id;
        }

        return $slug . '-export.zip';
    }

    private function deleteDirectory(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }

        foreach (scandir($dir) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $path = $dir . DIRECTORY_SEPARATOR . $entry;
            if (is_dir($path)) {
                $this->deleteDirectory($path);
            } else {
                @unlink($path);
            }
        }

        @rmdir($dir);
    }

    private function requestBoolean(Request $request, string $key, bool $default = false): bool
    {
        if (!$request->exists($key)) {
            return $default;
        }

        $raw = $request->input($key);
        if (is_bool($raw)) {
            return $raw;
        }
        if (is_string($raw)) {
            $normalized = strtolower(trim($raw));
            if (in_array($normalized, ['1', 'true', 'yes', 'on'], true)) {
                return true;
            }
            if (in_array($normalized, ['0', 'false', 'no', 'off', ''], true)) {
                return false;
            }
        }

        return filter_var($raw, FILTER_VALIDATE_BOOLEAN);
    }

    private function ensureAuthenticatedAdmin(Request $request): User
    {
        $user = $request->input('auth_user');
        if (!$user instanceof User) {
            throw new ApiException(401, 'Unauthorized.', ['error' => 'unauthorized']);
        }
        if (!$user->is_admin) {
            throw new ApiException(403, 'Forbidden.', ['error' => 'forbidden']);
        }

        return $user;
    }
}