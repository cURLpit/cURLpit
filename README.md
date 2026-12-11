# [cURLpit](https://github.com/curlpit/curlpit)

Curlpit is a PSR-15 middleware orchestrator micro framework for PHP – with branching, looping, declarative flow control, and multi-API aggregation built in.

Most middleware stacks are pipelines: request goes in, response comes out, linearly. Curlpit treats the middleware stack as an **instruction sequence** – with a program counter, named labels, conditional jumps, loops, and collection mapping. Business logic that would otherwise be hardcoded in handlers can be expressed as configuration.

> cURLpit isn't meant to replace your application logic entirely — only the parts that refuse to stay static.

## Installation

```
composer require curlpit/curlpit
```

Then install a PSR-7/17 implementation of your choice:

```
# nyholm/psr7 (recommended – lightweight, zero dependencies)
composer require nyholm/psr7 nyholm/psr7-server

# or guzzlehttp/psr7
composer require guzzlehttp/psr7
```

## How it differs

|  | Standard PSR-15 | Curlpit |
| --- | --- | --- |
| Execution | Linear chain | Instruction sequence (program counter) |
| Branching | None | `JumpMiddleware`, `IfMiddleware` |
| Looping | None | `LoopMiddleware` + `LoopContext` |
| Collection mapping | None | `MapMiddleware` + `CollectMiddleware` |
| Flow control | None | `BreakMiddleware`, `ContinueMiddleware`, `HaltMiddleware`, `AbortMiddleware` |
| HTTP client | None | `HttpMiddleware` (Guzzle → cURL → file_get_contents) |
| State | Informal | Explicit Set/Get/Inc/Dec middleware |
| Error handling | Manual | Built-in `ErrorHandlerMiddleware` |
| Config | Code only | JSON-declarable with `use` aliases |
| Environment | Hardcoded | `{env:VAR}` token interpolation |

## Quick start

Extend `Application`, override `instantiate()` to wire up your dependencies, point it at a `middleware.json`:

```php
use Curlpit\App\Application;
use Curlpit\Core\ConfigLoader;
use Curlpit\Core\Emitter;
use Psr\Http\Server\MiddlewareInterface;

class MyApp extends Application
{
    protected function instantiate(string $class, array $options): MiddlewareInterface
    {
        return match ($class) {
            MyMiddleware::class => new MyMiddleware($this->responseFactory),
            default             => parent::instantiate($class, $options),
        };
    }
}

$app      = (new MyApp($responseFactory, $streamFactory))
                ->withConfig(ConfigLoader::fromFile(__DIR__ . '/middleware.json'));
$response = $app->handle($serverRequest);
(new Emitter())->emit($response);
```

## Flow config (middleware.json)

```json
{
  "middleware": [
    { "Curlpit\\Core\\Middleware\\ErrorHandlerMiddleware": { "debug": false } },
    { "My\\AuthMiddleware": {} },
    {
      "Curlpit\\Core\\Middleware\\JumpMiddleware": {
        "condition": { "type": "attr", "name": "user_role", "eq": "admin" },
        "jump_to_label": "admin"
      }
    },
    { "My\\PublicDispatch": {} },
    { "My\\AdminDispatch": { "label": "admin" } }
  ]
}
```

### `use` aliases

Avoid repeating full class names throughout `middleware.json`. Aliases are resolved
at config load time by `ConfigLoader`, including inside nested `middleware` blocks:

```json
{
    "use": {
        "Http":     "Curlpit\\Core\\Middleware\\HttpMiddleware",
        "Map":      "Curlpit\\Core\\Middleware\\MapMiddleware",
        "Collect":  "Curlpit\\Core\\Middleware\\CollectMiddleware",
        "If":       "Curlpit\\Core\\Middleware\\IfMiddleware",
        "Break":    "Curlpit\\Core\\Middleware\\BreakMiddleware",
        "Continue": "Curlpit\\Core\\Middleware\\ContinueMiddleware",
        "Noop":     "Curlpit\\Core\\Middleware\\NoopMiddleware",
        "Halt":     "Curlpit\\Core\\Middleware\\HaltMiddleware"
    },
    "middleware": [
        { "Http": { "url": "https://api.example.com/posts" } }
    ]
}
```

## Token interpolation

All middleware that accepts string values supports token interpolation via `Interpolator`:

| Token | Resolves to |
|---|---|
| `{attr:key}` | Request attribute |
| `{attr:key.nested.path}` | Dot-notation into array attribute |
| `{context:key}` | LoopContext value |
| `{env:VAR_NAME}` | Environment variable (`$_ENV`, then `getenv()`). Curlpit does not load `.env` files; your application does, e.g. with `vlucas/phpdotenv`. |

```json
"url":     "https://api.example.com/users/{attr:current_post.userId}",
"headers": { "x-api-key": "{env:MY_API_KEY}" }
```

Custom token types can be added by extending `Curlpit\Core\Interpolator::resolveToken()`.

### Environment-aware configuration

The `{env:...}` token makes the same `middleware.json` work across environments
without any PHP code changes – only the environment differs (for example the `.env` file your application loads):

```
# .env.dev
PAYMENTS_API_URL=https://sandbox.stripe.com

# .env.prod
PAYMENTS_API_URL=https://api.stripe.com
```

```json
"url": "{env:PAYMENTS_API_URL}/transactions/{attr:order.id}"
```

`{env:...}` is also resolved when the pipeline is built, in the scalar options passed to a
middleware constructor, so connection settings can come from the environment too:

```json
{ "MyApp\\Db\\PdoMiddleware": { "dsn": "mysql:host={env:DB_HOST};dbname={env:DB_NAME}" } }
```

A variable that is not set leaves the token as-is. `{attr:...}` and `{context:...}` are request-time
tokens and are never touched at build time.

## Condition DSL

```
{ "type": "always" }
{ "type": "never" }
{ "type": "attr",    "name": "status",   "eq":  "active" }
{ "type": "attr",    "name": "retries",  "lte": 3        }
{ "type": "context", "name": "has_more"                  }
{ "type": "context", "name": "count",    "gt":  0        }
```

Operators: `eq`, `neq`, `gt`, `gte`, `lt`, `lte`. Without an operator, truthy check.

## Built-in middleware

### Core

* **`RequestHandler`** – PSR-15 handler with program counter and label-based jumps
* **`JumpMiddleware`** – conditional branch to a named label (`else_label` for two-way branch)
* **`IfMiddleware`** – compile-time construct translating to `Jump` + label combinations. Both `then` and `else` support full nested pipelines. `else` is optional.
* **`LoopMiddleware`** – repeat a sub-handler while a condition holds. Options: `condition`, `body.middleware` (the pipeline to repeat) and `max_iterations` (default 100). Loop state that the condition should see belongs in the `LoopContext` (`{ "type": "context", ... }`).
* **`BreakMiddleware`** – breaks out of the enclosing `LoopMiddleware` or `MapMiddleware`. Analogous to C's `break`.
* **`ContinueMiddleware`** – skips the remainder of the current iteration. Analogous to C's `continue`.
* **`TryMiddleware`** – execute a sub-handler, jump to catch label on exception
* **`MapMiddleware`** – iterates a collection attribute, runs inner pipeline per item. Supports `source_path` dot-notation for envelope unwrapping. Multiple nested instances must use distinct `accumulator_attr` values.
* **`CollectMiddleware`** – gathers key-value pairs from request attributes, LoopContext, and env vars into `MapAccumulator`. Must be used inside a `MapMiddleware` pipeline.
* **`HttpMiddleware`** – outgoing HTTP request with transport fallback: Guzzle → cURL → file_get_contents. Supports full token interpolation in URL, headers, and body.
* **`RoutingMiddleware`** – path pattern matching with `{param}` placeholders, 404/405 aware
* **`DispatchMiddleware`** – resolves and calls the matched handler via an injected resolver callable. Register it with `$app->registerResolver('callable', fn () => fn (string $class) => new $class());` (return any PSR-15 `RequestHandlerInterface`).
* **`ErrorHandlerMiddleware`** – catches all exceptions and answers with JSON when the `Accept` header contains `application/json`, plaintext otherwise. With `"debug": true` the response contains the exception class, message, file and stack trace: **never enable it in production**. Default is `false`.
* **`SetVariableMiddleware`** / **`GetVariableMiddleware`** – read/write request attributes
* **`IncrementMiddleware`** / **`DecrementMiddleware`** – numeric counters in request attributes
* **`NoopMiddleware`** – passes the request unchanged. Used as a label anchor (e.g. in `IfMiddleware` else branches) or as a placeholder.
* **`HaltMiddleware`** – terminates the pipeline immediately and returns a response without calling the next handler. Options: `status_code` (static, default 200), `status_attr` (read the status from a request attribute), `body_attr` (use the value of a request attribute as the body; arrays are JSON-encoded) and `content_type` (header used together with `body_attr`, default `text/plain; charset=utf-8`).
* **`AbortMiddleware`** – emergency exit. Sends an optional response (same options as `Halt`, but the default status is 500) straight to the client with the `Emitter` and ends the process with `exit`. Unlike `Halt`, whose response still travels back through the middleware before it, nothing after it and nothing on the way back runs: no logging, no database write, and no headers that outer middleware would have added (CORS, security headers). Use it only when no further side effect may happen, and prefer `Halt` otherwise. `exit` still runs shutdown functions and destructors; do not use `Abort` with long-running runtimes (Swoole, RoadRunner, FrankenPHP worker mode), where it would stop the whole worker.
* **`LoopContext`** – mutable state container for loop iterations
* **`MapAccumulator`** – mutable result container for `MapMiddleware` iterations.
* **`FlowSignal`** – small mutable object that carries break/continue signals from `BreakMiddleware`/`ContinueMiddleware` to the enclosing `LoopMiddleware`/`MapMiddleware`. The request stays immutable; only this shared object changes.
* **`Interpolator`** – unified token resolver shared by `HttpMiddleware`, `CollectMiddleware`, and any custom middleware. Extensible via `resolveToken()` override.
* **`ConfigLoader`** – loads and validates `middleware.json` with `use` alias resolution, standalone and cacheable
* **`Emitter`** – sends PSR-7 responses to the SAPI with chunked streaming

---

### HttpMiddleware example

```json
{
    "Curlpit\\Core\\Middleware\\HttpMiddleware": {
        "url":               "https://api.example.com/posts/{attr:current_post.id}/comments",
        "method":            "GET",
        "headers":           { "Accept": "application/json", "x-api-key": "{env:API_KEY}" },
        "store_response_as": "comments_raw",
        "store_status_as":   "comments_status",
        "timeout":           10
    }
}
```

### MapMiddleware + CollectMiddleware example

```json
{
    "Curlpit\\Core\\Middleware\\MapMiddleware": {
        "source_attr":      "posts_raw",
        "source_path":      "data",
        "item_attr":        "current_post",
        "result_attr":      "final_results",
        "accumulator_attr": "__map_posts",
        "middleware": [
            {
                "Curlpit\\Core\\Middleware\\HttpMiddleware": {
                    "url":               "https://api.example.com/users/{attr:current_post.userId}",
                    "store_response_as": "user_raw",
                    "store_status_as":   "user_status"
                }
            },
            {
                "Curlpit\\Core\\Middleware\\IfMiddleware": {
                    "condition": { "type": "attr", "name": "user_status", "eq": 404 },
                    "then": [ { "Curlpit\\Core\\Middleware\\ContinueMiddleware": {} } ]
                }
            },
            {
                "Curlpit\\Core\\Middleware\\CollectMiddleware": {
                    "accumulator_attr": "__map_posts",
                    "template": {
                        "post": "{attr:current_post}",
                        "user": "{attr:user_raw}"
                    }
                }
            }
        ]
    }
}
```

### IfMiddleware example

```json
{
    "Curlpit\\Core\\Middleware\\IfMiddleware": {
        "condition": { "type": "attr", "name": "api_status", "eq": 503 },
        "then": [
            { "Curlpit\\Core\\Middleware\\HaltMiddleware": { "status_code": 503 } }
        ],
        "else": [
            { "Curlpit\\Core\\Middleware\\NoopMiddleware": {} }
        ]
    }
}
```

---

## Using third-party PSR-15 middleware

Any PSR-15 compliant middleware works with Curlpit without modification or wrappers – including inside loops, maps, and try bodies. Curlpit's flow control state (`__pc`, `__jump_to`, `__flow_signal`) travels in request attributes and is invisible to third-party middleware.

Requests and responses stay immutable PSR-7 messages. The few mutable helpers (`LoopContext`, `MapAccumulator`, `FlowSignal`) are plain objects that travel as attribute *values*, so an inner pipeline can report back to its loop or map; they never replace the messages themselves.

### Static wiring (explicit)

For middleware with complex constructor dependencies, wire them up in `instantiate()`:

```php
protected function instantiate(string $class, array $options): MiddlewareInterface
{
    return match ($class) {
        \Middlewares\AccessLog::class => new AccessLog($this->buildLogger()),
        default                       => parent::instantiate($class, $options),
    };
}
```

## Declarative autowire

Curlpit supports **fully declarative middleware configuration** via `middleware.json`.

For simpler cases, there is **no need to register or wire anything in your application code**.
All dependencies, configuration values, and even method calls can be defined in a single place.

Constructor parameter names must match the keys in `middleware.json` – snake_case is the convention
for autowire-compatible middleware (e.g. `store_response_as` maps directly to the JSON key).

> **Note:** Declarative autowire is experimental. The API may change in future versions.

---

### Middlewares/AccessLog + Monolog

```
composer require middlewares/access-log monolog/monolog
```

```json
{
  "middleware": [
    {
      "Middlewares\\AccessLog": {
        "autowire": {
          "logger": {
            "class": "Monolog\\Logger",
            "args": [
              "access",
              [
                {
                  "class": "Monolog\\Handler\\StreamHandler",
                  "args": ["/var/log/myapp/access.log", 200]
                }
              ]
            ]
          }
        }
      }
    }
  ]
}
```

---

### Middlewares/BasicAuthentication

```
composer require middlewares/http-authentication
```

Generate a password hash – the middleware uses `password_verify()` internally,
so plain text passwords will never match. Only the hash goes into `middleware.json`,
never the password. A hash cannot be reversed, but a weak password can still be
guessed from it, so keep the file out of public reach and use strong passwords.

```
php -r "echo password_hash('your_password', PASSWORD_DEFAULT);"
```

```json
{
  "middleware": [
    {
      "Middlewares\\BasicAuthentication": {
        "autowire": {
          "users": { "admin": "$2y$12$abc123..." }
        },
        "calls": [["verifyHash", []]]
      }
    }
  ]
}
```

## PSR-11 container integration

> **This is an optional integration.** Most projects will not need it.

For projects where middleware share services (loggers, database connections, etc.) and a PSR-11 container is already in use, Curlpit provides `ContainerApplication`:

```php
use Curlpit\App\ContainerApplication;

$app      = new ContainerApplication($responseFactory, $streamFactory, $container);
$response = $app->handle($serverRequest);
(new Emitter())->emit($response);
```

### Resolution order

1. **PSR-11 container** – if the container knows the class, it resolves it
2. **Declarative autowire** – fallback for classes the container doesn't know

## Complete example

See [`middleware.example.json`](middleware.example.json): a pipeline that fetches posts from one API, then
for every post fetches its comments and its author from two other APIs (`MapMiddleware` +
`CollectMiddleware`), authenticates with a key from the environment (`REQRES_API_KEY`), and answers with the
aggregated JSON through `HaltMiddleware`. Errors are handled by `ErrorHandlerMiddleware`.

## Example project

[DBCommander](https://github.com/curlpit/dbcommander) – a Norton Commander-style MySQL manager built on Curlpit.

## License

MIT
