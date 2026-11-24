<?php declare(strict_types = 1);

namespace OriPhpstan\Spaghetti\Typing;

use PhpParser\Node;
use PHPStan\Analyser\Scope;
use PHPStan\DependencyInjection\Container;
use PHPStan\Node\UnreachableStatementNode;
use PHPStan\Rules\DeadCode\UnreachableStatementRule;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;

/**
 * @implements Rule<UnreachableStatementNode>
 */
final class UnreachableAfterMarkerRule implements Rule
{

	public const MetadataKey = 'orisai.spaghetti.unreachable';

	private bool $enabled;

	public function __construct(Container $container)
	{
		$this->enabled = $container->findServiceNamesByType(UnreachableStatementRule::class) !== [];
	}

	public function getNodeType(): string
	{
		return UnreachableStatementNode::class;
	}

	public function processNode(Node $node, Scope $scope): array
	{
		if (!$this->enabled || $node->getOriginalStatement()->getAttribute(SeedVisitor::SyntheticAttribute) !== true) {
			return [];
		}

		// PHPStan reports the first statement after one that always terminates; after an include, that is a marker.
		foreach ($node->getNextStatements() as $statement) {
			if ($statement->getAttribute(SeedVisitor::SyntheticAttribute) === true) {
				continue;
			}

			return [
				RuleErrorBuilder::message('Unreachable statement - code above always terminates.')
					->identifier('deadCode.unreachable')
					->line($statement->getStartLine())
					->metadata([self::MetadataKey => true])
					->build(),
			];
		}

		return [];
	}

}
