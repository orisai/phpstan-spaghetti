<?php declare(strict_types = 1);

namespace OriPhpstan\Spaghetti\Summary;

use OriPhpstan\Spaghetti\Seam\Packages;
use PHPStan\PhpDocParser\Ast\Attribute;
use PHPStan\PhpDocParser\Ast\PhpDoc\GenericTagValueNode;
use PHPStan\PhpDocParser\Ast\PhpDoc\VarTagValueNode;
use PHPStan\PhpDocParser\Lexer\Lexer;
use PHPStan\PhpDocParser\Parser\ConstExprParser;
use PHPStan\PhpDocParser\Parser\PhpDocParser;
use PHPStan\PhpDocParser\Parser\TokenIterator;
use PHPStan\PhpDocParser\Parser\TypeParser;
use PHPStan\PhpDocParser\ParserConfig;
use function array_fill_keys;
use function array_search;
use function assert;
use function count;
use function is_int;
use function preg_match;
use function preg_match_all;
use function preg_quote;
use function strlen;
use function strpos;
use function substr;
use function substr_count;
use function trim;
use const PREG_OFFSET_CAPTURE;

/**
 * Where the tags of a doc comment that declare a variable are: from the `@` to the end of the description.
 *
 * @phpstan-type Tag array{name: string, variable: string, line: int, start: int, end: int, joined: bool}
 */
final class HeaderTags
{

	public const Optional = '@orisai-spaghetti-var-optional';

	public const Output = '@orisai-spaghetti-var-out';

	public const Clobbered = '@orisai-spaghetti-var-clobbered';

	/** The tags PHPStan reads as @var, the one it prefers last. */
	private const VarTags = ['@var', '@phan-var', '@psalm-var', '@phpstan-var'];

	private Lexer $lexer;

	private PhpDocParser $parser;

	/** @var array{string, list<Tag>}|null of the last doc: a header is asked about once for each variable it declares */
	private ?array $last = null;

	private bool $isOpen;

	public function __construct(Packages $packages)
	{
		$this->isOpen = $packages->isOpen();
		$config = new ParserConfig(['lines' => true, 'indexes' => true]);
		$constants = new ConstExprParser($config);
		$this->lexer = new Lexer($config);
		$this->parser = new PhpDocParser($config, new TypeParser($config, $constants), $constants);
	}

	/**
	 * @return list<Tag> `line` counted from 0 at the doc's first, `start` and `end` as offsets in the doc, `joined`
	 *     where the description holds what looks like another tag
	 */
	public function of(string $doc): array
	{
		if ($this->last === null || $this->last[0] !== $doc) {
			$this->last = [$doc, $this->parse($doc)];
		}

		return $this->last[1];
	}

	/**
	 * @return list<Tag>
	 */
	private function parse(string $doc): array
	{
		$tokens = $this->lexer->tokenize($doc);
		$starts = [];
		$ends = [];
		$offset = 0;
		foreach ($tokens as $i => $token) {
			$starts[$i] = $offset;
			$offset += strlen($token[Lexer::VALUE_OFFSET]);
			$ends[$i] = $offset;
		}

		$tags = [];
		foreach ($this->parser->parse(new TokenIterator($tokens))->getTags() as $tag) {
			$variable = null;
			if ($tag->value instanceof VarTagValueNode) {
				$variable = $tag->value->variableName;
			} elseif (
				$tag->value instanceof GenericTagValueNode
				&& ($tag->name === self::Optional || $tag->name === self::Output)
			) {
				$values = $this->parser->parse(
					new TokenIterator($this->lexer->tokenize('/** @var ' . trim($tag->value->value) . ' */')),
				)->getVarTagValues();
				$variable = count($values) === 1 ? $values[0]->variableName : null;
			}

			if ($variable === null || $variable === '') {
				continue;
			}

			$first = $tag->getAttribute(Attribute::START_INDEX);
			$last = $tag->getAttribute(Attribute::END_INDEX);
			assert(is_int($first) && is_int($last) && isset($starts[$first], $ends[$last]));
			$start = $starts[$first];
			$text = substr($doc, $start, $ends[$last] - $start);
			$named = preg_match('~' . preg_quote($variable, '~') . '\b~', $text, $match, PREG_OFFSET_CAPTURE) === 1
				? $match[0][1] + strlen($variable)
				: strlen($text);
			// PHPStan's parser takes the paragraphs after the tag for its description.
			$end = preg_match('~\R[ \t]*\*?[ \t]*\R~', $text, $match, PREG_OFFSET_CAPTURE, $named) === 1
				? $match[0][1]
				: strlen($text);
			$tags[] = [
				'name' => $tag->name,
				'variable' => substr($variable, 1),
				'line' => substr_count($doc, "\n", 0, $start),
				'start' => $start,
				'end' => $start + $end,
				'joined' => preg_match('~\s@[a-z]~i', substr($text, 0, $end), $match, 0, $named) === 1,
			];
		}

		return $tags;
	}

	/**
	 * Whether the doc is a file header where its statement stands first: it declares an output, an optional input or, in
	 * an open project, a clobbered variable, or names a variable the statement does not write.
	 *
	 * @param array<string, true> $written the variables the statement writes
	 */
	public function declares(string $doc, array $written): bool
	{
		if (preg_match('~^\s*(?:/\*\*|\*)?\s*@orisai-spaghetti-var-(?:out|optional)\b~m', $doc) === 1) {
			return true;
		}

		if ($this->isOpen && $this->clobbered($doc) !== [] && !$this->isInternal($doc)) {
			return true;
		}

		if (preg_match('~@(?:phan-|psalm-|phpstan-)?var\s~', $doc) !== 1) {
			return false;
		}

		foreach ($this->of($doc) as $tag) {
			if (!isset($written[$tag['variable']])) {
				return true;
			}
		}

		return false;
	}

	/**
	 * The variables the doc says the file uses for itself.
	 *
	 * @return array<string, true>
	 */
	public function clobbered(string $doc): array
	{
		preg_match_all('~^\s*(?:/\*\*|\*)?\s*' . self::Clobbered . '[ \t]+\$(\w+)(?!\S)~m', $doc, $matches);

		return array_fill_keys($matches[1], true);
	}

	/**
	 * Whether the doc has an `@internal` tag, as PHPStan reads it.
	 */
	public function isInternal(string $doc): bool
	{
		return strpos($doc, '@internal') !== false
			&& $this->parser->parse(new TokenIterator($this->lexer->tokenize($doc)))->getTagsByName('@internal') !== [];
	}

	/**
	 * The line of the tag PHPStan takes the variable's type from, counted from 0 at the doc's first.
	 */
	public function lineOf(string $doc, string $variable): int
	{
		$line = 0;
		$best = -1;
		foreach ($this->of($doc) as $tag) {
			$rank = array_search($tag['name'], self::VarTags, true);
			if ($tag['variable'] === $variable && $rank !== false && $rank >= $best) {
				$best = $rank;
				$line = $tag['line'];
			}
		}

		return $line;
	}

}
