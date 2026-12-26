<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Spaghetti\Unit\Summary;

use OriPhpstan\Spaghetti\Seam\BuildWorkers;
use OriPhpstan\Spaghetti\Summary\EntryUnions;
use OriPhpstan\Spaghetti\Summary\TypeDescriptions;
use PHPStan\Testing\PHPStanTestCase;
use Tests\OriPhpstan\Spaghetti\Extension;
use function array_keys;
use function range;
use function sprintf;

final class EntryUnionsTest extends PHPStanTestCase
{

	/**
	 * @return iterable<string, array{string, bool}>
	 */
	public static function provideTypes(): iterable
	{
		yield 'strings' => ["'Page %d'", true];
		yield 'shapes' => ["array{array{id: %d, 'a-b'?: 'it\\'s', list: list<int<0, max>>|null}}", true];
		yield 'floats' => ['%d.5', true];
		yield 'class names' => ["class-string<stdClass>|'a%d'", false];
		yield 'objects' => ['array{%d, stdClass}', false];
		yield 'constants' => ['array{%d, stdClass::A}', false];
	}

	/**
	 * @dataProvider provideTypes
	 */
	public function testAUnionIsKeptUnlessADeclarationMayChangeIt(string $format, bool $kept): void
	{
		$types = [];
		foreach (range(1, 20) as $number) {
			$types[] = sprintf($format, $number);
		}

		$descriptions = self::getContainer()->getByType(TypeDescriptions::class);
		$unions = new EntryUnions($descriptions, self::getContainer()->getByType(BuildWorkers::class));
		$unions->start([]);
		$union = $unions->of($types);

		self::assertSame($descriptions->union($types), $union);
		self::assertCount($kept ? 1 : 0, $unions->getKept());
	}

	public function testAKeptUnionAnswersALaterBuildThatAsksForIt(): void
	{
		$types = [];
		foreach (range(1, 20) as $number) {
			$types[] = sprintf("'Page %d'", $number);
		}

		$unions = self::unions();
		$unions->start([]);
		$unions->of($types);
		$key = array_keys($unions->getKept())[0];

		$unions->start([$key => 'string', 'another' => 'int']);
		self::assertSame('string', $unions->of($types));
		self::assertSame([$key => 'string'], $unions->getKept());
	}

	public function testAUnionOfAFewTypesIsNotKept(): void
	{
		$unions = self::unions();
		$unions->start([]);

		self::assertSame('1|2', $unions->of(['1', '2']));
		self::assertSame([], $unions->getKept());
	}

	public function testPreparedUnionsAreTheOnesTheTypesHave(): void
	{
		$entries = [];
		foreach (['a', 'b', 'c'] as $variable) {
			foreach (range(1, 70) as $number) {
				$entries['file'][$variable][] = sprintf("array{%s: 'Page %d'}", $variable, $number);
			}
		}

		$entries['file']['d'] = ['1', '2'];
		$prepared = self::unions();
		$prepared->start([]);
		$prepared->prepare($entries);
		$unions = self::unions();
		$unions->start([]);
		foreach ($entries['file'] as $types) {
			self::assertSame($unions->of($types), $prepared->of($types));
		}

		self::assertSame($unions->getKept(), $prepared->getKept());
	}

	private static function unions(): EntryUnions
	{
		return new EntryUnions(
			self::getContainer()->getByType(TypeDescriptions::class),
			self::getContainer()->getByType(BuildWorkers::class),
		);
	}

	public static function getAdditionalConfigFiles(): array
	{
		return Extension::configs();
	}

}
