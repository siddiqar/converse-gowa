<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Laravel\Converse\ConverseManager;
use Siddiqar\ConverseGowa\ConverseGowaServiceProvider;
use Siddiqar\ConverseGowa\GowaDriver;

it('boots the package service provider', function (): void {
    expect(app()->getProvider(ConverseGowaServiceProvider::class))->not->toBeNull();
});

it('resolves the whatsapp connection through the gowa driver', function (): void {
    $driver = app(ConverseManager::class)->instance('whatsapp');

    expect($driver)->toBeInstanceOf(GowaDriver::class)
        ->and($driver->connection())->toBe('whatsapp')
        ->and($driver->platform())->toBe('gowa');
});

it('registers the built-in converse webhook route for gowa', function (): void {
    expect(Route::has('converse.webhook'))->toBeTrue();

    $route = Route::getRoutes()->getByName('converse.webhook');

    expect($route)->not->toBeNull()
        ->and($route->uri())->toBe('converse/{bot}/{connection}');
});
