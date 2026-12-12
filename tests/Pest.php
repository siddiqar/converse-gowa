<?php

declare(strict_types=1);

use Illuminate\Testing\TestResponse;
use Laravel\Converse\ConverseManager;
use Siddiqar\ConverseGowa\GowaDriver;
use Siddiqar\ConverseGowa\Tests\TestCase;

uses(TestCase::class)->in(__DIR__);

/**
 * @return array<string, mixed>
 */
function gowaFixture(string $name): array
{
    $path = __DIR__.'/Fixtures/gowa/'.$name.'.json';

    /** @var array<string, mixed> $payload */
    $payload = json_decode((string) file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);

    return $payload;
}

function gowaDriver(): GowaDriver
{
    $driver = app(ConverseManager::class)->instance('whatsapp');

    expect($driver)->toBeInstanceOf(GowaDriver::class);

    return $driver;
}

/**
 * @param  array<string, mixed>  $payload
 * @return array<int, mixed>
 */
function gowaEvents(array $payload): array
{
    return iterator_to_array(gowaDriver()->events($payload), false);
}

/**
 * @param  array<string, mixed>  $payload
 */
function postGowaWebhook(array $payload, ?string $signature = null): TestResponse
{
    $body = json_encode($payload, JSON_THROW_ON_ERROR);
    $signature ??= 'sha256='.hash_hmac('sha256', $body, 'webhook-secret');

    return test()->call('POST', '/converse/test/whatsapp', [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_ACCEPT' => 'application/json',
        'HTTP_X_HUB_SIGNATURE_256' => $signature,
    ], $body);
}
