<?php

namespace App\Services;

use Carbon\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Symfony\Component\Process\ExecutableFinder;
use ZipArchive;

/** The database and all chat files in one zip that opens only with the password. */
class Backup
{
    private const NAME = '/^backup-(\d{4}-\d{2}-\d{2}-\d{6})\.zip$/';

    /** Disks with people's files. Unfinished uploads are left out. */
    private const DISKS = ['public', 'local'];

    /*
    |--------------------------------------------------------------------------
    | MAKING ONE
    |--------------------------------------------------------------------------
    */

    /** Returns the path of the new backup. */
    public function create(): string
    {
        $password = (string) config('backup.password');
        if ($password === '') throw new RuntimeException('Set BACKUP_PASSWORD in the .env file first.');

        $lock = Cache::lock('backup', 3600);
        if (! $lock->get()) throw new RuntimeException('Another backup is still running.');

        $folder = config('backup.path');
        $target = $folder . '/backup-' . now()->format('Y-m-d-His') . '.zip';
        $temp   = $this->tempFolder();

        try {
            File::ensureDirectoryExists($folder);
            $this->dumpDatabase("$temp/database.sql");
            $this->zip("$target.partial", "$temp/database.sql", $password);
            $this->verify("$target.partial", $password, filesize("$temp/database.sql"));
            if (! rename("$target.partial", $target)) throw new RuntimeException("Could not save $target.");
        } finally {
            File::deleteDirectory($temp);
            File::delete("$target.partial");
            $lock->release();
        }

        return $target;
    }

    /** Puts the backup in the second place too. False when no second place is set. */
    public function copyAway(string $file): bool
    {
        $folder = config('backup.copy_path');
        if (! $folder) return false;

        $target = $folder . '/' . basename($file);
        if (! is_dir($folder) || ! @copy($file, "$target.partial")
            || filesize("$target.partial") !== filesize($file) || ! rename("$target.partial", $target)) {
            File::delete("$target.partial");
            throw new RuntimeException("The backup was made, but could not be copied to $folder.");
        }

        return true;
    }

    /** Removes backups older than the days to keep, but never the newest. Returns how many. */
    public function removeOld(): int
    {
        $before  = now()->subDays(max(1, config('backup.keep_days')));
        $removed = 0;
        foreach (array_filter([config('backup.path'), config('backup.copy_path')]) as $folder) {
            foreach (array_slice($this->all($folder), 1) as $backup) {
                if ($backup['time']->lt($before) && File::delete($backup['path'])) $removed++;
            }
        }

        return $removed;
    }

    private function dumpDatabase(string $file): void
    {
        $this->mysql(['mysqldump', 'mariadb-dump'], [
            '--single-transaction', '--quick', '--hex-blob', '--no-tablespaces', '--default-character-set=utf8mb4', "--result-file=$file",
        ]);

        // mysqldump writes this line last, so without it something is missing
        $handle = is_file($file) ? fopen($file, 'rb') : false;
        if ($handle) {
            fseek($handle, -min(200, filesize($file)), SEEK_END);
            $end = stream_get_contents($handle);
            fclose($handle);
        }
        if (! str_contains($end ?? '', 'Dump completed')) throw new RuntimeException('The database copy is not complete.');
    }

    private function zip(string $target, string $database, string $password): void
    {
        $zip = new ZipArchive();
        if ($zip->open($target, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) throw new RuntimeException("Could not write $target.");

        $add = function (string $path, string $name) use ($zip, $password) {
            if (! $zip->addFile($path, $name) || ! $zip->setEncryptionName($name, ZipArchive::EM_AES_256, $password)) {
                throw new RuntimeException("Could not add $name.");
            }
        };

        $add($database, 'database.sql');
        foreach (self::DISKS as $name) {
            $disk = Storage::disk($name);
            foreach ($disk->allFiles() as $file) {
                if (str_starts_with($file, 'livewire-tmp/') || basename($file) === '.gitignore') continue;
                $add($disk->path($file), "files/$name/$file");
            }
        }

        if (! @$zip->close()) throw new RuntimeException('Could not finish the zip: ' . $zip->getStatusString());
    }

    /** A backup that cannot be read is worse than none. */
    private function verify(string $file, string $password, int $size): void
    {
        $zip  = $this->open($file, $password);
        $read = 0;
        $from = $zip->getStream('database.sql');
        while ($from && ! feof($from)) $read += strlen((string) fread($from, 1 << 20));
        $zip->close();
        if ($read !== $size) throw new RuntimeException('The new backup could not be read back.');
    }

    /*
    |--------------------------------------------------------------------------
    | FINDING THEM
    |--------------------------------------------------------------------------
    */

    /** Newest first: [['path' => …, 'time' => Carbon, 'size' => bytes], …] */
    public function all(?string $folder = null): array
    {
        $found = [];
        foreach (glob(($folder ?? config('backup.path')) . '/backup-*.zip') ?: [] as $path) {
            if (! preg_match(self::NAME, basename($path), $m)) continue;
            $found[] = ['path' => $path, 'time' => Carbon::createFromFormat('Y-m-d-His', $m[1]), 'size' => (int) @filesize($path)];
        }
        usort($found, fn ($a, $b) => $b['time'] <=> $a['time']);

        return $found;
    }

    /** True once the daily time has passed without a backup, so a computer that was off catches up. */
    public function isDue(): bool
    {
        if (! config('backup.password')) return false;

        $time = today()->setTimeFromTimeString(config('backup.time'));
        if ($time->isFuture()) $time->subDay();
        $last = $this->all()[0]['time'] ?? null;

        return $last === null || $last->lt($time);
    }

    /** For the dashboard. @return array{text: string, tone: string, help: ?string} */
    public function status(): array
    {
        if (! config('backup.password')) {
            return ['text' => 'Not set up', 'tone' => 'red', 'help' => 'Add BACKUP_PASSWORD to the .env file, then run: php artisan backup:run'];
        }

        $last = $this->all()[0] ?? null;
        if (! $last) return ['text' => 'None yet', 'tone' => 'red', 'help' => 'Make one now with: php artisan backup:run'];

        $when = $last['time']->diffForHumans();
        if ($last['time']->lt(now()->subHours(26))) {
            return ['text' => $when, 'tone' => 'red', 'help' => 'Daily backups need this running: php artisan schedule:work'];
        }
        if (config('backup.copy_path') && ! is_file(config('backup.copy_path') . '/' . basename($last['path']))) {
            return ['text' => 'No second copy', 'tone' => 'red', 'help' => 'The last backup could not be copied to BACKUP_COPY_PATH.'];
        }

        return ['text' => $when, 'tone' => 'green', 'help' => null];
    }

    /*
    |--------------------------------------------------------------------------
    | PUTTING ONE BACK
    |--------------------------------------------------------------------------
    */

    /** Checks the password and the contents before anything is changed. */
    public function open(string $file, string $password): ZipArchive
    {
        $zip = new ZipArchive();
        if (! is_file($file) || $zip->open($file, ZipArchive::RDONLY) !== true) throw new RuntimeException("$file is not a readable backup.");
        $zip->setPassword($password);

        $stream = $zip->getStream('database.sql');
        if (! $stream || fread($stream, 10) === false) throw new RuntimeException('Wrong password, or not a backup of this app.');
        fclose($stream);

        return $zip;
    }

    /** Replaces the database, and puts the files back. Files that came later stay. */
    public function restore(string $file, string $password): int
    {
        $zip  = $this->open($file, $password);
        $temp = $this->tempFolder();

        try {
            // First everything is unpacked, so a broken file changes nothing
            $files = [];
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $name = $zip->getNameIndex($i);
                if (str_contains($name, '..')) throw new RuntimeException("Unexpected file in the backup: $name");
                if ($name === 'database.sql') $this->unpack($zip, $name, "$temp/database.sql");
                elseif (preg_match('#^files/(' . implode('|', self::DISKS) . ')/(.+)$#', $name, $m)) {
                    $this->unpack($zip, $name, "$temp/files/$i");
                    $files[] = ["$temp/files/$i", Storage::disk($m[1])->path($m[2])];
                }
            }

            Schema::dropAllTables();   // also tables that are newer than the backup
            $this->mysql(['mysql', 'mariadb'], ['--default-character-set=utf8mb4'], "$temp/database.sql");
            DB::purge();
            Artisan::call('migrate', ['--force' => true]);   // a backup from before an update

            foreach ($files as [$from, $to]) {
                File::ensureDirectoryExists(dirname($to));
                if (! copy($from, $to)) throw new RuntimeException("Could not put back $to.");
            }
            Artisan::call('cache:clear');

            return count($files);
        } finally {
            $zip->close();
            File::deleteDirectory($temp);
        }
    }

    private function unpack(ZipArchive $zip, string $name, string $to): void
    {
        File::ensureDirectoryExists(dirname($to));
        $size = $zip->statName($name)['size'];
        $from = $zip->getStream($name);
        $into = fopen($to, 'wb');
        $done = $from && $into ? stream_copy_to_stream($from, $into) : false;
        if ($from) fclose($from);
        if ($into) fclose($into);
        if ($done !== $size) throw new RuntimeException("$name in the backup is damaged.");
    }

    /*
    |--------------------------------------------------------------------------
    | HELPERS
    |--------------------------------------------------------------------------
    */

    /** Runs mysqldump or mysql on the app's database. The password goes in a file, not on the command line. */
    private function mysql(array $names, array $options, ?string $input = null): void
    {
        $db = config('database.connections.' . config('database.default'));
        if (! in_array($db['driver'], ['mysql', 'mariadb'], true)) throw new RuntimeException('Backups work with MySQL and MariaDB only.');

        $quote  = fn ($value) => '"' . addcslashes((string) $value, '\\"') . '"';
        $access = $this->tempFolder() . '/access.cnf';
        $lines  = ['[client]', 'user=' . $quote($db['username']), 'password=' . $quote($db['password'])];
        array_push($lines, ...(! empty($db['unix_socket'])
            ? ['socket=' . $quote($db['unix_socket'])]
            : ['host=' . $quote($db['host']), 'port=' . (int) $db['port']]));
        file_put_contents($access, implode("\n", $lines));

        $stream = $input ? fopen($input, 'rb') : null;
        try {
            $process = Process::timeout(3000);
            if ($stream) $process = $process->input($stream);
            $result = $process->run([$this->program($names), "--defaults-extra-file=$access", ...$options, $db['database']]);
            if ($result->failed()) throw new RuntimeException($names[0] . ' failed: ' . trim($result->errorOutput()));
        } finally {
            if (is_resource($stream)) fclose($stream);
            File::deleteDirectory(dirname($access));
        }
    }

    private function program(array $names): string
    {
        $folders = array_filter([config('backup.mysql_bin'), 'C:/xampp/mysql/bin']);
        foreach ($names as $name) {
            if ($found = (new ExecutableFinder())->find($name, null, $folders)) return $found;
        }

        throw new RuntimeException($names[0] . ' was not found. Set BACKUP_MYSQL_BIN in the .env file to the folder it is in.');
    }

    private function tempFolder(): string
    {
        $folder = storage_path('app/backup-temp/' . Str::random(16));
        File::ensureDirectoryExists($folder, 0700);

        return $folder;
    }
}
