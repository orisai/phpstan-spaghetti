<html>
<?php
// first
$a = 'old';
include __DIR__ . '/part.php';
?>
<p><?= 'old' ?></p>
<?php include __DIR__ . '/part.php'; ?>
<p><?= $a . 'old' ?></p>
