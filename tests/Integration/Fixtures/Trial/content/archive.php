<?php declare(strict_types = 1);

require_once __DIR__ . '/../template/init.php';

use App\Report\Totals;
use function App\service;

/** @var Totals $totals */
$totals = service('totals');
$totals->setLang('cs');
include __DIR__ . '/shared_value.php';
