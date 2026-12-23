<?php
/** @var int $either */
include __DIR__ . (rand(0, 1) === 1 ? '/middle.php' : '/../outside/contract.php');
