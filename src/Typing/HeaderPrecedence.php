<?php declare(strict_types = 1);

namespace OriPhpstan\Spaghetti\Typing;

use InvalidArgumentException;
use function in_array;
use function sprintf;

final class HeaderPrecedence
{

	public const Header = 'header';

	public const Site = 'site';

	/**
	 * @return self::Header|self::Site
	 */
	public static function from(string $value): string
	{
		if (!in_array($value, [self::Header, self::Site], true)) {
			throw new InvalidArgumentException(sprintf(
				"Parameter orisai.spaghetti.headerPrecedence must be '%s' or '%s', '%s' given.",
				self::Header,
				self::Site,
				$value,
			));
		}

		return $value;
	}

}
