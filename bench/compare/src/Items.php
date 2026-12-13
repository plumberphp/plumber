<?php

declare(strict_types=1);

namespace Bench;

final class Items
{
    /** @return list<array{id: int, name: string, price: float, tags: list<string>}> */
    public static function make(int $n): array
    {
        $items = [];
        for ($i = 0; $i < $n; $i++) {
            $items[] = ['id' => $i, 'name' => "Item {$i}", 'price' => $i + 0.5, 'tags' => ['a', 'b']];
        }

        return $items;
    }
}
