<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Spaghetti\Integration;

final class ClassPhpDocDependenciesTest extends PhpDocDependenciesCase
{

	private const Documented = 'lib/Documented.php';

	protected function edits(): iterable
	{
		yield from $this->editsOfAFunction('method', self::Documented, 3, 1, 0, 0);

		foreach ([
			'@var of a class constant' => ['@var int the constant', '@var int|string the constant'],
			'@var of a property' => ['@var int the property', '@var string the property'],
			'@phpstan-var of a property' => [
				'@phpstan-var int the specific property',
				'@phpstan-var string the specific property',
			],
			'@property of a class' => ['@property int', '@property string'],
			'@method of a class' => ['@method int', '@method string'],
			'@template of a class' => ['@template T of int', '@template T of string'],
			'@phpstan-type of a class' => ['array{id: int}', 'array{id: string}'],
		] as $name => [$code, $edited]) {
			yield $name => [self::Documented, $code, $edited, 3, self::Told];
		}
	}

}
