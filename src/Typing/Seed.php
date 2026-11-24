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

	public const Included = 'included';

	/**
	 * @phpstan-pure
	 */
	public static function included(string $file): bool
	{
		return $file !== '';
	}

}
