<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Spaghetti\Unit\Rule;

use OriPhpstan\Spaghetti\Rule\IncludeNotDiscoverableRule;
use PHPStan\Rules\Rule;
use PHPStan\Testing\RuleTestCase;
use Tests\OriPhpstan\Spaghetti\Extension;

/**
 * @extends RuleTestCase<IncludeNotDiscoverableRule>
 */
final class IncludeNotDiscoverableRuleTest extends RuleTestCase
{

	private const Message = 'Path of the included file cannot be resolved to specific files.';

	private const Tip = 'Variables cannot be followed into a file that is not known, and the file is not known to be included here.'
		. ' Use a path made of literal strings, constants and __DIR__, or a variable holding a few literal strings.';

	protected function getRule(): Rule
	{
		return self::getContainer()->getByType(IncludeNotDiscoverableRule::class);
	}

	public function testPathsThatCannotBeResolvedAreReported(): void
	{
		$this->analyse([__DIR__ . '/Fixtures/NotDiscoverable/script.php'], [
			[self::Message, 13, self::Tip],
			[self::Message, 14, self::Tip],
			[self::Message, 16, self::Tip],
			[self::Message, 20, self::Tip],
			[self::Message, 22, self::Tip],
			[self::Message, 24, self::Tip],
		]);
	}

	public static function getAdditionalConfigFiles(): array
	{
		return Extension::configs();
	}

}
