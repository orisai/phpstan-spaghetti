<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Spaghetti\Unit\Summary;

use OriPhpstan\Spaghetti\Summary\HeaderTags;
use PHPStan\Testing\PHPStanTestCase;

final class HeaderTagsTest extends PHPStanTestCase
{

	protected function setUp(): void
	{
		parent::setUp();

		// PHPStan's own phpdoc-parser has to be loaded before an older one of the vendor directory.
		self::getContainer();
	}

	/**
	 * @return iterable<string, array{string, int}>
	 */
	public static function provideLines(): iterable
	{
		yield 'one line' => ['/** @var int $x */', 0];
		yield 'a multi-line type' => ["/**\n * Text.\n * @var array{\n *     a: int,\n * } \$x\n */", 2];
		yield 'not a name starting with it' => ["/**\n * @var int \$xy\n * @var int \$x\n */", 2];
		yield 'not a mention in a description' => ["/**\n * @var int \$y as \$x\n * @var int \$x\n */", 2];
		yield 'the tag PHPStan takes' => ["/**\n * @var int \$x\n * @psalm-var int \$x\n * @phpstan-var int \$x\n */", 3];
		yield 'other tags and one without a name' => ["/**\n * @var int\n * @orisai-spaghetti-var-out int\n * @see x\n * @var int \$x\n */", 4];
		yield 'CRLF' => ["/**\r\n * @var int \$y\r\n * @var int \$x\r\n */", 2];
	}

	/**
	 * @dataProvider provideLines
	 */
	public function testTheLineOfAVariable(string $doc, int $line): void
	{
		self::assertSame($line, (new HeaderTags())->lineOf($doc, 'x'));
	}

}
