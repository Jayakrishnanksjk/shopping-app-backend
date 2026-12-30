<?php

namespace App\Http\Controllers;

use App\Models\Attachment;
use App\Services\StorageImageCompressor;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use RuntimeException;

class ImageCompressionController extends Controller
{
    const EXTENSIONS = ['jpg', 'jpeg', 'png', 'webp'];

    private function getScanRoots(): array
    {
        $candidates = [
            'public' => public_path(),
            'storage' => storage_path('app/public'),
        ];

        $roots = [];
        foreach ($candidates as $prefix => $dir) {
            $real = is_dir($dir) ? realpath($dir) : false;
            if ($real && !in_array($real, $roots, true)) {
                $roots[$prefix] = $real;
            }
        }

        return $roots;
    }

    public function scan()
    {
        clearstatcache();
        $groups = [
            'gt_5mb' => [],
            'gt_2mb' => [],
            'gt_1mb' => [],
            'gt_500kb' => [],
            'lte_500kb' => [],
        ];
        $totalCount = 0;

        foreach ($this->getScanRoots() as $prefix => $root) {
            foreach (File::allFiles($root) as $file) {
                // Also leaves out the .bak files themselves
                if (!in_array(strtolower($file->getExtension()), self::EXTENSIONS, true)) {
                    continue;
                }

                $relativePath = str_replace('\\', '/', $file->getRelativePathname());
                $urlPrefix = $prefix === 'public' ? '' : 'storage/';
                $item = [
                    'path' => $prefix . ':' . $relativePath,
                    'filename' => $file->getFilename(),
                    'url' => asset($urlPrefix . $relativePath),
                ] + $this->fileState($file->getPathname());

                $groups[$this->groupFor($item['size'])][] = $item;
                $totalCount++;
            }
        }

        return response()->json([
            'groups' => $groups,
            'total_count' => $totalCount,
        ]);
    }

    public function compress(Request $request, StorageImageCompressor $compressor)
    {
        $request->validate([
            'paths' => ['required', 'array', 'min:1'],
            'paths.*' => ['required', 'string'],
            'quality' => ['nullable', 'integer', 'min:40', 'max:95'],
        ]);
        $quality = (int) $request->input('quality', 82);

        return $this->each($request, function (string $fullPath) use ($compressor, $quality) {
            $originalSize = filesize($fullPath);
            $backupPath = $fullPath . '.bak';
            $tempPath = $fullPath . '.tmp_' . uniqid();

            try {
                $skipReason = $compressor->compress($fullPath, $tempPath, $quality);
                if ($skipReason) {
                    $this->dropPointlessBackup($fullPath, $backupPath);

                    return [
                        'status' => 'skipped',
                        'original_size' => $originalSize,
                        'compressed_size' => $originalSize,
                        'saved_percent' => 0,
                        'reason' => $skipReason,
                    ];
                }

                // The first original is kept, even after compressing again
                if (!is_file($backupPath)) {
                    $this->copyFile($fullPath, $backupPath);
                }
                $this->swap($tempPath, $fullPath);
            } finally {
                if (is_file($tempPath)) {
                    @unlink($tempPath);
                }
            }

            $compressedSize = filesize($fullPath);

            return [
                'status' => 'success',
                'original_size' => $originalSize,
                'compressed_size' => $compressedSize,
                'saved_percent' => (int) round(($originalSize - $compressedSize) / $originalSize * 100),
            ];
        });
    }

    /** Puts the .bak original back in place of the compressed image */
    public function restore(Request $request)
    {
        $request->validate([
            'paths' => ['required', 'array', 'min:1'],
            'paths.*' => ['required', 'string'],
        ]);

        return $this->each($request, function (string $fullPath) {
            $backupPath = $fullPath . '.bak';
            if (!is_file($backupPath)) {
                throw new RuntimeException('No backup exists for this image');
            }
            if (!@getimagesize($backupPath)) {
                throw new RuntimeException('The backup is damaged, so the current image was kept');
            }
            $this->swap($backupPath, $fullPath);

            return ['status' => 'restored', 'restored_size' => filesize($fullPath)];
        });
    }

    /** Runs $work on each requested image. One bad image never stops the rest. */
    private function each(Request $request, callable $work)
    {
        @set_time_limit(300);
        $results = [];

        foreach ($request->input('paths') as $rawPath) {
            $fullPath = $this->resolve($rawPath);
            if (!$fullPath) {
                $results[] = [
                    'path' => $rawPath,
                    'status' => 'failed',
                    'reason' => 'File not found or invalid path',
                ];
                continue;
            }

            try {
                $result = $work($fullPath);
            } catch (\Throwable $e) {
                $result = ['status' => 'failed', 'reason' => $e->getMessage()];
            }

            clearstatcache();
            $state = $this->fileState($fullPath);
            if (in_array($result['status'], ['success', 'restored'], true)) {
                $this->updateMediaLibrarySize($rawPath, $state['size']);
            }
            $results[] = ['path' => $rawPath] + $result + ['file' => $state];
        }

        return response()->json(['results' => $results]);
    }

    /** Only existing images inside the scanned folders */
    private function resolve(string $rawPath): ?string
    {
        [$prefix, $relativePath] = strpos($rawPath, ':') !== false
            ? explode(':', $rawPath, 2)
            : ['storage', $rawPath];

        $root = $this->getScanRoots()[$prefix] ?? null;
        $fullPath = $root && strpos($relativePath, "\0") === false
            ? realpath($root . DIRECTORY_SEPARATOR . $relativePath)
            : false;

        $allowed = $fullPath
            && strpos($fullPath, $root . DIRECTORY_SEPARATOR) === 0
            && is_file($fullPath)
            && in_array(strtolower(pathinfo($fullPath, PATHINFO_EXTENSION)), self::EXTENSIONS, true);

        return $allowed ? $fullPath : null;
    }

    private function fileState(string $fullPath): array
    {
        $size = filesize($fullPath);
        $backupSize = is_file($fullPath . '.bak') ? filesize($fullPath . '.bak') : null;

        // Older versions also backed up images they then skipped. A same-size
        // backup is that same image, so there is nothing to restore.
        $hasBackup = $backupSize !== null && $backupSize !== $size;

        return [
            'size' => $size,
            'modified' => filemtime($fullPath),
            'has_backup' => $hasBackup,
            'backup_size' => $hasBackup ? $backupSize : null,
        ];
    }

    private function groupFor(int $size): string
    {
        $mb = 1024 * 1024;

        return match (true) {
            $size > 5 * $mb => 'gt_5mb',
            $size > 2 * $mb => 'gt_2mb',
            $size > $mb => 'gt_1mb',
            $size > 500 * 1024 => 'gt_500kb',
            default => 'lte_500kb',
        };
    }

    private function copyFile(string $from, string $to): void
    {
        if (!@copy($from, $to) || filesize($to) !== filesize($from)) {
            @unlink($to);
            throw new RuntimeException('Could not create the .bak backup. Check disk space and folder permissions');
        }
    }

    /** rename() swaps the file in one step, so visitors never get half an image */
    private function swap(string $from, string $to): void
    {
        @chmod($from, fileperms($to) & 0777);
        if (!@rename($from, $to)) {
            throw new RuntimeException('Could not replace the image. Check folder permissions');
        }
        clearstatcache();
    }

    /** Removes a backup only when it is byte for byte the image itself */
    private function dropPointlessBackup(string $fullPath, string $backupPath): void
    {
        if (is_file($backupPath)
            && filesize($backupPath) === filesize($fullPath)
            && hash_file('sha256', $backupPath) === hash_file('sha256', $fullPath)) {
            @unlink($backupPath);
        }
    }

    /** Media Library shows the size stored in the database, so keep it in step */
    private function updateMediaLibrarySize(string $rawPath, int $size): void
    {
        if (!preg_match('~^(?:storage:)?(\d+)/([^/]+)$~', $rawPath, $match)) {
            return;
        }
        try {
            DB::table((new Attachment)->getTable())
                ->where('id', $match[1])
                ->where('file_name', $match[2])
                ->update(['size' => $size]);
        } catch (\Throwable $e) {
            report($e);
        }
    }
}
