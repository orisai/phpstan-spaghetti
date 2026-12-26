<?php

$first = 1;
/** @var int $returned */
$returned = anything();
/** @phpstan-var int $specific */
$specific = anything();
$closure = static function () {
	/** @var int $inClosure */
	$inClosure = anything();

	return $inClosure;
};
$count = $closure();
$arrow = static fn () => (static function () {
	/** @var int $inArrow */
	$inArrow = anything();

	return $inArrow;
})();
$limit = $arrow();
$bound = anything();
assert(is_int($bound));
echo $undefined; // @phpstan-ignore variable.undefined
