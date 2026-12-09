<?php

use FluxErp\Actions\ActionManager;
use FluxErp\Models\Token;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use TeamNiftyGmbH\NuxbeCliManifest\Tests\Fixtures\CreateWidget;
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
    Route::post('other-mcp/tickets', fn () => null);

    expect($this->getJson('/api/cli/manifest')->json('mcp_servers'))->toBe([
        ['name' => 'nuxbe', 'path' => '/nuxbe-mcp'],
        ['name' => 'tickets', 'path' => '/nuxbe-mcp/tickets'],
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
});
