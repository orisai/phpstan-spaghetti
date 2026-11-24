<?php

namespace Elsewhere;

include_once __DIR__ . '/lib.php';

use Tests\OriPhpstan\Spaghetti\Unit\Summary\Fixtures\Zoo\Model\Facade;
use function PHPStan\Testing\assertType;

/** @var Facade $facade */
assertType('Tests\OriPhpstan\Spaghetti\Unit\Summary\Fixtures\Zoo\Model\Facade', $facade);
assertType('Tests\OriPhpstan\Spaghetti\Unit\Summary\Fixtures\Zoo\Model\Box<Tests\OriPhpstan\Spaghetti\Unit\Summary\Fixtures\Zoo\Model\ProjectFormFacade>', $box);
