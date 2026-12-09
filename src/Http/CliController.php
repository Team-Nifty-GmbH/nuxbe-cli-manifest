<?php

namespace TeamNiftyGmbH\NuxbeCliManifest\Http;

use Composer\InstalledVersions;
use FluxErp\Actions\ActionManager;
use FluxErp\Actions\FluxAction;
use FluxErp\Contracts\SupportsBulkExecution;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Spatie\Permission\Exceptions\UnauthorizedException;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use TeamNiftyGmbH\NuxbeCliManifest\RulesToJsonSchema;
use Throwable;

class CliController
{
    public const int MANIFEST_VERSION = 1;

    public function manifest(Request $request): JsonResponse
    {
        $fluxVersion = InstalledVersions::isInstalled('team-nifty-gmbh/flux-erp')
            ? InstalledVersions::getPrettyVersion('team-nifty-gmbh/flux-erp')
            : null;

        // Actions without a permission of their own are never offered, so they are not even instantiated
        $classes = app(ActionManager::class)->all()
            ->map(fn (array $action) => $this->resolveClass($action['class']))
            ->filter(fn (?string $class) => $class && $class::hasPermission())
            ->sortKeys();

        // Installed packages change rules and MCP tools without changing any action class
        $packages = hash('sha256', json_encode(InstalledVersions::getAllRawData()));

        // One hour TTL: rule changes in app code without a class or package change show up after that
        $schemas = Cache::remember(
            'nuxbe-cli-manifest.schemas.'.hash('sha256', json_encode([$packages, $classes])),
            3600,
            fn () => $classes->map(fn (string $class) => $this->schema($class))->all()
        );

        $actions = $classes
            ->filter(fn (string $class) => $this->allowed($request, $class))
            ->map(fn (string $class, string $name) => [
                'name' => $name,
                'description' => $class::description(),
                'models' => array_map(class_basename(...), $class::models()),
                'permission' => 'action.'.$class::name(),
                'class' => $class,
                'schema' => $schemas[$name] ?? ['type' => 'object'],
            ])
            ->values()
            ->all();

        $mcpServers = collect(app(Router::class)->getRoutes()->getRoutes())
            ->map(fn ($route) => $route->uri())
            ->filter(fn (string $uri) => ($uri === 'nuxbe-mcp' || str_starts_with($uri, 'nuxbe-mcp/'))
                && ! str_contains($uri, '{'))
            ->unique()
            ->sort()
            ->values()
            ->all();
        $mcpServers = $this->mcpServers($mcpServers);

        $hash = hash('sha256', json_encode([$fluxVersion, $packages, $actions, $mcpServers]));

        $response = response()->json([
            'manifest_version' => static::MANIFEST_VERSION,
            'hash' => $hash,
            'flux_version' => $fluxVersion,
            'actions' => $actions,
            'mcp_servers' => $mcpServers,
        ]);

        $response->setEtag($hash);
        $response->headers->set('Cache-Control', 'private, no-cache');
        // isNotModified() compares If-None-Match weakly (quoted and W/ forms) and turns the response into a 304
        $response->isNotModified($request);

        return $response;
    }

    public function execute(Request $request, string $name): JsonResponse
    {
        return $this->run($request, $name, true);
    }

    public function validate(Request $request, string $name): JsonResponse
    {
        return $this->run($request, $name, false);
    }

    protected function run(Request $request, string $name, bool $execute): JsonResponse
    {
        $class = ($action = app(ActionManager::class)->get($name))
            ? $this->resolveClass($action['class'])
            : null;

        if (! $class) {
            return response()->json(['message' => 'action not found'], Response::HTTP_NOT_FOUND);
        }

        if (! $this->allowed($request, $class)) {
            return response()->json(
                ['message' => 'forbidden', 'errors' => 'action.'.$name],
                Response::HTTP_FORBIDDEN
            );
        }

        // Only the JSON body is action data, route parameters and the query string stay out
        $data = $request->json()->all();

        if ($data !== [] && array_is_list($data) && ! is_a($class, SupportsBulkExecution::class, true)) {
            return response()->json(
                ['message' => 'validation failed', 'errors' => ['body' => ['This action takes a single JSON object, not a list.']]],
                Response::HTTP_UNPROCESSABLE_ENTITY
            );
        }

        try {
            $instance = $class::make($data)
                ->checkPermission()
                ->validate();

            if (! $execute) {
                return response()->json(['message' => 'valid']);
            }

            $result = $instance->execute();

            return response()->json(
                [
                    'message' => 'success',
                    'data' => is_bool($result) || is_null($result) ? null : $result,
                ],
                str_ends_with($name, '.create') ? Response::HTTP_CREATED : Response::HTTP_OK
            );
        } catch (ValidationException $e) {
            return response()->json(
                ['message' => 'validation failed', 'errors' => $e->errors()],
                Response::HTTP_UNPROCESSABLE_ENTITY
            );
        } catch (UnauthorizedException|AuthorizationException $e) {
            return response()->json(
                ['message' => 'forbidden', 'errors' => $e->getMessage()],
                Response::HTTP_FORBIDDEN
            );
        } catch (HttpExceptionInterface $e) {
            throw $e;
        } catch (ModelNotFoundException) {
            return response()->json(['message' => 'not found'], Response::HTTP_NOT_FOUND);
        } catch (Throwable $e) {
            report($e);

            return response()->json(
                ['message' => 'internal server error', 'errors' => app()->isProduction() ? null : $e->getMessage()],
                Response::HTTP_INTERNAL_SERVER_ERROR
            );
        }
    }

    /**
     * Stricter than FluxAction::canPerformAction(): actions without a permission are internal
     * (some of them mint tokens or touch carts of other users) and a permission missing from
     * the store grants nothing, so only an explicitly granted permission opens an action here.
     */
    protected function allowed(Request $request, string $class): bool
    {
        if (! $class::hasPermission()) {
            return false;
        }

        try {
            return (bool) $request->user()?->can('action.'.$class::name());
        } catch (Throwable $e) {
            report($e);

            return false;
        }
    }

    /**
     * A stale entry in the action cache must not take the whole manifest down.
     */
    protected function resolveClass(string $class): ?string
    {
        try {
            $resolved = resolve_static($class, 'class');

            if (is_string($resolved) && is_a($resolved, FluxAction::class, true)) {
                return $resolved;
            }

            throw new RuntimeException('Action class ['.$class.'] does not resolve to a FluxAction');
        } catch (Throwable $e) {
            // The manifest is fetched often, one report per stale class and hour is enough
            if (Cache::add('nuxbe-cli-manifest.stale.'.hash('sha256', $class), true, 3600)) {
                report($e);
            }

            return null;
        }
    }

    protected function schema(string $class): array
    {
        try {
            return RulesToJsonSchema::convert($class::make([])->setRulesFromRulesets()->getRules());
        } catch (Throwable $e) {
            // Bounded by the schema cache: once per class and hour
            report($e);

            return ['type' => 'object'];
        }
    }

    /**
     * Names are the path below nuxbe-mcp with / as -. "nuxbe" belongs to the root and "core" to the
     * CLI itself, so those and any duplicate get a numeric suffix.
     *
     * @param  array<int, string>  $uris  sorted, so the root comes first
     */
    protected function mcpServers(array $uris): array
    {
        $taken = ['core' => true];
        $servers = [];

        foreach ($uris as $uri) {
            $base = $uri === 'nuxbe-mcp' ? 'nuxbe' : str_replace('/', '-', Str::after($uri, 'nuxbe-mcp/'));
            $name = $base;

            for ($i = 2; isset($taken[$name]) || ($uri !== 'nuxbe-mcp' && $name === 'nuxbe'); $i++) {
                $name = $base.'-'.$i;
            }

            $taken[$name] = true;
            $servers[] = ['name' => $name, 'path' => '/'.$uri];
        }

        return $servers;
    }
}
