<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Spaghetti\Unit\PhpstanApi;

use PhpParser\Node\Name;
use PHPStan\Reflection\ReflectionProvider;
use PHPStan\Testing\PHPStanTestCase;
use PHPStan\Type\FunctionParameterOutTypeExtension;
use ReflectionClass;
use function array_map;

/**
 * What PHPStan exposes for a by-reference parameter: how it is passed, its out type, the parameter-out extensions
 * claiming it; the tracing core's scope feed and FileFlow::promises() decide a certain write from these.
 */
final class ParameterOutTypeTest extends PHPStanTestCase
{

	/**
	 * @return iterable<string, array{string, int, string, bool, list<string>}>
	 */
	public static function provideParameters(): iterable
	{
		yield 'preg_match' => ['preg_match', 2, 'createsNewVariable', true, ['PregMatchParameterOutTypeExtension']];
		yield 'sort' => ['sort', 0, 'readsArgument', false, []];
		yield 'parse_str' => ['parse_str', 1, 'createsNewVariable', true, ['ParseStrParameterOutTypeExtension']];
		yield 'exec' => ['exec', 1, 'createsNewVariable', true, []];
		yield 'getimagesize' => ['getimagesize', 1, 'createsNewVariable', false, []];
		yield 'user function with @param-out' => ['spaghettiFill', 0, 'createsNewVariable', true, []];
		yield 'user function without @param-out' => ['spaghettiMaybeFill', 0, 'createsNewVariable', false, []];
	}

	/**
	 * @param list<string> $extensions
	 *
	 * @dataProvider provideParameters
	 */
	public function testByReferenceParameter(
		string $function,
		int $index,
		string $passed,
		bool $outType,
		array $extensions
	): void
	{
		require_once __DIR__ . '/../Rule/Fixtures/Overwrites/functions.php';
		$reflection = self::getContainer()->getByType(ReflectionProvider::class)->getFunction(
			new Name($function),
			null,
		);
		$parameter = $reflection->getVariants()[0]->getParameters()[$index];
		self::assertSame(
			$passed,
			$parameter->passedByReference()->createsNewVariable() ? 'createsNewVariable' : 'readsArgument',
		);
		self::assertTrue($parameter->passedByReference()->yes());
		self::assertSame($outType, $parameter->getOutType() !== null);

		$supporting = [];
		foreach (self::getContainer()->getServicesByTag('phpstan.functionParameterOutTypeExtension') as $extension) {
			self::assertInstanceOf(FunctionParameterOutTypeExtension::class, $extension);
			if ($extension->isFunctionSupported($reflection, $parameter)) {
				$supporting[] = $extension;
			}
		}

		self::assertSame($extensions, array_map(
			static fn (object $extension): string => (new ReflectionClass($extension))->getShortName(),
			$supporting,
		));
	}

}
