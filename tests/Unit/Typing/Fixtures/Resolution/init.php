<?php

define('SPAGHETTI_APP_DIR', __DIR__);
const SPAGHETTI_PARTS = __DIR__ . '/parts';
if (!defined('SPAGHETTI_NESTED')) {
	define('SPAGHETTI_NESTED', SPAGHETTI_APP_DIR . '/parts');
}
