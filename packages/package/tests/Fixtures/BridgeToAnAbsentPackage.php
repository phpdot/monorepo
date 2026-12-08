<?php

declare(strict_types=1);

namespace PHPdot\Package\Tests\Fixtures;

use PHPdot\Container\Attribute\Binds;
use PHPdot\Container\Attribute\Scoped;
use PHPdot\Package\Tests\NotInstalled\ContractOfAnAbsentPackage;

#[Scoped]
#[Binds(ContractOfAnAbsentPackage::class)]
final class BridgeToAnAbsentPackage implements ContractOfAnAbsentPackage {}
