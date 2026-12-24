<?php

use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Storage;
use Spatie\Backup\Events\BackupHasFailed;
use Spatie\Backup\Events\BackupManifestWasCreated;
use Spatie\Backup\Events\BackupZipWasCreated;
use Spatie\Backup\Exceptions\BackupVerificationFailed;

beforeEach(function () {
    $this->setNow(2016, 1, 1, 21, 1, 1);

    $this->expectedZipPath = 'mysite/2016-01-01-21-01-01.zip';

    config()->set('backup.backup.destination.disks', ['local']);
    config()->set('backup.backup.source.files.include', [$this->getStubDirectory()]);
    config()->set('backup.backup.source.files.exclude', []);
    config()->set('backup.backup.verify_backup', true);
});

it('completes the backup when the archive contains every file of the manifest', function () {
    config()->set('backup.backup.source.databases', ['db1', 'db2']);

    $this->artisan('backup:run')->assertExitCode(0);

    Storage::disk('local')->assertExists($this->expectedZipPath);
});

it('fails the backup when the archive contains fewer files than the manifest', function () {
    removeFirstFileFromCreatedZip();

    $failure = null;
    Event::listen(BackupHasFailed::class, function (BackupHasFailed $event) use (&$failure) {
        $failure = $event->exception;
    });

    $this->artisan('backup:run --only-files')
        ->expectsOutputToContain('Backup verification failed')
        ->assertExitCode(1);

    expect($failure)->toBeInstanceOf(BackupVerificationFailed::class);

    Storage::disk('local')->assertMissing($this->expectedZipPath);
});

it('completes the backup when an included directory contains a broken symlink', function () {
    $directory = "{$this->getTempDirectory()}/with-broken-symlink";
    mkdir($directory);
    file_put_contents("{$directory}/file.txt", 'contents');
    symlink("{$directory}/missing.txt", "{$directory}/broken-link.txt");

    config()->set('backup.backup.source.files.include', [$directory]);

    $this->artisan('backup:run --only-files')->assertExitCode(0);

    Storage::disk('local')->assertExists($this->expectedZipPath);
});

it('completes the backup when the included paths overlap', function () {
    config()->set('backup.backup.source.files.include', [
        $this->getStubDirectory(),
        "{$this->getStubDirectory()}/directory1",
        "{$this->getStubDirectory()}/file1.txt",
    ]);

    $this->artisan('backup:run --only-files')->assertExitCode(0);

    Storage::disk('local')->assertExists($this->expectedZipPath);
});

it('fails the backup when a file disappears before it is added to the archive', function () {
    $directory = "{$this->getTempDirectory()}/with-disappearing-file";
    mkdir($directory);
    file_put_contents("{$directory}/file.txt", 'contents');
    file_put_contents("{$directory}/disappearing.txt", 'contents');

    config()->set('backup.backup.source.files.include', [$directory]);

    Event::listen(BackupManifestWasCreated::class, fn () => unlink("{$directory}/disappearing.txt"));

    $this->artisan('backup:run --only-files')
        ->expectsOutputToContain('Backup verification failed')
        ->assertExitCode(1);
});

it('fails the backup when the target of a symlink gets lost while zipping', function () {
    $directory = "{$this->getTempDirectory()}/with-symlink";
    $target = "{$this->getTempDirectory()}/target.txt";
    mkdir($directory);
    file_put_contents("{$directory}/file.txt", 'contents');
    file_put_contents($target, 'contents');
    symlink($target, "{$directory}/link.txt");

    config()->set('backup.backup.source.files.include', [$directory]);

    Event::listen(BackupZipWasCreated::class, function (BackupZipWasCreated $event) use ($directory, $target) {
        unlink($target);

        $zip = new ZipArchive;
        $zip->open($event->pathToZip);
        expect($zip->deleteName(ltrim("{$directory}/link.txt", '/')))->toBeTrue();
        $zip->close();
    });

    $this->artisan('backup:run --only-files')
        ->expectsOutputToContain('Backup verification failed')
        ->assertExitCode(1);
});

it('does not verify the archive when verification is disabled', function () {
    config()->set('backup.backup.verify_backup', false);

    removeFirstFileFromCreatedZip();

    $this->artisan('backup:run --only-files')->assertExitCode(0);

    Storage::disk('local')->assertExists($this->expectedZipPath);
});

function removeFirstFileFromCreatedZip(): void
{
    Event::listen(BackupZipWasCreated::class, function (BackupZipWasCreated $event) {
        $zip = new ZipArchive;

        $zip->open($event->pathToZip);
        $zip->deleteIndex(0);
        $zip->close();
    });
}
