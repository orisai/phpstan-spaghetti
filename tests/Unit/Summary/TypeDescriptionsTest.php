<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Spaghetti\Unit\Summary;

use OriPhpstan\Spaghetti\Summary\TypeDescriptions;
use PhpParser\Node;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Name;
use PHPStan\Analyser\Scope;
use PHPStan\Testing\TypeInferenceTestCase;
use PHPStan\Type\MixedType;
use PHPStan\Type\NeverType;
use PHPStan\Type\Type;
use PHPStan\Type\TypeCombinator;
use PHPStan\Type\VerbosityLevel;
use Tests\OriPhpstan\Spaghetti\Extension;
use function strpos;

final class TypeDescriptionsTest extends TypeInferenceTestCase
{

	/**
	 * @return iterable<string, array{Type, string, bool}>
	 */
	public static function provideTypes(): iterable
	{
		$scope = null;
		self::processFile(
			__DIR__ . '/Fixtures/Zoo/zoo.php',
			static function (Node $node, Scope $nodeScope) use (&$scope): void {
				if ($node instanceof FuncCall && $node->name instanceof Name && $node->name->toString() === 'capture') {
					$scope = $nodeScope;
				}
			},
		);
		self::assertInstanceOf(Scope::class, $scope);
		$descriptions = self::getContainer()->getByType(TypeDescriptions::class);
		foreach ($scope->getDefinedVariables() as $name) {
			$exact = strpos($name, 'exact_') === 0;
			if (!$exact && strpos($name, 'mapped_') !== 0) {
				continue;
			}

			$type = $scope->getVariableType($name);

			yield $name => [$type, $descriptions->describe($type), $exact];
		}
	}

	/**
	 * @dataProvider provideTypes
	 */
	public function testTypesComeBackFromTheirDescription(Type $original, string $description, bool $exact): void
	{
		$descriptions = self::getContainer()->getByType(TypeDescriptions::class);
		$type = $descriptions->resolve($description);
		$message = $original->describe(VerbosityLevel::precise()) . ' as ' . $description;

		self::assertStringNotContainsString('*ERROR*', $original->describe(VerbosityLevel::precise()));
		self::assertNotInstanceOf(MixedType::class, $type, $message);
		self::assertTrue($exact ? $type->equals($original) : $type->isSuperTypeOf($original)->yes(), $message);
		self::assertSame($description, $descriptions->describe($type), $message);
		self::assertStringNotContainsString('Other\\Place', $description);
	}

	/**
	 * @return iterable<string, array{non-empty-list<string>}>
	 */
	public static function provideUnions(): iterable
	{
		yield 'one' => [["'a'"]];
		yield 'values' => [["'a'", "'b'", '1', '2', 'null']];
		yield 'values and what holds them' => [["'a'", "'b'", 'string', "'c'", '1', 'int<1, 5>', 'true', 'false']];
		yield 'shapes that do not merge' => [["array{array{id: 1, name: 'a'}}", "array{array{id: 2, name: 'b'}}"]];
		yield 'shapes that merge in another way in another order' => [[
			'array{1, 1}',
			'array{1, 2}',
			'array{1, 3}',
			'array{2, 3}',
		]];

		yield 'shapes with an optional key' => [['array{a: 1}', 'array{a: 1, b: 2}', 'array{}', 'array{b: 3}']];
		yield 'unions' => [["'a'|'b'", "'b'|'c'", "'d'|null"]];
		yield 'arrays' => [['array<int, string>', "array{'a'}", 'list<int>', 'non-empty-array<string, int>']];
		yield 'objects' => [['stdClass', 'DateTimeImmutable', 'DateTimeInterface', 'DateTime']];
		yield 'benevolent' => [['(int|string)', "'a'", '1', 'null']];
		yield 'mixed' => [["'a'", 'mixed', '1']];
	}

	/**
	 * @param non-empty-list<string> $types
	 *
	 * @dataProvider provideUnions
	 */
	public function testAUnionIsWhatOneTypeAfterAnotherGives(array $types): void
	{
		$descriptions = self::getContainer()->getByType(TypeDescriptions::class);
		$union = new NeverType();
		foreach ($types as $type) {
			$union = TypeCombinator::union($union, $descriptions->resolve($type));
		}

		self::assertSame($descriptions->describe($union), $descriptions->union($types));
	}

	public static function getAdditionalConfigFiles(): array
	{
		return Extension::configs();
	}

}
