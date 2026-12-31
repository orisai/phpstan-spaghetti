<?php declare(strict_types = 1);

namespace OriPhpstan\Spaghetti\Typing;

use PhpParser\Node;
use PHPStan\Analyser\Error;
use PHPStan\Analyser\IgnoreErrorExtension;
use PHPStan\Analyser\Scope;

final class SyntheticNodeIgnoreExtension implements IgnoreErrorExtension
{

	/** The metadata of an error on a marker that is of the file. */
	public const KeptMetadata = 'orisai.spaghetti.kept';

	public function shouldIgnore(Error $error, Node $node, Scope $scope): bool
	{
		// IncludeHeaderRule checks the include sites against the header.
		if (
			$error->getIdentifier() === 'varTag.nativeType'
			&& $node->getAttribute(SeedVisitor::HeaderAttribute) === true
		) {
			return true;
		}

		if (($error->getMetadata()[self::KeptMetadata] ?? false) === true) {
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
