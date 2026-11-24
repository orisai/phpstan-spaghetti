<?php
function orisai_spaghetti_never(): void
{
	exit(4);
}

echo 'before never|';
orisai_spaghetti_never();
echo 'after never';
