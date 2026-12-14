<?php
/**
 * @orisai-spaghetti-var-out int $info
 * @orisai-spaghetti-var-out int $maybe
 */
getimagesize('x.png', $info);
if (rand(0, 1) === 1) {
	getimagesize('y.png', $maybe);
}
