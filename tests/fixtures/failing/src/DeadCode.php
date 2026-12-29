<?php

declare(strict_types=1);

namespace Fixture\Failing;

final class DeadCode
{
    public function answer(): int
    {
        return 42;
    }

    private function unused(): void
    {
    }
}
