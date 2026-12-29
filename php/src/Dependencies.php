<?php

declare(strict_types=1);

namespace DaggerModule;

use Dagger\Attribute\DaggerObject;
use Dagger\Attribute\Doc;

#[DaggerObject]
#[Doc('How Composer installs the dependencies')]
enum Dependencies: string
{
    #[Doc('composer install')]
    case Locked = 'locked';

    #[Doc('composer update --prefer-lowest --prefer-stable')]
    case Lowest = 'lowest';

    #[Doc('composer update --prefer-stable')]
    case Highest = 'highest';
}
