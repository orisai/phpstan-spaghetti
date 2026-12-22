<?php
$show = static function ($value): void {
};
for ($i = 0; $i < 2; $i++) {
	echo $codes[$i];
	$show($codes[$i]);
	echo $codes[$i];
}
