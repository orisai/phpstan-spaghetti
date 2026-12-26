<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Spaghetti\Integration;

use Nette\Utils\FileSystem;
use PHPUnit\Framework\TestCase;
use Tests\OriPhpstan\Spaghetti\Toolkit\TempDirectory;
use function count;
use function explode;
use function fclose;
use function getenv;
use function is_resource;
use function is_string;
use function proc_close;
use function proc_open;
use function str_replace;
use function stream_get_contents;
use function strpos;
use function substr_count;
use function trim;
use const PHP_BINARY;

/**
 * An ignore comment added to a file the scripts depend on or removed from it hides and shows the findings a clean
 * analysis does, also with the walks kept and PHPStan's result cache gone.
 */
final class IgnoreCommentDependenciesTest extends TestCase
{

	private const Root = __DIR__ . '/../..';

	private const Files = [
		'src/page.php' => <<<'PHP'
<?php

include __DIR__ . '/functions.php';
$value = first((new Named())->value());
include __DIR__ . '/part.php'; // site
PHP,
		'src/part.php' => <<<'PHP'
<?php

echo $value;
echo $missing;
$first = 1; // before
echo $undefined; // top level
$closure = static function (): void {
	echo $inClosure; // closure
};
PHP,
		'src/functions.php' => <<<'PHP'
<?php

function first(int $value): int
{
	echo $inFunction; // function

	return $value;
}
PHP,
		'src/Named.php' => <<<'PHP'
<?php

final class Named
{

	public function value(): int
	{
		$one = 1; // before
		echo $inMethod; // method

		return $one;
	}

}
PHP,
	];

	private const Edits = [
		'at the include' => ['src/page.php', '// site', '// @phpstan-ignore orisai.spaghetti.includedVariableUndefined'],
		'by the identifier at the top level' => ['src/part.php', '// top level', '// @phpstan-ignore variable.undefined'],
		'of the line at the top level' => ['src/part.php', '// top level', '/* @phpstan-ignore-line */'],
		'of the next line at the top level' => ['src/part.php', '// before', "\n// @phpstan-ignore-next-line"],
		'in a closure' => ['src/part.php', '// closure', '// @phpstan-ignore variable.undefined'],
		'by the identifier in a function' => ['src/functions.php', '// function', '// @phpstan-ignore variable.undefined'],
		'of the line in a method' => ['src/Named.php', '// method', '// @phpstan-ignore-line'],
		'of the next line in a method' => ['src/Named.php', '// before', "\n\t\t/** @phpstan-ignore-next-line */"],
	];

	private string $directory;

	protected function setUp(): void
	{
		$this->directory = TempDirectory::inProject('ignore-comments');
		foreach (self::Files as $file => $code) {
			FileSystem::write($this->directory . '/' . $file, $code);
		}
	}

	public function testAnIgnoreCommentActsAsInACleanAnalysis(): void
	{
		$shown = $this->analyse('kept');
		foreach (['Named.php', 'functions.php', 'page.php', 'part.php'] as $file) {
			self::assertNotSame(false, strpos($shown, $file), $shown);
		}

		foreach (self::Edits as $name => [$file, $code, $comment]) {
			$path = $this->directory . '/' . $file;
			$contents = FileSystem::read($path);
			self::assertSame(1, substr_count($contents, $code), $name);
			FileSystem::write($path, str_replace($code, $comment, $contents));

			$hidden = $this->analyse('kept');
			self::assertCount(count(explode("\n", trim($shown))) - 1, explode("\n", trim($hidden)), $name);
			$this->assertAsClean($hidden, $name);

			FileSystem::write($path, $contents);
			self::assertSame($shown, $this->analyse('kept'), "$name, removed");
			$this->assertAsClean($shown, "$name, removed");
		}
	}

	private function assertAsClean(string $findings, string $name): void
	{
		FileSystem::delete($this->directory . '/kept/resultCache.php');
		self::assertSame($findings, $this->analyse('kept'), "$name: the walks kept alone");
		FileSystem::delete($this->directory . '/clean');
		self::assertSame($findings, $this->analyse('clean'), "$name: a clean analysis");
	}

	private function analyse(string $tmpDir): string
	{
		FileSystem::write(
			$this->directory . "/$tmpDir.neon",
			"includes:\n\t- " . self::Root . "/extension.neon\n\nparameters:\n\tlevel: 5\n\ttmpDir: $tmpDir\n"
			. "\tpaths:\n\t\t- src\n\tparallel:\n\t\tmaximumNumberOfProcesses: 1\n",
		);
		$vendorDirectory = getenv('COMPOSER_VENDOR_DIR');
		$process = proc_open(
			[
				PHP_BINARY,
				self::Root . '/' . (is_string(
					$vendorDirectory,
				) && $vendorDirectory !== '' ? $vendorDirectory : 'vendor')
				. '/bin/phpstan',
				'analyse',
				'--no-progress',
				'--error-format=raw',
				'-c',
				$tmpDir . '.neon',
			],
			[1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
			$pipes,
			$this->directory,
		);
		self::assertTrue(is_resource($process));
		$output = (string) stream_get_contents($pipes[1]);
		$errorOutput = (string) stream_get_contents($pipes[2]);
		fclose($pipes[1]);
		fclose($pipes[2]);
		self::assertLessThan(2, proc_close($process), $output . $errorOutput);

		return $output;
	}

}
