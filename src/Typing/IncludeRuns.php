<?php declare(strict_types = 1);

namespace OriPhpstan\Spaghetti\Typing;

use OriPhpstan\Spaghetti\Includes\IncludeGraph;
use OriPhpstan\Spaghetti\Includes\SiteFile;
use OriPhpstan\Spaghetti\Summary\SummaryStore;
use PhpParser\Node\Expr\Include_;
use PHPStan\Analyser\Scope;
use function in_array;

final class IncludeRuns
{

	public const Runs = 'runs';

	public const Maybe = 'maybe';

	public const NoOp = 'noOp';

	public const Unfollowed = 'unfollowed';

	private SummaryStore $store;

	private SiteFile $siteFile;

	public function __construct(SummaryStore $store, SiteFile $siteFile)
	{
		$this->siteFile = $siteFile;
		$this->store = $store;
	}

	/**
	 * @return self::Runs|self::Maybe|self::NoOp|self::Unfollowed
	 */
	public function of(Include_ $include, string $target, Scope $scope): string
	{
		$key = IncludeGraph::siteKey($this->siteFile->of($scope), $include->getStartLine(), $target);
		if ($this->store->isNoOpSite($key)) {
			return self::NoOp;
		}

		if ($this->store->isUnfollowedSite($key)) {
			return self::Unfollowed;
		}

		$once = $include->type === Include_::TYPE_INCLUDE_ONCE || $include->type === Include_::TYPE_REQUIRE_ONCE;
		if (!$once || !in_array($target, $this->store->getOnceTargets(), true)) {
			return self::Runs;
		}

		$included = $scope->getType(OnceFlags::expression($target));
		if ($included->isTrue()->yes()) {
			return self::NoOp;
		}

		return $included->isFalse()->yes() ? self::Runs : self::Maybe;
	}

}
