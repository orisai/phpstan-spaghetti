<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Spaghetti\Unit\Rule;

use OriPhpstan\Spaghetti\Rule\HeaderVariableAssignTypeRule;
use OriPhpstan\Spaghetti\Summary\SummaryStore;
use PHPStan\Rules\Rule;
use PHPStan\Testing\RuleTestCase;
use function sprintf;

/**
 * @extends RuleTestCase<HeaderVariableAssignTypeRule>
 */
final class HeaderVariableAssignTypeRuleTest extends RuleTestCase
{

	public const Fixtures = __DIR__ . '/Fixtures/HeaderAssign';

	public const Tip = 'The header declares it on line %d; the include sites continue with what the file assigns.';

	protected function getRule(): Rule
	{
		return self::getContainer()->getByType(HeaderVariableAssignTypeRule::class);
	}

	public function testAnIncludedFileAssigningAHeaderVariableATypeTheHeaderDoesNotAcceptIsReported(): void
	{
		$files = [self::Fixtures . '/page.php', self::Fixtures . '/part.php', self::Fixtures . '/sub.php', self::Fixtures . '/entry.php'];
		self::getContainer()->getByType(SummaryStore::class)->build($files);
		$this->analyse($files, [
			['Variable $count declared by the file header expects int, string assigned.', 11, sprintf(self::Tip, 3)],
			['Variable $title declared by the file header expects string, null assigned.', 14, sprintf(self::Tip, 5)],
			[
				'Variable $items declared by the file header expects list<int>, non-empty-list<\'x\'|int> assigned.',
				16,
				sprintf(self::Tip, 6),
			],
			['Variable $counter declared by the file header expects int, string assigned.', 18, sprintf(
				self::Tip,
				8,
			)],
			['Variable $count declared by the file header expects int, string assigned.', 19, sprintf(self::Tip, 3)],
			['Variable $count declared by the file header expects int, string|null assigned.', 24, sprintf(
				self::Tip,
				3,
			)],
		]);
	}

	public static function getAdditionalConfigFiles(): array
	{
		return [__DIR__ . '/../../../extension.neon'];
	}

}
