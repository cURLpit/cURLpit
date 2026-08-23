<?php

declare(strict_types=1);

namespace Curlpit\Core\Middleware;

use Curlpit\Core\Interpolator;
use Curlpit\Core\LoopContext;
use Curlpit\Core\MapAccumulator;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use RuntimeException;

/**
 * Collects key-value pairs from request attributes, LoopContext,
 * and environment variables into the MapAccumulator set by MapMiddleware.
 *
 * Template values support all Interpolator tokens:
 * - {attr:key}             → request attribute (any type)
 * - {attr:key.nested.path} → dot-notation into array attributes
 * - {context:key}          → LoopContext value (any type)
 * - {env:VAR_NAME}         → environment variable
 * - Any other string       → used as-is (literal value)
 *
 * The $accumulator_attr must match the value set on the parent MapMiddleware.
 *
 * Example configuration (middleware.json):
 *
 * {
 *   "Curlpit\\Core\\Middleware\\CollectMiddleware": {
 *     "accumulator_attr": "__map_posts",
 *     "template": {
 *       "post":      "{attr:current_post}",
 *       "comments":  "{attr:comments_raw}",
 *       "user":      "{attr:user_raw}",
 *       "iteration": "{context:iteration}",
 *       "source":    "{env:API_SOURCE_LABEL}"
 *     }
 *   }
 * }
 */
class CollectMiddleware implements MiddlewareInterface
{
    public function __construct(
        private readonly array $template,
        private readonly string $accumulator_attr = '__map_accumulator',
        private readonly Interpolator $interpolator = new Interpolator(),
    ) {}

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $accumulator = $request->getAttribute($this->accumulator_attr);

        if (!$accumulator instanceof MapAccumulator) {
            throw new RuntimeException(
                "CollectMiddleware: no MapAccumulator found at attribute '{$this->accumulator_attr}'. "
                . 'Ensure the accumulator_attr matches the parent MapMiddleware.',
            );
        }

        $ctx  = $request->getAttribute('__loop_context') ?? new LoopContext();
        $item = [];

        foreach ($this->template as $key => $value) {
            $item[$key] = $this->interpolator->resolve($value, $request, $ctx);
        }

        $accumulator->push($item);

        return $handler->handle($request);
    }
}
