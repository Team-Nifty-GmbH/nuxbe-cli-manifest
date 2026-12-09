# nuxbe-cli-manifest

A Laravel package for [Flux ERP](https://github.com/Team-Nifty-GmbH/flux-core) that describes the actions of an instance as a JSON manifest and runs them over HTTP. The [nuxbe CLI](https://github.com/Team-Nifty-GmbH/nuxbe-cli) reads the manifest and builds its commands from it.

The manifest is built from the instance itself. Actions from plugins show up, and an action replaced through a container binding (`$this->app->bind(CoreAction::class, CustomAction::class)`) is listed with the class and validation rules of the replacement. Every token only sees the actions its user is allowed to run.

## Installation

```bash
composer require team-nifty-gmbh/nuxbe-cli-manifest
```

The service provider is discovered automatically. There is nothing to configure.

## Authentication

All routes use the same middleware as the Flux API: `throttle:api`, `auth:sanctum,token`, `ability:user,interface` and `localization`. Send a Flux API token as a bearer token. Permissions are checked per action.

## Endpoints

### `GET /api/cli/manifest`

```json
{
  "manifest_version": 1,
  "hash": "3f1c...",
  "flux_version": "v1.20.1",
  "actions": [
    {
      "name": "ticket.update",
      "description": "update ticket",
      "models": ["Ticket"],
      "permission": "action.ticket.update",
      "class": "FluxErp\\Actions\\Ticket\\UpdateTicket",
      "schema": {
        "type": "object",
        "properties": {
          "id": {"type": "integer", "x-model": "Ticket"},
          "title": {"type": "string", "maxLength": 255}
        },
        "required": ["id"]
      }
    }
  ],
  "mcp_servers": [
    {"name": "nuxbe", "path": "/nuxbe-mcp"},
    {"name": "tickets", "path": "/nuxbe-mcp/tickets"}
  ]
}
```

| Field | Meaning |
| --- | --- |
| `hash` | SHA-256 over flux version, actions and MCP servers. Also sent as `ETag`. |
| `flux_version` | Installed version of `team-nifty-gmbh/flux-erp`, or `null`. |
| `actions` | Actions the current user was explicitly granted (`action.<name>` permission), sorted by name. Actions without a permission check of their own are internal and never offered or run here. `class` is the class that actually runs, after container bindings. |
| `schema` | JSON Schema of the action data, converted from the Laravel validation rules. An action whose rules cannot be read gets `{"type": "object"}`. |
| `mcp_servers` | Routes at `nuxbe-mcp` or below, sorted by path. May be empty. |

The response carries `ETag: "<hash>"` and `Cache-Control: private, no-cache`. Send the ETag back in `If-None-Match` and the server answers `304 Not Modified` with an empty body while nothing changed.

Converted schemas are cached for one hour per set of action classes and flux version, so a rule change that keeps both shows up after at most an hour (or after `php artisan cache:clear`).

### `POST /api/cli/actions/{name}`

The JSON body is the action data. Route and query parameters are not passed to the action.

| Status | Body |
| --- | --- |
| 201 (names ending in `.create`), otherwise 200 | `{"message": "success", "data": ...}`, `data` is `null` when the action returns a bool or nothing |
| 404 | `{"message": "action not found"}` |
| 422 | `{"message": "validation failed", "errors": {"field": ["..."]}}` |
| 403 | `{"message": "forbidden", "errors": "..."}` |
| 500 | `{"message": "internal server error", "errors": "..."}`, `errors` is `null` in production |

### `POST /api/cli/actions/{name}/validate`

Same body and error responses, but the action is only permission checked and validated, never executed. Success is `200 {"message": "valid"}`.

## Schema conversion

| Rule | Schema |
| --- | --- |
| `string`, `integer`, `numeric`/`decimal`, `boolean`, `array` | `type` |
| `date`, `date_format` | `string` with format `date`, or `date-time` when the format contains `H` |
| `email`, `uuid`, `url` | `string` with format `email`, `uuid`, `uri` |
| `json` | `string` |
| `nullable` | adds `"null"` to `type` |
| `required` | listed in the parent's `required`, unless combined with `sometimes` |
| `required_with`, `required_if`, ... | `x-required-if` with the original rule string |
| `min`, `max`, `size`, `between` | `minimum`/`maximum`, `minLength`/`maxLength` or `minItems`/`maxItems` depending on type |
| `in`, `Rule::in`, `Rule::enum` | `enum` |
| `ModelExists`, `ExistsWithForeign`, `exists` | `integer` (or `string` if the rule says so) and `x-model`: the model's class basename for `ModelExists`, the singular StudlyCase table name for the other two |
| `a.*`, `a.*.b`, `a.b` | array items, array of objects, nested object |

Closures and rule objects it does not know are ignored.

## Testing

```bash
composer install
./vendor/bin/pint --test
./vendor/bin/pest
```

The tests boot this package on a bare Laravel app with Flux ERP autoloaded, so no database server is needed.

## License

MIT, see [LICENSE](LICENSE).
