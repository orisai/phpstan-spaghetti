<?php declare(strict_types = 1);

require_once __DIR__ . '/../template/init.php';

use App\Model\CatalogFacade;
use function App\service;

/** @var CatalogFacade $facade */
$facade = service('facade');
$ids = [101, 202, 303];
include __DIR__ . '/orders_list.php';
echo $count;
include __DIR__ . '/orders_header.php';
/** @var list<int> $sorted */
echo count($sorted);
