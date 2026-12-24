<?php

namespace App\Console\Commands;

/** PHP's zip extension is often there but switched off (XAMPP). Then the command starts itself again with it on. */
trait NeedsZip
{
    /** Null = zip is ready; otherwise the exit code of the second run. */
    private function runWithZip(): ?int
    {
        if (class_exists(\ZipArchive::class)) return null;

        if (getenv('BACKUP_SECOND_RUN') || ! defined('STDIN')) {
            $this->error("PHP's zip extension is missing. Turn on extension=zip in " . (php_ini_loaded_file() ?: 'php.ini') . '.');
            return self::FAILURE;
        }

        putenv('BACKUP_SECOND_RUN=1');
        $run = proc_open([PHP_BINARY, '-d', 'extension=zip', ...$_SERVER['argv']], [STDIN, STDOUT, STDERR], $pipes);

        return $run ? proc_close($run) : self::FAILURE;
    }
}
