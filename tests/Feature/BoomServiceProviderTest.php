<?php

use Boom\Laravel\BoomServiceProvider;
use Illuminate\Config\Repository;
use Illuminate\Contracts\Foundation\Application;

/*
 * The provider runs inside the user's Laravel app. Here it runs in this app's
 * container with a config that has no `boom` key yet, like a project's, and a
 * trusted proxy the project already configured.
 */

beforeEach(function () {
    $this->app->instance('config', new Repository(['trustedproxy' => ['proxies' => '10.0.0.1']]));
});

afterEach(function () {
    putenv('BOOM_NAME');
});

function bootBoomProvider(Application $app, string $environment, ?string $boomName): void
{
    $app['env'] = $environment;
    putenv($boomName === null ? 'BOOM_NAME' : "BOOM_NAME={$boomName}");

    $provider = new BoomServiceProvider($app);
    $provider->register();
    $provider->boot();
}

it('trusts every proxy inside a boom in the local environment', function () {
    bootBoomProvider($this->app, 'local', 'web');

    expect(config('boom.name'))->toBe('web')
        ->and(config('trustedproxy.proxies'))->toBe('*');
});

it('leaves trusted proxies untouched when BOOM_NAME is not set', function (?string $boomName) {
    bootBoomProvider($this->app, 'local', $boomName);

    expect(config('trustedproxy.proxies'))->toBe('10.0.0.1');
})->with(['unset' => null, 'empty' => '']);

it('leaves trusted proxies untouched outside the local environment, even with BOOM_NAME set', function (string $environment) {
    bootBoomProvider($this->app, $environment, 'web');

    expect(config('boom.name'))->toBe('web')
        ->and(config('trustedproxy.proxies'))->toBe('10.0.0.1');
})->with(['production', 'staging', 'testing']);

it('is registered for package discovery in composer.json', function () {
    $composer = json_decode((string) file_get_contents(dirname(__DIR__, 2).'/composer.json'), true, flags: JSON_THROW_ON_ERROR);

    expect($composer['extra']['laravel']['providers'])->toBe([BoomServiceProvider::class]);
});
