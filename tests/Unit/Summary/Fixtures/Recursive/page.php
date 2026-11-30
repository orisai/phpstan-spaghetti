<?php
/** @var Json $config */
$config = json_decode('{"a": [1, {"b": null}]}', true);
include __DIR__ . '/a.php';
echo json_encode($result);
