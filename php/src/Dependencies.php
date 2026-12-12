<?php

declare(strict_types=1);

namespace DaggerModule;

use Dagger\Attribute\DaggerObject;
use Dagger\Attribute\Doc;

#[DaggerObject]
#[Doc('How Composer installs the dependencies')]
enum Dependencies: string
{
    #[Doc('composer install: the versions of composer.lock')]
    case Locked = 'locked';

    #[Doc('composer update --prefer-lowest --prefer-stable: the lowest versions composer.json allows')]
    case Lowest = 'lowest';

    #[Doc('composer update: the highest versions composer.json allows')]
    case Highest = 'highest';
}
