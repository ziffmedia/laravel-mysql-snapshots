<?php

namespace ZiffMedia\LaravelMysqlSnapshots\Tests;

use Illuminate\Support\Facades\Storage;
use Orchestra\Testbench\TestCase;
use RuntimeException;
use ZiffMedia\LaravelMysqlSnapshots\MysqlSnapshotsServiceProvider;
use ZiffMedia\LaravelMysqlSnapshots\PlanGroup;
use ZiffMedia\LaravelMysqlSnapshots\SnapshotPlan;

class EnvironmentGuardTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config()->set('filesystems.disks.local.root', __DIR__ . '/fixtures/local-filesystem/');

        config()->set('mysql-snapshots', include __DIR__ . '/../config/mysql-snapshots.php');

        config()->set('mysql-snapshots.filesystem.archive_disk', 'local');
        config()->set('mysql-snapshots.filesystem.archive_path', 'cloud-snapshots');
        config()->set('mysql-snapshots.utilities.mysqldump', __DIR__ . '/fixtures/fakemysqldump');

        $this->cleanupFiles();

        SnapshotPlan::$unacceptedFiles = [];
    }

    protected function tearDown(): void
    {
        $this->cleanupFiles();

        parent::tearDown();
    }

    public function test_drop_local_tables_refuses_when_load_is_locked()
    {
        app()->detectEnvironment(fn () => 'production');

        $plan = new SnapshotPlan('daily', $this->planConfig());

        // No usable mysql connection exists in tests, so reaching dropAllTables() would throw a different error
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage("Plan 'daily' cannot be loaded in this environment (production)");

        $plan->dropLocalTables();
    }

    public function test_snapshot_load_refuses_when_load_is_locked_and_does_not_download()
    {
        $this->putArchiveFile('mysql-snapshot-daily-20240913.sql.gz');

        config()->set('mysql-snapshots.plans', ['daily' => $this->planConfig()]);

        $snapshot = SnapshotPlan::all()->firstWhere('name', 'daily')->snapshots->first();

        app()->detectEnvironment(fn () => 'production');

        try {
            $snapshot->load();
            $this->fail('Expected load() to refuse in a locked environment');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('cannot be loaded in this environment', $e->getMessage());
        }

        $this->assertFalse($snapshot->existsLocally(), 'Snapshot should not be downloaded when load is locked');
    }

    public function test_plan_group_drop_tables_refuses_when_any_plan_is_locked()
    {
        config()->set('mysql-snapshots.plans', [
            'open'   => $this->planConfig(['load' => 'testing']),
            'locked' => $this->planConfig(['load' => 'production'], 'mysql-snapshot-locked-{date|Ymd}'),
        ]);
        config()->set('mysql-snapshots.plan_groups', ['mixed' => ['plans' => ['open', 'locked']]]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Environment lock applies to: locked');

        PlanGroup::find('mixed')->dropTables();
    }

    public function test_group_create_cleanup_skips_plans_locked_for_create()
    {
        foreach (['20240910', '20240911', '20240912'] as $date) {
            $this->putArchiveFile("mysql-snapshot-locked-{$date}.sql.gz");
        }

        config()->set('mysql-snapshots.plans', [
            'open'   => $this->planConfig(['create' => 'testing']),
            'locked' => $this->planConfig(['create' => 'production'], 'mysql-snapshot-locked-{date|Ymd}'),
        ]);
        config()->set('mysql-snapshots.plan_groups', ['mixed' => ['plans' => ['open', 'locked']]]);

        $this->artisan('mysql-snapshots:create', ['plan' => 'mixed', '--cleanup' => true])
            ->assertExitCode(0);

        $archiveFiles = Storage::disk('local')->files('cloud-snapshots');

        $this->assertCount(3, array_filter($archiveFiles, fn ($f) => str_contains($f, 'mysql-snapshot-locked-')));
        $this->assertCount(1, array_filter($archiveFiles, fn ($f) => str_contains($f, 'mysql-snapshot-daily-')));
    }

    public function test_create_exits_with_error_when_create_is_locked()
    {
        config()->set('mysql-snapshots.plans', ['daily' => $this->planConfig(['create' => 'production'])]);

        $this->artisan('mysql-snapshots:create', ['plan' => 'daily'])
            ->expectsOutputToContain('Cannot create in this environment (testing)')
            ->assertExitCode(1);

        $this->assertEmpty(Storage::disk('local')->files('cloud-snapshots'));
    }

    public function test_group_create_exits_with_error_when_every_plan_is_locked()
    {
        foreach (['20240910', '20240911'] as $date) {
            $this->putArchiveFile("mysql-snapshot-daily-{$date}.sql.gz");
        }

        config()->set('mysql-snapshots.plans', [
            'daily'  => $this->planConfig(['create' => 'production']),
            'locked' => $this->planConfig(['create' => 'production'], 'mysql-snapshot-locked-{date|Ymd}'),
        ]);
        config()->set('mysql-snapshots.plan_groups', ['all-locked' => ['plans' => ['daily', 'locked']]]);

        $this->artisan('mysql-snapshots:create', ['plan' => 'all-locked', '--cleanup' => true])
            ->expectsOutputToContain('No snapshots created: every plan in group all-locked is locked')
            ->assertExitCode(1);

        $this->assertCount(2, Storage::disk('local')->files('cloud-snapshots'));
    }

    public function test_delete_refuses_when_create_is_locked()
    {
        $this->putArchiveFile('mysql-snapshot-daily-20240913.sql.gz');

        config()->set('mysql-snapshots.plans', ['daily' => $this->planConfig(['create' => 'production'])]);

        $this->artisan('mysql-snapshots:delete', ['plan' => 'daily', 'file' => 1, '--force' => true])
            ->expectsOutputToContain('Cannot delete in this environment (testing)')
            ->assertExitCode(1);

        $this->assertTrue(Storage::disk('local')->exists('cloud-snapshots/mysql-snapshot-daily-20240913.sql.gz'));
    }

    public function test_delete_asks_for_confirmation()
    {
        $this->putArchiveFile('mysql-snapshot-daily-20240913.sql.gz');

        config()->set('mysql-snapshots.plans', ['daily' => $this->planConfig(['create' => 'testing'])]);

        $this->artisan('mysql-snapshots:delete', ['plan' => 'daily', 'file' => 1])
            ->expectsConfirmation('Permanently delete mysql-snapshot-daily-20240913.sql.gz from the archive?', 'no')
            ->assertExitCode(1);

        $this->assertTrue(Storage::disk('local')->exists('cloud-snapshots/mysql-snapshot-daily-20240913.sql.gz'));

        $this->artisan('mysql-snapshots:delete', ['plan' => 'daily', 'file' => 1])
            ->expectsConfirmation('Permanently delete mysql-snapshot-daily-20240913.sql.gz from the archive?', 'yes')
            ->expectsOutput('File deleted.')
            ->assertExitCode(0);

        $this->assertFalse(Storage::disk('local')->exists('cloud-snapshots/mysql-snapshot-daily-20240913.sql.gz'));
    }

    public function test_delete_with_force_skips_confirmation()
    {
        $this->putArchiveFile('mysql-snapshot-daily-20240913.sql.gz');

        config()->set('mysql-snapshots.plans', ['daily' => $this->planConfig(['create' => 'testing'])]);

        $this->artisan('mysql-snapshots:delete', ['plan' => 'daily', 'file' => 1, '--force' => true])
            ->expectsOutput('File deleted.')
            ->assertExitCode(0);

        $this->assertFalse(Storage::disk('local')->exists('cloud-snapshots/mysql-snapshot-daily-20240913.sql.gz'));
    }

    public function test_load_asks_for_confirmation_in_production_before_dropping_tables()
    {
        $this->putArchiveFile('mysql-snapshot-daily-20240913.sql.gz');

        config()->set('mysql-snapshots.plans', ['daily' => $this->planConfig(['load' => 'production'])]);

        app()->detectEnvironment(fn () => 'production');

        // No usable mysql connection exists in tests, so reaching dropLocalTables() would throw
        $this->artisan('mysql-snapshots:load', ['plan' => 'daily'])
            ->expectsConfirmation('Load snapshot(s) into the production database?', 'no')
            ->expectsOutput('Load cancelled.')
            ->doesntExpectOutputToContain('Dropping existing tables')
            ->assertExitCode(1);
    }

    public function test_plan_group_load_asks_for_confirmation_in_production_before_dropping_tables()
    {
        config()->set('mysql-snapshots.plans', ['daily' => $this->planConfig(['load' => 'production'])]);
        config()->set('mysql-snapshots.plan_groups', ['all' => ['plans' => ['daily']]]);

        app()->detectEnvironment(fn () => 'production');

        $this->artisan('mysql-snapshots:load', ['plan' => 'all'])
            ->expectsConfirmation('Load snapshot(s) into the production database?', 'no')
            ->expectsOutput('Load cancelled.')
            ->doesntExpectOutputToContain('Dropping existing tables')
            ->assertExitCode(1);
    }

    public function test_load_with_force_proceeds_in_production()
    {
        $this->putArchiveFile('mysql-snapshot-daily-20240913.sql.gz');

        config()->set('mysql-snapshots.plans', ['daily' => $this->planConfig(['load' => 'production'])]);
        config()->set('mysql-snapshots.utilities.zcat', 'cat');
        config()->set('mysql-snapshots.utilities.mysql', 'true');

        app()->detectEnvironment(fn () => 'production');

        $this->artisan('mysql-snapshots:load', [
            'plan'                 => 'daily',
            '--force'              => true,
            '--no-drop'            => true,
            '--skip-post-commands' => true,
            '--no-interaction'     => true,
        ])
            ->expectsOutputToContain('Loading mysql-snapshot-daily-20240913.sql.gz')
            ->doesntExpectOutputToContain('Load cancelled')
            ->assertExitCode(0);
    }

    public function test_load_does_not_ask_for_confirmation_outside_production()
    {
        config()->set('mysql-snapshots.plans', ['daily' => $this->planConfig(['load' => 'testing'])]);

        // No snapshots exist, so the command stops at the lookup without prompting
        $this->artisan('mysql-snapshots:load', ['plan' => 'daily', '--no-interaction' => true])
            ->expectsOutputToContain('Snapshot at index 1 does not exist')
            ->doesntExpectOutputToContain('Load cancelled')
            ->assertExitCode(0);
    }

    protected function getPackageProviders($app)
    {
        return [MysqlSnapshotsServiceProvider::class];
    }

    protected function planConfig(array $locks = [], string $fileTemplate = 'mysql-snapshot-daily-{date|Ymd}'): array
    {
        return [
            'connection'        => 'mysql',
            'file_template'     => $fileTemplate,
            'mysqldump_options' => '--single-transaction',
            'keep_last'         => 1,
            'environment_locks' => array_merge(['create' => 'production', 'load' => 'local'], $locks),
        ];
    }

    protected function putArchiveFile(string $fileName): void
    {
        Storage::disk('local')->put("cloud-snapshots/{$fileName}", 'fake snapshot content');
    }

    protected function cleanupFiles()
    {
        $archiveDisk = Storage::disk(config('mysql-snapshots.filesystem.archive_disk'));

        foreach ($archiveDisk->allFiles(config('mysql-snapshots.filesystem.archive_path')) as $file) {
            $archiveDisk->delete($file);
        }

        $localDisk = Storage::disk(config('mysql-snapshots.filesystem.local_disk'));

        foreach ($localDisk->allFiles(config('mysql-snapshots.filesystem.local_path')) as $file) {
            $localDisk->delete($file);
        }

        $localDisk->delete('fakemysqldump-arguments.txt');
    }
}
