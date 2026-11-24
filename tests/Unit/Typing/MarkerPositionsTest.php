<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Spaghetti\Unit\Typing;

use OriPhpstan\Spaghetti\Typing\SeedVisitor;
use PhpParser\Node;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\CloningVisitor;
use PhpParser\Parser as PhpParser;
use PhpParser\PrettyPrinter\Standard;
use PHPStan\Parser\Parser;
use PHPStan\Testing\PHPStanTestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use function file_get_contents;
use function is_array;
use function property_exists;
use function realpath;
use function sort;
use function strpos;

final class MarkerPositionsTest extends PHPStanTestCase
{

	/**
	 * @return iterable<string, array{string}>
	 */
	public static function provideFiles(): iterable
	{
		$files = [];
		$iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(__DIR__ . '/../..'));
		foreach ($iterator as $file) {
			if (
				!$file instanceof SplFileInfo
				|| $file->getExtension() !== 'php'
				|| strpos($file->getPathname(), '/Fixtures/') === false
			) {
				continue;
			}

			$files[] = (string) realpath($file->getPathname());
		}

		sort($files);
		foreach ($files as $file) {
			yield $file => [$file];
		}
	}

	/**
	 * @dataProvider provideFiles
	 */
	public function testMarkersPrintAsNothing(string $file): void
	{
		$parser = self::getContainer()->getService('currentPhpVersionRichParser');
		self::assertInstanceOf(Parser::class, $parser);
		$code = (string) file_get_contents($file);
		$stmts = $parser->parseString($code);

		$tokenParser = self::getContainer()->getService('currentPhpVersionPhpParser');
		self::assertInstanceOf(PhpParser::class, $tokenParser);
		$tokenParser->parse($code);
		$cloned = (new NodeTraverser(new CloningVisitor()))->traverse($stmts);

		self::assertSame($code, (new Standard())->printFormatPreserving($cloned, $stmts, $tokenParser->getTokens()));
	}

	/**
	 * @dataProvider provideFiles
	 */
	public function testStatementListsKeepTheirTokenOrder(string $file): void
	{
		$parser = self::getContainer()->getService('currentPhpVersionRichParser');
		self::assertInstanceOf(Parser::class, $parser);
		$stmts = $parser->parseFile($file);

		$lists = [$stmts];
		foreach ((new NodeFinder())->find($stmts, static fn (Node $node): bool => true) as $node) {
			if (property_exists($node, 'stmts') && is_array($node->stmts)) {
				$lists[] = $node->stmts;
			}
		}

		foreach ($lists as $list) {
			$position = 0;
			foreach ($list as $stmt) {
				self::assertInstanceOf(Node::class, $stmt);
				self::assertGreaterThanOrEqual(
					$position,
					$stmt->getStartTokenPos(),
					$file . ':' . $stmt->getStartLine(),
				);
				self::assertGreaterThanOrEqual($stmt->getStartTokenPos() - 1, $stmt->getEndTokenPos());
				if ($stmt->getAttribute(SeedVisitor::SyntheticAttribute) === true) {
					self::assertSame($stmt->getStartTokenPos() - 1, $stmt->getEndTokenPos());
				}

				$position = $stmt->getEndTokenPos() + 1;
			}
		}
	}

	public static function getAdditionalConfigFiles(): array
	{
		return [__DIR__ . '/../../../extension.neon'];
	}

}
