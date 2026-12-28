<?php declare(strict_types = 1);

namespace OriPhpstan\Spaghetti\Includes;

use ParseError;
use function array_fill_keys;
use function fclose;
use function filesize;
use function fopen;
use function fread;
use function in_array;
use function ini_get;
use function is_array;
use function ltrim;
use function preg_match;
use function sha1;
use function strtolower;
use function substr;
use function token_get_all;
use const T_CONSTANT_ENCAPSED_STRING;
use const T_EVAL;
use const T_INCLUDE;
use const T_INCLUDE_ONCE;
use const T_REQUIRE;
use const T_REQUIRE_ONCE;
use const T_STRING_VARNAME;
use const T_VARIABLE;
use const TOKEN_PARSE;

/**
 * What is told of a file `excludePaths` leaves out, which may be too large, broken or no PHP at all: by its tokens, in
 * bounded time and memory, and as a use where they do not tell.
 *
 * @phpstan-type Uses array{names: array<string, true>, byName: string|null, includes: bool}
 */
final class ExcludedCode
{

	/** Bytes; the tokens of a larger file are not read. */
	public const MaxSize = 512 * 1_024;

	private const Chunk = 64 * 1_024;

	private const ByName = ['compact', 'extract', 'get_defined_vars'];

	private SourceFiles $sources;

	/** @var array<string, array{string, Uses|null}> */
	private array $uses = [];

	public function __construct(SourceFiles $sources)
	{
		$this->sources = $sources;
	}

	/**
	 * Whether the file has an opening tag, true where it cannot be read.
	 */
	public function hasCode(string $file): bool
	{
		$handle = @fopen($this->sources->toAnalysed($file), 'r');
		if ($handle === false) {
			return true;
		}

		$tag = (bool) ini_get('short_open_tag') ? '~<\?~' : '~<\?(?:=|php)~i';
		$last = '';
		do {
			$chunk = (string) @fread($handle, self::Chunk);
			$found = preg_match($tag, $last . $chunk) === 1;
			$last = substr($chunk, -4);
		} while (!$found && $chunk !== '');

		fclose($handle);

		return $found;
	}

	/**
	 * @return bool|array{string|null, bool} true where the code names the variable, else the use by name that may be of
	 *     it (null for an include) and whether the code could be read
	 */
	public function mayRead(string $file, string $name)
	{
		$uses = $this->usesOf($file);
		if ($uses === null) {
			return [null, false];
		}

		if (isset($uses['names'][$name])) {
			return true;
		}

		return $uses['byName'] !== null || $uses['includes'] ? [$uses['byName'], true] : false;
	}

	/**
	 * @return Uses|null
	 */
	private function usesOf(string $file): ?array
	{
		$size = @filesize($this->sources->toAnalysed($file));
		$code = $size !== false && $size <= self::MaxSize ? $this->sources->read($file) : false;
		if ($code === false) {
			return null;
		}

		$hash = sha1($code);
		if (($this->uses[$file][0] ?? null) !== $hash) {
			$this->uses[$file] = [$hash, self::scan($code)];
		}

		return $this->uses[$file][1];
	}

	/**
	 * @return Uses|null null where the code does not parse
	 */
	private static function scan(string $code): ?array
	{
		try {
			$tokens = @token_get_all($code, TOKEN_PARSE);
		} catch (ParseError $error) {
			return null;
		}

		$names = [];
		$byName = null;
		$includes = false;
		$afterDollar = false;
		foreach ($tokens as $token) {
			if (!is_array($token)) {
				if ($afterDollar && $token === '{') {
					$byName ??= 'a variable variable';
				}

				$afterDollar = $token === '$';

				continue;
			}

			[$id, $text] = $token;
			if ($id === T_VARIABLE) {
				$names[] = substr($text, 1);
				$byName ??= $afterDollar ? 'a variable variable' : ($text === '$GLOBALS' ? $text : null);
			} elseif ($id === T_CONSTANT_ENCAPSED_STRING) {
				$text = substr($text, 1, -1);
				$names[] = $text;
			} elseif ($id === T_STRING_VARNAME) {
				$names[] = $text;
			} elseif ($id === T_EVAL) {
				$byName ??= 'eval';
			} elseif (in_array($id, [T_INCLUDE, T_INCLUDE_ONCE, T_REQUIRE, T_REQUIRE_ONCE], true)) {
				$includes = true;
			}

			$function = strtolower(ltrim($text, '\\'));
			if (in_array($function, self::ByName, true)) {
				$byName ??= $function . '()';
			}

			$afterDollar = false;
		}

		return ['names' => array_fill_keys($names, true), 'byName' => $byName, 'includes' => $includes];
	}

}
