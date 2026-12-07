<?php

declare(strict_types=1);

namespace Curlpit\Core\Middleware;

use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\StreamFactoryInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * Halts the middleware pipeline immediately and returns a response.
 *
 * Options (middleware.json):
 *   status_code  – static HTTP status (default 200)
 *   status_attr  – read the status from a request attribute instead
 *   body_attr    – write the (stringified) value of a request attribute as the body
 *   content_type – Content-Type header used together with body_attr (default text/plain)
 */
class HaltMiddleware implements MiddlewareInterface
{
    public function __construct(
        private readonly ResponseFactoryInterface $responseFactory,
        private readonly int $status_code = 200,
        private readonly string|null $status_attr = null,
        private readonly ?StreamFactoryInterface $streamFactory = null,
        private readonly string|null $body_attr = null,
        private readonly string $content_type = 'text/plain; charset=utf-8',
    ) {}

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $status = $this->status_attr !== null
            ? (int) ($request->getAttribute($this->status_attr) ?? $this->status_code)
            : $this->status_code;

        $response = $this->responseFactory->createResponse($status);

        if ($this->body_attr !== null && $this->streamFactory !== null) {
            $value = $request->getAttribute($this->body_attr);
            $body  = is_scalar($value) || $value === null ? (string) $value : json_encode($value);
            $response = $response
                ->withHeader('Content-Type', $this->content_type)
                ->withBody($this->streamFactory->createStream($body));
        }

        return $response;
    }
}
