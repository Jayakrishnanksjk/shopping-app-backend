<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\File;

class ImageCompressionController extends Controller
{
    private function getStorageRoot(): string
    {
        return storage_path('app/public');
    }

    public function scan()
    {
        $root = $this->getStorageRoot();
        if (!is_dir($root)) {
            return response()->json([
                'groups' => [
                    'gt_5mb' => [],
                    'gt_2mb' => [],
                    'gt_1mb' => [],
                    'gt_500kb' => [],
                ],
                'total_count' => 0,
            ]);
        }

        $groups = [
            'gt_5mb' => [],
            'gt_2mb' => [],
            'gt_1mb' => [],
            'gt_500kb' => [],
        ];

        $extensions = ['jpg', 'jpeg', 'png', 'webp'];
        $files = File::allFiles($root);

        foreach ($files as $file) {
            $ext = strtolower($file->getExtension());
            if (!in_array($ext, $extensions, true)) {
                continue;
            }

            $size = $file->getSize();
            $relativePath = str_replace('\\', '/', $file->getRelativePathname());
            $item = [
                'path' => $relativePath,
                'filename' => $file->getFilename(),
                'size' => $size,
                'url' => asset('storage/' . $relativePath),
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
            }
        }

        $totalCount = count($groups['gt_5mb']) + count($groups['gt_2mb']) + count($groups['gt_1mb']) + count($groups['gt_500kb']);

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
        $root = realpath($this->getStorageRoot());
        $results = [];

        foreach ($request->input('paths') as $relativePath) {
            $cleanRel = ltrim(str_replace(['\\', '..'], ['/', ''], $relativePath), '/');
            $fullPath = $root ? realpath($root . DIRECTORY_SEPARATOR . $cleanRel) : false;

            if (!$fullPath || !$root || strpos($fullPath, $root) !== 0 || !is_file($fullPath)) {
                $results[] = [
                    'path' => $relativePath,
                    'status' => 'failed',
                    'reason' => 'File not found or invalid path',
                ];
                continue;
            }

            $originalSize = filesize($fullPath);
            $backupPath = $fullPath . '.bak';
            $tempPath = $fullPath . '.tmp_' . uniqid();

            // 1. Create .bak backup before touching original
            if (!file_exists($backupPath) && !@copy($fullPath, $backupPath)) {
                $results[] = [
                    'path' => $relativePath,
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

                // 2. Validate compressed image integrity, dimensions, format, readability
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
                        'path' => $relativePath,
                        'status' => 'skipped',
                        'original_size' => $originalSize,
                        'compressed_size' => $originalSize,
                        'saved_percent' => 0,
                        'reason' => 'Already optimal (compressed size not smaller)',
                    ];
                    continue;
                }

                // 3. Replace original only after validation passes; keep .bak as failover
                if (!@rename($tempPath, $fullPath)) {
                    @copy($backupPath, $fullPath);
                    throw new \RuntimeException('Failed to replace original; restored from backup');
                }

                $savedPct = (int) round((($originalSize - $compressedSize) / $originalSize) * 100);
                $results[] = [
                    'path' => $relativePath,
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
                    'path' => $relativePath,
                    'status' => 'failed',
                    'original_size' => $originalSize,
                    'reason' => $e->getMessage(),
                ];
            }
        }

        return response()->json(['results' => $results]);
    }
}
