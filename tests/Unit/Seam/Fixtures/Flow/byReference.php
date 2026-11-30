<?php
/**
 * @var-out list<int> $sorted
 * @var-out int $matched
 * @var-out int $info
 * @var-out int $promised
 * @var-out int $unpromised
 * @var-out int $ended
 */
$sorted = [3, 1];
sort($sorted);
$matched = 1;
preg_match('~a~', 'a', $matched);
$info = 1;
getimagesize('x.png', $info);
$promised = 1;
spaghettiFlowPromise($promised);
$unpromised = 1;
spaghettiFlowNoPromise($unpromised);
$ended = 1;
if (rand(0, 1) === 1) {
	$ended = 2;
	spaghettiFlowStop();
}
echo 'end';
