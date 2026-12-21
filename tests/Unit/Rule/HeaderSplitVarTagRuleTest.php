<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Spaghetti\Unit\Rule;

use OriPhpstan\Spaghetti\Summary\SummaryStore;
use PHPStan\Rules\PhpDoc\VarTagChangedExpressionTypeRule;
use PHPStan\Rules\Rule;
use PHPStan\Testing\RuleTestCase;
use Tests\OriPhpstan\Spaghetti\Extension;
use function array_map;

/**
 * @extends RuleTestCase<VarTagChangedExpressionTypeRule>
 */
final class HeaderSplitVarTagRuleTest extends RuleTestCase
{

	protected function getRule(): Rule
	{
		// @phpstan-ignore phpstanApi.classConstant (PHPStan's own rule under test)
		return self::getContainer()->getByType(VarTagChangedExpressionTypeRule::class);
	}

	public function testTheHeaderOnTheFirstAssignmentIsAppliedBeforeTheSitesTypesLikeAnyHeader(): void
	{
		$files = array_map(
			static fn (string $name): string => __DIR__ . '/Fixtures/HeaderSplit/' . $name . '.php',
			['page', 'split', 'output'],
		);
		self::getContainer()->getByType(SummaryStore::class)->build($files);
		// IncludeHeaderRule reports the sites' strings for the declared ints, at the include sites.
		$this->analyse($files, []);
	}

	public static function getAdditionalConfigFiles(): array
	{
		return Extension::configs(__DIR__ . '/varTagPhpDoc.neon');
	}

}
