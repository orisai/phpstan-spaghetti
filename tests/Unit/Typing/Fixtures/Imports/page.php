<?php

require_once __DIR__ . '/lib.php';

use Tests\OriPhpstan\Spaghetti\Unit\Summary\Fixtures\Zoo\Model\Box;
use Tests\OriPhpstan\Spaghetti\Unit\Summary\Fixtures\Zoo\Model\ProjectFormFacade;
use function PHPStan\Testing\assertType;

/** @var ProjectFormFacade $facade */
$facade = lib();
/** @var Box<ProjectFormFacade> $box */
$box = lib();
assertType('Tests\OriPhpstan\Spaghetti\Unit\Summary\Fixtures\Zoo\Model\ProjectFormFacade', $facade);
include __DIR__ . '/part.php';
