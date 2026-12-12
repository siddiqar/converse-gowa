<?php

declare(strict_types=1);

namespace Siddiqar\ConverseGowa;

use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\ServiceProvider;
use Laravel\Converse\Facades\Converse;

class ConverseGowaServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        Converse::extend('gowa', static fn (Application $app, array $config): GowaDriver => new GowaDriver($config));
    }
}
