<?php

declare(strict_types=1);

namespace Fixture\Library;

final class Calculator
{
    /**
     * @param numeric-string $a
     * @param numeric-string $b
     *
     * @return numeric-string
     */
    public function add(string $a, string $b): string
    {
        return bcadd($a, $b);
    }
}
