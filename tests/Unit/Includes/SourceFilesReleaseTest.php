<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Spaghetti\Unit\Includes;

use OriPhpstan\Spaghetti\Includes\SourceFacts;
use OriPhpstan\Spaghetti\Includes\SourceFiles;
use OriPhpstan\Spaghetti\Seam\BuildWorkers;
use OriPhpstan\Spaghetti\Seam\Packages;
use OriPhpstan\Spaghetti\Summary\HeaderTags;
use PHPStan\Parser\Parser;
use PHPStan\Php\PhpVersion;
use PHPStan\PhpDocParser\Lexer\Lexer;
use PHPStan\PhpDocParser\Parser\PhpDocParser;
use PHPStan\Testing\PHPStanTestCase;
use Tests\OriPhpstan\Spaghetti\Extension;
use Tests\OriPhpstan\Spaghetti\Toolkit\TempDirectory;
use WeakReference;
use function file_put_contents;
use function gc_disable;
use function gc_enable;
use function gc_enabled;
use function mkdir;
use function unlink;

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

	public function testAFileOfTheBuildIsTheTreeEveryoneReadingItMeanwhileGets(): void
	{
		$sources = self::getContainer()->getByType(SourceFiles::class);
		$shared = self::getContainer()->getService('orisai.trace.sharedRichParser');
		self::assertInstanceOf(Parser::class, $shared);
		$statement = $sources->parse(self::Fixtures . '/page.php')[0];

		self::assertSame($statement, $shared->parseFile(self::Fixtures . '/page.php')[0]);

		$sources->release();
	}

	public function testTheFactsAreNotHeldAfterTheBuildPersistedThem(): void
	{
		$directory = TempDirectory::path('facts-release');
		$facts = self::facts($directory);
		$facts->useSalt('salt');
		$facts->of(self::Fixtures . '/page.php');
		$facts->persist();
		$facts->of(self::Fixtures . '/page.php');
		self::assertSame(1, $facts->getMissCount(), 'read from the store');

		$facts->persist();
		unlink($directory . '/orisai-spaghetti/facts-salt.ser');
		$facts->of(self::Fixtures . '/page.php');
		self::assertSame(2, $facts->getMissCount(), 'nothing is held besides the store');
	}

	public function testTheNamesAreReadFromTheirOwnStoreUntilAFileChanges(): void
	{
		$directory = TempDirectory::path('facts-names');
		mkdir($directory, 0777, true);
		$file = $directory . '/file.php';
		file_put_contents($file, "<?php\nstrlen(PHP_EOL);\n");
		$workers = self::getContainer()->getByType(BuildWorkers::class);

		$facts = self::facts($directory);
		$facts->useSalt('salt');
		self::assertSame(['strlen', 'PHP_EOL'], $facts->namesOf([$file], $workers));
		self::assertSame(1, $facts->getMissCount());

		$facts = self::facts($directory);
		$facts->useSalt('salt');
		self::assertSame(['strlen', 'PHP_EOL'], $facts->namesOf([$file], $workers));
		self::assertSame(0, $facts->getMissCount(), 'no facts are needed');

		file_put_contents($file, "<?php\ncount([]);\n");
		self::getContainer()->getByType(SourceFiles::class)->release();
		self::assertSame(['count'], $facts->namesOf([$file], $workers));
		self::assertSame(1, $facts->getMissCount());
	}

	private static function facts(string $directory): SourceFacts
	{
		return new SourceFacts(
			self::getContainer()->getByType(SourceFiles::class),
			self::getContainer()->getByType(Lexer::class),
			self::getContainer()->getByType(PhpDocParser::class),
			self::getContainer()->getByType(PhpVersion::class),
			self::getContainer()->getByType(HeaderTags::class),
			self::getContainer()->getByType(Packages::class),
			$directory,
		);
	}

	public static function getAdditionalConfigFiles(): array
	{
		return Extension::configs();
	}

}
