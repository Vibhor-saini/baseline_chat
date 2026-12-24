<?php

namespace App\Console\Commands;

use App\Services\Backup;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

class BackupRun extends Command
{
    use NeedsZip;

    protected $signature   = 'backup:run';
    protected $description = 'Save the database and all chat files in one locked zip';

    public function handle(Backup $backup): int
    {
        if (($code = $this->runWithZip()) !== null) return $code;

        try {
            $file = $backup->create();
            $this->info('Backup made: ' . $file . ' (' . round(filesize($file) / 1048576, 1) . ' MB)');
            if ($backup->copyAway($file)) $this->info('Copied to: ' . config('backup.copy_path'));
            if ($old = $backup->removeOld()) $this->line("Old backups removed: $old");

            return self::SUCCESS;
        } catch (\Throwable $e) {
            Log::error('[Backup] ' . $e->getMessage());
            $this->error($e->getMessage());

            return self::FAILURE;
        }
    }
}
