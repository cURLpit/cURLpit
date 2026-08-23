<?php

declare(strict_types=1);

namespace Curlpit\Core;

/**
 * Mutable accumulator for MapMiddleware iterations.
 *
 * Follows the same pattern as LoopContext: the object reference is stored
 * as a request attribute once, and CollectMiddleware mutates it directly
 * so results survive across PSR-7 immutable request chains.
 */
final class MapAccumulator
{
    private array $items = [];

    public function push(array $item): void
    {
        $this->items[] = $item;
    }

    public function all(): array
    {
        return $this->items;
    }
}
