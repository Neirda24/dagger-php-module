<?php

declare(strict_types=1);

namespace Fixture\Failing;

final class WrongType
{
    public function name(): string
    {
        return 42;
    }
}
