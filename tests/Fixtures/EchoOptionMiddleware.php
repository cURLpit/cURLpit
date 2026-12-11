<?php

declare(strict_types=1);

namespace Curlpit\Tests\Fixtures;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

/** Exposes the (autowired) "value" option as the "echo" attribute. */
final class EchoOptionMiddleware implements MiddlewareInterface
{
    public function __construct(private readonly string $value) {}

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        return $handler->handle($request->withAttribute('echo', $this->value));
    }
}
