<?php declare(strict_types = 1);

namespace OriPhpstan\Spaghetti\Rule;

use OriPhpstan\Spaghetti\Includes\IncludePathResolver;
use OriPhpstan\Spaghetti\Includes\SiteFile;
use OriPhpstan\Spaghetti\Seam\Effects\IncludedValueReads;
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
use PHPStan\Php\PhpVersion;
use PHPStan\Reflection\ReflectionProvider;
use PHPStan\Rules\IdentifierRuleError;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;
use function array_pop;
use function count;
use function in_array;
use function is_string;
use function realpath;
use function sprintf;
use function strlen;
use function strpos;
use function substr;

/**
 * A variable an include defines and the including code then reads, where the include is not a bootstrap include.
 *
 * @phpstan-type Index array{includes: array<int, array{int, bool, array<string, true>}>, sites: array<int, array{Include_, IncludedValueReads}>}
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
	private array $index = ['includes' => [], 'sites' => []];

	private PhpVersion $phpVersion;

	private ReflectionProvider $reflectionProvider;

	/**
	 * @param list<string>|null $bootstrapFiles
	 */
	public function __construct(
		SummaryStore $store,
		IncludePathResolver $pathResolver,
		IncludeRuns $runs,
		IncludeContexts $contexts,
		Parser $parser,
		PhpVersion $phpVersion,
		ReflectionProvider $reflectionProvider,
		string $currentWorkingDirectory,
		?array $bootstrapFiles
	)
	{
		$this->phpVersion = $phpVersion;
		$this->reflectionProvider = $reflectionProvider;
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
		$file = SiteFile::of($scope);
		$index = $this->indexOf($file);
		$site = $index['includes'][$node->getStartFilePos()] ?? null;
		$parsed = $index['sites'][$node->getStartFilePos()] ?? null;
		if ($site === null || $parsed === null) {
			return [];
		}

		[, $first, $assignedBefore] = $site;
		[$include, $bodyReads] = $parsed;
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
					|| !$this->readsAfter($file, $bodyReads, $include, $name, $scope)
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
	 * @param Scope&DependencyTracker $scope
	 */
	private function readsAfter(
		string $file,
		IncludedValueReads $bodyReads,
		Include_ $include,
		string $name,
		Scope $scope
	): bool
	{
		$reach = $this->store->getIncludeReach();

		return $bodyReads->reachRead(
			$include,
			$name,
			fn (Include_ $later): ?bool => $this->writes($reach->targetsAt($file, $later->getStartFilePos()), $name),
			static function (Include_ $later) use ($reach, $file, $name): bool {
				foreach ($reach->targetsAt($file, $later->getStartFilePos()) ?? [] as $target) {
					if ($reach->readsFirst($target, $name)) {
						return true;
					}
				}

				return false;
			},
			$scope->getClassReflection(),
			static function (string $declaration) use ($scope): void {
				$scope->trackFileDependency($declaration);
			},
		);
	}

	/**
	 * Whether an include surely writes the variable (true), may write it (null) or never does (false): one the package
	 * cannot follow, or of a file whose writes it does not know, surely, as it may replace it.
	 *
	 * @param list<string>|null $targets
	 */
	private function writes(?array $targets, string $name): ?bool
	{
		if ($targets === null || $targets === []) {
			return true;
		}

		$writes = false;
		foreach ($targets as $target) {
			$summary = $this->store->get($target);
			if ($summary === null || $summary->writes === null || in_array($name, $summary->certainWrites, true)) {
				return true;
			}

			if (in_array($name, $summary->writes, true)) {
				$writes = null;
			}
		}

		return $writes;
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

			/** @var array<int, array{int, bool, array<string, true>}> */
			public array $includes = [];

			/** @var array<int, array{Include_, Node\Stmt\ClassMethod|Node\Stmt\Function_|Expr\Closure|Expr\ArrowFunction|null}> */
			public array $sites = [];

			/** @var list<int> */
			private array $bodies = [-1];

			/** @var list<Node\Stmt\ClassMethod|Node\Stmt\Function_|Expr\Closure|Expr\ArrowFunction|null> */
			private array $functions = [];

			/** @var array<int, array<string, true>> */
			private array $assigned = [];

			/** @var array<int, true> */
			private array $firstSeen = [];

			public function enterNode(Node $node): ?int
			{
				$body = $this->bodies[count($this->bodies) - 1];
				if ($node instanceof Node\FunctionLike) {
					$this->bodies[] = $node->getStartFilePos();
					$this->functions[] = $node instanceof Node\Stmt\ClassMethod
						|| $node instanceof Node\Stmt\Function_
						|| $node instanceof Expr\Closure
						|| $node instanceof Expr\ArrowFunction
						? $node
						: null;

					return null;
				}

				if ($node instanceof Expr\Assign || $node instanceof Expr\AssignRef) {
					$this->written($body, [$node->var]);
				} elseif ($node instanceof Node\Stmt\Foreach_) {
					$this->written($body, [$node->keyVar, $node->valueVar]);
				} elseif ($node instanceof Node\Stmt\Catch_) {
					$this->written($body, [$node->var]);
				} elseif ($node instanceof Node\StaticVar) {
					$this->written($body, [$node->var]);
				} elseif ($node instanceof Node\Stmt\Global_) {
					$this->written($body, $node->vars);
				} elseif ($node instanceof Include_) {
					$this->includes[$node->getStartFilePos()] = [
						$body,
						!isset($this->firstSeen[$body]),
						$this->assigned[$body] ?? [],
					];
					$this->firstSeen[$body] = true;
					$this->sites[$node->getStartFilePos()] = [
						$node,
						$this->functions !== [] ? $this->functions[count($this->functions) - 1] : null,
					];
				}

				return null;
			}

			/**
			 * @param array<Expr|null> $targets
			 */
			private function written(int $body, array $targets): void
			{
				while ($targets !== []) {
					$target = array_pop($targets);
					if ($target instanceof Expr\Variable && is_string($target->name)) {
						$this->assigned[$body][$target->name] = true;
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
					array_pop($this->functions);
				}

				return null;
			}

		};
		$traverser = new NodeTraverser();
		$traverser->addVisitor($visitor);
		$traverser->traverse($nodes);

		$this->indexedFile = $file;
		$bodies = [];
		$sites = [];
		foreach ($visitor->sites as $position => [$include, $function]) {
			$key = $function !== null ? $function->getStartFilePos() : -1;
			$bodies[$key] ??= $function !== null
				? IncludedValueReads::ofFunction(
					$function,
					$this->phpVersion->getVersionId(),
					$this->reflectionProvider,
				)
				: IncludedValueReads::ofStatements(
					$nodes,
					$this->phpVersion->getVersionId(),
					$this->reflectionProvider,
				);
			$sites[$position] = [$include, $bodies[$key]];
		}

		return $this->index = ['includes' => $visitor->includes, 'sites' => $sites];
	}

	private function relative(string $file): string
	{
		$base = $this->currentWorkingDirectory . '/';

		return strpos($file, $base) === 0 ? substr($file, strlen($base)) : $file;
	}

}
