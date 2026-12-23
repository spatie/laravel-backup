<?php

namespace Spatie\Backup\Notifications;

use Illuminate\Notifications\Notification;
use Illuminate\Support\Collection;
use Spatie\Backup\BackupDestination\BackupDestination;
use Spatie\Backup\Config\Config;
use Spatie\Backup\Helpers\Format;
use Spatie\Backup\Notifications\Notifications\BackupWasSuccessfulNotification;
use Spatie\Backup\Notifications\Notifications\CleanupWasSuccessfulNotification;
use Spatie\Backup\Notifications\Notifications\HealthyBackupWasFoundNotification;

abstract class BaseNotification extends Notification
{
    /** @return array<string, string> */
    public function via(): array
    {
        $notifications = $this->config()->notifications->notifications;

        $notificationChannels = match (static::class) {
            BackupWasSuccessfulNotification::class,
            CleanupWasSuccessfulNotification::class,
            HealthyBackupWasFoundNotification::class => $notifications[static::class] ?? [],
            default => $notifications[static::class],
        };

        return array_filter($notificationChannels);
    }

    public function config(): Config
    {
        return app(Config::class);
    }

    public function applicationName(): string
    {
        $name = config('app.name') ?? config('app.url') ?? 'Laravel';
        $env = app()->environment();

        return "{$name} ({$env})";
    }

    protected function diskName(): ?string
    {
        return $this->event->diskName ?? null;
    }

    protected function backupName(): ?string
    {
        return $this->event->backupName ?? null;
    }

    /** @return Collection<string, string>  */
    protected function backupDestinationProperties(): Collection
    {
        $diskName = $this->diskName();
        $backupName = $this->backupName();

        if (! $diskName || ! $backupName) {
            return collect();
        }

        $backupDestination = BackupDestination::create($diskName, $backupName);

        $backupDestination->fresh();

        $newestBackup = $backupDestination->newestBackup();
        $oldestBackup = $backupDestination->oldestBackup();

        $noBackupsText = trans('backup::notifications.no_backups_info');
        $applicationName = trans('backup::notifications.application_name');
        $backupNameLabel = trans('backup::notifications.backup_name');
        $disk = trans('backup::notifications.disk');
        $newestBackupSize = trans('backup::notifications.newest_backup_size');
        $numberOfBackups = trans('backup::notifications.number_of_backups');
        $totalStorageUsed = trans('backup::notifications.total_storage_used');
        $newestBackupDate = trans('backup::notifications.newest_backup_date');
        $oldestBackupDate = trans('backup::notifications.oldest_backup_date');

        return collect([
            $applicationName => $this->applicationName(),
            $backupNameLabel => $backupName,
            $disk => $diskName,
            $newestBackupSize => $newestBackup ? Format::humanReadableSize($newestBackup->sizeInBytes()) : $noBackupsText,
            $numberOfBackups => (string) $backupDestination->backups()->count(),
            $totalStorageUsed => Format::humanReadableSize($backupDestination->backups()->size()),
            $newestBackupDate => $newestBackup ? $newestBackup->date()->setTimezone(config('app.timezone'))->format('Y/m/d H:i:s') : $noBackupsText,
            $oldestBackupDate => $oldestBackup ? $oldestBackup->date()->setTimezone(config('app.timezone'))->format('Y/m/d H:i:s') : $noBackupsText,
        ])->filter();
    }
}
