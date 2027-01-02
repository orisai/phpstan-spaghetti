<?php declare(strict_types = 1);

namespace OriPhpstan\Spaghetti\Typing;

use OriPhpstan\Spaghetti\Includes\SiteFile;
use OriPhpstan\Spaghetti\Seam\Effects\CalledGlobals;
use OriPhpstan\Spaghetti\Seam\Effects\Dependencies;
use OriPhpstan\Spaghetti\Seam\Effects\ScriptGlobals;
use OriPhpstan\Spaghetti\Summary\SummaryStore;
use OriPhpstan\Spaghetti\Summary\SummaryValueExtension;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\Include_;
use PHPStan\Analyser\DependencyTracker;
use PHPStan\Analyser\Scope;
use function array_keys;
use function array_pop;
use function in_array;
use function sprintf;

/**
 * Whether a function called earlier may have defined a variable as a global, which no scope of PHPStan has: asked only
 * where a variable is certainly undefined by the scope.
 *
 * @phpstan-import-type Ran from ScriptGlobals
 */
final class DefinedGlobals
{

	private SummaryStore $store;

	private CalledGlobals $called;

	private ScriptGlobals $scripts;

	private SiteFile $siteFile;

	/** @var array<string, array{Ran|null, list<string>}> by file and include, what ran before it and the files read */
	private array $before = [];

	public function __construct(
		SummaryStore $store,
		CalledGlobals $called,
		ScriptGlobals $scripts,
		SiteFile $siteFile
	)
	{
		$this->store = $store;
		$this->called = $called;
		$this->scripts = $scripts;
		$this->siteFile = $siteFile;
	}

	/**
	 * What a finding this class made weaker adds to its tip.
	 */
	public static function tip(string $name): string
	{
		return sprintf(
			' A function called before may define it as a global (global $%s), which is not followed.',
			$name,
		);
	}

	/**
	 * Before the include, by the file making it or by those including that.
	 *
	 * @param Scope&DependencyTracker $scope at the include
	 */
	public function mayDefineBefore(Include_ $include, string $name, Scope $scope): bool
	{
		if ($name === 'this' || !$this->isInGlobalScope($scope)) {
			return false;
		}

		$file = $this->siteFile->of($scope);
		$ran = $this->scripts->beforeInclude(
			$file,
			$include->getStartFilePos(),
			static fn (Expr $object): array => $scope->getType($object)->getObjectClassReflections(),
			Dependencies::tracked($scope),
		);

		return ($ran !== null && $this->defines($file, $ran, $name, $scope))
			|| $this->mayDefineBeforeEntry($file, $name, $scope);
	}

	/**
	 * Before the file starts, by the files including it in the global scope.
	 *
	 * @param Scope&DependencyTracker $scope
	 */
	public function mayDefineBeforeEntry(string $file, string $name, Scope $scope): bool
	{
		$seen = [$file => true];
		$left = [$file];
		while ($left !== []) {
			$included = array_pop($left);
			foreach ($this->includersOf($included, $scope)[1] as $includer) {
				if (!$this->runsInGlobalScope($includer, $scope)) {
					continue;
				}

				foreach ($this->store->getIncludeReach()->sitesOf($includer, $included) as $position) {
					$ran = $this->beforeInclude($includer, $position, $scope);
					if ($ran !== null && $this->defines($includer, $ran, $name, $scope)) {
						return true;
					}
				}

				if (!isset($seen[$includer])) {
					$seen[$includer] = true;
					$left[] = $includer;
				}
			}
		}

		return false;
	}

	/**
	 * By a call of the file, or of what it includes.
	 *
	 * @param Scope&DependencyTracker $scope
	 */
	public function mayDefineWithin(string $file, string $name, Scope $scope): bool
	{
		$reach = $this->store->getIncludeReach();
		$seen = [$file => true];
		$left = [$file];
		while ($left !== []) {
			$current = array_pop($left);
			if ($this->mayFileDefine($current, $name, $scope)) {
				return true;
			}

			foreach ($reach->positionsIn($current) as $position) {
				foreach ($reach->targetsAt($current, $position) ?? [] as $target) {
					if (!isset($seen[$target])) {
						$seen[$target] = true;
						$left[] = $target;
					}
				}
			}
		}

		return false;
	}

	/**
	 * Before each read of the variable in the included file, or in what it includes at its top level, that requires it
	 * of the includer: only then no read is certainly of an undefined variable.
	 *
	 * @param Scope&DependencyTracker $scope at the include
	 */
	public function mayDefineBeforeReads(string $file, string $name, Scope $scope): bool
	{
		if (!$this->isInGlobalScope($scope)) {
			return false;
		}

		$found = false;
		$seen = [$file => true];
		$left = [$file];
		$reach = $this->store->getIncludeReach();
		while ($left !== []) {
			$reading = array_pop($left);
			foreach ($this->scripts->beforeReads($reading, $name, Dependencies::tracked($scope)) as $ran) {
				if (!$this->defines($reading, $ran, $name, $scope)) {
					return false;
				}

				$found = true;
			}

			foreach ($reach->positionsIn($reading) as $position) {
				$requiring = [];
				foreach ($reach->targetsAt($reading, $position) ?? [] as $target) {
					if ($this->requires($target, $name)) {
						$requiring[$target] = true;
					}
				}

				$ran = $requiring !== [] ? $this->beforeInclude($reading, $position, $scope) : null;
				if ($ran === null) {
					continue;
				}

				if ($this->defines($reading, $ran, $name, $scope)) {
					$found = true;

					continue;
				}

				foreach (array_keys($requiring) as $target) {
					if (!isset($seen[$target])) {
						$seen[$target] = true;
						$left[] = $target;
					}
				}
			}
		}

		return $found;
	}

	/**
	 * The values the calls of what the include runs assign to the global and may leave it with.
	 *
	 * @param Scope&DependencyTracker $scope at the include
	 * @return list<array{list<string>, Expr|null}> each with the file making the call and those whose includes run it,
	 *     the nearest first; null for a value not seen
	 */
	public function valuesLeftByInclude(Include_ $include, string $name, Scope $scope): array
	{
		$reach = $this->store->getIncludeReach();
		$values = [];
		foreach ($reach->targetsAt($this->siteFile->of($scope), $include->getStartFilePos()) ?? [] as $target) {
			foreach ($this->valuesLeftBy($target, $name, $scope, []) as $value) {
				$values[] = $value;
			}
		}

		return $values;
	}

	/**
	 * The values the calls of the file, and of what it includes at its top level, assign to the global and may leave it
	 * with.
	 *
	 * @param Scope&DependencyTracker $scope
	 * @param list<string> $through the files whose includes run the file, the nearest first
	 * @return list<array{list<string>, Expr|null}> each with the file making the call and those whose includes run it;
	 *     null for a value not seen
	 */
	private function valuesLeftBy(string $file, string $name, Scope $scope, array $through): array
	{
		$foreign = $this->store->foreign($file);
		if (in_array($file, $through, true) || ($foreign !== null && $foreign['notFollowed'] !== null)) {
			return [];
		}

		$chain = [$file, ...$through];
		[$assigned, $includes] = $this->scripts->atEnd($file, $name, Dependencies::tracked($scope));
		$values = [];
		foreach ($assigned as $value) {
			$values[] = [$chain, $value];
		}

		foreach ($includes as $position) {
			foreach ($this->store->getIncludeReach()->targetsAt($file, $position) ?? [] as $target) {
				foreach ($this->valuesLeftBy($target, $name, $scope, $chain) as $value) {
					$values[] = $value;
				}
			}
		}

		return $values;
	}

	/**
	 * Whether the scope is of the top level of a file whose variables may be the globals.
	 *
	 * @param Scope&DependencyTracker $scope
	 */
	public function isInGlobalScope(Scope $scope): bool
	{
		return $scope->getFunction() === null
			&& !$scope->isInAnonymousFunction()
			&& $this->runsInGlobalScope($this->siteFile->of($scope), $scope);
	}

	/**
	 * Whether the file's variables may be the globals: it is a script, or an include at the top level of such a file.
	 *
	 * @param Scope&DependencyTracker $scope
	 */
	public function runsInGlobalScope(string $file, Scope $scope): bool
	{
		$seen = [$file => true];
		$left = [$file];
		while ($left !== []) {
			[$isScript, $includers] = $this->includersOf(array_pop($left), $scope);
			if ($isScript) {
				return true;
			}

			foreach ($includers as $includer) {
				if (!isset($seen[$includer])) {
					$seen[$includer] = true;
					$left[] = $includer;
				}
			}
		}

		return false;
	}

	/**
	 * Whether what the file ran may define the variable.
	 *
	 * @param Ran $ran
	 * @param Scope&DependencyTracker $scope
	 */
	public function defines(string $file, array $ran, string $name, Scope $scope): bool
	{
		if (CalledGlobals::has($ran[0], $name)) {
			return true;
		}

		foreach ($ran[1] as $position) {
			foreach ($this->store->getIncludeReach()->runAt($file, $position) as $included) {
				if ($this->mayFileDefine($included, $name, $scope)) {
					return true;
				}
			}
		}

		return false;
	}

	/**
	 * @param Scope&DependencyTracker $scope
	 */
	private function mayFileDefine(string $file, string $name, Scope $scope): bool
	{
		$foreign = $this->store->foreign($file);

		return ($foreign === null || $foreign['notFollowed'] === null)
			&& CalledGlobals::has($this->called->ofFile($file, Dependencies::tracked($scope)), $name);
	}

	private function requires(string $file, string $name): bool
	{
		$summary = $this->store->get($file);
		foreach ($summary !== null ? $summary->contexts : [] as $result) {
			if (isset($result['requires'][$name])) {
				return true;
			}
		}

		return false;
	}

	/**
	 * @param Scope&DependencyTracker $scope
	 * @return Ran|null
	 */
	private function beforeInclude(string $file, int $position, Scope $scope): ?array
	{
		$key = $file . ':' . $position;
		if (!isset($this->before[$key])) {
			$files = [];
			$ran = $this->scripts->beforeInclude(
				$file,
				$position,
				null,
				static function (string $read) use (&$files): void {
					$files[$read] = true;
				},
			);
			$this->before[$key] = [$ran, array_keys($files)];
		}

		$tracked = Dependencies::tracked($scope);
		foreach ($this->before[$key][1] as $read) {
			$tracked($read);
		}

		return $this->before[$key][0];
	}

	/**
	 * @param Scope&DependencyTracker $scope
	 * @return array{bool, list<string>}
	 */
	private function includersOf(string $file, Scope $scope): array
	{
		$scope->trackValueDependency(SummaryValueExtension::class, SummaryValueExtension::includersKey($file));

		return $this->store->getIncludeReach()->includersOf($file);
	}

}
