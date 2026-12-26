<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Spaghetti\Unit\Tools;

use PHPUnit\Framework\TestCase;
use Tests\OriPhpstan\Spaghetti\Benchmark\AnalysisBench;
use Tests\OriPhpstan\Spaghetti\Benchmark\LegacyApplication;
use Tests\OriPhpstan\Spaghetti\Benchmark\LongScript;
use function array_filter;
use function count;
use function ksort;
use function serialize;
use function sha1;
use function strpos;
use function substr_count;
use const ARRAY_FILTER_USE_KEY;

final class BenchmarkCorpusTest extends TestCase
{

	private const Digest = '8c224251d8b5d854acc2bf8ea618959ca6d81503';

	private const LongScriptDigest = '38795dde8e8f08c367225ad8518cb1f68e2b4f70';

	/**
	 * A change of the generated application moves the counts of every case.
	 */
	public function testTheApplicationIsTheOneTheExpectationsWereCountedOn(): void
	{
		$files = LegacyApplication::files(...AnalysisBench::Sizes);
		ksort($files);

		self::assertSame(self::Digest, sha1(serialize($files)));

		$files = LongScript::files(...AnalysisBench::LongScriptSizes);
		ksort($files);
		self::assertSame(self::LongScriptDigest, sha1(serialize($files)));
	}

	public function testTheLongScriptReadsWhatEachKindOfItsIncludesDefines(): void
	{
		[$lines, $parts] = AnalysisBench::LongScriptSizes;
		$script = LongScript::files(...AnalysisBench::LongScriptSizes)['app/long.php'];

		self::assertGreaterThan($lines - 100, substr_count($script, "\n"));
		self::assertSame($parts, substr_count($script, 'include '));
		self::assertStringContainsString("as \$turn) {\n\tinclude ", $script);
		self::assertStringContainsString("])) {\n\tinclude ", $script);
		self::assertStringContainsString("\ninclude ", $script);
		self::assertStringContainsString('echo $part_', $script);
	}

	public function testItIncludesFilesInEachWayTheBenchmarksAreAbout(): void
	{
		$files = LegacyApplication::files(...AnalysisBench::Sizes);
		$pages = array_filter(
			$files,
			static fn (string $path): bool => strpos($path, 'app/page_') === 0,
			ARRAY_FILTER_USE_KEY,
		);
		$dynamic = 0;
		foreach ($pages as $page) {
			self::assertStringContainsString("include TEMPLATE_DIR . '/header.php';", $page);
			self::assertGreaterThan(3, substr_count($page, 'include '));
			$dynamic += substr_count($page, "include __DIR__ . '/template/view_' . \$view . '.php';");
		}

		self::assertCount(AnalysisBench::Sizes[0], $pages);
		self::assertGreaterThan(1, $dynamic);
		self::assertStringContainsString('* @var string $title', $files['app/template/header.php']);
		self::assertStringContainsString('outside/tracker.php', $files['app/template/footer.php']);
		self::assertGreaterThan(count($pages), count($files));
	}

}
