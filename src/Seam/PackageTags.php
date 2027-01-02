<?php declare(strict_types = 1);

namespace OriPhpstan\Spaghetti\Seam;

use OriPhpstan\Trace\Support\WrittenTags;
use PhpParser\Node;

/**
 * The PHPDoc tags of this package written in a file, on whatever they stand.
 */
final class PackageTags
{

	private const Prefix = '@orisai-spaghetti-';

	/**
	 * @param array<Node> $nodes the statements of the file
	 * @return list<array{string, int}> each tag's name and line
	 */
	public static function ofFile(string $file, array $nodes): array
	{
		$tags = [];
		foreach (WrittenTags::ofFile($file, $nodes, self::Prefix) as $tag) {
			$tags[] = [$tag->getName(), $tag->getLine()];
		}

		return $tags;
	}

	/**
	 * @return list<array{string, string, int}> each tag of the doc comment: its name, what follows it, its line counted from 0
	 */
	public static function ofText(string $doc): array
	{
		return WrittenTags::ofText($doc, self::Prefix);
	}

}
