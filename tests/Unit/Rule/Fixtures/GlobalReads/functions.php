<?php

function globalReadsEcho(): void
{
	global $result;
	echo $result;
}

function globalReadsEchoGlobals(): void
{
	echo $GLOBALS['result'];
}

function globalReadsAssign(): void
{
	global $result;
	$result = 1;
}

function globalReadsAssignGlobals(): void
{
	$GLOBALS['result'] = 1;
}

function globalReadsAssignSome(): void
{
	global $result;
	if (rand(0, 1) === 1) {
		$result = 1;
	}
}

function globalReadsOuterAssign(): void
{
	globalReadsAssign();
}

function globalReadsOuterEcho(): void
{
	globalReadsEcho();
}

function globalReadsUnset(): void
{
	global $result;
	unset($result);
}

function globalReadsNothing(): void
{
	$result = 1;
	echo $result;
}

function globalReadsCycle(int $depth): void
{
	global $result;
	if ($depth > 0) {
		globalReadsCycle($depth - 1);
	}

	$result = 1;
}

function globalReadsDynamic(string $name): void
{
	$GLOBALS[$name] = 1;
}

function globalReadsEchoThenAssign(): void
{
	global $result;
	echo $result;
	$result = 1;
}

final class GlobalReadsMethods
{

	public static function assign(): void
	{
		global $result;
		$result = 1;
	}

}

function globalReadsStatic(): void
{
	global $result;
	static $result;
	echo $result;
}

function globalReadsRebound(): void
{
	global $result;
	$other = 1;
	$result = &$other;
}

function globalReadsAppend(): void
{
	global $result;
	$result .= 'x';
}

function globalReadsAppendGlobals(): void
{
	$GLOBALS['result'] .= 'x';
}

function globalReadsFill(&$value): void
{
	$value = 1;
}

function globalReadsFilled(): void
{
	global $result;
	globalReadsFill($result);
}

function globalReadsGoto(): void
{
	global $result;
	goto end;
	end:
	echo $result;
}

function globalReadsDeep1(): void
{
	globalReadsDeep2();
}

function globalReadsDeep2(): void
{
	globalReadsDeep3();
}

function globalReadsDeep3(): void
{
	globalReadsDeep4();
}

function globalReadsDeep4(): void
{
	globalReadsDeep5();
}

function globalReadsDeep5(): void
{
	global $result;
	echo $result;
}

class GlobalReadsLate
{

	public static function run(): void
	{
		static::assign();
	}

	public static function assign(): void
	{
		global $result;
		$result = 1;
	}

}

function globalReadsLocalThenGlobals(): void
{
	global $result;
	$result = 1;
	echo $GLOBALS['result'];
}

function globalReadsOther(): void
{
	global $title;
	echo $title;
	$GLOBALS['title'] = 'y';
}

final class GlobalReadsConstructed
{

	public function __construct()
	{
		$this->assign();
	}

	private function assign(): void
	{
		global $result;
		$result = 1;
	}

}
