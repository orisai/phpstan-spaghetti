<?php declare(strict_types = 1);

namespace OriPhpstan\Spaghetti\Rule;

use OriPhpstan\Spaghetti\Seam\PackageTags;
use OriPhpstan\Spaghetti\Summary\HeaderTags;
use OriPhpstan\Spaghetti\Typing\SeedVisitor;
use PhpParser\Node;
use PHPStan\Analyser\Scope;
use PHPStan\Node\FileNode;
use PHPStan\Rules\Rule;
use function in_array;
use function sprintf;
use function substr_count;

/**
 * A tag of this package outside the file's header doc block, which the package does not read, and one of an unknown
 * name.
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
		$tags = PackageTags::ofFile($scope->getFile(), $node->getNodes());
		$header = $tags === [] ? null : SeedVisitor::header($node->getNodes(), $this->tags);
		$errors = [];
		foreach ($tags as [$name, $line]) {
			if (!in_array($name, [HeaderTags::Output, HeaderTags::Optional, HeaderTags::Clobbered], true)) {
				$errors[] = Findings::message(sprintf('Unknown PHPDoc tag %s.', $name))
					->identifier('orisai.spaghetti.unknownTag')
					->tip(sprintf(
						'The tags of this package are %s, %s and %s.',
						HeaderTags::Output,
						HeaderTags::Optional,
						HeaderTags::Clobbered,
					))
					->line($line)
					->build();

				continue;
			}

			if ($name === HeaderTags::Clobbered) {
				$errors[] = Findings::message(sprintf(
					'PHPDoc tag %s is ignored in an analysed file, whose code tells what it writes.',
					$name,
				))
					->identifier('orisai.spaghetti.clobberedTagNotNeeded')
					->tip('Remove the tag. Only a file outside the analysed paths needs it.')
					->line($line)
					->build();

				continue;
			}

			if (
				$header !== null
				&& $line >= $header[1]
				&& $line <= $header[1] + substr_count($header[0], "\n")
			) {
				continue;
			}

			$errors[] = Findings::message(sprintf(
				'PHPDoc tag %s is only read in the file\'s header doc block; here it is ignored.',
				$name,
			))
				->identifier(
					$name === HeaderTags::Output
						? 'orisai.spaghetti.outputTagNotInHeader'
						: 'orisai.spaghetti.optionalTagNotInHeader',
				)
				->line($line)
				->build();
		}

		return $errors;
	}

}
