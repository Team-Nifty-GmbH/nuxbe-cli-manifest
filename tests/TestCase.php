<?php

namespace TeamNiftyGmbH\NuxbeCliManifest\Tests;

use FluxErp\Actions\ActionManager;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Orchestra\Testbench\TestCase as BaseTestCase;
use TeamNiftyGmbH\NuxbeCliManifest\NuxbeCliManifestServiceProvider;
use TeamNiftyGmbH\NuxbeCliManifest\Tests\Fixtures\PassThrough;

/**
 * Boots only this package on top of a bare Laravel app. Flux ERP itself is autoloaded but its
 * providers are not booted (they need MySQL), so the pieces the routes depend on are stubbed here.
 */
abstract class TestCase extends BaseTestCase
{
    protected function getPackageProviders($app): array
    {
        return [NuxbeCliManifestServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        $app['config']->set('auth.guards.sanctum', ['driver' => 'session', 'provider' => 'users']);
        $app['config']->set('auth.guards.token', ['driver' => 'session', 'provider' => 'users']);
        $app['config']->set('cache.default', 'array');

        $app->singleton(ActionManager::class);

        $app['router']->aliasMiddleware('ability', PassThrough::class);
        $app['router']->aliasMiddleware('localization', PassThrough::class);

        RateLimiter::for('api', fn (Request $request) => Limit::none());
    }
}
