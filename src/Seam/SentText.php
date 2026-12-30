<?php declare(strict_types = 1);

namespace OriPhpstan\Spaghetti\Seam;

use OriPhpstan\Trace\Support\SentText as TraceSentText;

/**
 * Text sent from PHPStan's worker processes, which lose the bytes of a string that is not valid UTF-8.
 */
final class SentText
{

	private function __construct()
	{
	}

	/**
	 * @template T
	 * @param T $data scalars and arrays of them
	 * @return T with every string valid UTF-8, the data itself where it is already
	 */
	public static function encode($data)
	{
		return TraceSentText::encode($data);
	}

	/**
	 * @template T
	 * @param T $data what encode() returned, or an array of it
	 * @return T
	 */
	public static function decode($data)
	{
		return TraceSentText::decode($data);
	}

	/**
	 * The text as a finding shows it: each byte that is not valid UTF-8 as PHP writes it in a string, `\xE8`.
	 */
	public static function readable(string $text): string
	{
		return TraceSentText::readable($text);
	}

}
