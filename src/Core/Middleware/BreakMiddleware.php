<?php

declare(strict_types=1);

namespace Curlpit\Core\Middleware;

use Curlpit\Core\FlowSignal;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use RuntimeException;

/**
 * Breaks out of the enclosing loop/map entirely.
 *
 * Mutates the FlowSignal object stored in __flow_signal by the
 * enclosing MapMiddleware / LoopMiddleware, triggering a break.
 * The enclosing loop detects this after the iteration completes
 * and terminates. The outer pipeline continues normally.
 *
 * Analogous to C's `break` statement inside a loop body.
 *
 * Example configuration (middleware.json):
 *
 * {
 *   "Curlpit\\Core\\Middleware\\BreakMiddleware": {}
 * }
 */
class BreakMiddleware implements MiddlewareInterface
{
    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $signal = $request->getAttribute('__flow_signal');

        if (!$signal instanceof FlowSignal) {
            throw new RuntimeException(
                'BreakMiddleware must be used inside a MapMiddleware or LoopMiddleware pipeline.',
            );
        }

        $signal->triggerBreak();

        return $handler->handle($request);
    }
}
