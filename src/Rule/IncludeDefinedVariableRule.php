<?php declare(strict_types = 1);

namespace OriPhpstan\Spaghetti\Rule;

use OriPhpstan\Spaghetti\Includes\IncludePathResolver;
use OriPhpstan\Spaghetti\Includes\SiteFile;
use OriPhpstan\Spaghetti\Summary\SummaryStore;
use OriPhpstan\Spaghetti\Summary\SummaryValueExtension;
use OriPhpstan\Spaghetti\Typing\IncludeContexts;
use OriPhpstan\Spaghetti\Typing\IncludeRuns;
use OriPhpstan\Spaghetti\Typing\OnceFlags;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\Include_;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitorAbstract;
use PHPStan\Analyser\DependencyTracker;
use PHPStan\Analyser\Scope;
use PHPStan\Parser\Parser;
use PHPStan\Parser\ParserErrorsException;
use PHPStan\Rules\IdentifierRuleError;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;
use function array_pop;
use function count;
use function in_array;
use function is_string;
use function realpath;
use function spl_object_id;
use function sprintf;
use function strlen;
use function strpos;
use function substr;

/**
 * A variable an include defines and the including code then reads, where the include is not a bootstrap include.
 *
 * @phpstan-type Index array{reads: array<int, array<string, list<int>>>, assigns: array<int, array<string, list<int>>>, includes: array<int, array{int, bool, array<string, true>}>}
 *
 * @implements Rule<Include_>
 */
final class IncludeDefinedVariableRule implements Rule
{

	private SummaryStore $store;

	private IncludePathResolver $pathResolver;

	private IncludeRuns $runs;

	private IncludeContexts $contexts;

	private Parser $parser;

	private string $currentWorkingDirectory;

	/** @var array<string, true>|null */
	private ?array $bootstrapFiles;

	private ?string $indexedFile = null;

	/** @var Index */
	private array $index = ['reads' => [], 'assigns' => [], 'includes' => []];

	/**
	 * @param list<string>|null $bootstrapFiles
	 */
	public function __construct(
		SummaryStore $store,
		IncludePathResolver $pathResolver,
		IncludeRuns $runs,
		IncludeContexts $contexts,
		Parser $parser,
		string $currentWorkingDirectory,
		?array $bootstrapFiles
	)
	{
		$this->store = $store;
		$this->pathResolver = $pathResolver;
		$this->runs = $runs;
		$this->contexts = $contexts;
		$this->parser = $parser;
		$this->currentWorkingDirectory = $currentWorkingDirectory;
		if ($bootstrapFiles === null) {
			$this->bootstrapFiles = null;
		} else {
			$this->bootstrapFiles = [];
			foreach ($bootstrapFiles as $file) {
				$path = strpos($file, '/') === 0 ? $file : $currentWorkingDirectory . '/' . $file;
				$this->bootstrapFiles[(string) (realpath($path) !== false ? realpath($path) : $path)] = true;
			}
		}
	}

	public function getNodeType(): string
	{
		return Include_::class;
	}

	/**
	 * @param Scope&DependencyTracker $scope
	 */
	public function processNode(Node $node, Scope $scope): array
	{
		$targets = $this->pathResolver->resolve($node->expr, SiteFile::of($scope), $scope);
		if ($targets === null || $targets === []) {
			return [];
		}

		$scope->trackValueDependency(SummaryValueExtension::class, SummaryValueExtension::GraphKey);
		$index = $this->indexOf(SiteFile::of($scope));
		$site = $index['includes'][$node->getStartFilePos()] ?? null;
		if ($site === null) {
			return [];
		}

		[$body, $first, $assignedBefore] = $site;
		$reads = $index['reads'][$body] ?? [];
		$assigns = $index['assigns'][$body] ?? [];
		$errors = [];
		foreach ($targets as $target) {
			if ($this->runs->of($node, $target, $scope) === IncludeRuns::NoOp) {
				continue;
			}

			$scope->trackValueDependency(SummaryValueExtension::class, SummaryValueExtension::headerKey($target));
			$contract = $this->store->contractOf($target);
			// A file declaring any output declares all of them, bootstrap or not.
			$closed = $contract !== null && $contract[1] !== [];
			if (!$closed && $this->isBootstrap($target, $first, $assignedBefore)) {
				continue;
			}

			$result = $this->contexts->after($node, $target, $scope);
			$summary = $closed ? $this->store->get($target) : null;
			foreach ($result['exit'] ?? [] as $name => $variable) {
				$existed = in_array($name, $scope->getDefinedVariables(), true)
					|| in_array($name, $scope->getMaybeDefinedVariables(), true);
				if (
					($closed && (isset($contract[0][$name]) || isset($contract[1][$name])))
					|| ($variable === null && !$existed)
					|| $name === 'this'
					|| OnceFlags::fileOf($name) !== null
					|| in_array($name, Scope::SUPERGLOBAL_VARIABLES, true)
					|| ($existed && !$closed)
					// A variable it had: only one the file (or what it includes at its top level) writes itself counts, not one
					// it merely passes to a call.
					|| ($existed && ($summary === null || $summary->writes === null || !in_array(
						$name,
						$summary->writes,
						true,
					)))
					|| !$this->readsAfter(
						SiteFile::of($scope),
						$name,
						$reads[$name] ?? [],
						$assigns[$name] ?? [],
						$index['includes'],
						$body,
						$node->getEndFilePos(),
					)
				) {
					continue;
				}

				if ($closed) {
					$errors[] = $this->undeclared(
						$name,
						$target,
						$existed ? ($variable === null ? 'unset' : 'overwritten') : 'defined',
						!$existed || in_array($name, $summary->certainWrites, true),
					);

					continue;
				}

				$errors[] = RuleErrorBuilder::message(sprintf(
					'Variable $%s read after the include is defined only by included file %s.',
					$name,
					$this->relative($target),
				))
					->identifier('orisai.spaghetti.variableDefinedByInclude')
					->tip(
						'Assign it in the including file, declare the included file a bootstrap file '
						. '(orisai.spaghetti.bootstrapFiles) or ignore the finding.',
					)
					->build();
			}
		}

		return $errors;
	}

	private function undeclared(string $name, string $target, string $how, bool $certain): IdentifierRuleError
	{
		return RuleErrorBuilder::message(sprintf(
			'Variable $%s read after the include %s %s by included file %s, which does not declare it as an output.',
			$name,
			$certain ? 'is' : 'may be',
			$how,
			$this->relative($target),
		))
			->identifier(
				$certain ? 'orisai.spaghetti.undeclaredIncludeOutput' : 'orisai.spaghetti.possiblyUndeclaredIncludeOutput',
			)
			->tip(
				'Declare it with @orisai-spaghetti-var-out in the header of the included file, or assign it in the including file.',
			)
			->build();
	}

	/**
	 * @param array<string, true> $assignedBefore
	 */
	private function isBootstrap(string $target, bool $first, array $assignedBefore): bool
	{
		if ($this->bootstrapFiles !== null) {
			return isset($this->bootstrapFiles[$target]);
		}

		if (!$first) {
			return false;
		}

		$reads = $this->store->readsOf($target);
		if ($reads === null) {
			return true;
		}

		foreach ($assignedBefore as $name => $_) {
			if (!isset($reads[$name])) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Whether the code after the include, or a file it includes later, reads the variable before it is assigned again.
	 *
	 * @param list<int> $reads
	 * @param list<int> $assigns
	 * @param array<int, array{int, bool, array<string, true>}> $includes
	 */
	private function readsAfter(
		string $file,
		string $name,
		array $reads,
		array $assigns,
		array $includes,
		int $body,
		int $end
	): bool
	{
		$assigned = null;
		foreach ($assigns as $position) {
			if ($position > $end && ($assigned === null || $position < $assigned)) {
				$assigned = $position;
			}
		}

		foreach ($reads as $position) {
			if ($position > $end && ($assigned === null || $position < $assigned)) {
				return true;
			}
		}

		foreach ($includes as $position => [$includeBody]) {
			if ($includeBody !== $body || $position <= $end || ($assigned !== null && $position > $assigned)) {
				continue;
			}

			$reach = $this->store->getIncludeReach();
			foreach ($reach->targetsAt($file, $position) ?? [] as $target) {
				if ($reach->readsFirst($target, $name)) {
					return true;
				}
			}
		}

		return false;
	}

	/**
	 * @return Index
	 */
	private function indexOf(string $file): array
	{
		if ($this->indexedFile === $file) {
			return $this->index;
		}

		try {
			$nodes = $this->parser->parseFile($file);
		} catch (ParserErrorsException $e) { // @codeCoverageIgnore PHPStan parsed the file with this parser
			$nodes = []; // @codeCoverageIgnore PHPStan parsed the file with this parser
		}

		$visitor = new class extends NodeVisitorAbstract {

			/** @var array<int, array<string, list<int>>> */
			public array $reads = [];

			/** @var array<int, array<string, list<int>>> */
			public array $assigns = [];

			/** @var array<int, array{int, bool, array<string, true>}> */
			public array $includes = [];

			/** @var list<int> */
			private array $bodies = [-1];

			/** @var array<int, array<string, true>> */
			private array $assigned = [];

			/** @var array<int, true> */
			private array $targets = [];

			/** @var array<int, true> */
			private array $firstSeen = [];

			public function enterNode(Node $node): ?int
			{
				$body = $this->bodies[count($this->bodies) - 1];
				if ($node instanceof Node\FunctionLike) {
					$this->bodies[] = $node->getStartFilePos();

					return null;
				}

				if ($node instanceof Expr\Assign || $node instanceof Expr\AssignRef) {
					$this->written($body, [$node->var], $node->getEndFilePos());
				} elseif ($node instanceof Node\Stmt\Foreach_) {
					$this->written($body, [$node->keyVar, $node->valueVar], $node->valueVar->getEndFilePos());
				} elseif ($node instanceof Node\Stmt\Catch_) {
					$this->written($body, [$node->var], $node->getStartFilePos());
				} elseif ($node instanceof Node\StaticVar) {
					$this->written($body, [$node->var], $node->getEndFilePos());
				} elseif ($node instanceof Node\Stmt\Global_) {
					$this->written($body, $node->vars, $node->getEndFilePos());
				} elseif ($node instanceof Include_) {
					$this->includes[$node->getStartFilePos()] = [
						$body,
						!isset($this->firstSeen[$body]),
						$this->assigned[$body] ?? [],
					];
					$this->firstSeen[$body] = true;
				} elseif (
					$node instanceof Expr\Variable
					&& is_string($node->name)
					&& !isset($this->targets[spl_object_id($node)])
					&& $node->getStartFilePos() >= 0
				) {
					$this->reads[$body][$node->name][] = $node->getStartFilePos();
				}

				return null;
			}

			/**
			 * @param array<Expr|null> $targets
			 */
			private function written(int $body, array $targets, int $position): void
			{
				while ($targets !== []) {
					$target = array_pop($targets);
					if ($target instanceof Expr\Variable && is_string($target->name)) {
						$this->targets[spl_object_id($target)] = true;
						$this->assigned[$body][$target->name] = true;
						$this->assigns[$body][$target->name][] = $position;
					} elseif ($target instanceof Expr\List_ || $target instanceof Expr\Array_) {
						foreach ($target->items as $item) {
							if ($item !== null) {
								$targets[] = $item->value;
							}
						}
					}
				}
			}

			public function leaveNode(Node $node): ?int
			{
				if ($node instanceof Node\FunctionLike) {
					array_pop($this->bodies);
				}

				return null;
			}

		};
		$traverser = new NodeTraverser();
		$traverser->addVisitor($visitor);
		$traverser->traverse($nodes);

		$this->indexedFile = $file;

		return $this->index = ['reads' => $visitor->reads, 'assigns' => $visitor->assigns, 'includes' => $visitor->includes];
	}

	private function relative(string $file): string
	{
		$base = $this->currentWorkingDirectory . '/';

		return strpos($file, $base) === 0 ? substr($file, strlen($base)) : $file;
	}

}
