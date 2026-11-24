<?php declare(strict_types = 1);

$x = 1;
include __DIR__ . '/part.php';
if ($x > 0) {
	include __DIR__ . '/part.php';
} elseif ($x < -5) {
	require __DIR__ . '/part.php';
} else {
	include_once __DIR__ . '/part.php';
}

if (rand(0, 1) === 1) include __DIR__ . '/part.php';
foreach ([1, 2] as $i) {
	include __DIR__ . '/part.php';
}

for ($i = 0; $i < 2; $i++) {
	include __DIR__ . '/part.php';
}

while (rand(0, 1) === 1) {
	include __DIR__ . '/part.php';
}

do {
	include __DIR__ . '/part.php';
} while (rand(0, 1) === 1);

switch ($x) {
	case 1:
		include __DIR__ . '/part.php';
		break;
	default:
		include __DIR__ . '/part.php';
}

try {
	include __DIR__ . '/part.php';
} catch (Throwable $e) {
	include __DIR__ . '/part.php';
} finally {
	include __DIR__ . '/part.php';
}

function positions_function(): int
{
	$x = 2;
	include __DIR__ . '/part.php';

	return $x;
}

final class Positions
{

	/** @var Closure(): int */
	public Closure $closure;

	public function __construct()
	{
		$this->closure = static function (): int {
			$x = 3;
			include __DIR__ . '/part.php';

			return $x;
		};
	}

	public function method(): int
	{
		$x = 4;
		include __DIR__ . '/part.php';

		return $x;
	}

	public static function staticMethod(): int
	{
		$x = 5;
		include __DIR__ . '/part.php';

		return $x;
	}

	/**
	 * @return Generator<int, int>
	 */
	public function generator(): Generator
	{
		$x = 6;
		include __DIR__ . '/part.php';
		yield $x;
	}

}

$value = (static function (): int {
	$x = 7;
	include __DIR__ . '/part.php';

	return $x;
})();
echo $value === 8 ? 'a' : 'b';
echo isset(array_map(static function (int $i): array {
	$x = $i;
	include __DIR__ . '/part.php';

	return [$x];
}, [1])[0]) ? 'y' : 'n';
$handlers = ['one' => static function (): int {
	$x = 8;
	include __DIR__ . '/part.php';

	return (static function (): int {
		$x = 9;
		include __DIR__ . '/part.php';

		return $x;
	})() + $x;
}];
echo $handlers['one']() > 1 ? 'more' : 'less';
$arrow = static fn (int $v): int => $v + positions_function();
echo $arrow(1) > 2 ? 'big' : 'small';
$matched = include __DIR__ . '/match.php';
$ternary = $x > 1 ? include __DIR__ . '/value.php' : 0;
$short = $x > 1 && (include __DIR__ . '/value.php') === 1;
$coalesced = (include __DIR__ . '/value.php') ?? null;
$name = 'part';
include __DIR__ . "/{$name}.php";
echo (new Positions())->method() + Positions::staticMethod() + (new Positions())->method();
echo (new class {

	public function run(): int
	{
		$x = 10;
		include __DIR__ . '/part.php';

		return $x;
	}

})->run();
echo $matched . $ternary . ($short ? 1 : 0) . $coalesced;
