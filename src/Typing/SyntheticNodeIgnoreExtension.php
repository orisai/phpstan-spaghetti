<?php declare(strict_types = 1);

namespace OriPhpstan\Spaghetti\Typing;

use OriPhpstan\Spaghetti\Rule\HeaderOutputEndRule;
use PhpParser\Node;
use PHPStan\Analyser\Error;
use PHPStan\Analyser\IgnoreErrorExtension;
use PHPStan\Analyser\Scope;

final class SyntheticNodeIgnoreExtension implements IgnoreErrorExtension
{

	public function shouldIgnore(Error $error, Node $node, Scope $scope): bool
	{
		// IncludeHeaderRule checks the include sites against the header.
		if (
			$error->getIdentifier() === 'varTag.nativeType'
			&& $node->getAttribute(SeedVisitor::HeaderAttribute) === true
		) {
			return true;
		}

		// PHPStan does not know the header's @phpstan-var-out, the package's own tag.
		if (
			$error->getIdentifier() === 'phpDoc.phpstanTag'
			&& $error->getMessage() === 'Unknown PHPDoc tag: @phpstan-var-out'
			&& $node->getAttribute(SeedVisitor::HeaderAttribute) === true
		) {
			return true;
		}

		if (
			($error->getMetadata()[UnreachableAfterMarkerRule::MetadataKey] ?? false) === true
			|| ($error->getMetadata()[HeaderOutputEndRule::MetadataKey] ?? false) === true
		) {
			return false;
		}

		// Every node a marker consists of is synthetic. PHPStan's FileNode, none of these kinds, takes the attributes of
		// the first statement, which may be synthetic.
		return (
			$node instanceof Node\Stmt
			|| $node instanceof Node\Expr
			|| $node instanceof Node\Name
			|| $node instanceof Node\Identifier
			|| $node instanceof Node\UseItem
		) && $node->getAttribute(SeedVisitor::SyntheticAttribute) === true;
	}

}
