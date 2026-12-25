<?php
$x = 'text';
$rows = ['text'];
include __DIR__ . '/after_declare.php';
include __DIR__ . '/after_use.php';
include __DIR__ . '/after_html.php';
include __DIR__ . '/after_comment.php';
include __DIR__ . '/before_text.php';
include __DIR__ . '/own_assignment.php';
include __DIR__ . '/own_foreach.php';
include __DIR__ . '/own_static.php';
include __DIR__ . '/own_global.php';
include __DIR__ . '/later.php';
include __DIR__ . '/output.php';
include __DIR__ . '/on_namespace.php';
include __DIR__ . '/empty_namespace.php';
include __DIR__ . '/multi_line.php';
echo $made;
