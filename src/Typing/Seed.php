<?php declare(strict_types = 1);

namespace OriPhpstan\Spaghetti\Typing;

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

	public const Defaulted = 'defaulted';

	public const Included = 'included';

	public const Optional = 'optional';

	/**
	 * @phpstan-pure
	 */
	public static function included(string $file): bool
	{
		return $file !== '';
	}

	/**
	 * @phpstan-pure
	 */
	public static function optional(string $name): bool
	{
		return $name !== '';
	}

}
