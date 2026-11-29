<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Spaghetti\Unit\Summary;

use OriPhpstan\Spaghetti\Summary\SummaryBuilder;
use OriPhpstan\Spaghetti\Summary\SummarySalt;
use OriPhpstan\Spaghetti\Summary\SummaryStore;
use PHPStan\Testing\PHPStanTestCase;
use function array_values;
use function file_put_contents;
use function getmypid;
use function glob;
use function is_dir;
use function mkdir;
use function realpath;
use function rmdir;
use function sha1;
use function substr;
use function unlink;

final class WalkCacheTest extends PHPStanTestCase
{

	private string $directory;

	protected function setUp(): void
	{
		parent::setUp();
		$directory = __DIR__ . '/../../../var/tests/walks-' . getmypid();
		if (!is_dir($directory)) {
			mkdir($directory, 0777, true);
		}

		$this->directory = (string) realpath($directory);

		file_put_contents(
			$this->directory . '/page.php',
			"<?php\n\$title = 'Page';\ninclude __DIR__ . '/header.php';\ninclude __DIR__ . '/menu.php';\necho \$menu;\n",
		);
		file_put_contents(
			$this->directory . '/other.php',
			"<?php\n\$title = 'Other';\ninclude __DIR__ . '/menu.php';\n",
		);
		file_put_contents($this->directory . '/header.php', "<?php\n\$heading = \$title . '!';\n");
		file_put_contents($this->directory . '/menu.php', "<?php\n\$menu = [\$title];\n");
	}

	protected function tearDown(): void
	{
		$files = glob($this->directory . '/*');
		foreach ($files !== false ? $files : [] as $file) {
			unlink($file);
		}

		rmdir($this->directory);
	}

	public function testAWarmBuildWalksNothingAndAnEditWalksWhatDependsOnIt(): void
	{
		$files = [
			$this->directory . '/header.php',
			$this->directory . '/menu.php',
			$this->directory . '/other.php',
			$this->directory . '/page.php',
		];
		$store = self::getContainer()->getByType(SummaryStore::class);
		$builder = self::getContainer()->getByType(SummaryBuilder::class);

		$store->build($files);
		$cold = $store->all();
		self::assertGreaterThan(0, $builder->getStatistics()['walks']);

		$store->build($files);
		self::assertSame(0, $builder->getStatistics()['walks']);
		self::assertEquals($cold, $store->all());

		file_put_contents($this->directory . '/header.php', "<?php\n\$heading = \$title . '?';\n");
		$store->build($files);
		self::assertSame(1, $builder->getStatistics()['walks'], 'only the edited file: its exit is unchanged');

		file_put_contents($this->directory . '/header.php', "<?php\n\$heading = \$title . '?';\n\$title = 1;\n");
		$store->build($files);
		self::assertSame(
			4,
			$builder->getStatistics()['walks'],
			'the edited file, its includer before and after the file it includes next, and that file',
		);
	}

	public function testAnUndoneEditFindsTheEarlierWalkAndADeletedFileLosesItsWalks(): void
	{
		$files = [
			$this->directory . '/header.php',
			$this->directory . '/menu.php',
			$this->directory . '/other.php',
			$this->directory . '/page.php',
		];
		$store = self::getContainer()->getByType(SummaryStore::class);
		$builder = self::getContainer()->getByType(SummaryBuilder::class);
		$tmpDir = self::getContainer()->getParameter('tmpDir');
		self::assertIsString($tmpDir);
		$walks = self::walkDirectory($tmpDir, $this->directory . '/other.php');

		$store->build($files);
		file_put_contents($this->directory . '/menu.php', "<?php\n\$menu = [\$title, 'more'];\n");
		$store->build($files);
		self::assertGreaterThan(0, $builder->getStatistics()['walks']);

		file_put_contents($this->directory . '/menu.php', "<?php\n\$menu = [\$title];\n");
		$store->build($files);
		self::assertSame(0, $builder->getStatistics()['walks']);
		self::assertFileExists($walks);

		unlink($this->directory . '/other.php');
		unset($files[2]);
		$store->build(array_values($files));
		self::assertFileDoesNotExist($walks);
	}

	public function testABuildDeletesTheTemporaryFilesOfAWorkerThatDiedWritingAWalk(): void
	{
		$files = [$this->directory . '/menu.php', $this->directory . '/other.php'];
		$store = self::getContainer()->getByType(SummaryStore::class);
		$tmpDir = self::getContainer()->getParameter('tmpDir');
		self::assertIsString($tmpDir);
		$walks = self::walkDirectory($tmpDir, $this->directory . '/menu.php');

		$store->build($files);
		$written = glob($walks . '/*.ser');
		self::assertNotFalse($written);
		self::assertNotSame([], $written);
		file_put_contents($written[0] . '.12345.6789abc', 'a:1:{i:0;a:2:{s:8:"cons');
		file_put_contents($this->directory . '/menu.php', "<?php\n\$menu = [\$title, 'again'];\n");
		$store->build($files);

		self::assertSame([], glob($walks . '/*.ser.*'));
		self::assertNotSame([], glob($walks . '/*.ser'));
	}

	private static function walkDirectory(string $tmpDir, string $file): string
	{
		$salt = self::getContainer()->getByType(SummarySalt::class)->walks();

		return $tmpDir . '/orisai-spaghetti/walks/' . substr($salt, 0, 16) . '/' . sha1($file);
	}

	public static function getAdditionalConfigFiles(): array
	{
		return [__DIR__ . '/../../../extension.neon'];
	}

}
