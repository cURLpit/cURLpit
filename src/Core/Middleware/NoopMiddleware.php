<?php

declare(strict_types=1);

namespace Curlpit\Core\Middleware;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * Does nothing – passes the request to the next handler unchanged.
 *
 * Used internally as a label anchor, e.g. by IfMiddleware to mark
 * the end of then/else branches in the program counter system.
 * Can also be used directly in middleware.json as a placeholder.
 */
class NoopMiddleware implements MiddlewareInterface
{
    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        return $handler->handle($request);
    }
}
