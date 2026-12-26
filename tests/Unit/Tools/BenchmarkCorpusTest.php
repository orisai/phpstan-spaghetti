<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Spaghetti\Unit\Tools;

use PHPUnit\Framework\TestCase;
use Tests\OriPhpstan\Spaghetti\Benchmark\AnalysisBench;
use Tests\OriPhpstan\Spaghetti\Benchmark\LegacyApplication;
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

	/**
	 * A change of the generated application moves the counts of every case.
	 */
	public function testTheApplicationIsTheOneTheExpectationsWereCountedOn(): void
	{
		$files = LegacyApplication::files(...AnalysisBench::Sizes);
		ksort($files);

		self::assertSame(self::Digest, sha1(serialize($files)));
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
