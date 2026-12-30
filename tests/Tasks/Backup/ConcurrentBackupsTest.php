<?php

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\File;
use Spatie\Backup\Events\BackupManifestWasCreated;

beforeEach(function () {
    config()->set('backup.backup.destination.disks', ['local']);
    config()->set('backup.backup.source.databases', ['db1', 'db2']);

    File::deleteDirectory(storage_path('app/backup-temp'));
});

it('can run while another backup is running', function () {
    $exitCode = null;

    Event::listen(BackupManifestWasCreated::class, function () use (&$exitCode) {
        Event::forget(BackupManifestWasCreated::class);

        $exitCode = Artisan::call('backup:run --only-db --db-name=db2 --filename=second.zip');
    });

    $this->artisan('backup:run --only-db --db-name=db1 --filename=first.zip')->assertExitCode(0);

    expect($exitCode)->toBe(0);

    $this->assertFileExistsInZip('local', 'mysite/first.zip', 'sqlite-db1-database.sql');
    $this->assertFileExistsInZip('local', 'mysite/second.zip', 'sqlite-db2-database.sql');

    expect(storage_path('app/backup-temp/temp'))->not->toBeDirectory();
});

it('deletes temporary files of other backups only when they are old, and never backs them up', function () {
    config()->set('backup.backup.source.files.include', [$this->getStubDirectory(), storage_path('app/backup-temp')]);
    config()->set('backup.backup.source.files.exclude', []);

    $temporaryDirectory = storage_path('app/backup-temp/temp');

    File::ensureDirectoryExists("{$temporaryDirectory}/running");
    File::put("{$temporaryDirectory}/running/running.sql", 'dummy content');

    File::ensureDirectoryExists("{$temporaryDirectory}/killed");
    File::put("{$temporaryDirectory}/killed/killed.sql", 'dummy content');
    touch("{$temporaryDirectory}/killed", now()->subDays(2)->getTimestamp());

    $this->artisan('backup:run --only-files --filename=files.zip')->assertExitCode(0);

    expect("{$temporaryDirectory}/running/running.sql")->toBeFile()
        ->and("{$temporaryDirectory}/killed")->not->toBeDirectory();

    $this->assertFileDoesntExistsInZip('local', 'mysite/files.zip', 'running.sql');
});
