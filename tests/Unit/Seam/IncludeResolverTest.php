<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Spaghetti\Unit\Seam;

use OriPhpstan\Spaghetti\Seam\IncludeResolver;
use OriPhpstan\Spaghetti\Summary\SummaryStore;
use OriPhpstan\Trace\Includes\IncludeResolver as TracingIncludeResolver;
use OriPhpstan\Trace\Includes\IncludeSite;
use PhpParser\Node\Expr\Include_;
use PhpParser\NodeFinder;
use PhpParser\ParserFactory;
use PHPStan\Testing\PHPStanTestCase;
use Tests\OriPhpstan\Spaghetti\Extension;
use function array_map;
use function assert;
use function file_get_contents;
use function str_replace;
use function strlen;

final class IncludeResolverTest extends PHPStanTestCase
{

	private const Fixtures = __DIR__ . '/Fixtures/Reach';

	public function testTheResolverAnswersWhatEachIncludeMayReach(): void
	{
		self::getContainer()->getByType(SummaryStore::class)->build([
			self::Fixtures . '/main.php',
			self::Fixtures . '/consts.php',
			self::Fixtures . '/parts/reads.php',
			self::Fixtures . '/parts/other.php',
			self::Fixtures . '/parts/chain.php',
			self::Fixtures . '/parts/deep.php',
			self::Fixtures . '/parts/by_name.php',
			self::Fixtures . '/parts/this.php',
		]);
		$resolvers = self::getContainer()->getServicesByTag('orisai.trace.includeResolver');
		self::assertCount(1, $resolvers);
		$resolver = $resolvers[0];
		assert($resolver instanceof IncludeResolver);

		$file = self::Fixtures . '/main.php';
		$nodes = (new ParserFactory())->createForNewestSupportedVersion()->parse((string) file_get_contents($file));
		self::assertNotNull($nodes);
		$answers = [];
		foreach ((new NodeFinder())->findInstanceOf($nodes, Include_::class) as $include) {
			$answers[$include->getStartLine()] = self::answer($resolver, new IncludeSite(
				$file,
				$include->getStartLine(),
				$include->getStartFilePos(),
				$include->type,
				true,
			));
		}

		self::assertSame([
			2 => [['consts.php'], [], ['consts.php', 'main.php']],
			4 => [['parts/reads.php'], ['a', 'b'], ['main.php', 'parts/reads.php']],
			5 => [['parts/reads.php'], ['a', 'b'], ['main.php', 'parts/reads.php']],
			7 => [
				['parts/other.php', 'parts/reads.php'],
				['a', 'b', 'o'],
				['main.php', 'parts/other.php', 'parts/reads.php'],
			],
			8 => [['parts/chain.php'], ['a', 'b', 'c'], ['consts.php', 'main.php', 'parts/chain.php', 'parts/reads.php']],
			9 => [['parts/banner.html'], [], ['main.php', 'parts/banner.html']],
			10 => [['parts/by_name.php'], null, ['main.php', 'parts/by_name.php']],
			11 => null,
			14 => [['parts/reads.php'], ['a', 'b'], ['main.php', 'parts/reads.php']],
			22 => [['parts/this.php'], ['this', 'title'], ['main.php', 'parts/this.php']],
			27 => [['outside/contract.php'], ['count', 'hidden', 'title'], ['main.php', 'outside/contract.php']],
			28 => [['outside/plain.php'], ['form'], ['main.php', 'outside/plain.php']],
			29 => [
				['parts/other.php', 'parts/reads.php'],
				['a', 'b', 'o'],
				['main.php', 'parts/other.php', 'parts/reads.php'],
			],
		], $answers);
		self::assertNull($resolver->resolve(new IncludeSite($file, 4, 1, Include_::TYPE_INCLUDE, true)));
		self::assertNull(
			$resolver->resolve(new IncludeSite(self::Fixtures . '/elsewhere.php', 1, 0, Include_::TYPE_INCLUDE, true)),
		);
	}

	public function testTheFingerprintIsConstantForARun(): void
	{
		$resolvers = self::getContainer()->getServicesByTag('orisai.trace.includeResolver');
		$resolver = $resolvers[0];
		assert($resolver instanceof IncludeResolver);

		self::assertSame($resolver->fingerprint(), $resolver->fingerprint());
		self::assertSame(40, strlen($resolver->fingerprint()));
	}

	public static function getAdditionalConfigFiles(): array
	{
		return Extension::configs();
	}

	/**
	 * @return array{list<string>|null, list<string>|null, list<string>}|null
	 */
	private static function answer(TracingIncludeResolver $resolver, IncludeSite $site): ?array
	{
		$answer = $resolver->resolve($site);
		if ($answer === null) {
			return null;
		}

		$relative = static fn (string $path): string => str_replace(self::Fixtures . '/', '', $path);
		$targets = $answer->getTargets();

		return [
			$targets === null ? null : array_map($relative, $targets),
			$answer->getVariables(),
			array_map($relative, $answer->getDependencies()),
		];
	}

}
