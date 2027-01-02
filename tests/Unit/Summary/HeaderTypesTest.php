<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Spaghetti\Unit\Summary;

use OriPhpstan\Spaghetti\Summary\HeaderTypes;
use PHPStan\Testing\PHPStanTestCase;
use Tests\OriPhpstan\Spaghetti\Extension;
use function implode;

final class HeaderTypesTest extends PHPStanTestCase
{

	/**
	 * @return iterable<string, array{list<string>, array{string, int}|null, array{string, int}|null}>
	 */
	public static function provideSignatures(): iterable
	{
		yield 'plain' => [['@return int', '@throws LogicException'], ['int', 1], ['LogicException', 2]];
		yield 'phpstan over the rest, whatever the order' => [
			['@phpstan-return int', '@psalm-return string', '@return mixed', '@phpstan-throws LogicException', '@throws Exception'],
			['int', 1],
			['LogicException', 4],
		];

		yield 'psalm over phan' => [['@psalm-return int', '@phan-real-return string', '@phan-return bool'], ['int', 1], null];
		yield 'the real return of phan' => [['@return string', '@phan-real-return int', '@phan-return bool'], ['int', 2], null];
		yield 'the last of the same' => [['@return string', '@return int'], ['int', 2], null];
		yield 'a throws tag PHPStan does not read' => [
			['@psalm-throws Exception', '@throws LogicException'],
			null,
			['LogicException', 2],
		];
	}

	/**
	 * @param list<string> $tags
	 * @param array{string, int}|null $returns
	 * @param array{string, int}|null $throws
	 *
	 * @dataProvider provideSignatures
	 */
	public function testTheSignatureIsOfTheTagsPhpstanTakes(array $tags, ?array $returns, ?array $throws): void
	{
		$signature = self::getContainer()->getByType(HeaderTypes::class)->signature(
			__DIR__ . '/../Rule/Fixtures/ArgumentReads/byref.php',
			["/**\n * " . implode("\n * ", $tags) . "\n */", 0, [], false],
		);
		self::assertNotNull($signature);
		self::assertSame($returns, $signature['returns']);
		self::assertSame($throws, $signature['throws']);
	}

	public static function getAdditionalConfigFiles(): array
	{
		return Extension::configs();
	}

}
