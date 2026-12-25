<?php declare(strict_types = 1);

namespace OriPhpstan\Spaghetti\Rule;

use OriPhpstan\Spaghetti\Summary\HeaderTags;
use OriPhpstan\Spaghetti\Typing\SeedVisitor;
use PhpParser\Comment\Doc;
use PhpParser\Node;
use PhpParser\NodeFinder;
use PHPStan\Analyser\Scope;
use PHPStan\Node\FileNode;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;
use function explode;
use function preg_match;
use function sprintf;

/**
 * An @orisai-spaghetti-var-out or @orisai-spaghetti-var-optional tag outside the file's header doc block, which the
 * package does not read.
 *
 * @implements Rule<FileNode>
 */
final class HeaderTagPlacementRule implements Rule
{

	private HeaderTags $tags;

	public function __construct(HeaderTags $tags)
	{
		$this->tags = $tags;
	}

	public function getNodeType(): string
	{
		return FileNode::class;
	}

	public function processNode(Node $node, Scope $scope): array
	{
		$header = SeedVisitor::header($node->getNodes(), $this->tags);
		$errors = [];
		$seen = [];
		foreach ((new NodeFinder())->find($node->getNodes(), static fn (Node $node): bool => true) as $found) {
			foreach ($found->getComments() as $comment) {
				if (
					!$comment instanceof Doc
					|| isset($seen[$comment->getStartFilePos()])
					|| ($header !== null && $comment->getStartLine() === $header[1])
				) {
					continue;
				}

				$seen[$comment->getStartFilePos()] = true;
				foreach (explode("\n", $comment->getText()) as $offset => $text) {
					if (preg_match(
						'~^\s*(?:/\*\*|\*)?\s*@(orisai-spaghetti-var-(out|optional))\b~',
						$text,
						$match,
					) !== 1) {
						continue;
					}

					$errors[] = RuleErrorBuilder::message(sprintf(
						'PHPDoc tag @%s is only read in the file\'s header doc block; here it is ignored.',
						$match[1],
					))
						->identifier(
							$match[2] === 'out' ? 'orisai.spaghetti.outputTagNotInHeader' : 'orisai.spaghetti.optionalTagNotInHeader',
						)
						->line($comment->getStartLine() + $offset)
						->build();
				}
			}
		}

		return $errors;
	}

}
