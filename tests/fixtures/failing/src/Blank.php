<?php

declare(strict_types=1);

namespace Fixture\Failing;

final class Blank
{
    public function isBlank(string $value): bool
    {
        return empty($value);
    }
}
