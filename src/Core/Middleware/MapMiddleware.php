<?php

declare(strict_types=1);

namespace Curlpit\Core\Middleware;

use Curlpit\Core\MapAccumulator;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use RuntimeException;

/**
 * Iterates over a collection stored in a request attribute,
 * runs an inner middleware pipeline for each item, and accumulates
 * the results collected by CollectMiddleware into a single attribute.
 *
 * This is the declarative equivalent of Collection::map() – designed
 * for scenarios where each item requires further HTTP calls or
 * processing before being merged into a final result set.
 *
 * $source_path supports dot-notation to extract a nested collection
 * from an API envelope (e.g. "data" for {"data": [...], "total": 100}).
 *
 * $accumulator_attr allows multiple nested MapMiddleware instances
 * to coexist without their accumulators conflicting.
 *
 * Example configuration (middleware.json):
 *
 * {
 *   "Curlpit\\Core\\Middleware\\MapMiddleware": {
 *     "source_attr":      "posts_raw",
 *     "source_path":      "data",
 *     "item_attr":        "current_post",
 *     "result_attr":      "final_results",
 *     "accumulator_attr": "__map_posts",
 *     "max_iterations":   100,
 *     "middleware": [...]
 *   }
 * }
 */
class MapMiddleware implements MiddlewareInterface
{
    private $handlerFactory;

    public function __construct(
        private readonly string $source_attr,
        private readonly string $item_attr,
        private readonly string $result_attr,
        callable $handlerFactory,
        private readonly string|null $source_path = null,
        private readonly string $accumulator_attr = '__map_accumulator',
        private readonly int $max_iterations = 100,
    ) {
        $this->handlerFactory = $handlerFactory;
    }

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $raw = $request->getAttribute($this->source_attr);

        $decoded = is_string($raw)
            ? json_decode($raw, associative: true)
            : $raw;

        $collection = $this->source_path !== null
            ? $this->dotGet($decoded, $this->source_path)
            : $decoded;

        if (!is_array($collection) || !array_is_list($collection)) {
            throw new RuntimeException(
                "MapMiddleware: could not find an indexed collection at "
                . "'{$this->source_attr}'"
                . ($this->source_path !== null ? ".{$this->source_path}" : '')
                . ".",
            );
        }

        $accumulator = new MapAccumulator();
        $iterations  = min(count($collection), $this->max_iterations);

        for ($i = 0; $i < $iterations; $i++) {
            $innerRequest = $request
                ->withAttribute($this->item_attr,        $collection[$i])
                ->withAttribute($this->accumulator_attr, $accumulator)
                ->withAttribute('__pc',                  0);

            /** @var RequestHandlerInterface $loop */
            $loop = ($this->handlerFactory)();
            $loop->handle($innerRequest);
        }

        return $handler->handle(
            $request->withAttribute($this->result_attr, $accumulator->all()),
        );
    }

    // -------------------------------------------------------------------------

    private function dotGet(mixed $data, string $path): mixed
    {
        foreach (explode('.', $path) as $key) {
            if (!is_array($data) || !array_key_exists($key, $data)) {
                return null;
            }
            $data = $data[$key];
        }
        return $data;
    }
}
