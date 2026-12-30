<?php

namespace Spatie\Backup\Tasks\Backup;

use Carbon\Carbon;
use Exception;
use FilesystemIterator;
use Generator;
use Illuminate\Console\Command;
use Illuminate\Contracts\Container\BindingResolutionException;
use Illuminate\Support\Collection;
use Spatie\Backup\BackupDestination\BackupDestination;
use Spatie\Backup\Config\Config;
use Spatie\Backup\Enums\DumpFilenameBase;
use Spatie\Backup\Events\BackupHasFailed;
use Spatie\Backup\Events\BackupManifestWasCreated;
use Spatie\Backup\Events\BackupWasSuccessful;
use Spatie\Backup\Events\BackupZipWasCreated;
use Spatie\Backup\Events\DumpingDatabase;
use Spatie\Backup\Exceptions\BackupFailed;
use Spatie\Backup\Exceptions\BackupVerificationFailed;
use Spatie\Backup\Exceptions\InvalidBackupJob;
use Spatie\DbDumper\Databases\MongoDb;
use Spatie\DbDumper\Databases\Sqlite;
use Spatie\DbDumper\DbDumper;
use Spatie\SignalAwareCommand\Facades\Signal;
use Spatie\TemporaryDirectory\TemporaryDirectory;
use ZipArchive;

class BackupJob
{
    public const FILENAME_FORMAT = 'Y-m-d-H-i-s.\z\i\p';

    protected FileSelection $fileSelection;

    /** @var Collection<string, DbDumper> */
    protected Collection $dbDumpers;

    /** @var Collection<int, BackupDestination> */
    protected Collection $backupDestinations;

    protected string $filename;

    protected TemporaryDirectory $temporaryDirectory;

    protected TemporaryDirectory $workingDirectory;

    protected bool $signals = true;

    /**
     * @throws BindingResolutionException
     */
    public function __construct(protected Config $config)
    {
        $this
            ->dontBackupFilesystem()
            ->dontBackupDatabases()
            ->setDefaultFilename();

        $this->backupDestinations = new Collection;
        $this->temporaryDirectory = app()->make('backup-temporary-project');
    }

    public function dontBackupFilesystem(): self
    {
        $this->fileSelection = FileSelection::create();

        return $this;
    }

    /** @param array<string> $allowedDbNames */
    public function onlyDbName(array $allowedDbNames): self
    {
        foreach ($allowedDbNames as $dbName) {
            if (! $this->dbDumpers->has((string) $dbName)) {
                throw InvalidBackupJob::databaseDoesNotExist((string) $dbName);
            }
        }

        $this->dbDumpers = $this->dbDumpers->filter(
            fn (DbDumper $dbDumper, string $connectionName) => in_array($connectionName, $allowedDbNames)
        );

        return $this;
    }

    public function dontBackupDatabases(): self
    {
        $this->dbDumpers = new Collection;

        return $this;
    }

    public function disableSignals(): self
    {
        $this->signals = false;

        return $this;
    }

    public function setDefaultFilename(): self
    {
        $this->filename = Carbon::now()->format(static::FILENAME_FORMAT);

        return $this;
    }

    public function fileSelection(): FileSelection
    {
        return $this->fileSelection;
    }

    public function setFileSelection(FileSelection $fileSelection): self
    {
        $this->fileSelection = $fileSelection;

        return $this;
    }

    /**
     * @param  Collection<string, DbDumper>  $dbDumpers
     * @return $this
     */
    public function setDbDumpers(Collection $dbDumpers): self
    {
        $this->dbDumpers = $dbDumpers;

        return $this;
    }

    public function setFilename(string $filename): self
    {
        $this->filename = $filename;

        return $this;
    }

    public function appendToFilename(string $suffix): self
    {
        $extension = pathinfo($this->filename, PATHINFO_EXTENSION);
        $basename = pathinfo($this->filename, PATHINFO_FILENAME);

        $this->filename = "{$basename}-{$suffix}.{$extension}";

        return $this;
    }

    public function setDestinationPath(string $path): self
    {
        $this->backupDestinations->each(
            fn (BackupDestination $backupDestination) => $backupDestination->setBackupName($path)
        );

        return $this;
    }

    public function onlyBackupTo(string $diskName): self
    {
        $this->backupDestinations = $this->backupDestinations->filter(
            fn (BackupDestination $backupDestination) => $backupDestination->diskName() === $diskName
        );

        if ($this->backupDestinations->isEmpty()) {
            throw InvalidBackupJob::destinationDoesNotExist($diskName);
        }

        return $this;
    }

    /** @param Collection<int, BackupDestination> $backupDestinations */
    public function setBackupDestinations(Collection $backupDestinations): self
    {
        $this->backupDestinations = $backupDestinations;

        return $this;
    }

    /** @throws Exception */
    public function run(): void
    {
        $this->createWorkingDirectory();

        if ($this->signals) {
            Signal::handle(SIGINT, function (Command $command) {
                $command->info('Cleaning up temporary directory...');

                $this->deleteWorkingDirectory();
            });
        }

        try {
            if ($this->backupDestinations->isEmpty()) {
                throw InvalidBackupJob::noDestinationsSpecified();
            }

            $manifest = $this->createBackupManifest();

            if (! $manifest->count()) {
                throw InvalidBackupJob::noFilesToBeBackedUp();
            }

            $zipFile = $this->createZipContainingEveryFileInManifest($manifest);

            $this->copyToBackupDestinations($zipFile);
        } catch (Exception $exception) {
            backupLogger()->error("Backup failed because: {$exception->getMessage()}.".PHP_EOL.$exception->getTraceAsString());

            $this->deleteWorkingDirectory();

            throw BackupFailed::from($exception);
        }

        $this->deleteWorkingDirectory();

        if ($this->signals) {
            Signal::clearHandlers(SIGINT);
        }
    }

    /** Other backups can be running, so every backup works in its own directory. */
    protected function createWorkingDirectory(): void
    {
        rescue(fn () => $this->temporaryDirectory->name('temp')->create(), report: false);

        $this->workingDirectory = $this->temporaryDirectory::make($this->temporaryDirectory->path());

        foreach (new FilesystemIterator($this->temporaryDirectory->path()) as $file) {
            // Left behind by a killed backup. A file that is gone by now has no time.
            if (@filemtime($file->getPathname()) < now()->subDay()->getTimestamp()) {
                (new TemporaryDirectory($file->getPathname()))->delete();
            }
        }
    }

    protected function deleteWorkingDirectory(): void
    {
        $this->workingDirectory->delete();

        // Fails when another backup still works in it
        @rmdir($this->temporaryDirectory->path());
    }

    protected function createBackupManifest(): Manifest
    {
        $databaseDumps = $this->dumpDatabases();

        backupLogger()->info('Determining files to backup...');

        $manifest = Manifest::create($this->workingDirectory->path('manifest.txt'))
            ->addFiles($databaseDumps)
            ->addFiles($this->filesToBeBackedUp());

        event(new BackupManifestWasCreated($manifest));

        return $manifest;
    }

    public function filesToBeBackedUp(): Generator
    {
        $this->fileSelection->excludeFilesFrom($this->directoriesUsedByBackupJob());

        return $this->fileSelection->selectedFiles();
    }

    /** @return array<string> */
    protected function directoriesUsedByBackupJob(): array
    {
        return $this->backupDestinations
            ->filter(fn (BackupDestination $backupDestination) => $backupDestination->filesystemType() === 'localfilesystemadapter')
            ->map(
                fn (BackupDestination $backupDestination) => $backupDestination->disk()->path('').$backupDestination->backupName()
            )
            ->each(fn (string $backupDestinationDirectory) => $this->fileSelection->excludeFilesFrom($backupDestinationDirectory))
            ->push($this->temporaryDirectory->path())
            ->toArray();
    }

    protected function createZipContainingEveryFileInManifest(Manifest $manifest): string
    {
        backupLogger()->info("Zipping {$manifest->count()} files and directories...");

        $pathToZip = $this->workingDirectory->path($this->config->backup->destination->filenamePrefix.$this->filename);

        $zip = Zip::createForManifest($manifest, $pathToZip);

        backupLogger()->info("Created zip containing {$zip->count()} files and directories. Size is {$zip->humanReadableSize()}");

        event(new BackupZipWasCreated($pathToZip));

        if ($this->config->backup->verifyBackup) {
            $this->verifyBackup($pathToZip, $manifest->count());
        }

        return $pathToZip;
    }

    protected function verifyBackup(string $pathToZip, int $expectedFileCount): void
    {
        backupLogger()->info('Verifying backup integrity...');

        $zip = new ZipArchive;
        $result = $zip->open($pathToZip, ZipArchive::RDONLY);

        if ($result !== true) {
            throw BackupVerificationFailed::couldNotOpenZip($pathToZip, $result);
        }

        $actualCount = $zip->numFiles;
        $zip->close();

        if ($actualCount === 0) {
            throw BackupVerificationFailed::zipIsEmpty($pathToZip);
        }

        if ($actualCount !== $expectedFileCount) {
            throw BackupVerificationFailed::unexpectedFileCount($expectedFileCount, $actualCount);
        }

        backupLogger()->info("Backup verified: {$actualCount} files in archive.");
    }

    /**
     * Dumps the databases to the given directory.
     * Returns an array with paths to the dump files.
     *
     * @return array<string, string>
     */
    protected function dumpDatabases(): array
    {
        return $this->dbDumpers
            ->map(function (DbDumper $dbDumper, string $key): string {
                backupLogger()->info("Dumping database {$dbDumper->getDbName()}...");

                $dbType = mb_strtolower(basename(str_replace('\\', '/', $dbDumper::class)));

                if ($this->config->backup->databaseDumpFilenameBase === DumpFilenameBase::Connection) {
                    $dbName = $key;
                } elseif ($dbDumper instanceof Sqlite) {
                    $dbName = $key.'-database';
                } else {
                    $dbName = $dbDumper->getDbName();
                }

                $timeStamp = '';

                if ($timeStampFormat = $this->config->backup->databaseDumpFileTimestampFormat) {
                    $timeStamp = '-'.Carbon::now()->format($timeStampFormat);
                }

                $fileName = "{$dbType}-{$dbName}{$timeStamp}.{$this->getExtension($dbDumper)}";

                if ($compressor = $this->config->backup->databaseDumpCompressor) {
                    $dbDumper->useCompressor(new $compressor);
                    $fileName .= '.'.$dbDumper->getCompressorExtension();
                }

                $temporaryFilePath = $this->workingDirectory->path('db-dumps'.DIRECTORY_SEPARATOR.$fileName);

                event(new DumpingDatabase($dbDumper));

                $dbDumper->dumpToFile($temporaryFilePath);

                return $temporaryFilePath;
            })
            ->toArray();
    }

    /**
     * @throws Exception
     */
    protected function copyToBackupDestinations(string $path): void
    {
        $continueOnFailure = $this->config->backup->destination->continueOnFailure;
        $failures = [];

        $this->backupDestinations
            ->each(function (BackupDestination $backupDestination) use ($path, $continueOnFailure, &$failures) {
                try {
                    if (! $backupDestination->isReachable()) {
                        throw new Exception("Could not connect to disk {$backupDestination->diskName()} because: {$backupDestination->connectionError()}");
                    }

                    backupLogger()->info("Copying zip to disk named {$backupDestination->diskName()}...");

                    $backupDestination->write($path);

                    backupLogger()->info("Successfully copied zip to disk named {$backupDestination->diskName()}.");

                    event(new BackupWasSuccessful(
                        diskName: $backupDestination->diskName(),
                        backupName: $backupDestination->backupName(),
                    ));
                } catch (Exception $exception) {
                    backupLogger()->error("Copying zip failed because: {$exception->getMessage()}.");

                    if (! $continueOnFailure) {
                        throw BackupFailed::from($exception)->destination($backupDestination);
                    }

                    $failures[] = ['destination' => $backupDestination, 'exception' => $exception];

                    event(new BackupHasFailed(
                        exception: $exception,
                        diskName: $backupDestination->diskName(),
                        backupName: $backupDestination->backupName(),
                    ));
                }
            });

        if ($continueOnFailure && count($failures) === count($this->backupDestinations)) {
            throw BackupFailed::from(new Exception('Backup failed on all destinations.'));
        }
    }

    protected function getExtension(DbDumper $dbDumper): string
    {
        if ($extension = $this->config->backup->databaseDumpFileExtension) {
            return $extension;
        }

        return $dbDumper instanceof MongoDb
            ? 'archive'
            : 'sql';
    }
}
