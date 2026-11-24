<?php
unset($refilled);
$refilled[] = 'again';
$handle = new stdClass();
unset($handle);
unset($given);
unset($_GET['a'], $_GET['b']);
unset($_POST['c']);
if ($condition) {
	unset($conditional);
}
