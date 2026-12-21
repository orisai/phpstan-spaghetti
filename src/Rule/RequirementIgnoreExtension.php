<?php declare(strict_types = 1);

namespace OriPhpstan\Spaghetti\Rule;

use OriPhpstan\Spaghetti\Includes\SiteFile;
use OriPhpstan\Spaghetti\Includes\SourceFacts;
use OriPhpstan\Spaghetti\Summary\RequirementRead;
use OriPhpstan\Spaghetti\Summary\SummaryStore;
use PhpParser\Node;
use PhpParser\Node\Expr\Variable;
use PHPStan\Analyser\Error;
use PHPStan\Analyser\IgnoreErrorExtension;
use PHPStan\Analyser\Scope;
use function in_array;
use function is_string;

/**
 * Drops PHPStan's variable.undefined of a requirement read in an included file, where nothing but a value the includer
 * does not pass leaves the variable undefined: IncludeHeaderRule reports it at the include sites that do not pass it.
 */
final class RequirementIgnoreExtension implements IgnoreErrorExtension
{

	private SummaryStore $store;

	private SourceFacts $facts;

	public function __construct(SummaryStore $store, SourceFacts $facts)
	{
		$this->store = $store;
		$this->facts = $facts;
	}

	public function shouldIgnore(Error $error, Node $node, Scope $scope): bool
	{
		if (
			$error->getIdentifier() !== 'variable.undefined'
			|| !$node instanceof Variable
			|| !is_string($node->name)
			|| $scope->getFunction() !== null
			|| $scope->isInAnonymousFunction()
		) {
			return false;
		}

		$file = SiteFile::of($scope);
		$summary = $this->store->get($file);
		if ($summary === null || !$summary->included || !in_array($node->name, $summary->requirements, true)) {
			return false;
		}

		$undefinedReads = $this->facts->of($file)['undefinedReads'];

		return !RequirementRead::mayBeUnset($node, $undefinedReads) && RequirementRead::of(
			$node,
			$node->name,
			$scope,
			$summary->entry,
			$this->store->getOnceTargets(),
			$undefinedReads,
			$summary->writes === null || in_array($node->name, $summary->writes, true),
		) !== null;
	}

}
