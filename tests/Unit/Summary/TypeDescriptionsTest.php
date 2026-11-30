<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Spaghetti\Unit\Summary;

use OriPhpstan\Spaghetti\Summary\TypeDescriptions;
use PhpParser\Node;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Name;
use PHPStan\Analyser\Scope;
use PHPStan\Testing\TypeInferenceTestCase;
use PHPStan\Type\MixedType;
use PHPStan\Type\Type;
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

	public static function getAdditionalConfigFiles(): array
	{
		return Extension::configs();
	}

}
