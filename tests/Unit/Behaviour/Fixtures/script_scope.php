<?php
$outer = 'global';

function orisai_spaghetti_scope(): string
{
	include __DIR__ . '/scope_inner.php';

	return $inner;
}

echo orisai_spaghetti_scope();
echo '|';
echo isset($inner) ? 'inner leaked' : 'inner local';
echo '|';
include __DIR__ . '/scope_inner.php';
echo $inner;
