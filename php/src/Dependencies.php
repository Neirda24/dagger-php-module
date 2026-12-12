<?php

declare(strict_types=1);

namespace DaggerModule;

/** How Composer installs the dependencies, as the dependencies setting names it. */
enum Dependencies: string
{
    case Locked = 'locked';
    case Lowest = 'lowest';
    case Highest = 'highest';
}
