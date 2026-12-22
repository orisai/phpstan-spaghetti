<?php
global $viaGlobal;
echo $viaGlobal . $GLOBALS['viaGlobals'];
echo $unread ?? 0;
function declared(): void
{
	global $viaDeclared;
	echo $viaDeclared;
}
