<?php declare(strict_types = 1);

namespace OriPhpstan\Spaghetti\Rule;

use OriPhpstan\Spaghetti\Seam\SentText;
use PHPStan\Rules\RuleError;
use PHPStan\Rules\RuleErrorBuilder;

/**
 * The findings of the package: their messages are the same from a worker and from the main process.
 */
final class Findings
{

	private function __construct()
	{
	}

	/**
	 * @return RuleErrorBuilder<RuleError>
	 */
	public static function message(string $message): RuleErrorBuilder
	{
		return RuleErrorBuilder::message(SentText::readable($message));
	}

}
