<?php
/**
 * @orisai-spaghetti-var-out mixed $sort
 */
$sort = [3, 1];
sort($sort);
$rsort = [3, 1];
rsort($rsort);
$usort = [3, 1];
usort($usort, static fn (int $a, int $b): int => $a <=> $b);
$uasort = [3, 1];
uasort($uasort, static fn (int $a, int $b): int => $a <=> $b);
$uksort = [3, 1];
uksort($uksort, static fn (int $a, int $b): int => $a <=> $b);
$asort = [3, 1];
asort($asort);
$arsort = [3, 1];
arsort($arsort);
$ksort = [3, 1];
ksort($ksort);
$krsort = [3, 1];
krsort($krsort);
$natsort = ['b', 'a'];
natsort($natsort);
$natcasesort = ['b', 'a'];
natcasesort($natcasesort);
$push = [1];
array_push($push, 2);
$pushAlone = [1];
array_push($pushAlone);
$unshift = [1];
array_unshift($unshift, 2);
$pop = [1];
array_pop($pop);
$shift = [1];
array_shift($shift);
$shuffle = [1, 2];
shuffle($shuffle);
$splice = [1, 2];
array_splice($splice, 1);
$walk = [1, 2];
array_walk($walk, static function (int $value): void {
});
$walkByReference = [1, 2];
array_walk($walkByReference, static function (int &$value): void {
	$value++;
});
$end = [1, 2];
end($end);
$reset = [1, 2];
reset($reset);
$settype = 1;
settype($settype, 'string');
$matched = 1;
preg_match('~a~', 'a', $matched);
$info = 1;
getimagesize('x.png', $info);
getimagesize('y.png', $fresh);
if (rand(0, 1) === 1) {
	getimagesize('z.png', $sometimes);
}

$promised = 1;
spaghettiFlowPromise($promised);
$unpromised = 1;
spaghettiFlowNoPromise($unpromised);
echo 'end';
