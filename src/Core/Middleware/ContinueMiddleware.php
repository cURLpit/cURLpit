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
 * Skips the remainder of the current loop/map iteration.
 *
 * Mutates the FlowSignal object stored in __flow_signal by the
 * enclosing MapMiddleware / LoopMiddleware, triggering a continue.
 * The enclosing loop detects this after the iteration completes
 * and resets the signal before the next iteration begins.
 *
 * Analogous to C's `continue` statement inside a loop body.
 *
 * Example configuration (middleware.json):
 *
 * {
 *   "Curlpit\\Core\\Middleware\\ContinueMiddleware": {}
 * }
 */
class ContinueMiddleware implements MiddlewareInterface
{
    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $signal = $request->getAttribute('__flow_signal');

        if (!$signal instanceof FlowSignal) {
            throw new RuntimeException(
                'ContinueMiddleware must be used inside a MapMiddleware or LoopMiddleware pipeline.',
            );
        }

        $signal->triggerContinue();

        return $handler->handle($request);
    }
}
