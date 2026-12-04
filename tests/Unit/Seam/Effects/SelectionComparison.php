<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Spaghetti\Unit\Seam\Effects;

use OriPhpstan\Spaghetti\Seam\Effects\FileVariables;
use OriPhpstan\Spaghetti\Seam\Effects\ReadVariables;
use OriPhpstan\Spaghetti\Seam\Effects\Selection;
use OriPhpstan\Spaghetti\Seam\Effects\WrittenVariables;
use OriPhpstan\Trace\Facts\VariableEffectsBuilder;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Stmt;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor;
use PhpParser\NodeVisitorAbstract;
use PHPStan\Parser\Parser;
use PHPStan\Parser\ParserErrorsException;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use Tests\OriPhpstan\Spaghetti\Unit\Seam\Effects\Legacy\LegacyFacts;
use Tests\OriPhpstan\Spaghetti\Unit\Seam\Effects\Legacy\ReadVariablesVisitor;
use Tests\OriPhpstan\Spaghetti\Unit\Seam\Effects\Legacy\WrittenVariablesVisitor;
use function dirname;
use function getenv;
use function is_array;
use function is_string;
use function realpath;
use function sort;
use function sprintf;
use function strlen;
use function substr;
use function var_export;

// Runs the per-file read and write sets as selections over the tracing core's variable effects beside the visitors they
// replaced and lists every difference, with the counts of what was compared and of the syntax visits on both sides.
final class SelectionComparison
{

	// The files with the constructs the selections correct (step 3b), where the visitors' answer was wrong: fixtures, and
	// a vendor file in any vendor directory.
	private const Corrected = [
		'tests/Unit/Rule/Fixtures/HeaderReads/called.php',
		'tests/Unit/Rule/Fixtures/HeaderReads/dynamic.php',
		'tests/Unit/Rule/Fixtures/HeaderReads/qualified.php',
		'tests/Unit/Rule/Fixtures/HeaderOnOffset/inc.php',
		'tests/Unit/Rule/Fixtures/TargetWrites/reads.php',
		'tests/Unit/Typing/Fixtures/ReadSet/call_user_func.php',
		'/nette/neon/examples/editing/removing.php',
	];

	/**
	 * @return list<string>
	 */
	public static function corpus(): array
	{
		$root = dirname(__DIR__, 4);
		$vendor = getenv('COMPOSER_VENDOR_DIR');
		$files = [];
		foreach (['tests', 'src', is_string($vendor) && $vendor !== '' ? $vendor : 'vendor'] as $directory) {
			$iterator = new RecursiveIteratorIterator(
				new RecursiveDirectoryIterator($root . '/' . $directory, RecursiveDirectoryIterator::SKIP_DOTS),
			);
			foreach ($iterator as $file) {
				if (
					$file instanceof SplFileInfo
					&& $file->getExtension() === 'php'
					&& !self::isCorrected(substr($file->getPathname(), strlen($root) + 1))
				) {
					$files[] = (string) realpath($file->getPathname());
				}
			}
		}

		sort($files);

		return $files;
	}

	private static function isCorrected(string $file): bool
	{
		foreach (self::Corrected as $corrected) {
			if ($file === $corrected || ($corrected[0] === '/' && substr($file, -strlen($corrected)) === $corrected)) {
				return true;
			}
		}

		return false;
	}

	/**
	 * @param list<string> $files
	 */
	public static function compare(array $files, Parser $parser): ComparisonResult
	{
		$result = new ComparisonResult();
		foreach ($files as $file) {
			try {
				$nodes = $parser->parseFile($file);
			} catch (ParserErrorsException $e) {
				$result->unparsed++;

				continue;
			}

			$result->files++;
			self::compareNodes($file, $nodes, $result);
		}

		return $result;
	}

	/**
	 * @param array<Node> $nodes
	 */
	public static function compareNodes(string $file, array $nodes, ComparisonResult $result): void
	{
		$result->nodes += self::nodeCount($nodes, []);

		$visits = LegacyFacts::$visits;
		$oldWritten = LegacyFacts::written($nodes);
		$oldRead = LegacyFacts::read($nodes);
		$oldLines = [];
		foreach (self::statements($nodes) as $stmt) {
			$oldLines[] = LegacyFacts::written([$stmt]);
		}

		$result->before += LegacyFacts::$visits - $visits;
		$oldAssigned = [];
		foreach (self::statements($nodes) as $stmt) {
			$oldAssigned[] = LegacyFacts::assignedNames($stmt);
		}

		$visits = VariableEffectsBuilder::visits();
		$variables = FileVariables::of($nodes);
		$newWritten = $variables->written();
		$newRead = $variables->read();
		$result->after += VariableEffectsBuilder::visits() - $visits;
		$result->bodies += 1 + self::arrowFunctions($nodes);

		self::same($file, 'written', self::oldWritten($oldWritten), self::newWritten($newWritten), $result);
		self::same($file, 'read', self::oldRead($oldRead), self::newRead($newRead), $result);
		foreach (self::statements($nodes) as $index => $stmt) {
			$result->statements++;
			$where = sprintf('statement on line %d', $stmt->getStartLine());
			self::same(
				$file,
				'written by the ' . $where,
				self::oldWritten($oldLines[$index]),
				self::newWritten($variables->writtenIn($stmt)),
				$result,
			);
			$assigned = Selection::assignedAsHeaderPlacement($stmt);
			self::same($file, 'assigned by the ' . $where, $oldAssigned[$index], $assigned, $result);
		}
	}

	/**
	 * @param mixed $old
	 * @param mixed $new
	 */
	private static function same(string $file, string $what, $old, $new, ComparisonResult $result): void
	{
		$result->decisions += self::decisions($old);
		if ($old !== $new) {
			$result->differences[] = sprintf(
				"%s: %s\nold: %s\nnew: %s",
				$file,
				$what,
				var_export($old, true),
				var_export($new, true),
			);
		}
	}

	/**
	 * @param mixed $value
	 */
	private static function decisions($value): int
	{
		if (!is_array($value)) {
			return 1;
		}

		$count = 0;
		foreach ($value as $item) {
			$count += self::decisions($item);
		}

		return $count === 0 ? 1 : $count;
	}

	/**
	 * @return array<string, mixed>
	 */
	private static function oldWritten(WrittenVariablesVisitor $visitor): array
	{
		return [
			'names' => $visitor->names,
			'arguments' => $visitor->arguments,
			'unset' => $visitor->unset,
			'lines' => $visitor->lines,
			'includeLines' => $visitor->includeLines,
			'all' => $visitor->all,
			'firstMentions' => $visitor->firstMentions,
			'readFirst' => $visitor->readFirst(),
			'mayWrite' => $visitor->mayWrite(),
		];
	}

	/**
	 * @return array<string, mixed>
	 */
	private static function newWritten(WrittenVariables $written): array
	{
		return [
			'names' => $written->names,
			'arguments' => $written->arguments,
			'unset' => $written->unset,
			'lines' => $written->lines,
			'includeLines' => $written->includeLines,
			'all' => $written->all,
			'firstMentions' => $written->firstMentions,
			'readFirst' => $written->readFirst(),
			'mayWrite' => $written->mayWrite(),
		];
	}

	/**
	 * @return array<string, mixed>
	 */
	private static function oldRead(ReadVariablesVisitor $visitor): array
	{
		return [
			'names' => $visitor->all ? null : $visitor->names,
			'all' => $visitor->all,
			'values' => $visitor->valuesAll ? null : $visitor->values,
			'valuesAll' => $visitor->valuesAll,
		];
	}

	/**
	 * @return array<string, mixed>
	 */
	private static function newRead(ReadVariables $read): array
	{
		return [
			'names' => $read->all ? null : $read->names,
			'all' => $read->all,
			'values' => $read->valuesAll ? null : $read->values,
			'valuesAll' => $read->valuesAll,
		];
	}

	/**
	 * The statements the write lines take one by one: the top level's, a namespace's instead of the namespace.
	 *
	 * @param array<Node> $nodes
	 * @return list<Stmt>
	 */
	private static function statements(array $nodes): array
	{
		$stmts = [];
		foreach ($nodes as $node) {
			if ($node instanceof Stmt\Namespace_) {
				foreach ($node->stmts as $inner) {
					$stmts[] = $inner;
				}
			} elseif ($node instanceof Stmt) {
				$stmts[] = $node;
			}
		}

		return $stmts;
	}

	/**
	 * @param array<Node> $nodes
	 */
	private static function arrowFunctions(array $nodes): int
	{
		$counter = new class extends NodeVisitorAbstract {

			public int $count = 0;

			public function enterNode(Node $node): ?int
			{
				if (
					$node instanceof Stmt\Function_
					|| $node instanceof Stmt\ClassLike
					|| $node instanceof Expr\Closure
				) {
					return NodeVisitor::DONT_TRAVERSE_CHILDREN;
				}

				if ($node instanceof Expr\ArrowFunction) {
					$this->count++;
				}

				return null;
			}

		};
		(new NodeTraverser($counter))->traverse($nodes);

		return $counter->count;
	}

	/**
	 * @param array<Node> $nodes
	 * @param list<class-string<Node>> $skipped
	 */
	private static function nodeCount(array $nodes, array $skipped): int
	{
		$counter = new class ($skipped) extends NodeVisitorAbstract {

			public int $count = 0;

			/** @var list<class-string<Node>> */
			private array $skipped;

			/**
			 * @param list<class-string<Node>> $skipped
			 */
			public function __construct(array $skipped)
			{
				$this->skipped = $skipped;
			}

			public function enterNode(Node $node): ?int
			{
				$this->count++;
				foreach ($this->skipped as $class) {
					if ($node instanceof $class) {
						return NodeVisitor::DONT_TRAVERSE_CHILDREN;
					}
				}

				return null;
			}

		};
		(new NodeTraverser($counter))->traverse($nodes);

		return $counter->count;
	}

}
