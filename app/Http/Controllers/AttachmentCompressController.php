<?php

namespace App\Http\Controllers;

use App\Enums\RoleEnum;
use App\Helpers\Helpers;
use App\Models\Attachment;
use App\Services\ImageCompressor;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Media library: compress images in place, and undo it.
 *
 * The file keeps its name, URL and attachment id, so nothing that uses the image
 * has to change. The original is kept in storage/app/image-originals (not public)
 * until `php artisan media:purge-originals` removes it.
 */
class AttachmentCompressController extends Controller
{
    // The admin site sends one image per request, so one big batch can't block the API
    const MAX_PER_REQUEST = 5;

    /** Images that haven't been compressed yet, largest first */
    public function candidates()
    {
        $images = $this->attachments()
            ->where('disk', '!=', 'external')
            ->whereIn('mime_type', ['image/jpeg', 'image/jpg', 'image/png', 'image/webp'])
            ->whereNull('custom_properties->image_compress')
            ->orderByDesc('size')
            ->toBase()
            ->get(['id', 'name', 'size']);

        return response()->json([
            'success' => true,
            'total' => $images->count(),
            'total_size' => (int) $images->sum('size'),
            'data' => $images,
        ]);
    }

    public function compress(Request $request, ImageCompressor $compressor)
    {
        return $this->each($request, function (Attachment $attachment) use ($compressor) {
            if ($attachment->disk === 'external') {
                return $this->result($attachment, 'skipped', 'Stored on Cloudinary. Sync it to local storage first.');
            }
            if (($attachment->custom_properties['image_compress']['status'] ?? null) === 'compressed') {
                return $this->result($attachment, 'skipped', 'Already compressed');
            }

            $path = $attachment->getPath();
            if (!is_file($path)) {
                return $this->result($attachment, 'failed', 'File is missing on the server');
            }

            $temp = $path . '.compressing';
            try {
                $outcome = $compressor->compress($path, $temp);
                if ($outcome['status'] === 'compressed') {
                    $this->replace($attachment, $path, $temp);
                }
            } finally {
                File::delete($temp);
            }

            // Not remembered when it's worth retrying, so "compress all" picks it up later
            if (empty($outcome['retry'])) {
                $this->saveState($attachment, $outcome['after'], [
                    'status' => $outcome['status'],
                    'original_size' => $outcome['before'],
                    'at' => now()->toIso8601String(),
                ]);
            }

            return $this->result($attachment, $outcome['status'], $outcome['reason'], $outcome['before'], $outcome['after']);
        });
    }

    /** Put the original file back */
    public function restore(Request $request)
    {
        return $this->each($request, function (Attachment $attachment) {
            $path = $attachment->getPath();
            $backup = $this->backupPath($attachment);
            $compressed = ($attachment->custom_properties['image_compress']['status'] ?? null) === 'compressed';
            if (!$compressed || !is_file($backup)) {
                return $this->result($attachment, 'failed', 'The original is no longer available');
            }

            $before = is_file($path) ? filesize($path) : 0;
            $temp = $path . '.compressing';
            try {
                $this->copy($backup, $temp);
                $this->swap($temp, $path);
            } finally {
                File::delete($temp);
            }

            // "restored" keeps it out of the next "compress all"; selecting it still works
            $this->saveState($attachment, filesize($path), ['status' => 'restored', 'at' => now()->toIso8601String()]);
            File::deleteDirectory(dirname($backup));

            return $this->result($attachment, 'restored', null, $before, filesize($path));
        });
    }

    protected function each(Request $request, callable $work)
    {
        $request->validate([
            'ids' => 'required|array|min:1|max:' . self::MAX_PER_REQUEST,
            'ids.*' => 'integer',
        ]);
        @set_time_limit(120);

        $attachments = $this->attachments()->whereIn('id', $request->ids)->get()->keyBy('id');
        $results = [];
        foreach (array_unique($request->ids) as $id) {
            $attachment = $attachments->get($id);
            if (!$attachment) {
                $results[] = ['id' => (int) $id, 'name' => "#{$id}", 'status' => 'failed', 'reason' => 'Image not found', 'before' => 0, 'after' => 0];
                continue;
            }

            // Two people pressing the button must not work on the same file
            $lock = Cache::lock("image-compress-{$attachment->id}", 180);
            if (!$lock->get()) {
                $results[] = $this->result($attachment, 'skipped', 'Someone else is compressing it right now');
                continue;
            }
            try {
                $results[] = $work($attachment->fresh() ?? $attachment);
            } catch (Throwable $e) {
                Log::error("Image compress/restore failed for attachment {$attachment->id}: " . $e->getMessage());
                $results[] = $this->result($attachment, 'failed', 'Could not process this image. See the server log.');
            } finally {
                $lock->release();
            }
        }

        return response()->json(['success' => true, 'data' => $results]);
    }

    /** Everyone except admins and their staff only reaches their own uploads */
    protected function attachments()
    {
        $query = Attachment::query();
        if (in_array(Helpers::getCurrentRoleName(), [RoleEnum::VENDOR, RoleEnum::CONSUMER], true)) {
            $query->where('created_by_id', Helpers::getCurrentUserId());
        }

        return $query;
    }

    protected function replace(Attachment $attachment, string $path, string $temp): void
    {
        // The original must be safely stored before it's replaced
        $backup = $this->backupPath($attachment);
        File::ensureDirectoryExists(dirname($backup));
        $this->copy($path, $backup);
        $this->swap($temp, $path);
    }

    protected function copy(string $from, string $to): void
    {
        if (!@copy($from, $to) || filesize($to) !== filesize($from)) {
            throw new \RuntimeException("Could not copy {$from}. Check disk space and folder permissions.");
        }
    }

    /** rename() swaps the file in one step, so visitors never get half an image */
    protected function swap(string $temp, string $path): void
    {
        if (is_file($path)) {
            @chmod($temp, fileperms($path) & 0777);
        }
        if (!@rename($temp, $path)) {
            throw new \RuntimeException("Could not replace {$path}. Check folder permissions.");
        }
        clearstatcache(true, $path);
    }

    protected function backupPath(Attachment $attachment): string
    {
        return storage_path("app/image-originals/{$attachment->id}/" . basename($attachment->file_name));
    }

    /** Straight to the table: saving the model would change who uploaded the image */
    protected function saveState(Attachment $attachment, int $size, array $state): void
    {
        $properties = is_array($attachment->custom_properties) ? $attachment->custom_properties : [];
        $properties['image_compress'] = $state;

        DB::table($attachment->getTable())->where('id', $attachment->id)->update([
            'size' => $size,
            'custom_properties' => json_encode($properties),
        ]);
    }

    protected function result(Attachment $attachment, string $status, ?string $reason, int $before = 0, int $after = 0): array
    {
        return [
            'id' => $attachment->id,
            'name' => $attachment->name ?: $attachment->file_name,
            'status' => $status,
            'reason' => $reason,
            'before' => $before,
            'after' => $after,
        ];
    }
}
