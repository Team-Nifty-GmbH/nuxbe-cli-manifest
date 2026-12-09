<?php

use Composer\InstalledVersions;
use FluxErp\Actions\ActionManager;
use FluxErp\Models\Token;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Symfony\Component\HttpKernel\Exception\HttpException;
use TeamNiftyGmbH\NuxbeCliManifest\Tests\Fixtures\BrokenRulesWidget;
use TeamNiftyGmbH\NuxbeCliManifest\Tests\Fixtures\BulkWidget;
use TeamNiftyGmbH\NuxbeCliManifest\Tests\Fixtures\CreateWidget;
use TeamNiftyGmbH\NuxbeCliManifest\Tests\Fixtures\Custom\RenamedUpdateWidget;
use TeamNiftyGmbH\NuxbeCliManifest\Tests\Fixtures\Custom\UpdateWidget as CustomUpdateWidget;
use TeamNiftyGmbH\NuxbeCliManifest\Tests\Fixtures\DeleteWidget;
use TeamNiftyGmbH\NuxbeCliManifest\Tests\Fixtures\FailWidget;
use TeamNiftyGmbH\NuxbeCliManifest\Tests\Fixtures\PingWidget;
use TeamNiftyGmbH\NuxbeCliManifest\Tests\Fixtures\UpdateWidget;

beforeEach(function (): void {
    foreach ([CreateWidget::class, UpdateWidget::class, DeleteWidget::class, PingWidget::class, FailWidget::class] as $class) {
        app(ActionManager::class)->register($class::name(), $class);
    }

    $granted = ['action.widget.create', 'action.widget.update', 'action.widget.fail'];
    Gate::before(fn ($user, string $ability) => in_array($ability, $granted, true) ? true : null);

    CreateWidget::$executed = false;
    FailWidget::$throwable = null;

    // A token user skips the permission table lookup, so no database is needed
    $this->actingAs((new Token)->forceFill(['id' => 1]), 'sanctum');
});

test('manifest lists only permitted actions with schema', function (): void {
    $response = $this->getJson('/api/cli/manifest')->assertOk();

    expect($response->json('manifest_version'))->toBe(1)
        ->and($response->json('flux_version'))->toBeString()
        ->and(array_column($response->json('actions'), 'name'))
        ->toBe(['widget.create', 'widget.fail', 'widget.update'])
        ->and($response->json('actions.0'))->toBe([
            'name' => 'widget.create',
            'description' => 'create widget',
            'models' => ['Widget'],
            'permission' => 'action.widget.create',
            'class' => CreateWidget::class,
            'schema' => [
                'type' => 'object',
                'properties' => [
                    'name' => ['type' => 'string', 'maxLength' => 50],
                    'quantity' => ['type' => 'integer', 'minimum' => 1],
                ],
                'required' => ['name'],
            ],
        ])
        ->and($response->json('mcp_servers'))->toBe([]);
});

test('manifest sends an etag and answers 304 for a matching If-None-Match', function (): void {
    $response = $this->getJson('/api/cli/manifest')->assertOk();
    $hash = $response->json('hash');

    expect($response->headers->get('ETag'))->toBe('"'.$hash.'"')
        ->and($response->headers->get('Cache-Control'))->toContain('private')->toContain('no-cache');

    foreach (['"'.$hash.'"', 'W/"'.$hash.'"', '"other", "'.$hash.'"'] as $header) {
        $notModified = $this->getJson('/api/cli/manifest', ['If-None-Match' => $header])->assertNotModified();
        expect($notModified->getContent())->toBe('');
    }

    $this->getJson('/api/cli/manifest', ['If-None-Match' => '"stale"'])->assertOk();
});

test('manifest shows the bound override class and its schema', function (): void {
    app()->bind(UpdateWidget::class, CustomUpdateWidget::class);

    $action = collect($this->getJson('/api/cli/manifest')->json('actions'))->firstWhere('name', 'widget.update');

    expect($action['class'])->toBe(CustomUpdateWidget::class)
        ->and($action['schema']['required'])->toBe(['id', 'color']);
});

test('manifest lists nuxbe mcp routes', function (): void {
    Route::post('nuxbe-mcp', fn () => null);
    Route::get('nuxbe-mcp', fn () => null);
    Route::post('nuxbe-mcp/tickets', fn () => null);
    Route::post('nuxbe-mcp/a/tickets', fn () => null);
    Route::post('other-mcp/tickets', fn () => null);

    expect($this->getJson('/api/cli/manifest')->json('mcp_servers'))->toBe([
        ['name' => 'nuxbe', 'path' => '/nuxbe-mcp'],
        ['name' => 'a-tickets', 'path' => '/nuxbe-mcp/a/tickets'],
        ['name' => 'tickets', 'path' => '/nuxbe-mcp/tickets'],
    ]);
});

test('mcp names stay unique and keep nuxbe and core reserved', function (): void {
    Route::post('nuxbe-mcp', fn () => null);
    Route::post('nuxbe-mcp/a-tickets', fn () => null);
    Route::post('nuxbe-mcp/a/tickets', fn () => null);
    Route::post('nuxbe-mcp/core', fn () => null);
    Route::post('nuxbe-mcp/nuxbe', fn () => null);

    expect($this->getJson('/api/cli/manifest')->json('mcp_servers'))->toBe([
        ['name' => 'nuxbe', 'path' => '/nuxbe-mcp'],
        ['name' => 'a-tickets', 'path' => '/nuxbe-mcp/a-tickets'],
        ['name' => 'a-tickets-2', 'path' => '/nuxbe-mcp/a/tickets'],
        ['name' => 'core-2', 'path' => '/nuxbe-mcp/core'],
        ['name' => 'nuxbe-2', 'path' => '/nuxbe-mcp/nuxbe'],
    ]);
});

test('execute runs a create action with 201', function (): void {
    $this->postJson('/api/cli/actions/widget.create', ['name' => 'Sample'])
        ->assertCreated()
        ->assertExactJson(['message' => 'success', 'data' => ['id' => 1, 'name' => 'Sample']]);

    expect(CreateWidget::$executed)->toBeTrue();
});

test('execute returns null data for a bool result and keeps route and query out of the data', function (): void {
    $this->postJson('/api/cli/actions/widget.update?name=leak', ['id' => 5])
        ->assertOk()
        ->assertExactJson(['message' => 'success', 'data' => null]);
});

test('execute uses the bound override', function (): void {
    app()->bind(UpdateWidget::class, CustomUpdateWidget::class);

    $this->postJson('/api/cli/actions/widget.update', ['id' => 5])
        ->assertUnprocessable()
        ->assertJsonPath('errors.color.0', fn ($message) => is_string($message));
});

test('execute reports validation errors', function (): void {
    $this->postJson('/api/cli/actions/widget.create', ['quantity' => 0])
        ->assertUnprocessable()
        ->assertJsonPath('message', 'validation failed')
        ->assertJsonStructure(['errors' => ['name', 'quantity']]);
});

test('execute is forbidden without the permission', function (): void {
    $this->postJson('/api/cli/actions/widget.delete', [])
        ->assertForbidden()
        ->assertJsonPath('message', 'forbidden')
        ->assertJsonPath('errors', fn ($errors) => is_string($errors));
});

test('actions without a permission of their own are never offered or run', function (): void {
    Gate::before(fn () => true);

    expect(array_column($this->getJson('/api/cli/manifest')->json('actions'), 'name'))
        ->not->toContain('widget.ping');

    $this->postJson('/api/cli/actions/widget.ping', [])
        ->assertForbidden()
        ->assertJsonPath('message', 'forbidden');
});

test('execute turns an exception into a 500', function (): void {
    $this->postJson('/api/cli/actions/widget.fail', [])
        ->assertInternalServerError()
        ->assertExactJson(['message' => 'internal server error', 'errors' => 'widget unreachable']);
});

test('unknown action is a 404', function (): void {
    $this->postJson('/api/cli/actions/widget.explode', [])
        ->assertNotFound()
        ->assertExactJson(['message' => 'action not found']);

    $this->postJson('/api/cli/actions/widget.explode/validate', [])->assertNotFound();
});

test('validate checks without executing', function (): void {
    $this->postJson('/api/cli/actions/widget.create/validate', ['name' => 'Sample'])
        ->assertOk()
        ->assertExactJson(['message' => 'valid']);

    expect(CreateWidget::$executed)->toBeFalse();

    $this->postJson('/api/cli/actions/widget.create/validate', [])->assertUnprocessable();
    $this->postJson('/api/cli/actions/widget.delete/validate', [])->assertForbidden();
});

test('routes require authentication', function (): void {
    app('auth')->forgetGuards();

    $this->getJson('/api/cli/manifest')->assertUnauthorized();
    $this->postJson('/api/cli/actions/widget.create', ['name' => 'Sample'])->assertUnauthorized();
    $this->postJson('/api/cli/actions/widget.create/validate', ['name' => 'Sample'])->assertUnauthorized();

    expect(CreateWidget::$executed)->toBeFalse();
});

test('validate refuses actions without a permission of their own', function (): void {
    Gate::before(fn () => true);

    $this->postJson('/api/cli/actions/widget.ping/validate', [])
        ->assertForbidden()
        ->assertJsonPath('message', 'forbidden');
});

test('an override with another name is checked under its own permission', function (): void {
    app()->bind(UpdateWidget::class, RenamedUpdateWidget::class);

    expect(array_column($this->getJson('/api/cli/manifest')->json('actions'), 'name'))
        ->not->toContain('widget.update');

    $this->postJson('/api/cli/actions/widget.update', ['id' => 5])->assertForbidden();

    Gate::before(fn ($user, string $ability) => $ability === 'action.update_widget.renamed' ? true : null);

    $action = collect($this->getJson('/api/cli/manifest')->json('actions'))->firstWhere('name', 'widget.update');

    expect($action['permission'])->toBe('action.update_widget.renamed')
        ->and($action['class'])->toBe(RenamedUpdateWidget::class);

    $this->postJson('/api/cli/actions/widget.update', ['id' => 5])->assertOk();
});

test('a list body on an action without bulk support fails validation and runs nothing', function (): void {
    foreach (['/api/cli/actions/widget.create', '/api/cli/actions/widget.create/validate'] as $uri) {
        $this->postJson($uri, [['name' => 'First'], ['name' => 'Second']])
            ->assertUnprocessable()
            ->assertJsonPath('message', 'validation failed')
            ->assertJsonPath('errors.body.0', fn ($message) => is_string($message));
    }

    expect(CreateWidget::$executed)->toBeFalse();
});

test('a list body runs in bulk on an action with bulk support', function (): void {
    app(ActionManager::class)->register(BulkWidget::name(), BulkWidget::class);
    Gate::before(fn ($user, string $ability) => $ability === 'action.widget.bulk' ? true : null);

    $this->postJson('/api/cli/actions/widget.bulk', [['name' => 'First'], ['name' => 'Second']])
        ->assertOk()
        ->assertExactJson(['message' => 'success', 'data' => ['First', 'Second']]);
});

test('the etag differs between users with different permissions', function (): void {
    $first = $this->getJson('/api/cli/manifest')->json('hash');

    Gate::before(fn ($user, string $ability) => $user->getKey() === 2 && $ability === 'action.widget.delete' ? true : null);
    $this->actingAs((new Token)->forceFill(['id' => 2]), 'sanctum');

    $second = $this->getJson('/api/cli/manifest');

    expect(array_column($second->json('actions'), 'name'))->toContain('widget.delete')
        ->and($second->json('hash'))->not->toBe($first)
        ->and($second->headers->get('ETag'))->toBe('"'.$second->json('hash').'"');
});

test('the hash changes when installed packages change', function (): void {
    $before = $this->getJson('/api/cli/manifest')->json('hash');
    $original = InstalledVersions::getAllRawData()[0];

    try {
        $changed = $original;
        $changed['versions']['acme/extra-tools'] = ['pretty_version' => '1.0.0', 'version' => '1.0.0.0', 'reference' => 'abc', 'type' => 'library', 'install_path' => '/tmp', 'aliases' => [], 'dev_requirement' => false];
        InstalledVersions::reload($changed);

        expect($this->getJson('/api/cli/manifest')->json('hash'))->not->toBe($before);
    } finally {
        InstalledVersions::reload($original);
    }
});

test('a stale action class is skipped and reported', function (): void {
    Exceptions::fake();

    app(ActionManager::class)->all()->put('widget.ghost', [
        'name' => 'widget.ghost',
        'description' => 'ghost widget',
        'models' => [],
        'class' => 'Acme\\Actions\\GhostWidget',
    ]);

    expect(array_column($this->getJson('/api/cli/manifest')->assertOk()->json('actions'), 'name'))
        ->toBe(['widget.create', 'widget.fail', 'widget.update']);

    $this->postJson('/api/cli/actions/widget.ghost', [])->assertNotFound();
    $this->getJson('/api/cli/manifest')->assertOk();

    Exceptions::assertReported(RuntimeException::class);
    Exceptions::assertReportedCount(1);
});

test('a failing permission check is reported and denies', function (): void {
    Exceptions::fake();
    // Abilities granted in beforeEach never reach this callback, widget.delete does
    Gate::before(fn () => throw new RuntimeException('permission store down'));

    expect(array_column($this->getJson('/api/cli/manifest')->assertOk()->json('actions'), 'name'))
        ->not->toContain('widget.delete');
    $this->postJson('/api/cli/actions/widget.delete', [])->assertForbidden();

    Exceptions::assertReported(fn (RuntimeException $e) => $e->getMessage() === 'permission store down');
});

test('an action whose rules cannot be read gets an open schema and is reported', function (): void {
    Exceptions::fake();
    app(ActionManager::class)->register(BrokenRulesWidget::name(), BrokenRulesWidget::class);
    Gate::before(fn ($user, string $ability) => $ability === 'action.'.BrokenRulesWidget::name() ? true : null);

    $action = collect($this->getJson('/api/cli/manifest')->json('actions'))->firstWhere('name', BrokenRulesWidget::name());

    expect($action['schema'])->toBe(['type' => 'object']);
    Exceptions::assertReported(fn (RuntimeException $e) => $e->getMessage() === 'rules unavailable');
});

test('an authorization exception is a 403', function (): void {
    FailWidget::$throwable = new AuthorizationException('not your widget');

    $this->postJson('/api/cli/actions/widget.fail', [])
        ->assertForbidden()
        ->assertExactJson(['message' => 'forbidden', 'errors' => 'not your widget']);
});

test('http exceptions keep their status', function (): void {
    FailWidget::$throwable = new HttpException(409, 'widget busy');

    $this->postJson('/api/cli/actions/widget.fail', [])
        ->assertConflict()
        ->assertJsonPath('message', 'widget busy');
});

test('a missing model is a 404', function (): void {
    FailWidget::$throwable = new ModelNotFoundException;

    $this->postJson('/api/cli/actions/widget.fail', [])
        ->assertNotFound()
        ->assertExactJson(['message' => 'not found']);
});

test('errors are reported and answered as json 500', function (): void {
    Exceptions::fake();
    FailWidget::$throwable = new TypeError('wrong widget type');

    $this->postJson('/api/cli/actions/widget.fail', [])
        ->assertInternalServerError()
        ->assertExactJson(['message' => 'internal server error', 'errors' => 'wrong widget type']);

    Exceptions::assertReported(TypeError::class);
});
