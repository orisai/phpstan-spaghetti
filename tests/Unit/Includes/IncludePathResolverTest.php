<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Spaghetti\Unit\Includes;

use OriPhpstan\Spaghetti\Includes\ConfiguredPaths;
use OriPhpstan\Spaghetti\Includes\ConstantTable;
use OriPhpstan\Spaghetti\Includes\IncludePathResolver;
use OriPhpstan\Spaghetti\Includes\PathExpressions;
use PhpParser\Node\Arg;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\BinaryOp\Concat;
use PhpParser\Node\Expr\ConstFetch;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Expr\Match_;
use PhpParser\Node\Expr\New_;
use PhpParser\Node\Expr\Ternary;
use PhpParser\Node\Expr\Throw_;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\InterpolatedStringPart;
use PhpParser\Node\MatchArm;
use PhpParser\Node\Name;
use PhpParser\Node\Scalar\Int_;
use PhpParser\Node\Scalar\InterpolatedString;
use PhpParser\Node\Scalar\MagicConst\Dir;
use PhpParser\Node\Scalar\MagicConst\File;
use PhpParser\Node\Scalar\String_;
use PHPUnit\Framework\TestCase;

final class IncludePathResolverTest extends TestCase
{

	private const Fixtures = __DIR__ . '/Fixtures';

	private const Includer = self::Fixtures . '/sub/includer.php';

	/**
	 * @return iterable<string, array{Expr, list<string>|null}>
	 */
	public static function providePaths(): iterable
	{
		yield 'absolute literal' => [new String_(self::Fixtures . '/target.php'), [self::Fixtures . '/target.php']];
		yield '__DIR__ concatenation' => [
			new Concat(new Dir(), new String_('/inner.php')),
			[self::Fixtures . '/sub/inner.php'],
		];

		yield 'dirname of __FILE__' => [
			new Concat(new FuncCall(new Name('dirname'), [new Arg(new File())]), new String_('/inner.php')),
			[self::Fixtures . '/sub/inner.php'],
		];

		yield 'dirname with levels' => [
			new Concat(
				new FuncCall(new Name('dirname'), [new Arg(new File()), new Arg(new Int_(2))]),
				new String_('/target.php'),
			),
			[self::Fixtures . '/target.php'],
		];

		yield 'parent directory segments' => [
			new Concat(new Dir(), new String_('/../sub/../target.php')),
			[self::Fixtures . '/target.php'],
		];

		yield 'relative to the including file' => [new String_('inner.php'), [self::Fixtures . '/sub/inner.php']];
		yield 'dot-relative' => [new String_('../target.php'), [self::Fixtures . '/target.php']];
		yield 'interpolated' => [
			new InterpolatedString([new Dir(), new InterpolatedStringPart('/inner.php')]),
			[self::Fixtures . '/sub/inner.php'],
		];

		yield 'missing file' => [new Concat(new Dir(), new String_('/missing.php')), []];
		yield 'variable without a scope' => [new Variable('path'), null];
		yield 'unknown call' => [new FuncCall(new Name('path')), null];
		yield 'unknown part' => [new Concat(new Dir(), new Variable('path')), null];
		yield 'dirname with a variable level' => [
			new FuncCall(new Name('dirname'), [new Arg(new File()), new Arg(new Variable('levels'))]),
			null,
		];

		yield 'dirname with level 0' => [
			new FuncCall(new Name('dirname'), [new Arg(new File()), new Arg(new Int_(0))]),
			null,
		];

		yield 'dirname with three arguments' => [
			new FuncCall(new Name('dirname'), [new Arg(new File()), new Arg(new Int_(1)), new Arg(new Int_(1))]),
			null,
		];

		yield 'constant' => [
			new Concat(new ConstFetch(new Name\FullyQualified('ROOT')), new String_('/target.php')),
			[self::Fixtures . '/target.php'],
		];

		yield 'unknown constant' => [new ConstFetch(new Name('UNKNOWN')), null];
		yield 'ternary of literal branches' => [
			new Ternary(
				new Variable('condition'),
				new Concat(new Dir(), new String_('/inner.php')),
				new String_(self::Fixtures . '/target.php'),
			),
			[self::Fixtures . '/sub/inner.php', self::Fixtures . '/target.php'],
		];

		yield 'concatenated ternary' => [
			new Concat(
				new Dir(),
				new Ternary(new Variable('condition'), new String_('/inner.php'), new String_('/../target.php')),
			),
			[self::Fixtures . '/sub/inner.php', self::Fixtures . '/target.php'],
		];

		yield 'ternary of the same file' => [
			new Ternary(new Variable('condition'), new String_('inner.php'), new String_('./inner.php')),
			[self::Fixtures . '/sub/inner.php'],
		];

		yield 'ternary with an unknown branch' => [
			new Ternary(new Variable('condition'), new String_('inner.php'), new Variable('path')),
			null,
		];

		yield 'short ternary of a falsy literal' => [
			new Ternary(new String_(''), null, new String_('inner.php')),
			[self::Fixtures . '/sub/inner.php'],
		];

		yield 'short ternary of a truthy literal' => [
			new Ternary(new String_('inner.php'), null, new Variable('path')),
			[self::Fixtures . '/sub/inner.php'],
		];

		yield 'match of literal arms' => [
			new Match_(new Variable('which'), [
				new MatchArm([new Int_(1)], new Concat(new Dir(), new String_('/inner.php'))),
				new MatchArm([new Int_(2)], new String_('../target.php')),
				new MatchArm(null, new Throw_(new New_(new Name('Exception')))),
			]),
			[self::Fixtures . '/sub/inner.php', self::Fixtures . '/target.php'],
		];

		yield 'match with an unknown arm' => [
			new Match_(new Variable('which'), [new MatchArm(null, new Variable('path'))]),
			null,
		];
	}

	/**
	 * @param list<string>|null $expected
	 *
	 * @dataProvider providePaths
	 */
	public function testResolve(Expr $path, ?array $expected): void
	{
		$constants = new ConstantTable(null);
		$constants->replace(['ROOT' => [self::Fixtures]]);
		$resolver = new IncludePathResolver(null, null, $constants, new ConfiguredPaths([], []));

		self::assertSame($expected, $resolver->resolve($path, self::Includer));
		// As the per-file cache keeps it.
		self::assertSame(
			$expected,
			$resolver->resolve(PathExpressions::decode(PathExpressions::encode($path)), self::Includer),
		);
	}

	public function testTheIncludePathComesBeforeTheIncludingFilesDirectory(): void
	{
		$resolver = new IncludePathResolver(
			null,
			[self::Fixtures],
			new ConstantTable(null),
			new ConfiguredPaths([], []),
		);

		self::assertSame([self::Fixtures . '/inner.php'], $resolver->resolve(new String_('inner.php'), self::Includer));
		self::assertSame(
			[self::Fixtures . '/sub/inner.php'],
			$resolver->resolve(new String_('./inner.php'), self::Includer),
		);
	}

	public function testConstantsResolveFromTheirDefinitions(): void
	{
		$constants = new ConstantTable(null);
		$constants->replace(['ROOT' => [self::Fixtures], 'UNKNOWN' => null]);
		$resolver = new IncludePathResolver(null, null, $constants, new ConfiguredPaths([], []));

		self::assertSame(
			[self::Fixtures . '/target.php'],
			$resolver->resolve(
				new Concat(new ConstFetch(new Name('ROOT')), new String_('/target.php')),
				self::Includer,
			),
		);
		self::assertNull(
			$resolver->resolve(
				new Concat(new ConstFetch(new Name('UNKNOWN')), new String_('/target.php')),
				self::Includer,
			),
		);
	}

	public function testTheWorkingDirectoryResolvesDotRelativePaths(): void
	{
		$resolver = new IncludePathResolver(self::Fixtures, null, new ConstantTable(null), new ConfiguredPaths([], []));

		self::assertSame(
			[self::Fixtures . '/target.php'],
			$resolver->resolve(new String_('./target.php'), self::Includer),
		);
		self::assertSame(
			[self::Fixtures . '/inner.php'],
			$resolver->resolve(new String_('inner.php'), self::Includer),
		);
	}

}
