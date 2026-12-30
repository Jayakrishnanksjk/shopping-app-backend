<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;

class PurgeImageOriginals extends Command
{
    protected $signature = 'media:purge-originals {--days=30 : Only delete originals kept longer than this} {--dry-run : Only show what would be deleted}';

    protected $description = 'Delete the originals kept by the image compression tool. Those images can no longer be undone.';

    public function handle(): int
    {
        $root = storage_path('app/image-originals');
        $cutoff = now()->subDays(max(0, (int) $this->option('days')))->getTimestamp();
        $count = 0;
        $bytes = 0;

        foreach (File::isDirectory($root) ? File::directories($root) : [] as $directory) {
            foreach (File::files($directory) as $file) {
                if ($file->getMTime() > $cutoff) {
                    continue;
                }
                $count++;
                $bytes += $file->getSize();
                if (!$this->option('dry-run')) {
                    File::delete($file->getPathname());
                }
            }
            if (!$this->option('dry-run') && !File::files($directory)) {
                File::deleteDirectory($directory);
            }
        }

        $this->info(($this->option('dry-run') ? 'Would delete' : 'Deleted') . " {$count} originals (" . round($bytes / 1048576, 1) . ' MB).');

        return self::SUCCESS;
    }
}
