<?php declare(strict_types = 1);

namespace OriPhpstan\Spaghetti\Summary;

use PHPStan\Type\ErrorType;
use PHPStan\Type\FileTypeMapper;
use PHPStan\Type\NeverType;
use PHPStan\Type\ObjectType;
use PHPStan\Type\Type;
use PHPStan\Type\TypeTraverser;
use Throwable;
use function is_string;
use function preg_match_all;
use function substr_count;
use const PREG_OFFSET_CAPTURE;

/**
 * The types a file's header declares: its inputs (`@var`) and its outputs (`@orisai-spaghetti-var-out`), resolved in
 * the file's name scope as PHPStan resolves the header's own tags.
 *
 * @phpstan-type Signature array{throws: array{string, int}|null, returns: array{string, int}|null, unresolvable: int|null}
 * @phpstan-import-type Declared from FileSummary
 */
final class HeaderTypes
{

	/** In the order PHPStan prefers them (`PhpDocNodeResolver`). */
	private const ReturnTags = ['phpstan-return', 'psalm-return', 'phan-real-return', 'phan-return', 'return'];

	private const ThrowsTags = ['phpstan-throws', 'throws'];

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
	 * @param array{string, int, array<string, true>, bool}|null $header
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
	 * What the header says the file throws and returns (`@throws`, `@return`), each with its line, and the line of a
	 * `@return` nobody can resolve.
	 *
	 * @param array{string, int, array<string, true>, bool}|null $header
	 * @return Signature|null
	 */
	public function signature(string $file, ?array $header): ?array
	{
		if ($header === null || $header[3]) {
			return null;
		}

		[$doc, $line] = $header;
		$resolved = $this->fileTypeMapper->getResolvedPhpDoc($file, null, null, null, $doc);
		$tag = $resolved->getThrowsTag();
		$throws = $tag !== null ? $tag->getType() : null;
		if (
			$throws !== null
			&& !$throws->isVoid()->yes()
			&& !(new ObjectType(Throwable::class))->isSuperTypeOf(
				$throws,
			)->yes()
		) {
			$throws = null;
		}

		$tag = $resolved->getReturnTag();
		$returns = $tag !== null ? $tag->getType() : null;
		$returnLine = $line + self::lineIn($doc, self::ReturnTags);
		$unresolvable = $returns !== null && self::isUnresolvable($returns);
		if ($throws === null && $returns === null) {
			return null;
		}

		return [
			'throws' => $throws !== null
				? [$this->descriptions->describe($throws), $line + self::lineIn($doc, self::ThrowsTags)]
				: null,
			'returns' => $returns !== null && !$unresolvable
				? [$this->descriptions->describe($returns), $returnLine]
				: null,
			'unresolvable' => $unresolvable ? $returnLine : null,
		];
	}

	public static function isUnresolvable(Type $type): bool
	{
		$found = false;
		TypeTraverser::map($type, static function (Type $type, callable $traverse) use (&$found): Type {
			if ($type instanceof ErrorType || ($type instanceof NeverType && !$type->isExplicit())) {
				$found = true;

				return $type;
			}

			return $traverse($type);
		});

		return $found;
	}

	/**
	 * The line of the last of the tags PHPStan takes, counted from 0 at the doc's first.
	 *
	 * @param list<string> $tags
	 */
	private static function lineIn(string $doc, array $tags): int
	{
		foreach ($tags as $tag) {
			$count = (int) preg_match_all('~@' . $tag . '(?![\w-])~', $doc, $matches, PREG_OFFSET_CAPTURE);
			if ($count > 0) {
				return substr_count($doc, "\n", 0, $matches[0][$count - 1][1]);
			}
		}

		return 0;
	}

	/**
	 * The variables a header declares as an input, optional ones included.
	 *
	 * @param array{string, int, array<string, true>, bool} $header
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
