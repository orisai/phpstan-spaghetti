<html>
<?php
// first
$a = 'new';
include __DIR__ . '/part.php';
?>
<p><?= 'new' ?></p>
<?php include __DIR__ . '/part.php'; ?>
<p><?= $a . 'new' ?></p>
