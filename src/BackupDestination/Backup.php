<?php

namespace Spatie\Backup\BackupDestination;

use Carbon\Carbon;
use Illuminate\Contracts\Filesystem\Filesystem;
use InvalidArgumentException;
use Spatie\Backup\Exceptions\InvalidBackupFile;
use Spatie\Backup\Tasks\Backup\BackupJob;

class Backup
{
    public bool $exists = true;

    private ?Carbon $cachedDate = null;

    private ?int $cachedSize = null;

    public function __construct(
        protected Filesystem $disk,
        protected string $path,
        ?bool $exists = null,
        ?int $sizeInBytes = null,
    ) {
        $this->exists = $exists ?? $this->disk->exists($this->path);
        $this->cachedSize = $sizeInBytes;
    }

    public function disk(): Filesystem
    {
        return $this->disk;
    }

    public function path(): string
    {
        return $this->path;
    }

    public function exists(): bool
    {
        return $this->exists;
    }

    public function date(): Carbon
    {
        if ($this->cachedDate === null) {
            try {
                $filename = basename($this->path);

                // The date comes last, after the `filename_prefix` when there is one.
                preg_match('/\d{4}(-\d{2}){5}\.zip\z/', $filename, $matches);

                $date = Carbon::createFromFormat(BackupJob::FILENAME_FORMAT, $matches[0] ?? $filename);

                // PHP only warns about a date such as February 31, and moves it to March.
                if ($date === null || Carbon::getLastErrors() !== false) {
                    throw new InvalidArgumentException("There is no valid date in `{$filename}`.");
                }

                $this->cachedDate = $date;
            } catch (InvalidArgumentException) {
                $this->cachedDate = Carbon::createFromTimestamp($this->disk->lastModified($this->path), date_default_timezone_get());
            }
        }

        return $this->cachedDate;
    }

    public function sizeInBytes(): float
    {
        if ($this->cachedSize === null) {
            if (! $this->exists()) {
                return 0;
            }

            $this->cachedSize = $this->disk->size($this->path);
        }

        return $this->cachedSize;
    }

    /** @return resource */
    public function stream()
    {
        return throw_unless(
            $this->disk->readStream($this->path),
            InvalidBackupFile::readError($this)
        );
    }

    public function delete(): void
    {
        if (! $this->disk->delete($this->path)) {
            backupLogger()->error("Failed to delete backup `{$this->path}`.");

            return;
        }

        $this->exists = false;
        $this->cachedSize = null;

        backupLogger()->info("Deleted backup `{$this->path}`.");
    }
}
