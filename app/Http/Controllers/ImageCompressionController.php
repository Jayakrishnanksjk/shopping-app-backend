<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\File;

class ImageCompressionController extends Controller
{
    private function getScanRoots(): array
    {
        $candidates = [
            'storage' => storage_path('app/public'),
            'uploads' => public_path('uploads'),
            'public_storage' => public_path('storage'),
        ];

        $roots = [];
        $seenReal = [];
        foreach ($candidates as $prefix => $dir) {
            $real = is_dir($dir) ? realpath($dir) : false;
            if ($real && !in_array($real, $seenReal, true)) {
                $seenReal[] = $real;
                $roots[$prefix] = $real;
            }
        }
        return $roots;
    }

    public function scan()
    {
        $roots = $this->getScanRoots();
        $groups = [
            'gt_5mb' => [],
            'gt_2mb' => [],
            'gt_1mb' => [],
            'gt_500kb' => [],
            'lte_500kb' => [],
        ];

        $extensions = ['jpg', 'jpeg', 'png', 'webp'];

        foreach ($roots as $prefix => $root) {
            $files = File::allFiles($root);
            foreach ($files as $file) {
                $ext = strtolower($file->getExtension());
                if (!in_array($ext, $extensions, true)) {
                    continue;
                }

                $size = $file->getSize();
                $relativePath = str_replace('\\', '/', $file->getRelativePathname());
                $urlPrefix = $prefix === 'uploads' ? 'uploads/' : 'storage/';

                $item = [
                    'path' => $prefix . ':' . $relativePath,
                    'filename' => $file->getFilename(),
                    'size' => $size,
                    'url' => asset($urlPrefix . $relativePath),
                    'has_backup' => file_exists($file->getPathname() . '.bak'),
                ];

                if ($size > 5 * 1024 * 1024) {
                    $groups['gt_5mb'][] = $item;
                } elseif ($size > 2 * 1024 * 1024) {
                    $groups['gt_2mb'][] = $item;
                } elseif ($size > 1 * 1024 * 1024) {
                    $groups['gt_1mb'][] = $item;
                } elseif ($size > 500 * 1024) {
                    $groups['gt_500kb'][] = $item;
                } else {
                    $groups['lte_500kb'][] = $item;
                }
            }
        }

        $totalCount = count($groups['gt_5mb']) + count($groups['gt_2mb']) + count($groups['gt_1mb']) + count($groups['gt_500kb']) + count($groups['lte_500kb']);

        return response()->json([
            'groups' => $groups,
            'total_count' => $totalCount,
        ]);
    }

    public function compress(Request $request)
    {
        $request->validate([
            'paths' => ['required', 'array', 'min:1'],
            'paths.*' => ['required', 'string'],
            'quality' => ['nullable', 'integer', 'min:40', 'max:95'],
        ]);

        $quality = (int) ($request->input('quality', 82));
        $roots = $this->getScanRoots();
        $results = [];

        foreach ($request->input('paths') as $rawPath) {
            $prefix = 'storage';
            $relativePath = $rawPath;
            if (strpos($rawPath, ':') !== false) {
                [$prefix, $relativePath] = explode(':', $rawPath, 2);
            }

            $root = $roots[$prefix] ?? ($roots['storage'] ?? null);
            $cleanRel = ltrim(str_replace(['\\', '..'], ['/', ''], $relativePath), '/');
            $fullPath = $root ? realpath($root . DIRECTORY_SEPARATOR . $cleanRel) : false;

            if (!$fullPath || !$root || strpos($fullPath, $root) !== 0 || !is_file($fullPath)) {
                $results[] = [
                    'path' => $rawPath,
                    'status' => 'failed',
                    'reason' => 'File not found or invalid path',
                ];
                continue;
            }

            $originalSize = filesize($fullPath);
            $backupPath = $fullPath . '.bak';
            $tempPath = $fullPath . '.tmp_' . uniqid();

            if (!file_exists($backupPath) && !@copy($fullPath, $backupPath)) {
                $results[] = [
                    'path' => $rawPath,
                    'status' => 'failed',
                    'reason' => 'Failed to create .bak backup',
                ];
                continue;
            }

            try {
                $raw = @file_get_contents($fullPath);
                $img = $raw ? @imagecreatefromstring($raw) : false;
                if (!$img) {
                    throw new \RuntimeException('Unreadable source image');
                }

                $origInfo = @getimagesize($fullPath);
                $mime = $origInfo['mime'] ?? 'image/jpeg';

                $savedOk = false;
                if ($mime === 'image/png') {
                    imagesavealpha($img, true);
                    $pngLevel = (int) round((100 - $quality) / 11);
                    $savedOk = @imagepng($img, $tempPath, max(0, min(9, $pngLevel)));
                } elseif ($mime === 'image/webp' && function_exists('imagewebp')) {
                    $savedOk = @imagewebp($img, $tempPath, $quality);
                } else {
                    $savedOk = @imagejpeg($img, $tempPath, $quality);
                }
                imagedestroy($img);

                if (!$savedOk || !is_file($tempPath) || filesize($tempPath) === 0) {
                    throw new \RuntimeException('Compression output empty');
                }

                $compInfo = @getimagesize($tempPath);
                $compImg = @imagecreatefromstring(@file_get_contents($tempPath));
                if (!$compInfo || ($compInfo[0] ?? 0) <= 0 || ($compInfo[1] ?? 0) <= 0 || !$compImg) {
                    throw new \RuntimeException('Compressed image failed integrity validation');
                }
                imagedestroy($compImg);

                $compressedSize = filesize($tempPath);
                if ($compressedSize >= $originalSize) {
                    @unlink($tempPath);
                    $results[] = [
                        'path' => $rawPath,
                        'status' => 'skipped',
                        'original_size' => $originalSize,
                        'compressed_size' => $originalSize,
                        'saved_percent' => 0,
                        'reason' => 'Already optimal (compressed size not smaller)',
                    ];
                    continue;
                }

                if (!@rename($tempPath, $fullPath)) {
                    @copy($backupPath, $fullPath);
                    throw new \RuntimeException('Failed to replace original; restored from backup');
                }

                $savedPct = (int) round((($originalSize - $compressedSize) / $originalSize) * 100);
                $results[] = [
                    'path' => $rawPath,
                    'status' => 'success',
                    'original_size' => $originalSize,
                    'compressed_size' => $compressedSize,
                    'saved_percent' => $savedPct,
                ];
            } catch (\Throwable $e) {
                if (is_file($tempPath)) {
                    @unlink($tempPath);
                }
                if (file_exists($backupPath) && (!is_file($fullPath) || filesize($fullPath) === 0)) {
                    @copy($backupPath, $fullPath);
                }
                $results[] = [
                    'path' => $rawPath,
                    'status' => 'failed',
                    'original_size' => $originalSize,
                    'reason' => $e->getMessage(),
                ];
            }
        }

        return response()->json(['results' => $results]);
    }
}
