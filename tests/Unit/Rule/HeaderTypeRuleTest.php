<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Spaghetti\Unit\Rule;

use OriPhpstan\Spaghetti\Rule\HeaderTypeRule;
use OriPhpstan\Spaghetti\Summary\SummaryStore;
use PHPStan\Rules\Rule;
use PHPStan\Testing\RuleTestCase;
use function strlen;
use function strpos;
use function substr;

/**
 * @extends RuleTestCase<HeaderTypeRule>
 */
final class HeaderTypeRuleTest extends RuleTestCase
{

	private const Fixtures = __DIR__ . '/Fixtures/Header';

	protected function getRule(): Rule
	{
		return self::getContainer()->getByType(HeaderTypeRule::class);
	}

	public function testAHeaderTypeNarrowerThanAnIncludeSiteOrAVariableMissingThereIsReported(): void
	{
		$files = [self::Fixtures . '/page.php', self::Fixtures . '/other_page.php', self::Fixtures . '/header.php'];
		self::getContainer()->getByType(SummaryStore::class)->build($files);
		$workingDirectory = self::getContainer()->getParameter('currentWorkingDirectory');
		self::assertIsString($workingDirectory);
		$fixtures = strpos(self::Fixtures, $workingDirectory . '/') === 0
			? substr(self::Fixtures, strlen($workingDirectory) + 1)
			: self::Fixtures;

		$this->analyse($files, [
			[
				'Variable $count is declared as int by the file header, but ' . $fixtures . '/other_page.php includes the file with \'five\'.',
				2,
				'The header may declare a type only as precise as every include site provides. The include on line 6 gives \'five\'.',
			],
			[
				'Variable $maybe is declared by the file header, but it might not be defined where ' . $fixtures . '/page.php includes the file.',
				2,
				'The include is on line 10.',
			],
			[
				'Variable $missing is declared by the file header, but it is not defined where ' . $fixtures . '/other_page.php includes the file.',
				2,
				'The include is on line 6.',
			],
			[
				'Variable $title is declared as string by the file header, but ' . $fixtures . '/page.php includes the file with \'x\'|null.',
				2,
				'The header may declare a type only as precise as every include site provides. The include on line 10 gives \'x\'|null.',
			],
		]);
	}

	public static function getAdditionalConfigFiles(): array
	{
		return [__DIR__ . '/../../../extension.neon'];
	}

}
