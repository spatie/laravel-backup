<?php

use Carbon\Carbon;
use Illuminate\Notifications\ChannelManager;
use Illuminate\Notifications\Notification as LaravelNotification;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Spatie\Backup\BackupDestination\BackupDestinationFactory;
use Spatie\Backup\Config\Config;
use Spatie\Backup\Config\NotificationMailConfig;
use Spatie\Backup\Events\BackupHasFailed;
use Spatie\Backup\Events\BackupWasSuccessful;
use Spatie\Backup\Events\CleanupHasFailed;
use Spatie\Backup\Events\UnhealthyBackupWasFound;
use Spatie\Backup\Exceptions\InvalidConfig;
use Spatie\Backup\Notifications\Notifiable;
use Spatie\Backup\Notifications\Notifications\BackupHasFailedNotification;
use Spatie\Backup\Notifications\Notifications\BackupWasSuccessfulNotification;
use Spatie\Backup\Notifications\Notifications\CleanupHasFailedNotification;
use Spatie\Backup\Notifications\Notifications\CleanupWasSuccessfulNotification;
use Spatie\Backup\Notifications\Notifications\HealthyBackupWasFoundNotification;
use Spatie\Backup\Notifications\Notifications\UnhealthyBackupWasFoundNotification;
use Spatie\Backup\Tasks\Monitor\HealthChecks\MaximumAgeInDays;
use Spatie\Backup\Tests\TestSupport\Notifications\BackupHasFailedNotification as CustomBackupHasFailedNotification;

beforeEach(function () {
    Notification::fake();
});

it('will send a notification by default when a backup has failed', function () {
    fireBackupHasFailedEvent();

    Notification::assertSentTo(new Notifiable, BackupHasFailedNotification::class);
});

it('shows afternoon backup times in unhealthy backup notifications', function () {
    $this->travelTo(Carbon::create(2026, 11, 18, 15, 0, 0));

    config()->set('backup.monitor_backups.0.health_checks', [MaximumAgeInDays::class => 1]);

    $this->createFileOnDisk('local', 'mysite/2026-11-16-14-30-00.zip', Carbon::create(2026, 11, 16, 14, 30, 0));

    $this->artisan('backup:monitor')->assertExitCode(1);

    Notification::assertSentTo(new Notifiable, UnhealthyBackupWasFoundNotification::class, function ($notification) {
        $failureMessage = 'The latest backup made on 2026/11/16 14:30:00 is considered too old.';

        expect((string) $notification->toMail()->render())->toContain($failureMessage);
        expect($notification->toDiscord()->toArray()['embeds'][0]['title'])->toContain($failureMessage);
        expect($notification->toWebhook()['failures'][0]['message'])->toBe($failureMessage);

        return true;
    });
});

it('will send a notification via the configured notification channels', function (array $expectedChannels) {
    config()->set('backup.notifications.notifications.'.BackupHasFailedNotification::class, $expectedChannels);

    fireBackupHasFailedEvent();

    Notification::assertSentTo(new Notifiable, BackupHasFailedNotification::class, function ($notification, $usedChannels) use ($expectedChannels) {
        return $expectedChannels == $usedChannels;
    });
})->with([
    [['mail']],
    [['mail', 'slack']],
    [['mail', 'slack', 'discord']],
]);

it('it will send backup failed notification once', function () {
    config()->set('backup.backup.source.files.include', []);
    config()->set('backup.backup.source.databases', []);

    $this->artisan('backup:run');

    Notification::assertSentTimes(BackupHasFailedNotification::class, 1);
});

it('it will send backup failed notification once with retries', function () {
    config()->set('backup.backup.destination.disks', ['non-existing-disk']);
    config()->set('backup.backup.source.files.include', []);
    config()->set('backup.backup.source.databases', []);

    $this->artisan('backup:run', ['--only-files' => true, '--tries' => 5]);

    Notification::assertSentTimes(BackupHasFailedNotification::class, 1);
});

it('will send a custom notification class when configured', function () {
    $notifications = config('backup.notifications.notifications');

    unset($notifications[BackupHasFailedNotification::class]);
    $notifications[CustomBackupHasFailedNotification::class] = ['mail'];

    config()->set('backup.notifications.notifications', $notifications);

    Config::rebind();

    fireBackupHasFailedEvent();

    Notification::assertSentTo(new Notifiable, CustomBackupHasFailedNotification::class);
    Notification::assertNotSentTo(new Notifiable, BackupHasFailedNotification::class);
});

it('will back up and clean every disk when success notifications are removed from the config', function () {
    $this->setNow(2026, 12, 23, 10);

    $notifications = config('backup.notifications.notifications');

    unset($notifications[BackupWasSuccessfulNotification::class]);
    unset($notifications[CleanupWasSuccessfulNotification::class]);
    unset($notifications[HealthyBackupWasFoundNotification::class]);

    config()->set('backup.notifications.notifications', $notifications);
    config()->set('backup.backup.source.files.include', [$this->getStubDirectory()]);
    config()->set('backup.backup.source.databases', []);
    config()->set('backup.backup.destination.disks', ['local', 'secondLocal']);

    Config::rebind();

    $this->artisan('backup:run', ['--only-files' => true])->assertExitCode(0);

    foreach (['local', 'secondLocal'] as $disk) {
        Storage::disk($disk)->assertExists('mysite/2026-12-23-10-00-00.zip');

        $this->createFileOnDisk($disk, 'mysite/expired.zip', now()->subYears(10));
    }

    $this->artisan('backup:clean')->assertExitCode(0);

    foreach (['local', 'secondLocal'] as $disk) {
        Storage::disk($disk)->assertExists('mysite/2026-12-23-10-00-00.zip');
        Storage::disk($disk)->assertMissing('mysite/expired.zip');
    }

    $this->artisan('backup:monitor')->assertExitCode(0);

    Notification::assertNothingSent();
});

it('requires an explicit empty channel list to disable failure notifications', function (string $notificationClass, object $event, bool $misspelled) {
    $notifications = config('backup.notifications.notifications');

    unset($notifications[$notificationClass]);

    if ($misspelled) {
        $notifications[$notificationClass.'Typo'] = ['mail'];
    }

    config()->set('backup.notifications.notifications', $notifications);

    Config::rebind();

    expect(fn () => event($event))->toThrow(ErrorException::class, 'Undefined array key "'.$notificationClass.'"');

    $notifications[$notificationClass] = [];

    config()->set('backup.notifications.notifications', $notifications);

    Config::rebind();

    event($event);

    Notification::assertNothingSent();
})->with([
    'backup failure' => [BackupHasFailedNotification::class, new BackupHasFailed(new Exception('Backup failed'))],
    'cleanup failure' => [CleanupHasFailedNotification::class, new CleanupHasFailed(new Exception('Cleanup failed'))],
    'unhealthy backup' => [UnhealthyBackupWasFoundNotification::class, new UnhealthyBackupWasFound('local', 'mysite', new Collection)],
])->with([false, true]);

it('finishes every disk when a success notification cannot be delivered', function (string $command, string $notificationClass) {
    $this->setNow(2026, 12, 23, 10);

    config()->set('backup.backup.source.files.include', [$this->getStubDirectory()]);
    config()->set('backup.backup.source.databases', []);
    config()->set('backup.backup.destination.disks', ['local', 'secondLocal']);
    config()->set('backup.notifications.notifications.'.$notificationClass, ['failing']);

    foreach (['local', 'secondLocal'] as $disk) {
        $this->createFileOnDisk($disk, 'mysite/newest.zip', now());
        $this->createFileOnDisk($disk, 'mysite/expired.zip', now()->subYears(10));
    }

    Notification::swap(new ChannelManager(app()));
    Notification::extend('failing', fn () => new class
    {
        public function send(object $notifiable, LaravelNotification $notification): void
        {
            throw new RuntimeException('Notification transport is unavailable');
        }
    });

    Exceptions::fake();

    $exitCode = Artisan::call($command);

    foreach (['local', 'secondLocal'] as $disk) {
        if ($command === 'backup:run') {
            Storage::disk($disk)->assertExists('mysite/2026-12-23-10-00-00.zip');

            continue;
        }

        Storage::disk($disk)->assertExists('mysite/newest.zip');
        Storage::disk($disk)->assertMissing('mysite/expired.zip');
    }

    expect($exitCode)->toBe(0);

    expect(Artisan::output())->toContain('Could not send '.$notificationClass.': Notification transport is unavailable');

    Exceptions::assertReported(fn (RuntimeException $exception) => $exception->getMessage() === 'Notification transport is unavailable');
})->with([
    ['backup:run', BackupWasSuccessfulNotification::class],
    ['backup:clean', CleanupWasSuccessfulNotification::class],
]);

it('does not hide failures to send failure alerts', function (object $event) {
    $notifiable = Mockery::mock(Notifiable::class);
    $notifiable->shouldReceive('notify')->andThrow(new RuntimeException('Connection could not be established'));

    app()->instance(Notifiable::class, $notifiable);

    expect(fn () => event($event))->toThrow(RuntimeException::class, 'Connection could not be established');
})->with([
    [new BackupHasFailed(new Exception('Backup failed'))],
    [new CleanupHasFailed(new Exception('Cleanup failed'))],
    [new UnhealthyBackupWasFound('local', 'mysite', new Collection)],
]);

it('does not hide programming errors in success notifications', function (Throwable $exception) {
    $notifiable = Mockery::mock(Notifiable::class);
    $notifiable->shouldReceive('notify')->andThrow($exception);

    app()->instance(Notifiable::class, $notifiable);

    expect(fn () => event(new BackupWasSuccessful('local', 'mysite')))->toThrow($exception::class, 'Invalid notification');
})->with([
    [new TypeError('Invalid notification')],
    [new ErrorException('Invalid notification')],
]);

it('will accept a single email address', function () {
    $data = [
        'to' => 'single@example.com',
        'from' => [
            'address' => 'from@example.com',
            'name' => 'Backup',
        ],
    ];

    $config = NotificationMailConfig::fromArray($data);

    expect($config->to)->toBe('single@example.com');
});

it('will accept multiple email addresses', function () {
    $data = [
        'to' => ['first@example.com', 'second@example.com'],
        'from' => [
            'address' => 'from@example.com',
            'name' => 'Backup',
        ],
    ];

    $config = NotificationMailConfig::fromArray($data);

    expect($config->to)->toBe(['first@example.com', 'second@example.com']);
});

it('will throw an exception for invalid email', function () {
    $data = [
        'to' => 'invalid-email',
        'from' => [
            'address' => 'from@example.com',
            'name' => 'Backup',
        ],
    ];

    expect(fn () => NotificationMailConfig::fromArray($data))->toThrow(InvalidConfig::class);
});

it('will throw an exception for invalid email in array', function () {
    $data = [
        'to' => ['valid@example.com', 'invalid-email'],
        'from' => [
            'address' => 'from@example.com',
            'name' => 'Backup',
        ],
    ];

    expect(fn () => NotificationMailConfig::fromArray($data))->toThrow(InvalidConfig::class);
});

function fireBackupHasFailedEvent(): void
{
    $exception = new Exception('Dummy exception');

    $config = Config::fromArray(config('backup'));

    $backupDestination = BackupDestinationFactory::createFromArray($config)->first();

    event(new BackupHasFailed($exception, $backupDestination->diskName(), $backupDestination->backupName()));
}
