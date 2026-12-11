<?php

declare(strict_types=1);

namespace Curlpit\Tests\Fixtures;

use Curlpit\Core\Middleware\AbortMiddleware;
use Psr\Http\Message\ResponseInterface;

/** AbortMiddleware that records instead of emitting and exiting, so a test can look at the result. */
final class CapturingAbortMiddleware extends AbortMiddleware
{
    /** @var list<ResponseInterface> */
    public static array $emitted = [];
    public static int $terminated = 0;

    public static function reset(): void
    {
        self::$emitted    = [];
        self::$terminated = 0;
    }

    protected function emit(ResponseInterface $response): void
    {
        self::$emitted[] = $response;
    }

    protected function terminate(): void
    {
        self::$terminated++;
    }
}
