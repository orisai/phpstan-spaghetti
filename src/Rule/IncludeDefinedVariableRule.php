<?php declare(strict_types = 1);

namespace OriPhpstan\Spaghetti\Rule;

use OriPhpstan\Spaghetti\Includes\IncludePathResolver;
use OriPhpstan\Spaghetti\Includes\SiteFile;
use OriPhpstan\Spaghetti\Seam\EditedFile;
use OriPhpstan\Spaghetti\Seam\Effects\IncludedValueReads;
use OriPhpstan\Spaghetti\Seam\Effects\IncludedValueReadsFactory;
use OriPhpstan\Spaghetti\Summary\ScopeVariables;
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
use function array_combine;
use function array_fill_keys;
use function array_keys;
use function array_pop;
use function array_values;
use function count;
use function in_array;
use function realpath;
use function sprintf;
use function strlen;
use function strpos;
use function substr;

/**
 * A variable an include defines and the including code then reads, where the include is not a bootstrap include.
 *
 * @phpstan-type Index array<int, array{Include_, IncludedValueReads}>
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
	private array $index = [];

	private IncludedValueReadsFactory $valueReads;

	private SiteFile $siteFile;

	private EditedFile $editedFile;

	/**
	 * @param list<string>|null $bootstrapFiles
	 */
	public function __construct(
		SummaryStore $store,
		IncludePathResolver $pathResolver,
		IncludeRuns $runs,
		IncludeContexts $contexts,
		Parser $parser,
		IncludedValueReadsFactory $valueReads,
		string $currentWorkingDirectory,
		?array $bootstrapFiles,
		SiteFile $siteFile,
		EditedFile $editedFile
	)
	{
		$this->editedFile = $editedFile;
		$this->siteFile = $siteFile;
		$this->valueReads = $valueReads;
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
		$targets = $this->pathResolver->resolve($node->expr, $this->siteFile->of($scope), $scope);
		if ($targets === null || $targets === []) {
			return [];
		}

		$scope->trackValueDependency(SummaryValueExtension::class, SummaryValueExtension::GraphKey);
		$file = $this->siteFile->of($scope);
		$parsed = $this->indexOf($file)[$node->getStartFilePos()] ?? null;
		if ($parsed === null) {
			return [];
		}

		[$include, $bodyReads] = $parsed;
		$defined = null;
		$errors = [];
		foreach ($targets as $target) {
			if ($this->runs->of($node, $target, $scope) === IncludeRuns::NoOp) {
				continue;
			}

			$scope->trackValueDependency(SummaryValueExtension::class, SummaryValueExtension::headerKey($target));
			$contract = $this->store->contractOf($target);
			// A file declaring any output declares all of them, bootstrap or not.
			$closed = $contract !== null && $contract[1] !== [];
			// A file with a header tells what it does to the variables of its includer.
			$headed = $contract !== null && ($contract[0] !== [] || $contract[3] !== [] || $closed);
			$bootstrap = !$closed && $this->isBootstrap($target, $include, $bodyReads);
			if ($bootstrap && !$headed) {
				continue;
			}

			$result = $this->contexts->after($node, $target, $scope);
			$summary = $this->store->get($target);
			$exit = $result['exit'] ?? [];
			$defined ??= array_fill_keys(
				[...$scope->getDefinedVariables(), ...$scope->getMaybeDefinedVariables()],
				true,
			);
			$candidates = [];
			foreach (ScopeVariables::names($exit) as $name) {
				$variable = $exit[$name];
				$existed = isset($defined[$name]);
				if (isset($contract[1][$name]) || ($closed || $existed ? isset($contract[0][$name]) : $bootstrap)) {
					continue;
				}

				if (
					($variable === null && !$existed)
					|| $name === 'this'
					|| OnceFlags::fileOf($name) !== null
					|| in_array($name, Scope::SUPERGLOBAL_VARIABLES, true)
					|| ($existed && !$headed)
					|| (!$closed && $summary !== null && in_array($name, $summary->declaredWrites, true))
					// A variable it had: only one the file (or what it includes at its top level) writes itself counts, not one
					// it merely passes to a call.
					|| ($existed && ($summary === null || $summary->writes === null || !in_array(
						$name,
						$summary->writes,
						true,
					)))
				) {
					continue;
				}

				$candidates[$name] = $existed ? ($variable === null ? 'unset' : 'overwritten') : 'defined';
			}

			$certainly = array_fill_keys($summary !== null ? $summary->certainWrites : [], true);
			foreach ($this->store->overwritesOf($target) as $name => [$certain, $assigns]) {
				if (isset($defined[$name])) {
					$candidates[$name] = $assigns ? 'overwritten' : 'unset';
					$certainly += $certain ? [$name => true] : [];
				} elseif ($assigns && (!$bootstrap || isset($contract[3][$name]))) {
					$candidates[$name] = 'defined';
				}
			}

			$names = ScopeVariables::names($candidates);
			$readAfter = $this->readsAfter($file, $target, $bodyReads, $include, $names, $scope);
			foreach ($names as $name) {
				if (!isset($readAfter[$name])) {
					continue;
				}

				$how = $candidates[$name];
				$clobbered = isset($contract[3][$name]);
				if ($closed || $clobbered || $how !== 'defined') {
					$errors[] = $this->undeclared(
						$name,
						$target,
						$how,
						($clobbered && ($summary === null || $summary->writes === null))
							|| $how === 'defined'
							|| isset($certainly[$name]),
						$clobbered,
					);

					continue;
				}

				$errors[] = Findings::message(sprintf(
					'Variable $%s read after the include is defined only by included file %s.',
					$name,
					$this->relative($target),
				))
					->identifier('orisai.spaghetti.variableDefinedByInclude')
					->tip(
						'Assign it in the including file, declare it in the header of the file defining it '
						. '(@orisai-spaghetti-var-out) or of the included file reading it (@var), declare the included file a '
						. 'bootstrap file (orisai.spaghetti.bootstrapFiles) or ignore the finding.',
					)
					->build();
			}
		}

		return $errors;
	}

	private function undeclared(
		string $name,
		string $target,
		string $how,
		bool $certain,
		bool $clobbered
	): IdentifierRuleError
	{
		return Findings::message(sprintf(
			'Variable $%s read after the include %s %s by included file %s, which %s.',
			$name,
			$certain ? 'is' : 'may be',
			$how,
			$this->relative($target),
			$clobbered ? 'declares it as clobbered' : 'does not declare it as an output',
		))
			->identifier(
				$certain ? 'orisai.spaghetti.undeclaredIncludeOutput' : 'orisai.spaghetti.possiblyUndeclaredIncludeOutput',
			)
			->tip(
				$clobbered
					? 'Keep the value under another name in the including file, or assign it there again.'
					: 'Declare it with @orisai-spaghetti-var-out in the header of the included file, or assign it in the including file.',
			)
			->build();
	}

	private function isBootstrap(string $target, Include_ $include, IncludedValueReads $bodyReads): bool
	{
		return $this->bootstrapFiles !== null
			? isset($this->bootstrapFiles[$target])
			: $bodyReads->assignsOnly($include, $this->store->readsOf($target));
	}

	/**
	 * @param list<string> $names
	 * @param Scope&DependencyTracker $scope
	 * @return array<string, true>
	 */
	private function readsAfter(
		string $file,
		string $target,
		IncludedValueReads $bodyReads,
		Include_ $include,
		array $names,
		Scope $scope
	): array
	{
		$reach = $this->store->getIncludeReach();
		$isOnce = $include->type === Include_::TYPE_INCLUDE_ONCE || $include->type === Include_::TYPE_REQUIRE_ONCE;

		return $bodyReads->reachRead(
			$include,
			$names,
			fn (Include_ $later, string $name): ?bool => $this->writes(
				$reach->targetsAt($file, $later->getStartFilePos()),
				$name,
			),
			static function (Include_ $later, string $name) use ($reach, $file, $target, $include, $isOnce, $scope): bool {
				foreach ($reach->targetsAt($file, $later->getStartFilePos()) ?? [] as $laterTarget) {
					if ($isOnce && $later === $include && $laterTarget === $target) {
						continue;
					}

					$scope->trackValueDependency(
						SummaryValueExtension::class,
						SummaryValueExtension::headerKey($laterTarget),
					);
					if ($reach->readsFirstUndeclared($laterTarget, $name)) {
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
			$nodes = $this->parser->parseFile($this->editedFile->toAnalysed($file));
		} catch (ParserErrorsException $e) { // @codeCoverageIgnore PHPStan parsed the file with this parser
			$nodes = []; // @codeCoverageIgnore PHPStan parsed the file with this parser
		}

		$visitor = new class extends NodeVisitorAbstract {

			/** @var array<int, array{Include_, Node\Stmt\ClassMethod|Node\Stmt\Function_|Expr\Closure|Expr\ArrowFunction|null}> */
			public array $sites = [];

			/** @var list<Node\Stmt\ClassMethod|Node\Stmt\Function_|Expr\Closure|Expr\ArrowFunction|null> */
			private array $functions = [];

			public function enterNode(Node $node): ?int
			{
				if ($node instanceof Node\FunctionLike) {
					$this->functions[] = $node instanceof Node\Stmt\ClassMethod
						|| $node instanceof Node\Stmt\Function_
						|| $node instanceof Expr\Closure
						|| $node instanceof Expr\ArrowFunction
						? $node
						: null;
				} elseif ($node instanceof Include_) {
					$this->sites[$node->getStartFilePos()] = [
						$node,
						$this->functions !== [] ? $this->functions[count($this->functions) - 1] : null,
					];
				}

				return null;
			}

			public function leaveNode(Node $node): ?int
			{
				if ($node instanceof Node\FunctionLike) {
					array_pop($this->functions);
				}

				return null;
			}

		};
		$traverser = new NodeTraverser();
		$traverser->addVisitor($visitor);
		$traverser->traverse($nodes);

		$this->indexedFile = $file;
		$functions = [];
		foreach ($visitor->sites as [, $function]) {
			$functions[$function !== null ? $function->getStartFilePos() : -1] = $function;
		}

		$bodies = array_combine(array_keys($functions), $this->valueReads->ofFile($nodes, array_values($functions)));
		$sites = [];
		foreach ($visitor->sites as $position => [$include, $function]) {
			$sites[$position] = [$include, $bodies[$function !== null ? $function->getStartFilePos() : -1]];
		}

		return $this->index = $sites;
	}

	private function relative(string $file): string
	{
		$base = $this->currentWorkingDirectory . '/';

		return strpos($file, $base) === 0 ? substr($file, strlen($base)) : $file;
	}

}
