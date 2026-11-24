<?php
unset($refilled);
$refilled[] = 'again';
$handle = new stdClass();
unset($handle);
unset($given);
unset($_GET['a'], $_GET['b']);
unset($_POST['c']);
if (rand(0, 1) === 1) {
	unset($conditional);
}
