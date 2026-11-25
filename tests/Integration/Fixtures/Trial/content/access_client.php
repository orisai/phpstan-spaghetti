<?php declare(strict_types = 1);

require_once __DIR__ . '/../template/init.php';

use App\Model\Forms\ProjectFormFacade;
use function Marketvision\service;

/** @var ProjectFormFacade $facade */
$facade = service('facade');
$ids = [1758, 3072, 3092];
include __DIR__ . '/access_list.php';
echo $count;
include __DIR__ . '/access_header.php';
/** @var list<int> $sorted */
echo count($sorted);
