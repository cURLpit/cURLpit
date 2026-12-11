<?php

declare(strict_types=1);

namespace Curlpit\App;

use Curlpit\Core\ConfigLoader;
use Curlpit\Core\ContainerResolver;
use Curlpit\Core\LoopContext;
use Curlpit\Core\RequestHandler;
use Curlpit\Core\Middleware\JumpMiddleware;
use Curlpit\Core\Middleware\LoopMiddleware;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\StreamFactoryInterface;
use Psr\Http\Server\MiddlewareInterface;

/**
 * Builds and runs the middleware flow defined in a ConfigLoader.
 *
 * By default looks for middleware.json next to this file (App/Config/).
 * Override configLoader() or call withConfig() to supply your own.
 *
 * PSR-17 factories are injected so any compliant PSR-7 library works.
 */
class Application
{
    protected ResponseFactoryInterface $responseFactory;
    protected StreamFactoryInterface   $streamFactory;

    private ?ConfigLoader      $configLoader      = null;
    private ?ContainerResolver $containerResolver = null;

    public function __construct(
        ResponseFactoryInterface $responseFactory,
        StreamFactoryInterface   $streamFactory,
    ) {
        $this->responseFactory = $responseFactory;
        $this->streamFactory   = $streamFactory;
    }

    /** Replace the config source before calling handle(). */
    public function withConfig(ConfigLoader $loader): static
    {
        $clone               = clone $this;
        $clone->configLoader = $loader;
        return $clone;
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $loader  = $this->configLoader ?? $this->defaultConfigLoader();
        $handler = $this->buildHandler($loader->getStack());

        return $handler->handle($request->withAttribute('__pc', 0));
    }

    // ── Overrideable ─────────────────────────────────────────

    /**
     * Default config: middleware.json in App/Config/ next to this file.
     * Override in subclass to change the path.
     */
    protected function defaultConfigLoader(): ConfigLoader
    {
        return ConfigLoader::fromFile(__DIR__ . '/Config/middleware.json');
    }

    /**
     * Default container: container.json next to middleware.json.
     * Override in subclass to change the path or return null to disable.
     */
    protected function defaultContainerResolver(): ?ContainerResolver
    {
        return null;
    }

    /**
     * Instantiate any middleware class.
     * Override in subclass to inject dependencies from a DI container.
     */
    protected function instantiate(string $class, array $options): MiddlewareInterface
    {
        // ── EXPERIMENTAL: ContainerResolver + reflection-based auto-wiring ────
        $resolver = $this->containerResolver ?? $this->defaultContainerResolver();
        if ($resolver?->has($class)) {
            $instance = $resolver->get($class);
            if (!$instance instanceof MiddlewareInterface) {
                throw new \RuntimeException("Resolved {$class} is not a MiddlewareInterface");
            }
            return $instance;
        }
        return $this->autowire($class, $options, $resolver);
        // ── END EXPERIMENTAL ──────────────────────────────────────────────────
    }

    // ── EXPERIMENTAL: auto-wiring via registerResolver ───────
    //
    // Allows any PSR-15 compliant middleware to be used directly
    // from middleware.json without subclass instantiate() overrides.
    //
    // Usage in subclass constructor:
    //   $this->registerResolver(
    //       \Psr\Log\LoggerInterface::class,
    //       fn(array $options) => (new Logger('app'))
    //           ->pushHandler(new StreamHandler($options['path'] ?? 'logs/app.log'))
    //   );
    //
    // Usage in middleware.json:
    //   {
    //     "Middlewares\\AccessLog": {
    //       "autowire": { "logger": { "path": "logs/access.log" } }
    //     }
    //   }

    /** @var array<string, callable(array): mixed> */
    private array $resolvers = [];

    public function registerResolver(string $type, callable $factory): void
    {
        $this->resolvers[$type] = $factory;
    }

    /**
     * Resolves {env:NAME} tokens in a string option while the pipeline is built, with the same
     * lookup as the runtime Interpolator. An unknown variable leaves the token as-is.
     * {attr:...} and {context:...} are request-time tokens and are never touched here.
     */
    private function resolveEnv(mixed $value): mixed
    {
        if (!is_string($value) || !str_contains($value, '{env:')) {
            return $value;
        }

        return preg_replace_callback(
            '/\{env:([^}]+)\}/',
            static fn(array $m): string => \Curlpit\Core\Interpolator::env($m[1]) ?? $m[0],
            $value,
        );
    }

    private function autowire(string $class, array $options, ?ContainerResolver $resolver = null): MiddlewareInterface
    {
        $ref  = new \ReflectionClass($class);
        $ctor = $ref->getConstructor();
        if (!$ctor) {
            $instance = new $class();
            foreach ($options['calls'] ?? [] as $call) {
                $method   = $call[0];
                $callArgs = $call[1] ?? [];
                $tempResolver = $resolver ?? new ContainerResolver([], [
                    \Psr\Http\Message\ResponseFactoryInterface::class => $this->responseFactory,
                    \Psr\Http\Message\StreamFactoryInterface::class   => $this->streamFactory,
                ]);
                $resolvedArgs = array_map(fn($a) => is_array($a) ? $tempResolver->resolve($a) : $a, $callArgs);
                $returned     = $instance->$method(...$resolvedArgs);
                if (is_object($returned)) {
                    $instance = $returned;
                }
            }
            return $instance;
        }

        $autowire = $options['autowire'] ?? [];
        $args     = [];

        foreach ($ctor->getParameters() as $param) {
            $name = $param->getName();
            $type = $param->getType()?->getName();

            // ContainerResolver
            if ($type && $resolver?->has($type)) {
                $args[] = $resolver->get($type);
                continue;
            }

            // Registered resolver for this type
            if ($type && isset($this->resolvers[$type])) {
                $args[] = ($this->resolvers[$type])($autowire[$name] ?? []);
                continue;
            }

            // Built-in PSR-17 factories
            if ($type === \Psr\Http\Message\ResponseFactoryInterface::class) {
                $args[] = $this->responseFactory;
                continue;
            }
            if ($type === \Psr\Http\Message\StreamFactoryInterface::class) {
                $args[] = $this->streamFactory;
                continue;
            }
if ($type === \Curlpit\Core\Interpolator::class) {
    $args[] = new \Curlpit\Core\Interpolator();
    continue;

}
            // Scalar/object from autowire block
            if (array_key_exists($name, $autowire)) {
                $value = $autowire[$name];
                if (is_array($value)) {
                    $tempResolver = $resolver ?? new ContainerResolver([], [
                        \Psr\Http\Message\ResponseFactoryInterface::class => $this->responseFactory,
                        \Psr\Http\Message\StreamFactoryInterface::class   => $this->streamFactory,
                    ]);
                    $args[] = $tempResolver->resolve($value);
                } else {
                    $args[] = $value;
                }
                continue;
            }

            // Scalar from options
            if (array_key_exists($name, $options)) {
                $args[] = $this->resolveEnv($options[$name]);
                continue;
            }

            // Optional parameter – use default
            if ($param->isOptional()) {
                $args[] = $param->getDefaultValue();
                continue;
            }

            throw new \RuntimeException(
                "Cannot resolve parameter \${$name} (type: {$type}) for {$class}. " .
                "Add a definition to container.json, register a resolver via registerResolver(), " .
                "or add it to 'autowire' in middleware.json."
            );
        }

        $instance = $ref->newInstanceArgs($args);

        // Apply method calls if defined in options
        foreach ($options['calls'] ?? [] as $call) {
            $method     = $call[0];
            $callArgs   = $call[1] ?? [];
            $tempResolver = $resolver ?? new ContainerResolver([], [
                \Psr\Http\Message\ResponseFactoryInterface::class => $this->responseFactory,
                \Psr\Http\Message\StreamFactoryInterface::class   => $this->streamFactory,
            ]);
            $resolvedArgs = array_map(fn($a) => is_array($a) ? $tempResolver->resolve($a) : $a, $callArgs);
            $returned     = $instance->$method(...$resolvedArgs);
            if (is_object($returned)) {
                $instance = $returned;
            }
        }

        return $instance;
    }
    // ── END EXPERIMENTAL ──────────────────────────────────────

    // ── Builder ──────────────────────────────────────────────

    private function buildHandler(array $stack): RequestHandler
    {
        $handler = new RequestHandler($this->responseFactory);
        $this->compile($handler, $stack);
        return $handler;
    }

    /**
     * Compiles a stack into the given handler. Recursive: IfMiddleware branches
     * are compiled inline, so Ifs (and Jumps) can be nested to any depth.
     * $prefix keeps the generated labels unique across nesting levels.
     */
    private function compile(RequestHandler $handler, array $stack, string $prefix = ''): void
    {
        foreach ($stack as $index => ['class' => $class, 'options' => $options, 'label' => $label]) {

            if ($class === \Curlpit\Core\Middleware\JumpMiddleware::class) {
                $handler->add(
                    new JumpMiddleware(
                        $this->buildCondition($options['condition'] ?? []),
                        $options['jump_to_label'],
                        $options['else_label'] ?? null,
                    ),
                    $label,
                );
                continue;
            }

if ($class === \Curlpit\Core\Middleware\LoopMiddleware::class) {
    $bodyMiddleware = $options['body']['middleware'] ?? [];
    $bodyStack      = ConfigLoader::fromArray($bodyMiddleware)->getStack();
    $maxIterations  = (int) ($options['max_iterations'] ?? 100);
    $rf = $this->responseFactory;
    $sf = $this->streamFactory;

    $userCondition = $this->buildCondition($options['condition'] ?? []);
    $signal        = new \Curlpit\Core\FlowSignal();

    // Wrap user condition: break signal short-circuits the loop
    $condition = function (
        \Curlpit\Core\LoopContext $ctx,
        \Psr\Http\Message\ServerRequestInterface $req,
    ) use ($userCondition, $signal): bool {
        if ($signal->isBreak()) {
            return false;
        }
        $signal->reset();
        return $userCondition($ctx, $req);
    };

    $handler->add(
        new \Curlpit\Core\Middleware\LoopMiddleware(
            $condition,
            function () use ($bodyStack, $signal): \Psr\Http\Server\RequestHandlerInterface {
                // Inject the shared FlowSignal into every inner request
                $innerHandler = $this->buildHandler($bodyStack);
                return new class($innerHandler, $signal) implements \Psr\Http\Server\RequestHandlerInterface {
                    public function __construct(
                        private \Curlpit\Core\RequestHandler $inner,
                        private \Curlpit\Core\FlowSignal $signal,
                    ) {}
                    public function handle(\Psr\Http\Message\ServerRequestInterface $request): \Psr\Http\Message\ResponseInterface {
                        return $this->inner->handle(
                            $request->withAttribute('__flow_signal', $this->signal),
                        );
                    }
                };
            },
            $rf,
            $sf,
            $maxIterations,
        ),
        $label,
    );
    continue;
}

 
// IfMiddleware is not a real class – it is a compile-time construct that
// translates into Jump + label combinations on the existing program counter
// system. No new runtime primitive is needed.

if ($class === 'Curlpit\\Core\\Middleware\\IfMiddleware') {
    // Deterministic label: __if_0_then, __if_1_then, etc.
    // Nested pipelines (Map/Loop body) are separate RequestHandlers,
    // so indices do not collide across nesting levels.
    $id        = $prefix . '__if_' . $index;
    $thenLabel = $id . '_then';
    $elseLabel = $id . '_else';
    $endLabel  = $id . '_end';

    $thenStack = \Curlpit\Core\ConfigLoader::fromArray($options['then'] ?? [])->getStack();
    $elseStack = \Curlpit\Core\ConfigLoader::fromArray($options['else'] ?? [])->getStack();
    $hasElse   = !empty($elseStack);

    $condition = $this->buildCondition($options['condition'] ?? []);

    // condition true -> then, false -> else (or end if there is no else)
    $handler->add(
        new \Curlpit\Core\Middleware\JumpMiddleware(
            $condition,
            $thenLabel,
            $hasElse ? $elseLabel : $endLabel,
        ),
        $label,
    );

    // then branch (anchor + inline recursive compile)
    $handler->add(new \Curlpit\Core\Middleware\NoopMiddleware(), $thenLabel);
    $this->compile($handler, $thenStack, $id . '_t_');
    $handler->add(new \Curlpit\Core\Middleware\JumpMiddleware(fn() => true, $endLabel));

    // else branch (optional)
    if ($hasElse) {
        $handler->add(new \Curlpit\Core\Middleware\NoopMiddleware(), $elseLabel);
        $this->compile($handler, $elseStack, $id . '_e_');
    }

    // end anchor
    $handler->add(new \Curlpit\Core\Middleware\NoopMiddleware(), $endLabel);
 
    continue;
}
            if ($class === \Curlpit\Core\Middleware\TryMiddleware::class) {
                $bodyMiddleware = $options['body']['middleware'] ?? [];
                $bodyStack      = ConfigLoader::fromArray($bodyMiddleware)->getStack();
                $catchLabel     = $options['catch_label'];
                $catchTypes     = $options['catch_types'] ?? [];

                $handler->add(
                    new \Curlpit\Core\Middleware\TryMiddleware(
                        fn() => $this->buildHandler($bodyStack),
                        $catchLabel,
                        $catchTypes,
                    ),
                    $label,
                );
                continue;
            }
if ($class === \Curlpit\Core\Middleware\MapMiddleware::class) {
    $bodyMiddleware = $options['middleware'] ?? [];
    $bodyStack      = \Curlpit\Core\ConfigLoader::fromArray($bodyMiddleware)->getStack();

    $handler->add(
        new \Curlpit\Core\Middleware\MapMiddleware(
            source_attr:      $options['source_attr'],
            item_attr:        $options['item_attr'],
            result_attr:      $options['result_attr'],
            handlerFactory:   fn() => $this->buildHandler($bodyStack),
            source_path:      $options['source_path'] ?? null,
            accumulator_attr: $options['accumulator_attr'] ?? '__map_accumulator',
            max_iterations:   (int) ($options['max_iterations'] ?? 100),
        ),
        $label,
    );
    continue;
}



            if (!class_exists($class)) {
                throw new \RuntimeException("Middleware class not found: {$class}");
            }

            $handler->add($this->instantiate($class, $options), $label);
        }
    }

    // ── Condition DSL ────────────────────────────────────────

    private function buildCondition(array $cfg): callable
    {
        $type = $cfg['type'] ?? 'always';

        return match ($type) {
            'always' => static fn() => true,
            'never'  => static fn() => false,

            'attr' => function (
                LoopContext $ctx,
                ServerRequestInterface $req,
            ) use ($cfg): bool {
                return $this->compare($req->getAttribute($cfg['name'] ?? ''), $cfg);
            },

            'context' => function (
                LoopContext $ctx,
            ) use ($cfg): bool {
                return $this->compare($ctx->get($cfg['name'] ?? ''), $cfg);
            },

            default => throw new \RuntimeException("Unknown condition type: {$type}"),
        };
    }

    private function compare(mixed $value, array $cfg): bool
    {
        if (isset($cfg['eq']))  return $value == $cfg['eq'];
        if (isset($cfg['neq'])) return $value != $cfg['neq'];
        if (isset($cfg['gt']))  return $value >  $cfg['gt'];
        if (isset($cfg['gte'])) return $value >= $cfg['gte'];
        if (isset($cfg['lt']))  return $value <  $cfg['lt'];
        if (isset($cfg['lte'])) return $value <= $cfg['lte'];
        return (bool) $value;
    }
}
