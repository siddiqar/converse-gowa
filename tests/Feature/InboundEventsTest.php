<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Laravel\Converse\BotEvents\Command;
use Laravel\Converse\BotEvents\Message;
use Laravel\Converse\Enums\AttachmentType;
use Laravel\Converse\Exceptions\AttachmentTooLargeException;

it('normalizes a direct text message into a converse event', function (): void {
    $events = gowaEvents(gowaFixture('text'));

    expect($events)->toHaveCount(1)
        ->and($events[0])->toBeInstanceOf(Message::class);

    /** @var Message $message */
    $message = $events[0];

    expect($message->thread()->connection())->toBe('whatsapp')
        ->and($message->thread()->channel()->id())->toBe('6281234567890')
        ->and($message->thread()->isDirectMessage())->toBeTrue()
        ->and($message->text())->toBe('halo')
        ->and($message->user()->id())->toBe('6281234567890')
        ->and($message->user()->name())->toBe('Sari Staf')
        ->and($message->isDirectMessage())->toBeTrue()
        ->and($message->id())->toBe('wamid.text')
        ->and($message->eventId())->toBe('platform-assistant/message:wamid.text')
        ->and($message->sentAt()->equalTo(CarbonImmutable::createFromTimestamp(1765000000, 'UTC')))->toBeTrue();
});

it('normalizes an image into a message with an image attachment', function (): void {
    $events = gowaEvents(gowaFixture('image'));

    expect($events)->toHaveCount(1);

    /** @var Message $message */
    $message = $events[0];
    $attachment = $message->attachments()->sole();

    expect($message->text())->toBe('Bukti transfer')
        ->and($message->hasAttachments())->toBeTrue()
        ->and($attachment->type())->toBe(AttachmentType::Image)
        ->and($attachment->mimeType())->toBe('image/jpeg')
        ->and($attachment->name())->toBe('bukti-transfer.jpg')
        ->and($attachment->size())->toBe(12345)
        ->and($attachment->id())->toBe('6281234567890:wamid.image');
});

it('normalizes a document into a message with a document attachment', function (): void {
    $events = gowaEvents(gowaFixture('document'));

    /** @var Message $message */
    $message = $events[0];
    $attachment = $message->attachments()->sole();

    expect($attachment->type())->toBe(AttachmentType::Document)
        ->and($attachment->mimeType())->toBe('application/pdf')
        ->and($attachment->name())->toBe('invoice-sewa.pdf')
        ->and($attachment->size())->toBe(54321);
});

it('normalizes a location into a maps link the assistant can read', function (): void {
    $events = gowaEvents(gowaFixture('location'));

    /** @var Message $message */
    $message = $events[0];

    expect($message->text())
        ->toContain('Location: -6.2, 106.816666')
        ->toContain('https://www.google.com/maps/search/?api=1&query=-6.2,106.816666');
});

it('normalizes a quoted reply into a converse message', function (): void {
    $events = gowaEvents(gowaFixture('reply'));

    /** @var Message $message */
    $message = $events[0];

    expect($message->text())->toBe('iya, setuju');
});

it('normalizes voice notes and videos as media attachments', function (): void {
    /** @var Message $audio */
    $audio = gowaEvents(gowaFixture('audio'))[0];

    expect($audio->attachments()->sole()->type())->toBe(AttachmentType::Audio)
        ->and($audio->attachments()->sole()->mimeType())->toBe('audio/ogg');

    /** @var Message $video */
    $video = gowaEvents(gowaFixture('video'))[0];

    expect($video->attachments()->sole()->type())->toBe(AttachmentType::Video)
        ->and($video->attachments()->sole()->mimeType())->toBe('video/mp4');
});

it('ignores acknowledgements, status broadcasts, echoes, groups, and lid-only senders', function (string $fixture): void {
    expect(gowaEvents(gowaFixture($fixture)))->toBe([]);
})->with(['ack', 'status', 'echo', 'group', 'lid']);

it('verifies the gowa hmac signature', function (): void {
    $body = json_encode(gowaFixture('text'), JSON_THROW_ON_ERROR);
    $signature = 'sha256='.hash_hmac('sha256', $body, 'webhook-secret');

    $valid = Request::create('/webhooks/converse/gowa', 'POST', server: [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_X_HUB_SIGNATURE_256' => $signature,
    ], content: $body);

    $invalid = Request::create('/webhooks/converse/gowa', 'POST', server: [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_X_HUB_SIGNATURE_256' => 'sha256=not-the-signature',
    ], content: $body);

    $missing = Request::create('/webhooks/converse/gowa', 'POST', server: [
        'CONTENT_TYPE' => 'application/json',
    ], content: $body);

    expect(gowaDriver()->verify($valid))->toBeTrue()
        ->and(gowaDriver()->verify($invalid))->toBeFalse()
        ->and(gowaDriver()->verify($missing))->toBeFalse();
});

it('downloads an inbound attachment through gowa', function (): void {
    Http::fake([
        'gowa.test/message/wamid.image/download*' => Http::response([
            'code' => 'SUCCESS',
            'results' => [
                'file_path' => 'https://gowa.test/statics/media/bukti-transfer.jpg',
                'file_size' => 5,
            ],
        ]),
        'gowa.test/statics/media/bukti-transfer.jpg' => Http::response('hello'),
    ]);

    /** @var Message $message */
    $message = gowaEvents(gowaFixture('image'))[0];

    expect(gowaDriver()->downloadAttachment($message->attachments()->sole(), 1024, 5))->toBe('hello');
});

it('refuses an inbound attachment larger than the configured limit', function (): void {
    Http::fake([
        'gowa.test/message/wamid.image/download*' => Http::response([
            'code' => 'SUCCESS',
            'results' => [
                'file_path' => 'https://gowa.test/statics/media/bukti-transfer.jpg',
                'file_size' => 2048,
            ],
        ]),
    ]);

    /** @var Message $message */
    $message = gowaEvents(gowaFixture('image'))[0];

    expect(fn (): string => gowaDriver()->downloadAttachment($message->attachments()->sole(), 1024, 5))
        ->toThrow(AttachmentTooLargeException::class);
});

it('normalizes a leading slash command into a converse command event', function (): void {
    $payload = gowaFixture('text');
    $payload['payload']['body'] = '/armada tersedia';

    $events = gowaEvents($payload);

    expect($events)->toHaveCount(1)
        ->and($events[0])->toBeInstanceOf(Command::class);

    /** @var Command $command */
    $command = $events[0];

    expect($command->name())->toBe('armada')
        ->and($command->text())->toBe('tersedia')
        ->and($command->isDirectMessage())->toBeTrue();
});

it('keeps plain slash or media messages as message events rather than commands', function (): void {
    $slashOnly = gowaFixture('text');
    $slashOnly['payload']['body'] = '/';

    expect(gowaEvents($slashOnly)[0])->toBeInstanceOf(Message::class);

    $imageWithCommandCaption = gowaFixture('image');
    $imageWithCommandCaption['payload']['caption'] = '/hariini';

    expect(gowaEvents($imageWithCommandCaption)[0])->toBeInstanceOf(Message::class);
});
