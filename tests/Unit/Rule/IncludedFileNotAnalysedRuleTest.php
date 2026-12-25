<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Spaghetti\Unit\Rule;

use OriPhpstan\Spaghetti\Rule\IncludedFileNotAnalysedRule;
use OriPhpstan\Spaghetti\Summary\SummaryStore;
use OriPhpstan\Spaghetti\Summary\SummaryValueExtension;
use PHPStan\Rules\Rule;
use PHPStan\Testing\RuleTestCase;
use Tests\OriPhpstan\Spaghetti\Extension;
use Tests\OriPhpstan\Spaghetti\Toolkit\TempDirectory;
use function copy;
use function file_put_contents;
use function ini_get;
use function mkdir;
use function realpath;
use function rmdir;
use function strlen;
use function strpos;
use function substr;
use function unlink;

/**
 * @extends RuleTestCase<IncludedFileNotAnalysedRule>
 */
final class IncludedFileNotAnalysedRuleTest extends RuleTestCase
{

	private const Fixtures = __DIR__ . '/Fixtures/NotAnalysed';

	private const Tip = 'The variables it defines are not known here and those it reads are not checked. Add the file to'
		. ' the analysed paths, or declare '
		. 'what it reads (@var) and defines (@orisai-spaghetti-var-out) in its header.';

	private const Copied = [
		'app/page.php',
		'app/part.php',
		'outside/code.php',
		'outside/static.html',
		'outside/echo.php',
		'outside/short.php',
		'outside/contract.php',
	];

	protected function getRule(): Rule
	{
		return self::getContainer()->getByType(IncludedFileNotAnalysedRule::class);
	}

	public function testAnIncludeOfAFileWithCodeOutsideTheAnalysedPathsIsReportedOncePerSiteAndTarget(): void
	{
		$files = self::build();
		$expected = [
			[self::message('code.php'), 3, self::Tip],
			[self::message('echo.php'), 5, self::Tip],
		];
		// PHP runs `<?` as code only with short_open_tag on; the lexer of the analysing PHP decides, as PHP's would.
		if ((bool) ini_get('short_open_tag')) {
			$expected[] = [self::message('short.php'), 6, self::Tip];
		}

		$expected[] = [self::message('contract.php'), 8, self::Tip];
		$expected[] = [self::message('code.php'), 9, self::Tip];
		$this->analyse($files, $expected);
	}

	public function testAFileWithoutCodeDoesNothingUntilCodeIsAddedToIt(): void
	{
		$directory = TempDirectory::inProject('not-analysed');
		@mkdir($directory . '/app', 0777, true);
		@mkdir($directory . '/outside', 0777, true);
		foreach (self::Copied as $file) {
			copy(self::Fixtures . '/' . $file, $directory . '/' . $file);
		}

		$directory = (string) realpath($directory);
		try {
			$this->checkAddingCode($directory);
		} finally {
			foreach (self::Copied as $file) {
				@unlink($directory . '/' . $file);
			}

			@rmdir($directory . '/app');
			@rmdir($directory . '/outside');
			@rmdir($directory);
		}
	}

	private function checkAddingCode(string $directory): void
	{
		$files = [$directory . '/app/page.php', $directory . '/app/part.php'];
		$static = $directory . '/outside/static.html';
		$store = self::getContainer()->getByType(SummaryStore::class);
		$values = self::getContainer()->getByType(SummaryValueExtension::class);
		$store->build($files);
		$foreign = $store->foreign($static);
		self::assertNotNull($foreign);
		self::assertFalse($foreign['php']);
		$before = $values->getValue(SummaryValueExtension::headerKey($static));
		self::assertStringStartsWith('foreign:', $before);

		file_put_contents($static, "<p>Static</p>\n<?php \$title = 'x'; ?>\n");
		$store->build($files);
		$foreign = $store->foreign($static);
		self::assertNotNull($foreign);
		self::assertTrue($foreign['php']);
		self::assertNotSame($before, $values->getValue(SummaryValueExtension::headerKey($static)));
		$this->analyse([$files[0]], [
			[self::message('code.php', $directory), 3, self::Tip],
			[self::message('static.html', $directory), 4, self::Tip],
			[self::message('echo.php', $directory), 5, self::Tip],
			...((bool) ini_get('short_open_tag') ? [[self::message('short.php', $directory), 6, self::Tip]] : []),
			[self::message('contract.php', $directory), 8, self::Tip],
			[self::message('code.php', $directory), 9, self::Tip],
		]);
	}

	public static function getAdditionalConfigFiles(): array
	{
		return Extension::configs();
	}

	/**
	 * @return list<string>
	 */
	private static function build(): array
	{
		$files = [self::Fixtures . '/app/page.php', self::Fixtures . '/app/part.php'];
		self::getContainer()->getByType(SummaryStore::class)->build($files);

		return $files;
	}

	private static function message(string $file, string $directory = self::Fixtures): string
	{
		return 'Included file ' . self::relative($directory . '/outside/' . $file)
			. ' is outside the analysed paths: what it does is not followed.';
	}

	private static function relative(string $path): string
	{
		$workingDirectory = self::getContainer()->getParameter('currentWorkingDirectory');
		self::assertIsString($workingDirectory);

		return strpos($path, $workingDirectory . '/') === 0
			? substr($path, strlen($workingDirectory) + 1)
			: $path;
	}

}
