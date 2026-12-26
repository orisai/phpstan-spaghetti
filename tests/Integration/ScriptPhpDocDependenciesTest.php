<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Spaghetti\Integration;

final class ScriptPhpDocDependenciesTest extends PhpDocDependenciesCase
{

	private const Included = 'scripts/included.php';

	private const Describing = 'scripts/Describing.php';

	protected function edits(): iterable
	{
		yield from $this->editsOfAFunction('function', 'scripts/functions.php', 4, 2, 1, 1);

		foreach ([
			'@var at the top level' => ['/** @var int $returned */', '/** @var string $returned */'],
			'@phpstan-var at the top level' => [
				'/** @phpstan-var int $specific */',
				'/** @phpstan-var string $specific */',
			],
			'@var in a closure' => ['/** @var int $inClosure */', '/** @var string $inClosure */'],
			'@var in an arrow function' => ['/** @var int $inArrow */', '/** @var string $inArrow */'],
		] as $name => [$code, $edited]) {
			yield $name => [self::Included, $code, $edited, 4, self::Walked];
		}

		yield 'an assert() at the top level' => [
			self::Included,
			'assert(is_int($bound))',
			'assert(is_string($bound))',
			4,
			self::Walked,
		];

		yield '@phpstan-ignore at the top level' => [
			self::Included,
			' // @phpstan-ignore variable.undefined',
			'',
			1,
			self::Same,
		];

		yield 'the header of an included file not analysed' => [
			'lib/foreign.php',
			'/** @var int $returned */',
			'/** @var string $returned */',
			1,
			self::Walked,
		];

		yield '@return of a method of a trait' => [
			self::Describing,
			'@return int the described',
			'@return string the described',
			4,
			self::Walked,
		];

		yield '@var in a body of a trait' => [
			self::Describing,
			'/** @var int $returned */',
			'/** @var string $returned */',
			2,
			self::Walked,
		];
	}

}
