<?php declare(strict_types = 1);

namespace OriPhpstan\Spaghetti\Typing;

use OriPhpstan\Spaghetti\Includes\IncludePathResolver;
use OriPhpstan\Spaghetti\Includes\SiteFile;
use OriPhpstan\Spaghetti\Summary\SummaryValueExtension;
use PhpParser\Node\Expr\Include_;
use PHPStan\Analyser\DependencyTracker;
use PHPStan\Analyser\Scope;
use PHPStan\Type\NeverType;
use PHPStan\Type\ObjectType;
use PHPStan\Type\Type;
use PHPStan\Type\TypeCombinator;
use Throwable;
use function array_keys;
use function sort;

/**
 * How an include that never returns ends every path, from its targets' summaries: '' an exit (an `exit`, a call that
 * never returns, a `require` of no file), otherwise the class a throw leaves with (Throwable: any).
 */
final class IncludeEnds
{

	public const Exit = '';

	private IncludePathResolver $pathResolver;

	private IncludeRuns $runs;

	private IncludeContexts $contexts;

	private SiteFile $siteFile;

	public function __construct(
		IncludePathResolver $pathResolver,
		IncludeRuns $runs,
		IncludeContexts $contexts,
		SiteFile $siteFile
	)
	{
		$this->siteFile = $siteFile;
		$this->pathResolver = $pathResolver;
		$this->runs = $runs;
		$this->contexts = $contexts;
	}

	/**
	 * @param Scope&DependencyTracker $scope
	 * @return list<string>|null null when the include may return: a target that may, one the package cannot follow or
	 *     that may not run, an include of a path that may name no file
	 */
	public function of(Include_ $include, Scope $scope): ?array
	{
		$require = $include->type === Include_::TYPE_REQUIRE || $include->type === Include_::TYPE_REQUIRE_ONCE;
		$targets = $this->pathResolver->resolve($include->expr, $this->siteFile->of($scope), $scope);
		if ($targets === null) {
			return null;
		}

		if ($targets === []) {
			return $require ? [self::Exit] : null;
		}

		$scope->trackValueDependency(SummaryValueExtension::class, SummaryValueExtension::GraphKey);
		$ends = [];
		foreach ($targets as $target) {
			if ($this->runs->of($include, $target, $scope) !== IncludeRuns::Runs) {
				return null;
			}

			$result = $this->contexts->at($include, $target, $scope);
			if ($result === null || $result['includeType'] !== 'never') {
				return null;
			}

			foreach ($result['ends'] as $end) {
				$ends[$end] = true;
			}
		}

		if (!$require && $this->pathResolver->missing($include->expr, $this->siteFile->of($scope), $scope) !== []) {
			return null;
		}

		$ends = array_keys($ends);
		sort($ends);

		return $ends;
	}

	/**
	 * The classes of what is thrown that no enclosing catch takes, as PHPStan decides a catch: a class that accepts the
	 * thrown type catches it, one that accepts a part catches that part, the rest goes on to the next try out.
	 *
	 * @param list<list<string>> $tries
	 * @return list<string>
	 */
	public static function escaping(Type $thrown, array $tries): array
	{
		$rest = $thrown;
		foreach ($tries as $classes) {
			foreach ($classes as $class) {
				$catch = new ObjectType($class);
				if ($catch->isSuperTypeOf($rest)->yes()) {
					return [];
				}

				$rest = TypeCombinator::remove($rest, $catch);
			}
		}

		if ($rest instanceof NeverType) {
			return [];
		}

		$classes = $rest->isObject()->yes() ? $rest->getObjectClassNames() : [];

		return $classes !== [] ? $classes : [Throwable::class];
	}

	/**
	 * @param list<string> $ends
	 */
	public static function thrownType(array $ends): Type
	{
		$types = [];
		foreach ($ends as $end) {
			if ($end !== self::Exit) {
				$types[] = new ObjectType($end);
			}
		}

		return TypeCombinator::union(...$types);
	}

}
