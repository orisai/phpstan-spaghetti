<?php declare(strict_types = 1);

namespace OriPhpstan\Spaghetti\Summary;

use PHPStan\Type\FileTypeMapper;
use function is_string;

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

	private HeaderTags $tags;

	public function __construct(FileTypeMapper $fileTypeMapper, TypeDescriptions $descriptions, HeaderTags $tags)
	{
		$this->tags = $tags;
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
					$line + $this->tags->lineOf($doc, $name),
				];
			}
		}

		return $declared;
	}

	/**
	 * The variables a header declares as an input, optional ones included.
	 *
	 * @param array{string, int, array<string, true>} $header
	 * @return array<string, true>
	 */
	public function declared(array $header): array
	{
		[$doc, , $written] = $header;
		$names = [];
		foreach ($this->tags->of($doc) as $tag) {
			if (
				$tag['name'] === HeaderTags::Optional
				|| ($tag['name'] !== HeaderTags::Output && !isset($written[$tag['variable']]))
			) {
				$names[$tag['variable']] = true;
			}
		}

		return $names;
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

}
