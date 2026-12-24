<?php

namespace Tests\Feature;

use App\Services\Backup;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Tests\TestCase;
use ZipArchive;

/** The database programs are faked here; the files, the zip and the rules are real. */
class BackupTest extends TestCase
{
    private const DUMP = "CREATE TABLE users (id int);\n-- Dump completed on 2026-12-24\n";

    private string $folder;
    private Backup $backup;

    protected function setUp(): void
    {
        parent::setUp();
        $this->folder = storage_path('framework/testing/backup-' . uniqid());
        File::ensureDirectoryExists($this->folder . '/second');
        Storage::fake('public');
        Storage::fake('local');
        config([
            'backup.password' => 'secret', 'backup.path' => $this->folder, 'backup.copy_path' => null, 'backup.time' => '02:00',
            'backup.keep_days' => 7, 'database.default' => 'mysql', 'backup.mysql_bin' => $this->folder,
        ]);
        foreach (['mysqldump', 'mysqldump.exe'] as $name) File::put("$this->folder/$name", '');
        if (PHP_OS_FAMILY !== 'Windows') chmod("$this->folder/mysqldump", 0755);
        $this->backup = new Backup();
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->folder);
        parent::tearDown();
    }

    private function needsZip(): void
    {
        if (! class_exists(ZipArchive::class)) $this->markTestSkipped('Run with: php -d extension=zip vendor/bin/phpunit');
    }

    private function fakeDump(string $sql = self::DUMP): void
    {
        Process::fake(function ($process) use ($sql) {
            foreach ($process->command as $part) {
                if (str_starts_with($part, '--result-file=')) file_put_contents(substr($part, 14), $sql);
            }
            return Process::result();
        });
    }

    private function existing(string $time, string $folder = ''): string
    {
        $path = $this->folder . $folder . '/backup-' . $time . '.zip';
        File::put($path, 'zip');

        return $path;
    }

    public function test_a_backup_holds_the_database_and_files_and_needs_the_password(): void
    {
        $this->needsZip();
        $this->fakeDump();
        Storage::disk('public')->put('chat-files/a.pdf', 'letter');
        Storage::disk('local')->put('group-files/b.png', 'photo');
        Storage::disk('local')->put('livewire-tmp/half.bin', 'x');

        $file = $this->backup->create();

        $zip = $this->backup->open($file, 'secret');
        $this->assertSame(self::DUMP, $zip->getFromName('database.sql'));
        $this->assertSame('letter', $zip->getFromName('files/public/chat-files/a.pdf'));
        $this->assertSame('photo', $zip->getFromName('files/local/group-files/b.png'));
        $this->assertSame(3, $zip->numFiles);
        for ($i = 0; $i < 3; $i++) $this->assertSame(ZipArchive::EM_AES_256, $zip->statIndex($i)['encryption_method']);
        $zip->close();

        $this->assertSame([], glob($this->folder . '/*.partial'));
        $this->expectExceptionMessage('Wrong password');
        $this->backup->open($file, 'guess');
    }

    public function test_the_database_password_is_not_on_the_command_line(): void
    {
        $this->needsZip();
        config(['database.connections.mysql.password' => 'db-secret']);
        $this->fakeDump();
        $this->backup->create();

        Process::assertRan(fn ($process) => ! str_contains(implode(' ', $process->command), 'db-secret'));
    }

    public function test_a_half_finished_dump_makes_no_backup(): void
    {
        $this->fakeDump("CREATE TABLE users (id int);\n");
        try {
            $this->backup->create();
            $this->fail();
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('not complete', $e->getMessage());
        }

        $this->assertSame([], $this->backup->all());
    }

    public function test_without_a_password_nothing_is_made(): void
    {
        config(['backup.password' => null]);
        $this->assertFalse($this->backup->isDue());
        $this->assertSame('Not set up', $this->backup->status()['text']);

        $this->expectExceptionMessage('BACKUP_PASSWORD');
        $this->backup->create();
    }

    public function test_it_is_due_once_a_day_and_catches_up(): void
    {
        $this->travelTo('2026-12-24 01:30');
        $this->assertTrue($this->backup->isDue());

        $this->existing('2026-12-23-020000');
        $this->assertFalse($this->backup->isDue());

        $this->travelTo('2026-12-24 02:00');
        $this->assertTrue($this->backup->isDue());

        $this->existing('2026-12-24-101500');   // the computer was off at 2
        $this->travelTo('2026-12-24 23:00');
        $this->assertFalse($this->backup->isDue());
    }

    public function test_old_backups_go_but_never_the_newest_or_other_files(): void
    {
        config(['backup.copy_path' => $this->folder . '/second']);
        $this->travelTo('2026-12-24 12:00');
        $old    = $this->existing('2026-12-10-020000');
        $recent = $this->existing('2026-12-18-020000');
        $only   = $this->existing('2026-11-01-020000', '/second');
        File::put($other = $this->folder . '/backup-of-my-photos.zip', 'mine');

        $this->assertSame(1, $this->backup->removeOld());
        $this->assertFileDoesNotExist($old);
        foreach ([$recent, $only, $other] as $file) $this->assertFileExists($file);
    }

    public function test_the_second_copy(): void
    {
        $file = $this->existing('2026-12-24-020000');
        $this->assertFalse($this->backup->copyAway($file));

        config(['backup.copy_path' => $this->folder . '/second']);
        $this->assertTrue($this->backup->copyAway($file));
        $this->assertFileEquals($file, $this->folder . '/second/backup-2026-12-24-020000.zip');

        config(['backup.copy_path' => $this->folder . '/unplugged']);
        $this->expectExceptionMessage('could not be copied');
        $this->backup->copyAway($file);
    }

    public function test_what_the_dashboard_says(): void
    {
        $this->travelTo('2026-12-24 12:00');
        $this->assertSame(['None yet', 'red'], array_slice(array_values($this->backup->status()), 0, 2));

        $this->existing('2026-12-22-020000');
        $this->assertSame(['2 days ago', 'red'], array_slice(array_values($this->backup->status()), 0, 2));

        $this->existing('2026-12-24-020000');
        $this->assertSame(['10 hours ago', 'green'], array_slice(array_values($this->backup->status()), 0, 2));

        config(['backup.copy_path' => $this->folder . '/second']);
        $this->assertSame('No second copy', $this->backup->status()['text']);
    }

    public function test_restore_changes_nothing_without_yes(): void
    {
        $this->needsZip();
        $this->fakeDump();
        $file = $this->backup->create();
        $this->artisan('backup:restore', ['file' => $file])->expectsQuestion('Type yes to go on', 'no')
            ->expectsOutput('Nothing was changed.')->assertSuccessful();
        Process::assertRanTimes(fn () => true, 1);   // only the dump for the backup itself
        $this->assertFalse(app()->isDownForMaintenance());
    }

    public function test_restore_refuses_a_wrong_password_or_file(): void
    {
        $this->needsZip();
        Process::fake();
        $file = $this->existing('2026-12-24-020000');

        $this->artisan('backup:restore', ['file' => $file])->expectsQuestion('Password of this backup', 'x')->assertFailed();
        Process::assertNothingRan();
    }
}
