<?php

final class Describer
{

	use Describing;

}

$specific = (new Describer())->described();
include __DIR__ . '/seen.php';
