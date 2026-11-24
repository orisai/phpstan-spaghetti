<?php declare(strict_types = 1);

namespace OriPhpstan\Spaghetti\Typing;

use PhpParser\Node;
use PHPStan\Analyser\Error;
use PHPStan\Analyser\IgnoreErrorExtension;
use PHPStan\Analyser\Scope;

final class SyntheticNodeIgnoreExtension implements IgnoreErrorExtension
{

	public function shouldIgnore(Error $error, Node $node, Scope $scope): bool
	{
		// HeaderTypeRule checks a header against the include sites, whose types PHPStan sees as native.
		if (
			$error->getIdentifier() === 'varTag.nativeType'
			&& $node->getAttribute(SeedVisitor::HeaderAttribute) === true
		) {
			return true;
		}

		if (($error->getMetadata()[UnreachableAfterMarkerRule::MetadataKey] ?? false) === true) {
			return false;
		}

		// PHPStan's FileNode takes the attributes of the first statement, which may be synthetic.
		return ($node instanceof Node\Stmt || $node instanceof Node\Expr || $node instanceof Node\Name)
			&& $node->getAttribute(SeedVisitor::SyntheticAttribute) === true;
	}

}
