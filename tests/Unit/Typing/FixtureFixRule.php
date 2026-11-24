<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Spaghetti\Unit\Typing;

use PhpParser\Node;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Name;
use PhpParser\Node\Scalar\String_;
use PhpParser\Node\Stmt\Expression;
use PHPStan\Analyser\Scope;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;

/**
 * @implements Rule<Node>
 */
final class FixtureFixRule implements Rule
{

	public function getNodeType(): string
	{
		return Node::class;
	}

	public function processNode(Node $node, Scope $scope): array
	{
		if ($node instanceof String_ && $node->value === 'old') {
			return [
				RuleErrorBuilder::message('Old string.')
					->identifier('tests.oldString')
					->fixNode($node, static fn (String_ $string): String_ => new String_('new'))
					->build(),
			];
		}

		if (
			$node instanceof Expression
			&& $node->expr instanceof FuncCall
			&& $node->expr->name instanceof Name
			&& $node->expr->name->toString() === 'drop'
		) {
			return [
				RuleErrorBuilder::message('Dropped statement.')
					->identifier('tests.drop')
					->removeNode($node)
					->build(),
			];
		}

		return [];
	}

}
