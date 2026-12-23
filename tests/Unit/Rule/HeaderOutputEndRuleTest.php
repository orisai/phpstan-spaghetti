<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Spaghetti\Unit\Rule;

use OriPhpstan\Spaghetti\Rule\HeaderOutputAssignCollector;
use OriPhpstan\Spaghetti\Rule\HeaderOutputCaughtCollector;
use OriPhpstan\Spaghetti\Rule\HeaderOutputEndCollector;
use OriPhpstan\Spaghetti\Rule\HeaderOutputEndRule;
use OriPhpstan\Spaghetti\Rule\HeaderOutputIncludeCollector;
use OriPhpstan\Spaghetti\Summary\SummaryStore;
use PhpParser\Node;
use PHPStan\Collectors\Collector;
use PHPStan\Rules\Rule;
use PHPStan\Testing\RuleTestCase;
use Tests\OriPhpstan\Spaghetti\Extension;
use function sprintf;

/**
 * @extends RuleTestCase<HeaderOutputEndRule>
 */
final class HeaderOutputEndRuleTest extends RuleTestCase
{

	protected function getRule(): Rule
	{
		return self::getContainer()->getByType(HeaderOutputEndRule::class);
	}

	public function testEveryPathBackToTheIncluderLeavesEachOutputDefinedWithTheDeclaredType(): void
	{
		$this->analyse(RuleFixtures::buildOutputs(self::getContainer()->getByType(SummaryStore::class)), [
			[
				'Variable $value declared as output by the file header is not defined when the file returns.',
				8,
				sprintf(RuleFixtures::OutputTip, 2),
			],
			[
				'Variable $total declared as output by the file header expects string, int<0, max> given at the end of the file, written here.',
				7,
				sprintf(RuleFixtures::OutputTip, 4),
			],
			[
				'Variable $n declared as output by the file header expects string, int|string given at the end of the file.',
				8,
				sprintf(RuleFixtures::OutputTip, 4),
			],
			[
				'Variable $m declared as output by the file header expects string, int given at the end of the file.',
				6,
				sprintf(RuleFixtures::OutputTip, 4),
			],
			[
				'Variable $maybe declared as output by the file header might not be defined at the end of the file.',
				13,
				sprintf(RuleFixtures::OutputTip, 4),
			],
			[
				'Variable $never declared as output by the file header is not defined at the end of the file.',
				13,
				sprintf(RuleFixtures::OutputTip, 6),
			],
			[
				'Variable $wrong declared as output by the file header expects string, string|null given at the end of the file, written here.',
				13,
				sprintf(RuleFixtures::OutputTip, 5),
			],
		]);
	}

	public function testAnOutputIsOnlyPossiblyUndefinedAfterAnIncludeThePackageCannotFollow(): void
	{
		$files = [__DIR__ . '/Fixtures/Unresolved/page_out.php', __DIR__ . '/Fixtures/Unresolved/out.php'];
		self::getContainer()->getByType(SummaryStore::class)->build($files);
		$this->analyse($files, [
			[
				'Variable $value declared as output by the file header might not be defined at the end of the file.',
				5,
				sprintf(RuleFixtures::OutputTip, 2),
			],
		]);
	}

	/**
	 * @return list<Collector<Node, mixed>>
	 */
	protected function getCollectors(): array
	{
		return [
			self::getContainer()->getByType(HeaderOutputEndCollector::class),
			self::getContainer()->getByType(HeaderOutputAssignCollector::class),
			self::getContainer()->getByType(HeaderOutputIncludeCollector::class),
			self::getContainer()->getByType(HeaderOutputCaughtCollector::class),
		];
	}

	public function testAnOutputAWriteByNameMayHaveDefinedIsNotCertainlyUndefined(): void
	{
		$fixtures = __DIR__ . '/Fixtures/ByNameSites';
		$files = [];
		foreach (['out_any', 'out_known', 'page_outputs', 'page_known_outputs'] as $name) {
			$files[] = $fixtures . '/' . $name . '.php';
		}

		self::getContainer()->getByType(SummaryStore::class)->build($files);
		$tip = sprintf(RuleFixtures::OutputTip, 3);
		$this->analyse($files, [
			['Variable $result declared as output by the file header might not be defined at the end of the file.', 5, $tip],
			['Variable $result declared as output by the file header is not defined at the end of the file.', 7, $tip],
		]);
	}

	public static function getAdditionalConfigFiles(): array
	{
		return Extension::configs();
	}

}
