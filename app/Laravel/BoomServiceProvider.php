<?php

namespace Boom\Laravel;

use Illuminate\Support\ServiceProvider;

/**
 * Loaded into the user's Laravel app through package discovery. Inside a boom,
 * OrbStack terminates HTTPS and forwards plain HTTP, so the app must trust that
 * proxy or it builds http:// URLs that the browser blocks as mixed content.
 *
 * It also offers the agent skill for publishing, for projects without Laravel Boost.
 */
class BoomServiceProvider extends ServiceProvider
{
    /** `php artisan vendor:publish --tag=boom-skill --force` */
    public const SKILL_TAG = 'boom-skill';

    public const SKILL_TARGET = '.claude/skills/boom-environments/SKILL.md';

    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../../config/boom.php', 'boom');
    }

    /**
     * TrustProxies reads `trustedproxy.proxies` per request, after every provider
     * has booted. Only a boom (BOOM_NAME set) in the local environment is changed.
     */
    public function boot(): void
    {
        $config = $this->app->make('config');

        if ($this->app->environment('local') && filled($config->get('boom.name'))) {
            $config->set('trustedproxy.proxies', '*');
        }

        if ($this->app->runningInConsole()) {
            $this->publishes([
                __DIR__.'/../../resources/boost/skills/boom-environments/SKILL.md' => $this->app->basePath(self::SKILL_TARGET),
            ], self::SKILL_TAG);
        }
    }
}
