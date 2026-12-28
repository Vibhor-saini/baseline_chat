<?php

namespace App\Console\Commands;

use App\Models\AdminActivity;
use App\Services\Backup;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

class BackupRestore extends Command
{
    use NeedsZip;

    protected $signature = 'backup:restore
        {file? : The backup to put back; asks when left out}
        {--without-safety-copy : Do not save the present state first}';
    protected $description = 'Put the database and chat files back from a backup';

    public function handle(Backup $backup): int
    {
        if (($code = $this->runWithZip()) !== null) return $code;

        $file = $this->argument('file') ?? $this->pick($backup);
        if (! $file) {
            $this->error('There are no backups in ' . config('backup.path'));
            return self::FAILURE;
        }

        $wasDown = app()->isDownForMaintenance();
        try {
            // A backup from another computer may have another password
            $password = (string) config('backup.password');
            try {
                $backup->open($file, $password)->close();
            } catch (\RuntimeException) {
                $password = (string) $this->secret('Password of this backup');
                $backup->open($file, $password)->close();
            }

            $this->warn('This replaces the whole database "' . config('database.connections.' . config('database.default') . '.database') . '" with ' . basename($file) . '.');
            $this->warn('Everything written after that backup will be gone.');
            if ($this->ask('Type yes to go on') !== 'yes') {
                $this->line('Nothing was changed.');
                return self::SUCCESS;
            }

            if (! $wasDown) $this->callSilently('down');
            if (! $this->option('without-safety-copy')) $this->info('The present state is saved in: ' . $backup->create());

            $count = $backup->restore($file, $password);
            try {
                AdminActivity::record('backup.restored', null, ['file' => basename($file)]);
            } catch (\Throwable) {
                // A backup from before the activity log has no table for it
            }
            $this->info("Done. The database and $count files are back.");

            return self::SUCCESS;
        } catch (\Throwable $e) {
            Log::error('[Backup] Restore: ' . $e->getMessage());
            $this->error($e->getMessage());

            return self::FAILURE;
        } finally {
            if (! $wasDown && app()->isDownForMaintenance()) $this->callSilently('up');
        }
    }

    private function pick(Backup $backup): ?string
    {
        $all = $backup->all();
        if (! $all) return null;

        $names = array_map(fn ($b) => basename($b['path']), $all);

        return config('backup.path') . '/' . $this->choice('Which backup?', $names, 0);
    }
}
