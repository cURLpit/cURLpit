<?php

declare(strict_types=1);

namespace Curlpit\Core\Middleware;

use Curlpit\Core\Emitter;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\StreamFactoryInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * Emergency exit: sends an optional response straight to the client and ends the PHP
 * process with exit().
 *
 * Unlike HaltMiddleware, which returns a response that still travels back through the
 * middleware before it (logging, CORS and security headers, ...), Abort never returns:
 * nothing that comes after it in the pipeline, and nothing on the way back, runs.
 * That also means response headers added by outer middleware are missing from the answer.
 * Use it for the rare case where no further side effect may happen; use Halt otherwise.
 *
 * exit() still runs shutdown functions and destructors (it is not a hard kill).
 * Do not use it with long-running runtimes (Swoole, RoadRunner, FrankenPHP worker mode):
 * it would stop the whole worker, not only the request.
 *
 * Options (middleware.json), the same as HaltMiddleware but with a default status of 500:
 *   status_code  – static HTTP status (default 500)
 *   status_attr  – read the status from a request attribute instead
 *   body_attr    – write the value of a request attribute as the body (arrays as JSON)
 *   content_type – Content-Type header used together with body_attr (default text/plain)
 *
 * The two protected methods exist so that tests can replace them.
 */
class AbortMiddleware implements MiddlewareInterface
{
    public function __construct(
        private readonly ResponseFactoryInterface $responseFactory,
        private readonly int $status_code = 500,
        private readonly string|null $status_attr = null,
        private readonly ?StreamFactoryInterface $streamFactory = null,
        private readonly string|null $body_attr = null,
        private readonly string $content_type = 'text/plain; charset=utf-8',
    ) {}

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $response = $this->buildResponse($request);

        $this->emit($response);
        $this->terminate();

        // Only reached when terminate() has been overridden (tests).
        return $response;
    }

    /** Sends status, headers and body to the client. */
    protected function emit(ResponseInterface $response): void
    {
        (new Emitter())->emit($response);
    }

    /** Ends the request. */
    protected function terminate(): void
    {
        exit;
    }

    private function buildResponse(ServerRequestInterface $request): ResponseInterface
    {
        $status = $this->status_attr !== null
            ? (int) ($request->getAttribute($this->status_attr) ?? $this->status_code)
            : $this->status_code;

        // An abort must not fail on a bad status taken from an attribute.
        if ($status < 100 || $status > 599) {
            $status = 500;
        }

        $response = $this->responseFactory->createResponse($status);

        if ($this->body_attr !== null && $this->streamFactory !== null) {
            $value = $request->getAttribute($this->body_attr);
            $body  = is_scalar($value) || $value === null
                ? (string) $value
                : (json_encode($value, JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR) ?: '');

            $response = $response
                ->withHeader('Content-Type', $this->content_type)
                ->withBody($this->streamFactory->createStream($body));
        }

        return $response;
    }
}
