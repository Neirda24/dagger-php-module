<?php

declare(strict_types=1);

namespace Fixture\Library\Tests;

use Fixture\Library\Calculator;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(Calculator::class)]
final class CalculatorTest extends TestCase
{
    public function testAddsIntegers(): void
    {
        self::assertSame('5', (new Calculator())->add('2', '3'));
    }

    public function testAddsBeyondFloatPrecision(): void
    {
        self::assertSame('10000000000000000000001', (new Calculator())->add('10000000000000000000000', '1'));
    }
}
