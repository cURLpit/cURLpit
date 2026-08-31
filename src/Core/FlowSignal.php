<?php

declare(strict_types=1);

namespace Curlpit\Core;

/**
 * Mutable flow control signal for loop/map iterations.
 *
 * Follows the same pattern as LoopContext and MapAccumulator:
 * the object reference is stored as a request attribute once,
 * and BreakMiddleware / ContinueMiddleware mutate it directly –
 * without violating PSR-7 immutability.
 *
 * MapMiddleware and LoopMiddleware read this signal after each
 * iteration to decide whether to break or continue.
 */
final class FlowSignal
{
    private bool $break    = false;
    private bool $continue = false;

    public function triggerBreak(): void
    {
        $this->break = true;
    }

    public function triggerContinue(): void
    {
        $this->continue = true;
    }

    public function isBreak(): bool
    {
        return $this->break;
    }

    public function isContinue(): bool
    {
        return $this->continue;
    }

    public function reset(): void
    {
        $this->break    = false;
        $this->continue = false;
    }
}
