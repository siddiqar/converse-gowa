<?php

declare(strict_types=1);

namespace Siddiqar\ConverseGowa\Tests;

use Illuminate\Foundation\Application;
use Laravel\Converse\BotRegistrar;
use Laravel\Converse\ConverseServiceProvider;
use Orchestra\Testbench\TestCase as Orchestra;
use Siddiqar\ConverseGowa\ConverseGowaServiceProvider;
use Siddiqar\ConverseGowa\Tests\Fixtures\Bot\EchoDirectMessages;

abstract class TestCase extends Orchestra
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->app->make(BotRegistrar::class)
            ->bot('test', EchoDirectMessages::class)
            ->connections(['whatsapp']);
    }

    /**
     * @return array<int, class-string>
     */
    protected function getPackageProviders($app): array
    {
        return [
            ConverseServiceProvider::class,
            ConverseGowaServiceProvider::class,
        ];
    }

    /**
     * @param  Application  $app
     */
    protected function defineEnvironment($app): void
    {
        $app['config']->set('database.default', 'sqlite');
        $app['config']->set('database.connections.sqlite', [
            'driver' => 'sqlite',
            'database' => ':memory:',
            'prefix' => '',
            'foreign_key_constraints' => true,
        ]);

        $app['config']->set('cache.default', 'array');
        $app['config']->set('queue.default', 'sync');

        $app['config']->set('converse.connections.whatsapp', [
            'driver' => 'gowa',
            'base_url' => 'https://gowa.test',
            'username' => 'reken',
            'password' => 'secret',
            'device_id' => 'platform-assistant',
            'webhook_secret' => 'webhook-secret',
            'webhook_path' => 'webhooks/converse/gowa',
            'bot' => 'test',
            'timeout' => 15,
        ]);
    }

    protected function defineDatabaseMigrations(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/../vendor/laravel/converse/database/migrations');
    }
}
