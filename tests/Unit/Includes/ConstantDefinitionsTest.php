<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Spaghetti\Unit\Includes;

use OriPhpstan\Spaghetti\Includes\ConstantDefinitions;
use PHPUnit\Framework\TestCase;

final class ConstantDefinitionsTest extends TestCase
{

	public function testAClassHasTheConstantsOfItsAncestors(): void
	{
		$own = ['s', 'own'];
		$definitions = new ConstantDefinitions();
		$definitions->add('/base.php', [['base::A', $own], ['i::B', $own], ['t::C', $own], ['\ROOT', $own]], []);
		$definitions->add('/child.php', [['child::D', $own]], [['child', 'middle', ['t', 'i']]]);
		$definitions->add('/middle.php', [], [['middle', 'base', []]]);

		self::assertSame([[$own, '/base.php']], $definitions->of('ROOT'));
		self::assertSame([[$own, '/child.php']], $definitions->of('child::D'));
		self::assertSame([[['classConst', 'middle::A'], '/child.php']], $definitions->of('child::A'));
		self::assertSame([[['classConst', 'base::A'], '/middle.php']], $definitions->of('middle::A'));
		self::assertSame([[['classConst', 'i::B'], '/child.php']], $definitions->of('child::B'));
		self::assertSame([[['classConst', 't::C'], '/child.php']], $definitions->of('child::C'));
		self::assertSame([[['classConst', 'middle::A'], '/child.php']], $definitions->of('child::parent::A'));
		self::assertSame([], $definitions->of('child::parent::D'));
		self::assertSame([], $definitions->of('child::Missing'));
		self::assertSame([], $definitions->of('base::parent::A'));
		self::assertSame([], $definitions->of('MISSING'));
	}

	public function testAClassExtendingItselfHasNoMoreConstants(): void
	{
		$definitions = new ConstantDefinitions();
		$definitions->add('/a.php', [], [['a', 'b', []], ['b', 'a', []]]);

		self::assertSame([], $definitions->of('a::A'));
	}

	public function testAConstantOneDeclarationOfTheClassMayLackIsNotKnown(): void
	{
		$definitions = new ConstantDefinitions();
		$definitions->add('/a.php', [['base::A', ['dir']]], [['child', 'base', []]]);
		$definitions->add('/b.php', [], [['child', 'other', []]]);

		self::assertSame([], $definitions->of('child::A'));
	}

}
