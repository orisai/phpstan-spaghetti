<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Spaghetti\Unit\Typing;

use OriPhpstan\Spaghetti\Typing\SeedStatement;
use OriPhpstan\Trace\Ir\Leaf;
use OriPhpstan\Trace\Ir\Node as IrNode;
use OriPhpstan\Trace\Summary\SummaryBuilder;
use PhpParser\Node;
use PhpParser\Node\Stmt\ClassMethod;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor;
use PhpParser\NodeVisitorAbstract;
use PHPStan\Parser\Parser;
use PHPStan\Testing\PHPStanTestCase;
use Tests\OriPhpstan\Spaghetti\Extension;
use function count;
use function get_class;
use function is_array;
use function is_object;

/**
 * orisai/phpstan-nette traces method bodies of the rich parse, which holds the markers: its summary of a body is the
 * same with them as without them.
 */
final class SiblingTracingTest extends PHPStanTestCase
{

	private const Fixtures = __DIR__ . '/../../Integration/Fixtures';

	/**
	 * @return iterable<string, array{string}>
	 */
	public static function provideFiles(): iterable
	{
		yield 'control' => [self::Fixtures . '/Combined/app/MenuControl.php'];
		yield 'presenter' => [self::Fixtures . '/Combined/app/HomePresenter.php'];
		yield 'includes everywhere' => [self::Fixtures . '/Positions/page.php'];
	}

	/**
	 * @dataProvider provideFiles
	 */
	public function testMarkersDoNotChangeTheSummaries(string $file): void
	{
		$parser = self::getContainer()->getService('currentPhpVersionRichParser');
		self::assertInstanceOf(Parser::class, $parser);
		$marked = $parser->parseFile($file);
		$finder = new NodeFinder();
		self::assertNotSame([], $finder->findInstanceOf($marked, SeedStatement::class));

		$plain = $parser->parseFile($file);
		$traverser = new NodeTraverser();
		$traverser->addVisitor(new class extends NodeVisitorAbstract {

			/**
			 * @return NodeVisitor::REMOVE_NODE|null
			 */
			public function leaveNode(Node $node): ?int
			{
				return $node instanceof SeedStatement ? NodeVisitor::REMOVE_NODE : null;
			}

		});
		$plain = $traverser->traverse($plain);
		self::assertSame([], $finder->findInstanceOf($plain, SeedStatement::class));

		$markedBodies = $finder->find(
			$marked,
			static fn (Node $node): bool => $node instanceof Node\FunctionLike && $node->getStmts() !== null,
		);
		$plainBodies = $finder->find(
			$plain,
			static fn (Node $node): bool => $node instanceof Node\FunctionLike && $node->getStmts() !== null,
		);
		self::assertCount(count($plainBodies), $markedBodies);
		$markers = 0;
		self::assertNotSame([], $markedBodies);
		foreach ($markedBodies as $index => $body) {
			self::assertTrue(
				$body instanceof ClassMethod || $body instanceof Node\Stmt\Function_ || $body instanceof Node\Expr\Closure
				|| $body instanceof Node\Expr\ArrowFunction,
			);
			$plainBody = $plainBodies[$index];
			self::assertTrue(
				$plainBody instanceof ClassMethod || $plainBody instanceof Node\Stmt\Function_
				|| $plainBody instanceof Node\Expr\Closure || $plainBody instanceof Node\Expr\ArrowFunction,
			);
			$markedSummary = SummaryBuilder::build($body);
			$plainSummary = SummaryBuilder::build($plainBody);
			$markedLeaves = [];
			foreach ($markedSummary->getLeaves() as $leaf) {
				if ($leaf[0] instanceof SeedStatement) {
					$markers++;

					continue;
				}

				$markedLeaves[] = $leaf;
			}

			foreach (self::markerLeaves($markedSummary->getProgram()) as $leaf) {
				self::assertSame([[], []], [$leaf->getAssignments(), $leaf->getCreated()]);
			}

			self::assertSame(
				self::keys([
					$plainSummary->getLeaves(),
					$plainSummary->getClosures(),
					$plainSummary->getAllCalls(),
					$plainSummary->isGenerator(),
					$plainSummary->jumps(),
				]),
				self::keys([
					$markedLeaves,
					$markedSummary->getClosures(),
					$markedSummary->getAllCalls(),
					$markedSummary->isGenerator(),
					$markedSummary->jumps(),
				]),
				'body on line ' . $body->getStartLine(),
			);
		}

		self::assertGreaterThan(0, $markers, 'the summaries hold the markers as statements without effects');
	}

	/**
	 * The nodes as their class and token range, which identify them in both parses; a node's subtree holds the markers
	 * of the closures in it.
	 *
	 * @param mixed $value
	 * @return mixed
	 */
	private static function keys($value)
	{
		if ($value instanceof Node) {
			return $value->getType() . ':' . $value->getStartTokenPos() . '-' . $value->getEndTokenPos();
		}

		if (is_array($value)) {
			$keys = [];
			foreach ($value as $key => $item) {
				$keys[$key] = self::keys($item);
			}

			return $keys;
		}

		return is_object($value) ? get_class($value) : $value;
	}

	/**
	 * @param list<IrNode> $program
	 * @return list<Leaf>
	 */
	private static function markerLeaves(array $program): array
	{
		$leaves = [];
		foreach ($program as $node) {
			if ($node instanceof Leaf && $node->getStmt() instanceof SeedStatement) {
				$leaves[] = $node;
			}
		}

		return $leaves;
	}

	public static function getAdditionalConfigFiles(): array
	{
		return Extension::configs();
	}

}
