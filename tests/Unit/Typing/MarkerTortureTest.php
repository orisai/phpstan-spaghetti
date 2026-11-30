<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Spaghetti\Unit\Typing;

use OriPhpstan\Spaghetti\Typing\SeedStatement;
use PhpParser\Node;
use PhpParser\NodeDumper;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\CloningVisitor;
use PhpParser\PrettyPrinter\Standard;
use PHPStan\Node\Printer\ExprPrinter;
use PHPStan\Node\Printer\Printer;
use PHPStan\Parser\Parser;
use PHPStan\Parser\ParserErrorsException;
use PHPStan\Testing\PHPStanTestCase;
use Tests\OriPhpstan\Spaghetti\Extension;
use function json_decode;
use function json_encode;
use function serialize;
use function unserialize;

final class MarkerTortureTest extends PHPStanTestCase
{

	private const MarkerText = '~Seed|OriPhpstan\\\\Spaghetti\\\\Typing|orisai\.spaghetti~';

	/**
	 * @return iterable<string, array{string}>
	 */
	public static function provideFiles(): iterable
	{
		return FixtureFiles::provide();
	}

	/**
	 * @dataProvider provideFiles
	 */
	public function testEveryConsumerOfTheMarkedTreeCopes(string $file): void
	{
		$parser = self::getContainer()->getService('currentPhpVersionRichParser');
		self::assertInstanceOf(Parser::class, $parser);
		try {
			$stmts = $parser->parseFile($file);
		} catch (ParserErrorsException $e) {
			// Newer syntax than the running PHP parses.
			self::assertStringContainsString('Syntax error', $e->getMessage());

			return;
		}

		$printer = self::getContainer()->getByType(Printer::class);
		$exprPrinter = self::getContainer()->getByType(ExprPrinter::class);
		self::assertDoesNotMatchRegularExpression(self::MarkerText, (new Standard())->prettyPrintFile($stmts));

		$nodes = (new NodeFinder())->find($stmts, static fn (Node $node): bool => true);
		$markers = 0;
		foreach ($nodes as $node) {
			if ($node instanceof SeedStatement) {
				$markers++;
			}

			if ($node instanceof Node\Stmt) {
				self::assertDoesNotMatchRegularExpression(self::MarkerText, $printer->prettyPrint([$node]));
				self::assertDoesNotMatchRegularExpression(self::MarkerText, (new Standard())->prettyPrint([$node]));
			} elseif ($node instanceof Node\Expr) {
				self::assertDoesNotMatchRegularExpression(self::MarkerText, $exprPrinter->printExpr($node));
				self::assertDoesNotMatchRegularExpression(self::MarkerText, (new Standard())->prettyPrintExpr($node));
			}
		}

		self::assertNotSame('', (new NodeDumper())->dump($stmts));
		$json = json_encode($stmts);
		self::assertIsString($json);
		self::assertIsArray(json_decode($json, true));
		/** @var array<Node> $copy */
		$copy = unserialize(serialize($stmts));
		self::assertCount(
			$markers,
			(new NodeFinder())->findInstanceOf($copy, SeedStatement::class),
		);
		self::assertCount(
			$markers,
			(new NodeFinder())->findInstanceOf(
				(new NodeTraverser(new CloningVisitor()))->traverse($stmts),
				SeedStatement::class,
			),
		);
	}

	public static function getAdditionalConfigFiles(): array
	{
		return Extension::configs();
	}

}
