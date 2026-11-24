<?php declare(strict_types = 1);

namespace OriPhpstan\Spaghetti\Typing;

use function mt_rand;

/**
 * @internal
 */
final class Seed
{

	public const Enter = 'enter';

	public const EnterMaybe = 'enterMaybe';

	public const Leave = 'leave';

	public const LeaveMaybe = 'leaveMaybe';

	public const LeaveFlags = 'leaveFlags';

	public const End = 'end';

	public const Header = 'header';

	public const Maybe = 'maybe';

	public const Included = 'included';

	/**
	 * @phpstan-impure
	 */
	public static function enter(): void
	{
		// Only analysed, never executed.
	}

	/**
	 * @phpstan-impure
	 */
	public static function enterMaybe(): void
	{
		// Only analysed, never executed.
	}

	/**
	 * @phpstan-impure
	 */
	public static function leave(): void
	{
		// Only analysed, never executed.
	}

	/**
	 * @phpstan-impure
	 */
	public static function leaveMaybe(): void
	{
		// Only analysed, never executed.
	}

	/**
	 * @phpstan-impure
	 */
	public static function leaveFlags(): void
	{
		// Only analysed, never executed.
	}

	/**
	 * @phpstan-impure
	 */
	public static function header(): void
	{
		// Only analysed, never executed.
	}

	/**
	 * @phpstan-impure
	 */
	public static function end(): void
	{
		// Only analysed, never executed.
	}

	/**
	 * @phpstan-pure
	 */
	public static function included(string $file): bool
	{
		return $file !== '';
	}

	/**
	 * @phpstan-impure
	 */
	public static function maybe(): bool
	{
		return mt_rand(0, 1) === 1;
	}

}
