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

    /**
     * @return list<string> the command that installs the dependencies
     */
    public function install(): array
    {
        return self::Locked === $this ? ['composer', 'install'] : $this->update();
    }

    /**
     * @return list<string> the command that picks the versions, when composer.lock does not
     */
    public function update(): array
    {
        return match ($this) {
            self::Locked => ['composer', 'update'],
            self::Lowest => ['composer', 'update', '--prefer-lowest', '--prefer-stable'],
            self::Highest => ['composer', 'update', '--prefer-stable'],
        };
    }
}
