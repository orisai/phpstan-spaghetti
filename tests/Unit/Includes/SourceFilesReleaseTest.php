<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Spaghetti\Unit\Includes;

use OriPhpstan\Spaghetti\Includes\SourceFacts;
use OriPhpstan\Spaghetti\Includes\SourceFiles;
use PHPStan\Testing\PHPStanTestCase;
use Tests\OriPhpstan\Spaghetti\Extension;
use WeakReference;
use function gc_disable;
use function gc_enable;
use function gc_enabled;

/**
 * PHPStan runs without the cycle collector: the build drops the parses it no longer needs, and frees them.
 */
final class SourceFilesReleaseTest extends PHPStanTestCase
{

	private const Fixtures = __DIR__ . '/Fixtures/Release';

	public function testTheFactsKeepOnlyTheParsesAWalkReadsAndTheReleaseFreesThem(): void
	{
		$enabled = gc_enabled();
		gc_disable();
		try {
			$sources = self::getContainer()->getByType(SourceFiles::class);
			$facts = self::getContainer()->getByType(SourceFacts::class);
			$parses = [];
			foreach (['Box.php', 'page.php', 'part.php'] as $file) {
				$parses[$file] = WeakReference::create($sources->parse(self::Fixtures . '/' . $file)[0]);
				$facts->extract(self::Fixtures . '/' . $file);
			}

			self::assertNull($parses['Box.php']->get(), 'a file no walk reads is dropped after its facts');
			self::assertNotNull($parses['page.php']->get(), 'an includer is kept for its walk');
			self::assertNotNull($parses['part.php']->get(), 'a script is kept for its walk');

			$sources->release();
			foreach ($parses as $file => $parse) {
				self::assertNull($parse->get(), $file);
			}
		} finally {
			if ($enabled) {
				gc_enable();
			}
		}
	}

	public static function getAdditionalConfigFiles(): array
	{
		return Extension::configs();
	}

}
