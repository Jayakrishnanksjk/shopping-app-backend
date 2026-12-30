<?php

namespace App\Services;

use RuntimeException;

/**
 * Makes JPG, PNG and WebP files smaller without a visible difference.
 *
 * - Format, dimensions, transparency and colour profile stay the same.
 * - The result is compared with the original. If it doesn't look the same, or
 *   isn't clearly smaller, the image is left alone.
 * - Works with plain GD. PNGs get much smaller if `pngquant` is installed.
 *
 * It never touches the source file: the result is written to $target.
 */
class ImageCompressor
{
    // Saving less than this isn't worth re-encoding a photo
    const MIN_SAVING = 0.10;
    const MIN_SAVING_LOSSLESS = 0.02;

    // Tried in order until the result is close enough to the original
    const QUALITIES = [85, 92];

    // Similarity (SSIM, 1 = identical): average, and the worst areas of the image
    const MIN_SIMILARITY = 0.97;
    const MIN_WORST_SIMILARITY = 0.88;

    const MAX_PIXELS = 25000000;

    protected bool $pngquantMissing = false;

    /**
     * `retry` means it's worth trying again after the server has been set up better.
     *
     * @return array{status: string, reason: ?string, before: int, after: int, retry?: bool}
     */
    public function compress(string $source, string $target): array
    {
        $before = (int) filesize($source);
        $info = @getimagesize($source);
        if (!$info) {
            return $this->skip($before, 'Not a readable image');
        }

        [$width, $height, $type] = $info;
        if (!in_array($type, [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_WEBP], true)) {
            return $this->skip($before, 'Only JPG, PNG and WebP can be compressed');
        }
        if ($width * $height > self::MAX_PIXELS) {
            return $this->skip($before, 'Dimensions are too large');
        }

        $bytes = file_get_contents($source);
        if ($reason = $this->unsafeReason($bytes, $type, $info)) {
            return $this->skip($before, $reason);
        }

        $this->raiseMemoryLimit();
        $image = @imagecreatefromstring($bytes);
        if (!$image) {
            return $this->skip($before, 'Could not open the image');
        }

        if ($type === IMAGETYPE_PNG) {
            return $this->compressPng($source, $bytes, $image, $target, $before);
        }

        if ($type === IMAGETYPE_JPEG) {
            $image = $this->upright($image, $source, $bytes);
            if (!$image) {
                return $this->skip($before, 'Photo rotation could not be read');
            }
        }

        $limit = $before * (1 - self::MIN_SAVING);
        foreach (self::QUALITIES as $quality) {
            $output = $this->encode($image, $type, $quality);
            if ($type === IMAGETYPE_JPEG) {
                $output = $this->copyJpegProfile($bytes, $output);
            }
            if (strlen($output) > $limit) {
                return $this->skip($before, 'Already well compressed');
            }
            if ($this->looksSame($image, $output)) {
                return $this->write($target, $output, $before);
            }
        }

        return $this->skip($before, 'Would lose visible quality');
    }

    protected function compressPng(string $source, string $bytes, $image, string $target, int $before): array
    {
        // Smaller palette PNG, only if pngquant can keep it at 90+ quality
        $quantized = $this->pngquant($source);
        if ($quantized !== null) {
            $quantized = $this->copyPngColourChunks($bytes, $quantized);
            if (strlen($quantized) <= $before * (1 - self::MIN_SAVING) && $this->looksSame($image, $quantized)) {
                return $this->write($target, $quantized, $before);
            }
        }

        // Same pixels, tighter packing
        imagealphablending($image, false);
        imagesavealpha($image, true);
        ob_start();
        imagepng($image, null, 9);
        $output = $this->copyPngColourChunks($bytes, (string) ob_get_clean());

        // Without pngquant, don't settle for a tiny gain now: it can do far better later
        $minSaving = $this->pngquantMissing ? self::MIN_SAVING : self::MIN_SAVING_LOSSLESS;
        if (strlen($output) > $before * (1 - $minSaving)) {
            if ($this->pngquantMissing) {
                return ['retry' => true] + $this->skip($before, 'PNG needs pngquant on the server to get smaller');
            }

            return $this->skip($before, 'Already well compressed');
        }
        if (!$this->looksSame($image, $output)) {
            return $this->skip($before, 'Would lose visible quality');
        }

        return $this->write($target, $output, $before);
    }

    /** Things GD would silently break */
    protected function unsafeReason(string $bytes, int $type, array $info): ?string
    {
        if ($type === IMAGETYPE_JPEG && ($info['channels'] ?? 3) == 4) {
            return 'Print (CMYK) images are not supported';
        }
        if ($type === IMAGETYPE_PNG) {
            if (strpos($bytes, 'acTL') !== false && strpos($bytes, 'fcTL') !== false) {
                return 'Animated images are not supported';
            }
            if (ord($bytes[24] ?? "\0") === 16) {
                return '16-bit PNGs are not supported';
            }
        }
        if ($type === IMAGETYPE_WEBP && substr($bytes, 12, 4) === 'VP8X') {
            $flags = ord($bytes[20] ?? "\0");
            if ($flags & 0x02) {
                return 'Animated images are not supported';
            }
            if ($flags & 0x20) {
                return 'WebP with a colour profile is not supported';
            }
        }

        return null;
    }

    protected function encode($image, int $type, int $quality): string
    {
        ob_start();
        if ($type === IMAGETYPE_JPEG) {
            imageinterlace($image, true);
            imagejpeg($image, null, $quality);
        } else {
            imagepalettetotruecolor($image);
            imagealphablending($image, false);
            imagesavealpha($image, true);
            imagewebp($image, null, $quality);
        }

        return (string) ob_get_clean();
    }

    /** Phone photos are often stored sideways with a "rotate me" tag, which GD drops */
    protected function upright($image, string $source, string $bytes)
    {
        if (strpos(substr($bytes, 0, 65536), "Exif\0\0") === false) {
            return $image;
        }
        if (!function_exists('exif_read_data')) {
            return null;
        }

        $exif = @exif_read_data($source);
        $orientation = (int) ($exif['Orientation'] ?? 1);
        if ($orientation <= 1 || $orientation > 8) {
            return $image;
        }
        if (in_array($orientation, [2, 5, 7], true)) {
            imageflip($image, IMG_FLIP_HORIZONTAL);
        } elseif ($orientation === 4) {
            imageflip($image, IMG_FLIP_VERTICAL);
        }
        $angle = [3 => 180, 5 => 90, 6 => 270, 7 => 270, 8 => 90][$orientation] ?? 0;

        return $angle ? imagerotate($image, $angle, 0) : $image;
    }

    /** Keep the colour profile, otherwise iPhone photos change colour */
    protected function copyJpegProfile(string $from, string $to): string
    {
        $profile = '';
        $pos = 2;
        $length = strlen($from);
        while ($pos + 4 <= $length && $from[$pos] === "\xFF") {
            $marker = ord($from[$pos + 1]);
            if ($marker === 0xDA) {
                break;
            }
            $size = unpack('n', substr($from, $pos + 2, 2))[1] + 2;
            if ($marker === 0xE2 && substr($from, $pos + 4, 12) === "ICC_PROFILE\0") {
                $profile .= substr($from, $pos, $size);
            }
            $pos += $size;
        }
        if ($profile === '') {
            return $to;
        }

        // Goes after the JFIF header, which must stay first
        $insert = 2;
        if (substr($to, 2, 2) === "\xFF\xE0") {
            $insert += unpack('n', substr($to, 4, 2))[1] + 2;
        }

        return substr($to, 0, $insert) . $profile . substr($to, $insert);
    }

    protected function copyPngColourChunks(string $from, string $to): string
    {
        $chunks = '';
        $pos = 8;
        while ($pos + 12 <= strlen($from)) {
            $size = unpack('N', substr($from, $pos, 4))[1];
            $name = substr($from, $pos + 4, 4);
            if ($name === 'IDAT') {
                break;
            }
            if (in_array($name, ['iCCP', 'sRGB', 'gAMA', 'cHRM'], true) && strpos(substr($to, 0, 4096), $name) === false) {
                $chunks .= substr($from, $pos, $size + 12);
            }
            $pos += $size + 12;
        }

        // Straight after the signature (8 bytes) and IHDR (25 bytes)
        return substr($to, 0, 33) . $chunks . substr($to, 33);
    }

    protected function pngquant(string $source): ?string
    {
        if (!function_exists('proc_open')) {
            $this->pngquantMissing = true;

            return null;
        }
        try {
            $process = @proc_open(
                ['pngquant', '--quality=90-100', '--speed', '1', '--strip', '--output', '-', '--', $source],
                [1 => ['pipe', 'w'], 2 => ['file', PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null', 'w']],
                $pipes
            );
            if (!is_resource($process)) {
                $this->pngquantMissing = true;

                return null;
            }
            $output = stream_get_contents($pipes[1]);
            fclose($pipes[1]);
            $exitCode = proc_close($process);
            // 127 = command not found; 98 and 99 = can't be done at this quality
            $this->pngquantMissing = $exitCode === 127;

            return $exitCode === 0 && $output !== '' ? $output : null;
        } catch (\Throwable $e) {
            $this->pngquantMissing = true;

            return null;
        }
    }

    /** Compares small areas spread over the whole image */
    protected function looksSame($original, string $output): bool
    {
        $result = @imagecreatefromstring($output);
        $width = imagesx($original);
        $height = imagesy($original);
        if (!$result || imagesx($result) !== $width || imagesy($result) !== $height) {
            return false;
        }
        imagepalettetotruecolor($original);
        imagepalettetotruecolor($result);

        $size = min(8, $width, $height);
        $columns = min(32, max(1, intdiv($width, $size)));
        $rows = min(32, max(1, intdiv($height, $size)));
        $scores = [];
        for ($row = 0; $row < $rows; $row++) {
            for ($column = 0; $column < $columns; $column++) {
                $x = $columns > 1 ? (int) (($width - $size) * $column / ($columns - 1)) : 0;
                $y = $rows > 1 ? (int) (($height - $size) * $row / ($rows - 1)) : 0;
                $scores[] = $this->similarity($original, $result, $x, $y, $size);
            }
        }
        sort($scores);
        $average = array_sum($scores) / count($scores);
        $worst = $scores[(int) floor(count($scores) * 0.02)];

        return $average >= self::MIN_SIMILARITY && $worst >= self::MIN_WORST_SIMILARITY;
    }

    /** SSIM of one area, on brightness, with transparency counted as white */
    protected function similarity($a, $b, int $left, int $top, int $size): float
    {
        $sumA = $sumB = $sumAA = $sumBB = $sumAB = 0.0;
        for ($y = $top; $y < $top + $size; $y++) {
            for ($x = $left; $x < $left + $size; $x++) {
                $va = $this->brightness(imagecolorat($a, $x, $y));
                $vb = $this->brightness(imagecolorat($b, $x, $y));
                $sumA += $va;
                $sumB += $vb;
                $sumAA += $va * $va;
                $sumBB += $vb * $vb;
                $sumAB += $va * $vb;
            }
        }
        $n = $size * $size;
        $meanA = $sumA / $n;
        $meanB = $sumB / $n;
        $varA = $sumAA / $n - $meanA * $meanA;
        $varB = $sumBB / $n - $meanB * $meanB;
        $cov = $sumAB / $n - $meanA * $meanB;
        // The standard constants are 6.5 and 58.5
        return ((2 * $meanA * $meanB + 6.5025) * (2 * $cov + 58.5225))
            / (($meanA * $meanA + $meanB * $meanB + 6.5025) * ($varA + $varB + 58.5225));
    }

    protected function brightness(int $pixel): float
    {
        $value = 0.299 * (($pixel >> 16) & 0xFF) + 0.587 * (($pixel >> 8) & 0xFF) + 0.114 * ($pixel & 0xFF);
        $transparent = (($pixel >> 24) & 0x7F) / 127;

        return $value * (1 - $transparent) + 255 * $transparent;
    }

    protected function write(string $target, string $output, int $before): array
    {
        if (file_put_contents($target, $output) !== strlen($output)) {
            @unlink($target);
            throw new RuntimeException('Could not save the compressed image. Check disk space and folder permissions.');
        }

        return ['status' => 'compressed', 'reason' => null, 'before' => $before, 'after' => strlen($output)];
    }

    protected function skip(int $before, string $reason): array
    {
        return ['status' => 'skipped', 'reason' => $reason, 'before' => $before, 'after' => $before];
    }

    protected function raiseMemoryLimit(): void
    {
        $limit = ini_get('memory_limit');
        if ($limit === '-1') {
            return;
        }
        $units = ['K' => 1024, 'M' => 1048576, 'G' => 1073741824];
        $bytes = (int) $limit * ($units[strtoupper(substr($limit, -1))] ?? 1);
        if ($bytes < 536870912) {
            @ini_set('memory_limit', '512M');
        }
    }
}
