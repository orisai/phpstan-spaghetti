<?php declare(strict_types = 1);

require_once __DIR__ . '/../template/init.php';

use App\Rewards\SumRewards;
use function Marketvision\service;

/** @var SumRewards $sumRewards */
$sumRewards = service('rewards');
$sumRewards->setLang('cs');
include __DIR__ . '/computed_value.php';
