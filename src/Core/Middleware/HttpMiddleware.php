<?php

declare(strict_types=1);

namespace Curlpit\Core\Middleware;

use Curlpit\Core\Interpolator;
use Curlpit\Core\LoopContext;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use RuntimeException;

/**
 * Makes an outgoing HTTP request as part of the middleware pipeline.
 *
 * URL, headers and body support token interpolation via Interpolator:
 * - {attr:key}             → request attribute
 * - {attr:key.nested.path} → dot-notation into array attributes
 * - {context:key}          → LoopContext value
 * - {env:VAR_NAME}         → environment variable
 *
 * Transport priority: Guzzle → cURL → file_get_contents → exception
 *
 * Constructor parameter names are snake_case for middleware.json autowire
 * compatibility (e.g. store_response_as maps directly to the JSON key).
 *
 * Example configuration (middleware.json):
 *
 * {
 *   "Curlpit\\Core\\Middleware\\HttpMiddleware": {
 *     "url":               "https://api.example.com/users/{attr:current_post.userId}",
 *     "method":            "GET",
 *     "headers": {
 *       "x-api-key":       "{env:MY_API_KEY}",
 *       "Authorization":   "Bearer {env:MY_TOKEN}"
 *     },
 *     "store_response_as": "user_raw",
 *     "store_status_as":   "user_status",
 *     "timeout":           10
 *   }
 * }
 */
class HttpMiddleware implements MiddlewareInterface
{
    private string $url;
    private string $method;
    /** @var array<string, string> */
    private array $headers;
    private string|null $body;
    private string $storeResponseAs;
    private string|null $storeStatusAs;
    private int $timeout;
    private Interpolator $interpolator;

    /**
     * @param array<string, string> $headers
     */
    public function __construct(
        string $url,
        string $method = 'GET',
        array $headers = [],
        string|null $body = null,
        string $store_response_as = 'http_response',
        string|null $store_status_as = null,
        int $timeout = 10,
        Interpolator $interpolator = new Interpolator(),
    ) {
        $this->url             = $url;
        $this->method          = strtoupper($method);
        $this->headers         = $headers;
        $this->body            = $body;
        $this->storeResponseAs = $store_response_as;
        $this->storeStatusAs   = $store_status_as;
        $this->timeout         = $timeout;
        $this->interpolator    = $interpolator;
    }

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $ctx = $request->getAttribute('__loop_context') ?? new LoopContext();

        $url     = (string) $this->interpolator->resolve($this->url, $request, $ctx);
        $body    = $this->body !== null
            ? (string) $this->interpolator->resolve($this->body, $request, $ctx)
            : null;
        $headers = array_map(
            fn(string $v) => (string) $this->interpolator->resolve($v, $request, $ctx),
            $this->headers,
        );

        [$responseBody, $statusCode] = $this->send($url, $this->method, $headers, $body);

        $request = $request->withAttribute($this->storeResponseAs, $responseBody);

        if ($this->storeStatusAs !== null) {
            $request = $request->withAttribute($this->storeStatusAs, $statusCode);
        }

        return $handler->handle($request);
    }

    // -------------------------------------------------------------------------
    // Transport: Guzzle → cURL → file_get_contents → exception
    // -------------------------------------------------------------------------

    /**
     * @param  array<string, string> $headers
     * @return array{0: string, 1: int}
     */
    private function send(string $url, string $method, array $headers, string|null $body): array
    {
        if (class_exists(\GuzzleHttp\Client::class)) {
            return $this->sendWithGuzzle($url, $method, $headers, $body);
        }

        if (extension_loaded('curl')) {
            return $this->sendWithCurl($url, $method, $headers, $body);
        }

        if (ini_get('allow_url_fopen')) {
            return $this->sendWithFileGetContents($url, $method, $headers, $body);
        }

        throw new RuntimeException(
            'HttpMiddleware: no transport available. '
            . 'Install guzzlehttp/guzzle, enable the cURL extension, or set allow_url_fopen=On in php.ini.',
        );
    }

    // -- Guzzle ---------------------------------------------------------------

    /**
     * @param array<string, string> $headers
     * @return array{0: string, 1: int}
     */
    private function sendWithGuzzle(string $url, string $method, array $headers, string|null $body): array
    {
        $client  = new \GuzzleHttp\Client(['timeout' => $this->timeout]);
        $options = ['headers' => $headers];

        if ($body !== null) {
            $options['body'] = $body;
        }

        $response   = $client->request($method, $url, $options);
        $statusCode = $response->getStatusCode();
        $bodyString = (string) $response->getBody();

        return [$bodyString, $statusCode];
    }

    // -- cURL -----------------------------------------------------------------

    /**
     * @param array<string, string> $headers
     * @return array{0: string, 1: int}
     */
    private function sendWithCurl(string $url, string $method, array $headers, string|null $body): array
    {
        $ch = curl_init();

        curl_setopt_array($ch, [
            CURLOPT_URL            => $url,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => $this->timeout,
            CURLOPT_CUSTOMREQUEST  => $method,
            CURLOPT_HTTPHEADER     => $this->formatHeadersForCurl($headers),
            CURLOPT_FOLLOWLOCATION => true,
        ]);

        if ($body !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
        }

        $response   = curl_exec($ch);
        $statusCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $error      = curl_error($ch);
        curl_close($ch);

        if ($response === false) {
            throw new RuntimeException("HttpMiddleware cURL error: $error");
        }

        return [(string) $response, $statusCode];
    }

    /**
     * @param  array<string, string> $headers
     * @return list<string>
     */
    private function formatHeadersForCurl(array $headers): array
    {
        $result = [];
        foreach ($headers as $name => $value) {
            $result[] = "$name: $value";
        }
        return $result;
    }

    // -- file_get_contents ----------------------------------------------------

    /**
     * @param array<string, string> $headers
     * @return array{0: string, 1: int}
     */
    private function sendWithFileGetContents(string $url, string $method, array $headers, string|null $body): array
    {
        $httpContext = [
            'method'        => $method,
            'header'        => $this->formatHeadersForStream($headers),
            'timeout'       => $this->timeout,
            'ignore_errors' => true,
        ];

        if ($body !== null) {
            $httpContext['content'] = $body;
        }

        $context  = stream_context_create(['http' => $httpContext]);
        $response = file_get_contents($url, false, $context);

        if ($response === false) {
            throw new RuntimeException("HttpMiddleware: file_get_contents failed for $url");
        }

        $statusCode = $this->parseStatusCodeFromHeaders($http_response_header ?? []);

        return [$response, $statusCode];
    }

    // -- Helpers --------------------------------------------------------------

    /**
     * @param array<string, string> $headers
     */
    private function formatHeadersForStream(array $headers): string
    {
        $lines = [];
        foreach ($headers as $name => $value) {
            $lines[] = "$name: $value";
        }
        return implode("\r\n", $lines);
    }

    /**
     * Parses HTTP status code from $http_response_header populated by
     * file_get_contents with a stream context.
     *
     * @param list<string> $responseHeaders
     */
    private function parseStatusCodeFromHeaders(array $responseHeaders): int
    {
        foreach ($responseHeaders as $header) {
            if (preg_match('/^HTTP\/\d+(?:\.\d+)?\s+(\d{3})/', $header, $matches)) {
                return (int) $matches[1];
            }
        }
        return 0;
    }
}
