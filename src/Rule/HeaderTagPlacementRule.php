<?php declare(strict_types = 1);

namespace OriPhpstan\Spaghetti\Rule;

use OriPhpstan\Spaghetti\Seam\Packages;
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

	private const NotInHeader = [
		HeaderTags::Output => 'orisai.spaghetti.outputTagNotInHeader',
		HeaderTags::Optional => 'orisai.spaghetti.optionalTagNotInHeader',
		HeaderTags::Clobbered => 'orisai.spaghetti.clobberedTagNotInHeader',
	];

	private HeaderTags $tags;

	private Packages $packages;

	public function __construct(HeaderTags $tags, Packages $packages)
	{
		$this->packages = $packages;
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
		$isShared = $tags !== []
			&& $this->packages->isOpen()
			&& !SeedVisitor::isInternal($node->getNodes(), $this->tags);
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

			if ($name === HeaderTags::Clobbered && !$isShared) {
				$errors[] = Findings::message(sprintf(
					'PHPDoc tag %s is ignored in %s: every includer is known and the code tells what it writes.',
					$name,
					$this->packages->isOpen() ? 'an @internal file' : 'a file of a closed project',
				))
					->identifier('orisai.spaghetti.clobberedTagNotNeeded')
					->tip('Remove the tag. Only a file code outside the package may include needs it.')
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
				->identifier(self::NotInHeader[$name])
				->line($line)
				->build();
		}

		return $errors;
	}

}
