<?php

namespace TeamNiftyGmbH\NuxbeCliManifest;

use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use TeamNiftyGmbH\NuxbeCliManifest\Http\CliController;

class NuxbeCliManifestServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        // Same auth stack as the Flux API, without the route permission check: each action checks its own
        Route::prefix('api/cli')
            ->middleware(['throttle:api', 'auth:sanctum,token', 'ability:user,interface', 'localization'])
            ->name('nuxbe-cli.')
            ->group(function (): void {
                Route::get('manifest', [CliController::class, 'manifest'])->name('manifest');
                Route::post('actions/{name}/validate', [CliController::class, 'validate'])->name('actions.validate');
                Route::post('actions/{name}', [CliController::class, 'execute'])->name('actions.execute');
            });
    }
}
