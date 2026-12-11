<?php

declare(strict_types=1);

/**
 * A Composer classmap of known fixture and source classes for ComposerDiscovery tests.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

use PHPdot\Attribute\Discovery\ComposerDiscovery;
use PHPdot\Attribute\Enum\StructureType;
use PHPdot\Attribute\Tests\Fixtures\Attributes\Route;
use PHPdot\Attribute\Tests\Fixtures\Classes\AnnotatedController;
use PHPdot\Attribute\Tests\Fixtures\Classes\AnnotatedEnum;
use PHPdot\Attribute\Tests\Fixtures\Classes\PlainClass;
use PHPdot\Attribute\Tests\Fixtures\Unmapped\UnmappedClass;

return [
    PlainClass::class => dirname(__DIR__, 3) . '/Classes/PlainClass.php',
    ComposerDiscovery::class => dirname(__DIR__, 5) . '/src/Discovery/ComposerDiscovery.php',
    Route::class => dirname(__DIR__, 3) . '/Attributes/Route.php',
    AnnotatedEnum::class => dirname(__DIR__, 3) . '/Classes/AnnotatedEnum.php',
    StructureType::class => dirname(__DIR__, 5) . '/src/Enum/StructureType.php',
    UnmappedClass::class => dirname(__DIR__, 3) . '/Unmapped/UnmappedClass.php',
    AnnotatedController::class => dirname(__DIR__, 3) . '/Classes/AnnotatedController.php',
];
