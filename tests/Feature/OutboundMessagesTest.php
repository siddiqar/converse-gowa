<?php

declare(strict_types=1);

use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Http;
use Laravel\Converse\Attachment;
use Laravel\Converse\Cards\Actions;
use Laravel\Converse\Cards\Button;
use Laravel\Converse\Cards\Card;
use Laravel\Converse\Cards\Field;
use Laravel\Converse\Cards\Fields;
use Laravel\Converse\Exceptions\DriverException;
use Laravel\Converse\Facades\Converse;
use Laravel\Converse\Markdown;
use Laravel\Converse\Thread;

function gowaThread(): Thread
{
    return new Thread('whatsapp', '0812-3456-7890', directMessage: true);
}

it('sends a text message through the gowa rest api', function (): void {
    Http::fake([
        'gowa.test/send/message' => Http::response([
            'code' => 'SUCCESS',
            'results' => ['message_id' => 'wamid.sent'],
        ]),
    ]);

    $sent = gowaDriver()->sendMessage(gowaThread(), 'halo');

    expect($sent->id())->toBe('wamid.sent');

    Http::assertSent(fn (ClientRequest $request): bool => $request->url() === 'https://gowa.test/send/message'
        && $request['phone'] === '6281234567890@s.whatsapp.net'
        && $request['message'] === 'halo'
        && $request->hasHeader('X-Device-Id', 'platform-assistant'));
});

it('sends markdown content as plain text', function (): void {
    Http::fake([
        'gowa.test/send/message' => Http::response([
            'code' => 'SUCCESS',
            'results' => ['message_id' => 'wamid.markdown'],
        ]),
    ]);

    gowaDriver()->sendMessage(gowaThread(), Markdown::make('*halo*'));

    Http::assertSent(fn (ClientRequest $request): bool => $request['message'] === '*halo*');
});

it('renders portable cards as readable chat text', function (): void {
    Http::fake([
        'gowa.test/send/message' => Http::response([
            'code' => 'SUCCESS',
            'results' => ['message_id' => 'wamid.card'],
        ]),
    ]);

    $card = Card::make('Approval required')
        ->withChildren(
            Fields::make(Field::make('Tool', 'delete_order')),
            Actions::make(
                Button::make('converse-approve-tools')->withLabel('Approve'),
                Button::make('converse-reject-tools')->withLabel('Reject'),
            ),
        );

    gowaDriver()->sendMessage(gowaThread(), $card);

    Http::assertSent(function (ClientRequest $request): bool {
        $message = (string) $request['message'];

        return str_contains($message, 'Approval required')
            && str_contains($message, 'Tool: delete_order')
            && str_contains($message, 'Approve / Reject');
    });
});

it('sends an image attachment through gowa', function (): void {
    Http::fake([
        'gowa.test/send/image' => Http::response([
            'code' => 'SUCCESS',
            'results' => ['message_id' => 'wamid.image-out'],
        ]),
    ]);

    $attachment = Attachment::fromContents('image-bytes', 'bukti.jpg', 'image/jpeg');

    $sent = gowaDriver()->sendAttachment(gowaThread(), $attachment, 'Bukti transfer');

    expect($sent->id())->toBe('wamid.image-out');

    Http::assertSent(fn (ClientRequest $request): bool => $request->url() === 'https://gowa.test/send/image'
        && $request->hasHeader('X-Device-Id', 'platform-assistant')
        && str_contains($request->body(), 'Bukti transfer'));
});

it('sends a document attachment through the file endpoint', function (): void {
    Http::fake([
        'gowa.test/send/file' => Http::response([
            'code' => 'SUCCESS',
            'results' => ['message_id' => 'wamid.document-out'],
        ]),
    ]);

    $attachment = Attachment::fromContents('pdf-bytes', 'invoice.pdf', 'application/pdf');

    $sent = gowaDriver()->sendAttachment(gowaThread(), $attachment);

    expect($sent->id())->toBe('wamid.document-out');

    Http::assertSent(fn (ClientRequest $request): bool => $request->url() === 'https://gowa.test/send/file');
});

it('opens a direct message thread with a normalized recipient', function (): void {
    $thread = gowaDriver()->openDirectMessage('0812-3456-7890');

    expect($thread->connection())->toBe('whatsapp')
        ->and($thread->channel()->id())->toBe('6281234567890')
        ->and($thread->isDirectMessage())->toBeTrue();

    $converseThread = Converse::directMessage('whatsapp', '+62 812 3456 7890');

    expect($converseThread->channel()->id())->toBe('6281234567890')
        ->and($converseThread->isDirectMessage())->toBeTrue();
});

it('surfaces gowa refusals as driver exceptions', function (): void {
    Http::fake([
        'gowa.test/send/message' => Http::response([
            'code' => 'DEVICE_NOT_FOUND',
            'message' => 'device not found',
        ], 500),
    ]);

    expect(fn () => gowaDriver()->sendMessage(gowaThread(), 'halo'))
        ->toThrow(DriverException::class);
});
