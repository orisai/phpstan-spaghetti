<?php declare(strict_types = 1);

namespace OriPhpstan\Spaghetti\Rule;

use OriPhpstan\Spaghetti\Summary\SummaryStore;
use PhpParser\Node;
use PhpParser\Node\Expr\Variable;
use PHPStan\Analyser\Error;
use PHPStan\Analyser\IgnoreErrorExtension;
use PHPStan\Analyser\Scope;
use function in_array;
use function is_string;

// A read of a variable the includers do not pass is reported at their include sites (IncludeHeaderRule).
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

		$summary = $this->store->get($scope->getFile());

		return $summary !== null && $summary->included && in_array($node->name, $summary->requirements, true);
	}

}
