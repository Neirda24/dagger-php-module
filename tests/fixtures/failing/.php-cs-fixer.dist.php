<?php

declare(strict_types=1);

use PhpCsFixer\Config;
use PhpCsFixer\Finder;

return (new Config())
    ->setRiskyAllowed(false)
    ->setRules(['@PER-CS2.0' => true])
    ->setFinder(Finder::create()->in(__DIR__ . '/src'));
