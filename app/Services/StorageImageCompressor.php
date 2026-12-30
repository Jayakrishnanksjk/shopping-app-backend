<?php

namespace App\Services;

use RuntimeException;

/**
 * Shrinks a JPG, PNG or WebP file for the admin Image Compressor.
 *
 * Needs only GD. It never touches the source: the smaller version is written
 * to $target, and nothing is written when the image can't be made smaller.
 *
 * PNG ignores "quality" in GD (it only has lossless zip levels), so PNGs are
 * reduced to a palette of up to 256 colours instead, keeping transparency.
 */
class StorageImageCompressor
{
    const MAX_DIMENSION = 1600;
    const MAX_PIXELS = 50000000;

    // Smaller gains aren't worth re-encoding the picture for
    const MIN_SAVING = 0.03;

    // From this quality up, PNGs keep every colour
    const PNG_LOSSLESS_FROM = 90;

    /** @return string|null Why the image was left alone, or null when $target was written */
    public function compress(string $source, string $target, int $quality): ?string
    {
        $info = @getimagesize($source);
        $bytes = @file_get_contents($source);
        if (!$info || !$bytes) {
            throw new RuntimeException('Unreadable image');
        }

        [$width, $height, $type] = $info;
        if ($reason = $this->unsupportedReason($bytes, $info)) {
            return $reason;
        }

        $this->raiseMemoryLimit();
        $image = @imagecreatefromstring($bytes);
        if (!$image) {
            throw new RuntimeException('Unreadable image');
        }
        imagepalettetotruecolor($image);

        if ($type === IMAGETYPE_JPEG) {
            $image = $this->upright($image, $source, $bytes);
            if (!$image) {
                return 'Photo rotation could not be read (PHP exif extension is missing)';
            }
        }
        $image = $this->fit($image);
        imagealphablending($image, false);
        imagesavealpha($image, true);

        if ($type === IMAGETYPE_PNG) {
            $output = $this->encodePng($image, $quality);
        } elseif ($type === IMAGETYPE_WEBP) {
            $output = $this->capture(fn () => imagewebp($image, null, $quality));
        } else {
            imageinterlace($image, true);
            $output = $this->capture(fn () => imagejpeg($image, null, $quality));
            $output = $this->copyJpegProfile($bytes, $output);
        }

        $check = $output !== '' ? @imagecreatefromstring($output) : false;
        if (!$check || imagesx($check) !== imagesx($image) || imagesy($check) !== imagesy($image)) {
            throw new RuntimeException('Compressed image failed the integrity check');
        }

        if (strlen($output) > strlen($bytes) * (1 - self::MIN_SAVING)) {
            return 'Already as small as it gets at this quality';
        }
        if (@file_put_contents($target, $output) !== strlen($output)) {
            throw new RuntimeException('Could not save. Check disk space and folder permissions');
        }

        return null;
    }

    /** Things GD would silently break */
    protected function unsupportedReason(string $bytes, array $info): ?string
    {
        [$width, $height, $type] = $info;
        if (!in_array($type, [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_WEBP], true)) {
            return 'Only JPG, PNG and WebP can be compressed';
        }
        if ($type === IMAGETYPE_WEBP && !function_exists('imagewebp')) {
            return 'WebP is not supported by PHP on this server';
        }
        if ($width * $height > self::MAX_PIXELS) {
            return 'Dimensions are too large to process safely';
        }
        if ($type === IMAGETYPE_JPEG && ($info['channels'] ?? 3) === 4) {
            return 'Print (CMYK) images are not supported';
        }
        $animatedPng = $type === IMAGETYPE_PNG && strpos($bytes, 'acTL') !== false && strpos($bytes, 'fcTL') !== false;
        $animatedWebp = $type === IMAGETYPE_WEBP && substr($bytes, 12, 4) === 'VP8X' && (ord($bytes[20] ?? "\0") & 0x02);
        if ($animatedPng || $animatedWebp) {
            return 'Animated images are not supported';
        }

        return null;
    }

    protected function fit($image)
    {
        $width = imagesx($image);
        $height = imagesy($image);
        $scale = self::MAX_DIMENSION / max($width, $height);
        if ($scale >= 1) {
            return $image;
        }

        $newWidth = max(1, (int) round($width * $scale));
        $newHeight = max(1, (int) round($height * $scale));
        $resized = imagecreatetruecolor($newWidth, $newHeight);
        imagealphablending($resized, false);
        imagesavealpha($resized, true);
        imagecopyresampled($resized, $image, 0, 0, 0, 0, $newWidth, $newHeight, $width, $height);

        return $resized;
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
        if (in_array($orientation, [2, 5, 7], true)) {
            imageflip($image, IMG_FLIP_HORIZONTAL);
        } elseif ($orientation === 4) {
            imageflip($image, IMG_FLIP_VERTICAL);
        }
        $angle = [3 => 180, 5 => 90, 6 => 270, 7 => 270, 8 => 90][$orientation] ?? 0;

        return $angle ? imagerotate($image, $angle, 0) : $image;
    }

    protected function encodePng($image, int $quality): string
    {
        $lossless = $this->capture(fn () => imagepng($image, null, 9));
        if ($quality >= self::PNG_LOSSLESS_FROM) {
            return $lossless;
        }

        $colours = $quality >= 70 ? 256 : ($quality >= 55 ? 128 : 64);
        if ($this->hasTransparency($image)) {
            // GD's own palette conversion throws transparency away
            $palette = $this->transparentPalettePng($image, $colours);
        } else {
            $copy = imagecreatetruecolor(imagesx($image), imagesy($image));
            imagecopy($copy, $image, 0, 0, 0, 0, imagesx($image), imagesy($image));
            imagetruecolortopalette($copy, true, $colours);
            $palette = $this->capture(fn () => imagepng($copy, null, 9));
        }

        return strlen($palette) < strlen($lossless) ? $palette : $lossless;
    }

    protected function hasTransparency($image): bool
    {
        $width = imagesx($image);
        $height = imagesy($image);
        for ($y = 0; $y < $height; $y++) {
            for ($x = 0; $x < $width; $x++) {
                if (imagecolorat($image, $x, $y) >> 24) {
                    return true;
                }
            }
        }

        return false;
    }

    /** Median cut over red, green, blue and alpha, written as an indexed PNG */
    protected function transparentPalettePng($image, int $colours): string
    {
        $width = imagesx($image);
        $height = imagesy($image);

        // Count similar colours together. GD alpha: 0 = solid, 127 = invisible
        $count = $red = $green = $blue = $alpha = [];
        for ($y = 0; $y < $height; $y++) {
            for ($x = 0; $x < $width; $x++) {
                $pixel = imagecolorat($image, $x, $y);
                $a = $pixel >> 24;
                if ($a === 127) {
                    continue;
                }
                $r = ($pixel >> 16) & 255;
                $g = ($pixel >> 8) & 255;
                $b = $pixel & 255;
                $key = (($a + 7) >> 3) << 15 | ($r >> 3) << 10 | ($g >> 3) << 5 | $b >> 3;
                if (isset($count[$key])) {
                    $count[$key]++;
                    $red[$key] += $r;
                    $green[$key] += $g;
                    $blue[$key] += $b;
                    $alpha[$key] += $a;
                } else {
                    $count[$key] = 1;
                    $red[$key] = $r;
                    $green[$key] = $g;
                    $blue[$key] = $b;
                    $alpha[$key] = $a;
                }
            }
        }

        $solid = $soft = [];
        foreach ($count as $key => $n) {
            $point = [$red[$key] / $n, $green[$key] / $n, $blue[$key] / $n, $alpha[$key] / $n * 2, $n, $key];
            // Kept apart, so solid pixels never become slightly see-through
            $key >> 15 ? $soft[] = $point : $solid[] = $point;
        }
        unset($count, $red, $green, $blue, $alpha);

        $boxes = [];
        foreach ([$solid, $soft] as $points) {
            if ($points) {
                $boxes[] = $this->box($points);
            }
        }
        while ($boxes && count($boxes) < $colours - 1) {
            $widest = array_search(max(array_column($boxes, 'spread')), array_column($boxes, 'spread'), true);
            if ($boxes[$widest]['spread'] <= 0) {
                break;
            }
            [$low, $high] = $this->split($boxes[$widest]);
            $boxes[$widest] = $this->box($low);
            $boxes[] = $this->box($high);
        }

        // Entry 0 is fully transparent
        $rgb = "\0\0\0";
        $opacity = "\0";
        $entries = [];
        foreach ($boxes as $i => $box) {
            [$r, $g, $b, $a] = array_map(fn ($value) => (int) round($value), $box['mean']);
            $a = intdiv($a, 2);
            $rgb .= chr($r) . chr($g) . chr($b);
            $opacity .= chr((int) round(255 - $a * 255 / 127));
            $entries[$i + 1] = [$r, $g, $b, $a];
        }
        $rows = $this->dither($image, $entries);

        return "\x89PNG\r\n\x1a\n"
            . $this->pngChunk('IHDR', pack('NNCCCCC', $width, $height, 8, 3, 0, 0, 0))
            . $this->pngChunk('PLTE', $rgb)
            . $this->pngChunk('tRNS', $opacity)
            . $this->pngChunk('IDAT', gzcompress($rows, 9))
            . $this->pngChunk('IEND', '');
    }

    /**
     * Picks a palette entry for every pixel and passes the rounding error on to
     * its neighbours (Floyd-Steinberg), so gradients stay smooth.
     */
    protected function dither($image, array $entries): string
    {
        $width = imagesx($image);
        $height = imagesy($image);
        $solidEntries = array_filter($entries, fn ($entry) => $entry[3] === 0);
        $nearest = [];
        $blank = array_fill(0, $width + 2, 0);
        $nextR = $nextG = $nextB = $nextA = $blank;
        $rows = '';

        for ($y = 0; $y < $height; $y++) {
            [$rowR, $rowG, $rowB, $rowA] = [$nextR, $nextG, $nextB, $nextA];
            $nextR = $nextG = $nextB = $nextA = $blank;
            $errorR = $errorG = $errorB = $errorA = 0;
            $row = "\0";

            for ($x = 0; $x < $width; $x++) {
                $pixel = imagecolorat($image, $x, $y);
                $a = $pixel >> 24;
                if ($a === 127) {
                    $row .= "\0";
                    $errorR = $errorG = $errorB = $errorA = 0;
                    continue;
                }

                // Errors are kept in sixteenths
                $r = (($pixel >> 16) & 255) + (($errorR + $rowR[$x + 1]) >> 4);
                $g = (($pixel >> 8) & 255) + (($errorG + $rowG[$x + 1]) >> 4);
                $b = ($pixel & 255) + (($errorB + $rowB[$x + 1]) >> 4);
                $r = $r < 0 ? 0 : ($r > 255 ? 255 : $r);
                $g = $g < 0 ? 0 : ($g > 255 ? 255 : $g);
                $b = $b < 0 ? 0 : ($b > 255 ? 255 : $b);
                $solid = $a === 0;
                if (!$solid) {
                    $a += ($errorA + $rowA[$x + 1]) >> 4;
                    $a = $a < 1 ? 1 : ($a > 126 ? 126 : $a);
                }

                $key = ($solid ? 0 : ($a >> 2) + 1) << 15 | ($r >> 3) << 10 | ($g >> 3) << 5 | $b >> 3;
                $choice = $nearest[$key]
                    ??= $this->nearest($solid && $solidEntries ? $solidEntries : $entries, $r, $g, $b, $a);
                $row .= chr($choice);

                [$pr, $pg, $pb, $pa] = $entries[$choice];
                $r -= $pr;
                $g -= $pg;
                $b -= $pb;
                $a = $solid ? 0 : $a - $pa;
                $errorR = $r * 7;
                $errorG = $g * 7;
                $errorB = $b * 7;
                $errorA = $a * 7;
                $nextR[$x] += $r * 3;
                $nextG[$x] += $g * 3;
                $nextB[$x] += $b * 3;
                $nextA[$x] += $a * 3;
                $nextR[$x + 1] += $r * 5;
                $nextG[$x + 1] += $g * 5;
                $nextB[$x + 1] += $b * 5;
                $nextA[$x + 1] += $a * 5;
                $nextR[$x + 2] += $r;
                $nextG[$x + 2] += $g;
                $nextB[$x + 2] += $b;
                $nextA[$x + 2] += $a;
            }
            $rows .= $row;
        }

        return $rows;
    }

    protected function nearest(array $entries, int $r, int $g, int $b, int $a): int
    {
        $best = 0;
        $bestDistance = PHP_INT_MAX;
        foreach ($entries as $i => [$er, $eg, $eb, $ea]) {
            $distance = ($r - $er) ** 2 + ($g - $eg) ** 2 + ($b - $eb) ** 2 + 6 * ($a - $ea) ** 2;
            if ($distance < $bestDistance) {
                $bestDistance = $distance;
                $best = $i;
            }
        }

        return $best;
    }

    /** Average colour of a group, and how badly it needs splitting */
    protected function box(array $points): array
    {
        $total = 0;
        $sum = $squares = [0, 0, 0, 0];
        foreach ($points as $point) {
            $n = $point[4];
            $total += $n;
            for ($c = 0; $c < 4; $c++) {
                $sum[$c] += $point[$c] * $n;
                $squares[$c] += $point[$c] * $point[$c] * $n;
            }
        }
        $mean = $variance = [];
        for ($c = 0; $c < 4; $c++) {
            $mean[$c] = $sum[$c] / $total;
            $variance[$c] = $squares[$c] - $sum[$c] * $mean[$c];
        }

        return [
            'points' => $points,
            'mean' => $mean,
            'channel' => array_search(max($variance), $variance, true),
            'spread' => count($points) > 1 ? max($variance) : 0,
        ];
    }

    protected function split(array $box): array
    {
        $channel = $box['channel'];
        $low = $high = [];
        foreach ($box['points'] as $point) {
            $point[$channel] <= $box['mean'][$channel] ? $low[] = $point : $high[] = $point;
        }
        if (!$low || !$high) {
            $points = $box['points'];
            $middle = intdiv(count($points), 2);

            return [array_slice($points, 0, $middle), array_slice($points, $middle)];
        }

        return [$low, $high];
    }

    protected function pngChunk(string $name, string $data): string
    {
        return pack('N', strlen($data)) . $name . $data . pack('N', crc32($name . $data));
    }

    /** Keep the colour profile, otherwise iPhone photos change colour */
    protected function copyJpegProfile(string $from, string $to): string
    {
        $profile = '';
        $pos = 2;
        $length = strlen($from);
        while ($pos + 4 <= $length && $from[$pos] === "\xFF" && ord($from[$pos + 1]) !== 0xDA) {
            $size = unpack('n', substr($from, $pos + 2, 2))[1] + 2;
            if ($from[$pos + 1] === "\xE2" && substr($from, $pos + 4, 12) === "ICC_PROFILE\0") {
                $profile .= substr($from, $pos, $size);
            }
            $pos += $size;
        }

        // Goes after the JFIF header, which must stay first
        $insert = substr($to, 2, 2) === "\xFF\xE0" ? unpack('n', substr($to, 4, 2))[1] + 4 : 2;

        return $profile === '' ? $to : substr($to, 0, $insert) . $profile . substr($to, $insert);
    }

    protected function capture(callable $write): string
    {
        ob_start();
        try {
            $write();
        } finally {
            $output = (string) ob_get_clean();
        }

        return $output;
    }

    protected function raiseMemoryLimit(): void
    {
        $limit = (string) ini_get('memory_limit');
        if ($limit === '-1') {
            return;
        }
        $units = ['K' => 1024, 'M' => 1048576, 'G' => 1073741824];
        if ((int) $limit * ($units[strtoupper(substr($limit, -1))] ?? 1) < 536870912) {
            @ini_set('memory_limit', '512M');
        }
    }
}
