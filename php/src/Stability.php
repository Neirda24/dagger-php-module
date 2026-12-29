<?php

declare(strict_types=1);

namespace DaggerModule;

use Dagger\Attribute\DaggerObject;
use Dagger\Attribute\Doc;

#[DaggerObject]
#[Doc('A Composer minimum-stability')]
enum Stability: string
{
    case Stable = 'stable';
    case Rc = 'RC';
    case Beta = 'beta';
    case Alpha = 'alpha';
    case Dev = 'dev';
}
