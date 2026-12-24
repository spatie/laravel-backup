<?php

use Carbon\Carbon;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Sleep;
use Spatie\Backup\Events\CleanupHasFailed;
use Spatie\Backup\Events\CleanupWasSuccessful;
use Spatie\Backup\Tests\TestSupport\FakeCleanupStrategy;

beforeEach(function () {
    Event::fake();

    $this->setNow(2016, 1, 1, 22, 00, 00);
});

it('can remove old backups until using less than maximum storage', function () {
    config()->set('backup.cleanup.default_strategy.delete_oldest_backups_when_using_more_megabytes_than', 2);
    $this->create1MbFileOnDisk('local', 'mysite/test1.zip', now()->subDays(1));
    $this->create1MbFileOnDisk('local', 'mysite/test2.zip', now()->subDays(2));
    $this->create1MbFileOnDisk('local', 'mysite/test3.zip', now()->subDays(3));
    $this->create1MbFileOnDisk('local', 'mysite/test4.zip', now()->subDays(4));

    $warnings = [];
    backupLogger()->onMessage(function (string $level, string $message) use (&$warnings) {
        if ($level === 'warning') {
            $warnings[] = $message;
        }
    });

    $this->artisan('backup:clean')->assertExitCode(0);

    Storage::disk('local')->assertExists('mysite/test1.zip');
    Storage::disk('local')->assertExists('mysite/test2.zip');
    Storage::disk('local')->assertMissing('mysite/test3.zip');
    Storage::disk('local')->assertMissing('mysite/test4.zip');

    expect($warnings)->toBe([
        'Deleted 2 backups because the backups used more than the 2 MB limit. Increase `delete_oldest_backups_when_using_more_megabytes_than` to keep more backups.',
    ]);
});

it('fails instead of looping forever when a backup cannot be deleted', function () {
    config()->set('backup.cleanup.default_strategy.delete_oldest_backups_when_using_more_megabytes_than', 2);
    $this->create1MbFileOnDisk('local', 'mysite/test1.zip', now()->subDays(1));
    $this->create1MbFileOnDisk('local', 'mysite/test2.zip', now()->subDays(2));
    $this->create1MbFileOnDisk('local', 'mysite/test3.zip', now()->subDays(3));
    $this->create1MbFileOnDisk('local', 'mysite/test4.zip', now()->subDays(4));

    $realDisk = Storage::disk('local');
    $disk = Mockery::mock(FilesystemAdapter::class);
    $disk->shouldReceive('delete')->andReturnFalse();
    $disk->shouldReceive('allFiles')->andReturnUsing(fn ($directory = null) => $realDisk->allFiles($directory));
    $disk->shouldReceive('size')->andReturnUsing(fn ($path) => $realDisk->size($path));
    $disk->shouldReceive('lastModified')->andReturnUsing(fn ($path) => $realDisk->lastModified($path));
    $disk->shouldReceive('exists')->andReturnUsing(fn ($path) => $realDisk->exists($path));
    $disk->shouldReceive('files')->andReturnUsing(fn ($directory = null) => $realDisk->files($directory));
    Storage::set('local', $disk);

    $this->artisan('backup:clean')
        ->expectsOutputToContain('Cleanup failed because: Failed to delete backup: mysite/test4.zip')
        ->assertExitCode(1);

    Event::assertDispatched(CleanupHasFailed::class, fn (CleanupHasFailed $event) => $event->diskName === 'local'
        && $event->backupName === 'mysite'
        && $event->exception->getMessage() === 'Failed to delete backup: mysite/test4.zip'
    );
    Event::assertNotDispatched(CleanupWasSuccessful::class);

    expect($realDisk->allFiles('mysite'))->toEqual([
        'mysite/test1.zip',
        'mysite/test2.zip',
        'mysite/test3.zip',
        'mysite/test4.zip',
    ]);
});

it('continues cleaning later disks after one disk is unreachable', function () {
    config()->set('backup.backup.destination.disks', ['missing', 'local']);
    config()->set('backup.cleanup.default_strategy.keep_all_backups_for_days', 0);
    config()->set('backup.cleanup.default_strategy.keep_daily_backups_for_days', 0);
    config()->set('backup.cleanup.default_strategy.keep_weekly_backups_for_weeks', 0);
    config()->set('backup.cleanup.default_strategy.keep_monthly_backups_for_months', 0);
    config()->set('backup.cleanup.default_strategy.keep_yearly_backups_for_years', 0);
    $this->createFileOnDisk('local', 'mysite/recent.zip', now());
    $this->createFileOnDisk('local', 'mysite/old.zip', now()->subYears(3));

    $this->artisan('backup:clean')
        ->expectsOutputToContain('Could not connect to disk missing')
        ->assertExitCode(1);

    Storage::disk('local')->assertExists('mysite/recent.zip');
    Storage::disk('local')->assertMissing('mysite/old.zip');
    Event::assertDispatched(CleanupHasFailed::class, fn (CleanupHasFailed $event) => $event->diskName === 'missing');
    Event::assertDispatched(CleanupWasSuccessful::class, fn (CleanupWasSuccessful $event) => $event->diskName === 'local');
});

it('does not delete retained backups to account for already expired storage', function () {
    config()->set('backup.cleanup.default_strategy.delete_oldest_backups_when_using_more_megabytes_than', 2);
    $this->create1MbFileOnDisk('local', 'mysite/newest.zip', now()->subDays(1));
    $this->create1MbFileOnDisk('local', 'mysite/retained.zip', now()->subDays(2));
    $this->create1MbFileOnDisk('local', 'mysite/expired.zip', now()->subYears(10));

    $warnings = [];
    backupLogger()->onMessage(function (string $level, string $message) use (&$warnings) {
        if ($level === 'warning') {
            $warnings[] = $message;
        }
    });

    $this->artisan('backup:clean')->assertExitCode(0);

    Storage::disk('local')->assertExists('mysite/newest.zip');
    Storage::disk('local')->assertExists('mysite/retained.zip');
    Storage::disk('local')->assertMissing('mysite/expired.zip');

    expect($warnings)->toBe([]);
});

it('can remove old backups from the backup directory', function () {
    [$expectedRemainingBackups, $expectedDeletedBackups] = Collection::times(1000)
        ->flatMap(function (int $numberOfDays) {
            $date = now()->subDays($numberOfDays);

            return [
                $this->createFileOnDisk('local', "mysite/test_{$date->format('Ymd')}_first.zip", $date),
                $this->createFileOnDisk('local', "mysite/test_{$date->format('Ymd')}_second.zip", $date->addHours(2)),
            ];
        })->partition(function (string $backupPath) {
            return in_array($backupPath, [
                'mysite/test_20131231_first.zip',
                'mysite/test_20141231_first.zip',
                'mysite/test_20150630_first.zip',
                'mysite/test_20150731_first.zip',
                'mysite/test_20150831_first.zip',
                'mysite/test_20150930_first.zip',
                'mysite/test_20151018_first.zip',
                'mysite/test_20151025_first.zip',
                'mysite/test_20151101_first.zip',
                'mysite/test_20151108_first.zip',
                'mysite/test_20151115_first.zip',
                'mysite/test_20151122_first.zip',
                'mysite/test_20151129_first.zip',
                'mysite/test_20151206_first.zip',
                'mysite/test_20151209_first.zip',
                'mysite/test_20151210_first.zip',
                'mysite/test_20151211_first.zip',
                'mysite/test_20151212_first.zip',
                'mysite/test_20151213_first.zip',
                'mysite/test_20151214_first.zip',
                'mysite/test_20151215_first.zip',
                'mysite/test_20151216_first.zip',
                'mysite/test_20151217_first.zip',
                'mysite/test_20151218_first.zip',
                'mysite/test_20151219_first.zip',
                'mysite/test_20151220_first.zip',
                'mysite/test_20151221_first.zip',
                'mysite/test_20151222_first.zip',
                'mysite/test_20151223_first.zip',
                'mysite/test_20151224_first.zip',
                'mysite/test_20151225_second.zip',
                'mysite/test_20151225_first.zip',
                'mysite/test_20151226_second.zip',
                'mysite/test_20151226_first.zip',
                'mysite/test_20151226_first.zip',
                'mysite/test_20151227_second.zip',
                'mysite/test_20151227_first.zip',
                'mysite/test_20151228_second.zip',
                'mysite/test_20151228_first.zip',
                'mysite/test_20151229_second.zip',
                'mysite/test_20151229_first.zip',
                'mysite/test_20151230_second.zip',
                'mysite/test_20151230_first.zip',
                'mysite/test_20151231_second.zip',
                'mysite/test_20151231_first.zip',
                'mysite/test_20160101_second.zip',
                'mysite/test_20160101_first.zip',
            ]);
        });

    $this->artisan('backup:clean')->assertExitCode(0);

    Storage::disk('local')
        ->assertExists($expectedRemainingBackups->toArray())
        ->assertMissing($expectedDeletedBackups->toArray());
});

it('will leave non zip files alone', function () {
    $paths = collect([
        $this->createFileOnDisk('local', 'mysite/test1.txt', now()->subDays(1)),
        $this->createFileOnDisk('local', 'mysite/test2.txt', now()->subDays(2)),
        $this->createFileOnDisk('local', 'mysite/test1000.txt', now()->subDays(1000)),
        $this->createFileOnDisk('local', 'mysite/test2000.txt', now()->subDays(2000)),
    ]);

    $this->artisan('backup:clean')->assertExitCode(0);

    $paths->each(function (string $path) {
        Storage::disk('local')->assertExists($path);
    });
});

it('will never delete the newest backup', function () {
    $backupPaths = collect(range(5, 10))->map(function (int $numberOfYears) {
        $date = now()->subYears($numberOfYears);

        return $this->createFileOnDisk('local', "mysite/test_{$date->format('Ymd')}.zip", $date);
    });

    $this->artisan('backup:clean')->assertExitCode(0);

    Storage::disk('local')->assertExists($backupPaths->first());

    $backupPaths->shift();

    $backupPaths->each(function (string $path) {
        Storage::disk('local')->assertMissing($path);
    });
});

it('keeps one weekly backup for an iso week that spans two years', function () {
    $this->setNow(2021, 2, 1, 12);

    $this->createFileOnDisk('local', 'mysite/newest.zip', now());
    $this->createFileOnDisk('local', 'mysite/2020-12-29.zip', Carbon::create(2020, 12, 29, 12));
    $this->createFileOnDisk('local', 'mysite/2021-01-02.zip', Carbon::create(2021, 1, 2, 12));

    $this->artisan('backup:clean')->assertExitCode(0);

    Storage::disk('local')->assertExists('mysite/2021-01-02.zip');
    Storage::disk('local')->assertMissing('mysite/2020-12-29.zip');
});

it('keeps the newest backup in each iso week around new year', function (int $year, array $retainedDates) {
    $this->setNow($year + 1, 2, 1, 12);

    $this->createFileOnDisk('local', 'mysite/newest.zip', now());

    $date = Carbon::create($year, 12, 29, 12);
    $backupPaths = [];

    for ($day = 0; $day < 6; $day++) {
        $backupPaths[] = $this->createFileOnDisk('local', "mysite/{$date->toDateString()}.zip", $date);

        $date->addDay();
    }

    $this->artisan('backup:clean')->assertExitCode(0);

    $expectedPaths = array_map(fn (string $date) => "mysite/{$date}.zip", $retainedDates);
    $expectedPaths[] = 'mysite/newest.zip';

    Storage::disk('local')->assertExists($expectedPaths);
    Storage::disk('local')->assertMissing(array_values(array_diff($backupPaths, $expectedPaths)));
})->with([
    'Monday starts week one in December' => [2014, ['2015-01-03']],
    'Tuesday starts in week 53' => [2015, ['2016-01-03']],
    'Thursday ends on Sunday' => [2016, ['2017-01-01', '2017-01-03']],
    'Friday crosses into week one' => [2017, ['2017-12-31', '2018-01-03']],
    'Saturday crosses into week one in December' => [2018, ['2018-12-30', '2019-01-03']],
    'Sunday precedes week one in December' => [2019, ['2019-12-29', '2020-01-03']],
    'Tuesday starts in week 53 of 2020' => [2020, ['2021-01-03']],
    'Wednesday includes December 31 and January 1 in week 53' => [2026, ['2027-01-03']],
]);

it('does not treat iso weeks a year apart as the same week', function (int $weeks) {
    config()->set('backup.cleanup.default_strategy.keep_weekly_backups_for_weeks', $weeks);

    $this->setNow(2026, 1, 22, 12);

    $this->createFileOnDisk('local', 'mysite/newest.zip', now());
    $this->createFileOnDisk('local', 'mysite/2025-01-01.zip', Carbon::create(2025, 1, 1, 12));
    $this->createFileOnDisk('local', 'mysite/2025-12-29.zip', Carbon::create(2025, 12, 29, 12));

    $this->artisan('backup:clean')->assertExitCode(0);

    Storage::disk('local')->assertExists('mysite/2025-01-01.zip');
    Storage::disk('local')->assertExists('mysite/2025-12-29.zip');
    Storage::disk('local')->assertExists('mysite/newest.zip');
})->with([52, 60]);

it('keeps a backup on the last day of the month before a monthly period that would overflow', function () {
    // The weekly period ends on 2016-10-31, four months earlier is 2016-06-30, not 2016-07-01.
    $this->setNow(2017, 1, 18, 22);

    $this->createFileOnDisk('local', 'mysite/newest.zip', now());
    $this->createFileOnDisk('local', 'mysite/2016-06-30.zip', Carbon::create(2016, 6, 30, 12));
    $this->createFileOnDisk('local', 'mysite/2016-07-01.zip', Carbon::create(2016, 7, 1, 12));
    $this->createFileOnDisk('local', 'mysite/2016-07-31.zip', Carbon::create(2016, 7, 31, 12));

    $this->artisan('backup:clean')->assertExitCode(0);

    Storage::disk('local')->assertExists([
        'mysite/newest.zip',
        'mysite/2016-06-30.zip',
        'mysite/2016-07-31.zip',
    ]);
    Storage::disk('local')->assertMissing('mysite/2016-07-01.zip');
});

it('keeps a yearly backup when the monthly period ends on february 29th', function () {
    // The monthly period ends on 2016-02-29, two years earlier is 2014-02-28, not 2014-03-01.
    $this->setNow(2016, 9, 16, 22);

    $this->createFileOnDisk('local', 'mysite/newest.zip', now());
    $this->createFileOnDisk('local', 'mysite/2014-02-28.zip', Carbon::create(2014, 2, 28, 23));

    $this->artisan('backup:clean')->assertExitCode(0);

    Storage::disk('local')->assertExists('mysite/2014-02-28.zip');
});

it('keeps the most recent backup of a day in the app timezone', function (string $prefix) {
    date_default_timezone_set('Asia/Tokyo');

    $this->setNow(2026, 12, 23, 12);

    $this->createFileOnDisk('local', "mysite/{$prefix}2026-12-23-08-00-00.zip", Carbon::create(2026, 12, 23, 8));

    foreach ([10, 11] as $day) {
        $this->createFileOnDisk('local', "mysite/{$prefix}2026-12-{$day}-08-00-00.zip", Carbon::create(2026, 12, $day, 8));
        $this->createFileOnDisk('local', "mysite/{$prefix}2026-12-{$day}-20-00-00.zip", Carbon::create(2026, 12, $day, 20));
    }

    $this->artisan('backup:clean')->assertExitCode(0);

    expect(Storage::disk('local')->allFiles('mysite'))->toBe([
        "mysite/{$prefix}2026-12-10-20-00-00.zip",
        "mysite/{$prefix}2026-12-11-20-00-00.zip",
        "mysite/{$prefix}2026-12-23-08-00-00.zip",
    ]);
})->with([
    'date read from the filename' => '',
    'date read from the last modified time' => 'custom_name_',
]);

it('should trigger the cleanup successful event', function () {
    $this->artisan('backup:clean')->assertExitCode(0);

    Event::assertDispatched(CleanupWasSuccessful::class);
});

it('should still dispatch the cleanup successful event when the notifications are disabled', function () {
    $this->artisan('backup:clean --disable-notifications')->assertExitCode(0);

    Event::assertDispatched(CleanupWasSuccessful::class);
});

it('should display correct used storage amount after cleanup', function () {
    config()->set('backup.cleanup.default_strategy.delete_oldest_backups_when_using_more_megabytes_than', 4);

    Collection::times(10)->each(function (int $number) {
        $this->create1MbFileOnDisk('local', "mysite/test{$number}.zip", now()->subDays($number));
    });

    Artisan::call('backup:clean');

    $this->seeInConsoleOutput('after cleanup: 4 MB.');
});

it('should try again after encountering an exception when using the tries argument', function () {
    // Use an invalid destination disk to trigger an exception
    config()->set('backup.backup.destination.disks', ['wrong']);

    $exitCode = Artisan::call('backup:clean --tries=3');
    $output = Artisan::output();

    expect($exitCode)->toEqual(1);

    $this->assertStringContainsString('Attempt n°2...', $output);
    $this->assertStringContainsString('Attempt n°3...', $output);
});

it('should try again after encountering an exception when using the tries configuration option', function () {
    config()->set('backup.cleanup.tries', 3);
    // Use an invalid destination disk to trigger an exception
    config()->set('backup.backup.destination.disks', ['wrong']);

    $exitCode = Artisan::call('backup:clean');
    $output = Artisan::output();

    expect($exitCode)->toEqual(1);

    $this->assertStringContainsString('Attempt n°2...', $output);
    $this->assertStringContainsString('Attempt n°3...', $output);
});

it('should wait before trying again when retry_delay is configured (with Sleep helper)', function () {
    Sleep::fake();

    // Use an invalid destination disk to trigger an exception
    config()->set('backup.backup.destination.disks', ['wrong']);

    config()->set('backup.cleanup.tries', 3);
    config()->set('backup.cleanup.retry_delay', 3);

    $exitCode = Artisan::call('backup:clean');
    $output = Artisan::output();

    expect($exitCode)->toEqual(1);

    $this->assertStringContainsString('Attempt n°2...', $output);
    $this->assertStringContainsString('Attempt n°3...', $output);

    Sleep::assertSleptTimes(2);
    Sleep::assertSequence([
        Sleep::for(3)->seconds(),
        Sleep::for(3)->seconds(),
    ]);
});

it('can cleanup with specified configuration', function () {
    config()->set('backup.cleanup.default_strategy.delete_oldest_backups_when_using_more_megabytes_than', 2);

    $this->create1MbFileOnDisk('local', 'mysite/test1.zip', now()->subDays(1));
    $this->create1MbFileOnDisk('local', 'mysite/test2.zip', now()->subDays(2));
    $this->create1MbFileOnDisk('local', 'mysite/test3.zip', now()->subDays(3));

    $this->artisan('backup:clean', ['--config' => 'backup'])
        ->expectsOutputToContain('Deleted 1 backup because the backups used more than the 2 MB limit.')
        ->assertExitCode(0);

    Storage::disk('local')->assertExists('mysite/test1.zip');
    Storage::disk('local')->assertExists('mysite/test2.zip');
    Storage::disk('local')->assertMissing('mysite/test3.zip');
});

it('uses the cleanup strategy from the specified configuration', function () {
    FakeCleanupStrategy::$wasUsed = false;

    config()->set('custom_backup', array_replace_recursive(
        config('backup'),
        ['cleanup' => ['strategy' => FakeCleanupStrategy::class]],
    ));

    $this->create1MbFileOnDisk('local', 'mysite/test1.zip', now()->subDays(1));

    $this->artisan('backup:clean', ['--config' => 'custom_backup'])->assertExitCode(0);

    expect(FakeCleanupStrategy::$wasUsed)->toBeTrue();

    FakeCleanupStrategy::$wasUsed = false;

    $this->create1MbFileOnDisk('local', 'mysite/expired.zip', now()->subYears(10));

    $this->artisan('backup:clean')->assertExitCode(0);

    expect(FakeCleanupStrategy::$wasUsed)->toBeFalse();

    Storage::disk('local')->assertMissing('mysite/expired.zip');
});

it('retries each independent cleanup invocation', function () {
    config()->set('backup.backup.destination.disks', ['wrong']);

    Artisan::call('backup:clean', ['--tries' => 3]);
    Artisan::call('backup:clean', ['--tries' => 3]);

    expect(Artisan::output())
        ->toContain('Starting cleanup...')
        ->toContain('Attempt n°2...')
        ->toContain('Attempt n°3...');
});
