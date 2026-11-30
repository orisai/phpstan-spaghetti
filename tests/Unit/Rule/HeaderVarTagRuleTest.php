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
final class HeaderVarTagRuleTest extends RuleTestCase
{

	private const Files = ['page', 'other_page', 'on_echo', 'on_other_assignment', 'wide', 'on_own_assignment', 'sanity'];

	protected function getRule(): Rule
	{
		return self::getContainer()->getByType(VarTagChangedExpressionTypeRule::class);
	}

	public function testPhpstanReportsNoNativeTypeOfAHeaderOfAnIncludedFile(): void
	{
		$files = array_map(
			static fn (string $name): string => __DIR__ . '/Fixtures/HeaderVarTag/' . $name . '.php',
			self::Files,
		);
		self::getContainer()->getByType(SummaryStore::class)->build($files);
		$this->analyse($files, [
			['PHPDoc tag @var with type int is not subtype of native type 5|\'five\'.', 4],
		]);
	}

	public static function getAdditionalConfigFiles(): array
	{
		return Extension::configs(__DIR__ . '/varTag.neon');
	}

}
