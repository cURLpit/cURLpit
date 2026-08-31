<?php

declare(strict_types=1);

namespace Curlpit\Core\Middleware;

use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * Halts the middleware pipeline immediately.
 *
 * Unlike NoopMiddleware, HaltMiddleware does NOT call the next handler –
 * it returns a response directly, terminating the pipeline at this point.
 *
 * Analogous to HLT in assembly: stop execution, return control.
 *
 * The optional $status_attr allows the HTTP status code to be read
 * from a request attribute set by a previous middleware, making the
 * halt condition-aware without requiring a JumpMiddleware wrapper.
 *
 * Example configuration (middleware.json):
 *
 * {
 *   "Curlpit\\Core\\Middleware\\HaltMiddleware": {
 *     "status_code": 204,
 *     "status_attr": "api_status"
 *   }
 * }
 */
class HaltMiddleware implements MiddlewareInterface
{
    public function __construct(
        private readonly ResponseFactoryInterface $responseFactory,
        private readonly int $status_code = 200,
        private readonly string|null $status_attr = null,
    ) {}

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $status = $this->status_attr !== null
            ? (int) ($request->getAttribute($this->status_attr) ?? $this->status_code)
            : $this->status_code;

        return $this->responseFactory->createResponse($status);
    }
}
