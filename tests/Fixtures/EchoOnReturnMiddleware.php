<?php

declare(strict_types=1);

namespace Curlpit\Tests\Fixtures;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

/** Marks that the response travelled back through it (written to STDERR, so it cannot disturb headers). */
final class EchoOnReturnMiddleware implements MiddlewareInterface
{
    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $response = $handler->handle($request);
        fwrite(STDERR, '[back]');

        return $response;
    }
}
