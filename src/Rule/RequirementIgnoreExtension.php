<?php declare(strict_types = 1);

namespace OriPhpstan\Spaghetti\Rule;

use OriPhpstan\Spaghetti\Includes\SiteFile;
use OriPhpstan\Spaghetti\Summary\SummaryStore;
use PhpParser\Node;
use PhpParser\Node\Expr\Variable;
use PHPStan\Analyser\Error;
use PHPStan\Analyser\IgnoreErrorExtension;
use PHPStan\Analyser\Scope;
use function in_array;
use function is_string;

/**
 * Drops PHPStan's variable.undefined of a requirement read in an included file: IncludeHeaderRule reports it at the
 * include sites that do not pass the variable.
 */
final class RequirementIgnoreExtension implements IgnoreErrorExtension
{

	private SummaryStore $store;

	public function __construct(SummaryStore $store)
	{
		$this->store = $store;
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

		$summary = $this->store->get(SiteFile::of($scope));

		return $summary !== null && $summary->included && in_array($node->name, $summary->requirements, true);
	}

}
