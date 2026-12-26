<?php

use Illuminate\Notifications\Messages\SlackMessage;
use Illuminate\Support\Facades\Event;
use Spatie\Backup\Events\CleanupHasFailed;
use Spatie\Backup\Notifications\Notifications\CleanupHasFailedNotification;

it('will fire an event when a cleanup has failed', function () {
    Event::fake();

    config()->set('backup.backup.destination.disks', ['non-existing-disk']);

    $this->artisan('backup:clean');

    Event::assertDispatched(CleanupHasFailed::class);
});

it('uses a translated title for the exception trace in the slack message', function () {
    $event = new CleanupHasFailed(new Exception('dummy exception message'));

    $slackMessage = (new CleanupHasFailedNotification($event))->toSlack();

    expect($slackMessage->attachments[1]->title)->toBe('Exception trace');
})->skip(! class_exists(SlackMessage::class), 'Requires laravel/slack-notification-channel');
