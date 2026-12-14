<?php declare(strict_types = 1);

namespace OriPhpstan\Spaghetti\Summary;

use PHPStan\Type\FileTypeMapper;
use function explode;
use function is_string;
use function preg_match;
use function preg_quote;

/**
 * The types a file's header declares: its inputs (`@var`) and its outputs (`@orisai-spaghetti-var-out`), resolved in
 * the file's name scope as PHPStan resolves the header's own tags.
 *
 * @phpstan-import-type Declared from FileSummary
 */
final class HeaderTypes
{

	private FileTypeMapper $fileTypeMapper;

	private TypeDescriptions $descriptions;

	public function __construct(FileTypeMapper $fileTypeMapper, TypeDescriptions $descriptions)
	{
		$this->fileTypeMapper = $fileTypeMapper;
		$this->descriptions = $descriptions;
	}

	/**
	 * @param array{string, int, array<string, true>}|null $header
	 * @return Declared
	 */
	public function inputs(string $file, ?array $header): array
	{
		if ($header === null) {
			return [];
		}

		[$doc, $line, $assigned] = $header;
		$declared = [];
		foreach ($this->fileTypeMapper->getResolvedPhpDoc(
			$file,
			null,
			null,
			null,
			$doc,
		)->getVarTags() as $name => $varTag) {
			if (is_string($name) && !isset($assigned[$name])) {
				$declared[$name] = [
					$this->descriptions->describe($varTag->getType()),
					self::tagLine($doc, $line, $name),
				];
			}
		}

		return $declared;
	}

	/**
	 * @param array<string, array{string, int, string}> $outputs
	 * @return Declared
	 */
	public function outputs(string $file, array $outputs): array
	{
		$declared = [];
		foreach ($outputs as $name => [$type, $line]) {
			$varTag = $this->fileTypeMapper->getResolvedPhpDoc(
				$file,
				null,
				null,
				null,
				'/** @var ' . $type . ' $' . $name . ' */',
			)->getVarTags()[$name] ?? null;
			if ($varTag !== null) {
				$declared[$name] = [$this->descriptions->describe($varTag->getType()), $line];
			}
		}

		return $declared;
	}

	private static function tagLine(string $doc, int $line, string $name): int
	{
		$found = null;
		foreach (explode("\n", $doc) as $offset => $text) {
			if (preg_match(
				'~@(phpstan-|psalm-)?var\s[^\n]*?\$' . preg_quote($name, '~') . '\b~',
				$text,
				$match,
			) !== 1) {
				continue;
			}

			// PHPStan takes @phpstan-var over @psalm-var over @var.
			$rank = ['phpstan-' => 0, 'psalm-' => 1, '' => 2][$match[1] ?? ''];
			if ($found === null || $rank < $found[0]) {
				$found = [$rank, $line + $offset];
			}
		}

		return $found !== null ? $found[1] : $line;
	}

}
