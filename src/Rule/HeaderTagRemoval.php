<?php declare(strict_types = 1);

namespace OriPhpstan\Spaghetti\Rule;

use OriPhpstan\Spaghetti\Summary\HeaderTags;
use PhpParser\Comment\Doc;
use function array_reverse;
use function array_slice;
use function count;
use function in_array;
use function max;
use function min;
use function preg_match;
use function preg_replace;
use function preg_split;
use function rtrim;
use function sprintf;
use function strlen;
use function strrpos;
use function strspn;
use function substr;
use function substr_count;
use const PREG_SPLIT_NO_EMPTY;

/**
 * The code of a file without the tags declaring some of its header's variables.
 *
 * @phpstan-import-type Tag from HeaderTags
 */
final class HeaderTagRemoval
{

	private string $code;

	private string $doc;

	private int $start;

	private int $end;

	/** @var list<Tag> */
	private array $tags;

	private HeaderTags $headerTags;

	/** @var array<string, true> */
	private array $written;

	private bool $alone;

	/**
	 * @param string $code the code the doc comment was parsed from
	 * @param array<string, true> $written the variables the statement of the doc comment writes
	 * @param bool $alone whether no other doc comment would become the header
	 */
	public function __construct(HeaderTags $tags, string $code, Doc $doc, array $written, bool $alone)
	{
		$this->headerTags = $tags;
		$this->written = $written;
		$this->code = $code;
		$this->start = $doc->getStartFilePos();
		$this->end = $doc->getEndFilePos() + 1;
		$this->doc = substr($code, $this->start, $this->end - $this->start);
		$this->tags = $tags->of($this->doc);
		$this->alone = $alone;
	}

	public function getCode(): string
	{
		return $this->code;
	}

	/**
	 * @param list<string> $variables
	 * @return string|null null where the tags cannot be told apart from the rest of the doc comment or another doc
	 *     comment would become the header
	 */
	public function without(array $variables): ?string
	{
		$doc = $this->docWithout($variables);
		if ($doc === null || !$this->staysHeader($doc)) {
			return null;
		}

		return self::isEmpty($doc)
			? $this->withoutDoc()
			: substr($this->code, 0, $this->start) . $doc . substr($this->code, $this->end);
	}

	/**
	 * Whether nothing is left in the doc comment without the tags, or another one would become the header.
	 *
	 * @param list<string> $variables
	 */
	public function endsDoc(array $variables): bool
	{
		$doc = $this->docWithout($variables);

		return $doc !== null && (self::isEmpty($doc) || !$this->staysHeader($doc));
	}

	private function staysHeader(string $doc): bool
	{
		return $this->alone || $this->headerTags->declares($doc, $this->written);
	}

	/**
	 * The unified diff to the code with something removed, where the smallest one does not do.
	 *
	 * @param bool $whole whether to replace every line of the doc comment, so that no other fix of it applies in the
	 *     same round
	 * @return string|null null where PHPStan's own diff does; at the end of a file without a newline it adds one
	 */
	public function diffTo(string $new, bool $whole): ?string
	{
		$old = self::lines($this->code);
		$lines = self::lines($new);
		$last = count($old) - 1;
		if (!$whole && (substr($old[$last], -1) === "\n" || $old[$last] === ($lines[count($lines) - 1] ?? null))) {
			return null;
		}

		$first = 0;
		while (isset($old[$first], $lines[$first]) && $old[$first] === $lines[$first]) {
			$first++;
		}

		$removed = count($old) - count($lines);
		while ($last >= $first && $last - $removed >= $first && $old[$last] === $lines[$last - $removed]) {
			$last--;
		}

		if ($whole) {
			$first = min($first, substr_count($this->code, "\n", 0, $this->start));
			$last = max($last, substr_count($this->code, "\n", 0, $this->end));
		}

		$count = $last - $first + 1;
		$diff = sprintf("@@ -%d,%d +%d,%d @@\n", $first + 1, $count, $first + 1, $count - $removed);
		foreach (array_slice($old, $first, $count) as $line) {
			$diff .= '-' . rtrim($line, "\n") . "\n";
		}

		foreach (array_slice($lines, $first, $count - $removed) as $line) {
			$diff .= '+' . $line;
		}

		return $diff;
	}

	/**
	 * @param list<string> $variables
	 */
	private function docWithout(array $variables): ?string
	{
		$doc = $this->doc;
		$removed = false;
		foreach (array_reverse($this->tags) as $tag) {
			if ($tag['name'] === HeaderTags::Output || !in_array($tag['variable'], $variables, true)) {
				continue;
			}

			if ($tag['joined']) {
				return null;
			}

			[$from, $to] = self::rangeOf($doc, $tag['start'], $tag['end']);
			$doc = substr($doc, 0, $from) . substr($doc, $to);
			$removed = true;
		}

		return $removed ? $doc : null;
	}

	/**
	 * The lines of the tag, without the opening and the closing of the doc comment on them.
	 *
	 * @return array{int, int}
	 */
	private static function rangeOf(string $doc, int $start, int $end): array
	{
		$end += strspn($doc, " \t", $end);
		$lineStart = (int) strrpos(substr($doc, 0, $start), "\n");
		$lineStart = $lineStart > 0 ? $lineStart + 1 : 0;
		if ($lineStart === 0) {
			// After the opening: what separates the tag from it goes, the closing keeps its space.
			$from = strlen(rtrim(substr($doc, 0, $start), " \t"));

			return [$from, substr($doc, $end) === '*/' ? $end - 1 : $end];
		}

		$newline = preg_match('~\G\R~', $doc, $match, 0, $end) === 1 ? strlen($match[0]) : 0;

		return $newline > 0
			? [$lineStart, $end + $newline]
			: [$lineStart + strspn($doc, " \t", $lineStart), $end];
	}

	private static function isEmpty(string $doc): bool
	{
		return preg_match('~^/\*\*[\s*]*\*/$~', $doc) === 1;
	}

	private function withoutDoc(): string
	{
		$before = substr($this->code, 0, $this->start);
		$after = substr($this->code, $this->end);
		$after = substr($after, strspn($after, " \t"));
		$newline = strrpos($before, "\n");
		$indent = $newline === false ? $before : substr($before, $newline + 1);
		if (strspn($indent, " \t") !== strlen($indent)) {
			// Code or the opening tag on the same line.
			return preg_match('~^\R|^$~', $after) === 1 ? rtrim($before, " \t") . $after : $before . $after;
		}

		if ($after !== '' && preg_match('~^\R~', $after) !== 1) {
			return $before . $after;
		}

		$before = substr($before, 0, strlen($before) - strlen($indent));
		$after = (string) preg_replace('~^\R~', '', $after);
		if (preg_match('~^\s*$~', $after) === 1) {
			return (string) preg_replace('~(\R)\s+$~', '$1', $before);
		}

		// One of the blank lines around the comment separates what is left, none after the opening tag.
		return preg_match('~(?:<\?php[ \t]*|\R[ \t]*)\R$~i', $before) === 1
			? $before . preg_replace('~^(?:[ \t]*\R)+~', '', $after)
			: $before . $after;
	}

	/**
	 * @return list<string>
	 */
	private static function lines(string $code): array
	{
		$lines = preg_split('~(?<=\n)~', $code, -1, PREG_SPLIT_NO_EMPTY);

		return $lines !== false ? $lines : []; // @codeCoverageIgnore a constant pattern does not fail
	}

}
