<?php

declare(strict_types=1);

namespace Fixture\Failing\Tests;

use PHPUnit\Framework\TestCase;

final class FailingTest extends TestCase
{
    public function testFails(): void
    {
        self::assertSame(1, 2);
    }
}
