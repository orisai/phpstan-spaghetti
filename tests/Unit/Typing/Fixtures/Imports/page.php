<?php

require_once __DIR__ . '/lib.php';

use Tests\OriPhpstan\Spaghetti\Unit\Summary\Fixtures\Zoo\Model\Box;
use Tests\OriPhpstan\Spaghetti\Unit\Summary\Fixtures\Zoo\Model\CatalogFacade;
use function PHPStan\Testing\assertType;

/** @var CatalogFacade $facade */
$facade = lib();
/** @var Box<CatalogFacade> $box */
$box = lib();
assertType('Tests\OriPhpstan\Spaghetti\Unit\Summary\Fixtures\Zoo\Model\CatalogFacade', $facade);
include __DIR__ . '/part.php';
