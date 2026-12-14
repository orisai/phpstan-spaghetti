<?php
/**
 * @orisai-spaghetti-var-out list<int> $sorted
 * @orisai-spaghetti-var-out int $matched
 * @orisai-spaghetti-var-out int $info
 * @orisai-spaghetti-var-out int $promised
 * @orisai-spaghetti-var-out int $unpromised
 * @orisai-spaghetti-var-out int $ended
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
