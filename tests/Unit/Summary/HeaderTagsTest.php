<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Spaghetti\Unit\Summary;

use OriPhpstan\Spaghetti\Summary\HeaderTags;
use PHPStan\Testing\PHPStanTestCase;
use Tests\OriPhpstan\Spaghetti\Toolkit\ProjectPackages;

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
		yield 'the last of the same tags' => ["/**\n * @var int \$x\n * @var string \$x\n */", 2];
		yield 'phan below psalm' => ["/**\n * @psalm-var int \$x\n * @phan-var int \$x\n */", 1];
		yield 'other tags and one without a name' => ["/**\n * @var int\n * @orisai-spaghetti-var-out int\n * @see x\n * @var int \$x\n */", 4];
		yield 'CRLF' => ["/**\r\n * @var int \$y\r\n * @var int \$x\r\n */", 2];
	}

	/**
	 * @dataProvider provideLines
	 */
	public function testTheLineOfAVariable(string $doc, int $line): void
	{
		self::assertSame($line, (new HeaderTags(ProjectPackages::of('closed')))->lineOf($doc, 'x'));
	}

	/**
	 * @return iterable<string, array{string, bool}>
	 */
	public static function provideDocs(): iterable
	{
		yield 'a licence' => ["/**\n * Licence.\n * @license MIT\n */", false];
		yield 'a tag without a variable' => ['/** @var int */', false];
		yield 'a mention' => ['/** Declare it with @orisai-spaghetti-var-out or a var $x. */', false];
		yield 'what the statement assigns' => ['/** @var int $own */', false];
		yield 'a variable' => ['/** @var int $x */', true];
		yield 'a variable beside what the statement assigns' => ["/**\n * @var int \$own\n * @var int \$x\n */", true];
		yield 'a multi-line type' => ["/**\n * @var array{\n *     a: int,\n * } \$x\n */", true];
		yield 'phpstan' => ['/** @phpstan-var int $x */', true];
		yield 'psalm' => ['/** @psalm-var int $x */', true];
		yield 'phan' => ['/** @phan-var int $x */', true];
		yield 'an output' => ['/** @orisai-spaghetti-var-out int $own */', true];
		yield 'an optional input' => ["/**\n * @orisai-spaghetti-var-optional int \$own\n */", true];
		yield 'an invalid output' => ['/** @orisai-spaghetti-var-out int */', true];
	}

	/**
	 * @dataProvider provideDocs
	 */
	public function testWhetherADocIsAHeader(string $doc, bool $declares): void
	{
		foreach (['open', 'closed'] as $projectType) {
			self::assertSame(
				$declares,
				(new HeaderTags(ProjectPackages::of($projectType)))->declares($doc, ['own' => true]),
			);
		}
	}

	public function testAClobberedVariableMakesAHeaderOfAnOpenProjectOnly(): void
	{
		$open = new HeaderTags(ProjectPackages::of('open'));
		$doc = '/** @orisai-spaghetti-var-clobbered $own */';
		self::assertTrue($open->declares($doc, ['own' => true]));
		self::assertFalse((new HeaderTags(ProjectPackages::of('closed')))->declares($doc, ['own' => true]));
		self::assertFalse($open->declares("/**\n * @internal\n * @orisai-spaghetti-var-clobbered \$own\n */", []));
	}

	public function testTheInternalTagIsReadAsPhpstanReadsIt(): void
	{
		$tags = new HeaderTags(ProjectPackages::of('closed'));
		self::assertTrue($tags->isInternal("/**\n * Text.\n *\n * @internal for the package\n */"));
		self::assertFalse($tags->isInternal('/** Not @internal, a mention. */'));
		self::assertFalse($tags->isInternal('/** @internals */'));
	}

}
