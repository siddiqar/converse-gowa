<?php

declare(strict_types=1);

use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Http;
use Siddiqar\ConverseGowa\Support\PhoneNumber;

it('echoes an inbound direct text message back through gowa', function (): void {
    Http::fake([
        'gowa.test/send/message' => Http::response([
            'code' => 'SUCCESS',
            'results' => ['message_id' => 'wamid.echo'],
        ]),
    ]);

    $response = postGowaWebhook(gowaFixture('text'));

    $response->assertNoContent();

    Http::assertSent(fn (ClientRequest $request): bool => $request->url() === 'https://gowa.test/send/message'
        && $request['phone'] === '6281234567890@s.whatsapp.net'
        && $request['message'] === 'halo');

    $this->assertDatabaseHas('converse_messages', [
        'role' => 'user',
        'text' => 'halo',
    ]);

    $this->assertDatabaseHas('converse_messages', [
        'role' => 'bot',
        'text' => 'halo',
    ]);
});

it('rejects a webhook without a signature', function (): void {
    Http::fake();

    postGowaWebhook(gowaFixture('text'), '')
        ->assertNotFound();

    Http::assertNothingSent();
});

it('rejects a webhook with an invalid signature', function (): void {
    Http::fake();

    postGowaWebhook(gowaFixture('text'), 'sha256=not-the-signature')
        ->assertNotFound();

    Http::assertNothingSent();
});

it('accepts but ignores acknowledgements, status broadcasts, echoes, groups, and lid-only senders', function (string $fixture): void {
    Http::fake();

    postGowaWebhook(gowaFixture($fixture))
        ->assertNoContent();

    Http::assertNothingSent();
})->with(['ack', 'status', 'echo', 'group', 'lid']);

it('rejects a payload that is not valid json', function (): void {
    $body = '{"event": "message",';
    $signature = 'sha256='.hash_hmac('sha256', $body, 'webhook-secret');

    $this->call('POST', '/converse/test/whatsapp', [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_ACCEPT' => 'application/json',
        'HTTP_X_HUB_SIGNATURE_256' => $signature,
    ], $body)->assertNotFound();
});

it('rejects empty local-part phone numbers and mismatched webhook device ids', function (): void {
    expect(PhoneNumber::normalize('@12345'))->toBeNull()
        ->and(PhoneNumber::normalize(':12345'))->toBeNull();

    config()->set('converse.connections.whatsapp.device_id', 'expected-device');

    Http::fake();

    $payload = array_merge(gowaFixture('text'), ['device_id' => 'other-device']);

    postGowaWebhook($payload)->assertNotFound();
    Http::assertNothingSent();
});
