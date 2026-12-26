<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Spaghetti\Integration;

use Nette\Utils\FileSystem;
use OriPhpstan\Spaghetti\Seam\WalkDependencies;
use PHPUnit\Framework\TestCase;
use Tests\OriPhpstan\Spaghetti\Toolkit\TempDirectory;
use function array_values;
use function fclose;
use function file_get_contents;
use function file_put_contents;
use function is_resource;
use function json_decode;
use function proc_close;
use function proc_open;
use function str_replace;
use function stream_get_contents;
use function substr_count;
use const PHP_BINARY;

/**
 * An edited PHPDoc of a file the scripts depend on gives what a build without kept walks does, and a digest of the
 * declarations without it does not.
 */
abstract class PhpDocDependenciesCase extends TestCase
{

	private const Fixture = __DIR__ . '/Fixtures/PhpDocDependencies';

	/** The answer changes and nothing but the digest of the declarations tells. */
	protected const Told = 'told';

	/** The answer changes and the content of a walked file tells. */
	protected const Walked = 'walked';

	protected const Same = 'same';

	private string $directory;

	protected function setUp(): void
	{
		$this->directory = TempDirectory::inProject('phpdocs');
		FileSystem::copy(self::Fixture . '/lib', $this->directory . '/lib');
		FileSystem::copy(self::Fixture . '/scripts', $this->directory . '/scripts');
	}

	public function testAnEditedPhpDocGivesWhatABuildWithoutKeptWalksDoes(): void
	{
		$digest = $this->digestWithoutPhpDocs();
		$pristine = $this->build('kept')['summaries'];
		self::assertSame($pristine, $this->build('kept-without', $digest)['summaries']);
		$index = 0;
		foreach ($this->edits() as $name => [$file, $code, $edited, $walks, $answer]) {
			$path = $this->directory . '/' . $file;
			$contents = (string) file_get_contents($path);
			self::assertSame(1, substr_count($contents, $code), $name);
			file_put_contents($path, str_replace($code, $edited, $contents));
			$index++;
			foreach (['kept', 'kept-without'] as $kept) {
				FileSystem::copy($this->directory . '/' . $kept, $this->directory . "/$kept-$index");
			}

			$cold = $this->build('cold-' . $index);
			$warm = $this->build('kept-' . $index);
			$without = $this->build('kept-without-' . $index, $digest);
			self::assertSame($cold['summaries'], $warm['summaries'], $name);
			self::assertSame($walks, $warm['statistics']['walks'], $name);
			self::assertSame($answer === self::Same, $cold['summaries'] === $pristine, $name);
			self::assertSame(
				$answer === self::Told,
				$without['summaries'] !== $cold['summaries'],
				"$name: a digest without the PHPDocs",
			);
			file_put_contents($path, $contents);
		}
	}

	/**
	 * @return iterable<string, array{string, string, string, int, self::Told|self::Walked|self::Same}> the file, the
	 *     code, its replacement, the contexts walked again and what the edit does
	 */
	abstract protected function edits(): iterable;

	/**
	 * @return iterable<string, array{string, string, string, int, self::Told|self::Same}>
	 */
	protected function editsOfAFunction(string $of, string $file, int $told, int $same, int $body, int $all): iterable
	{
		foreach ([
			'@return' => ["@return int the returned $of", "@return string the returned $of"],
			'@param' => [
				"callable(int): R \$map the map of the $of",
				"callable(string): R \$map the map of the $of",
			],
			'@template' => ["@template B of int the bound of the $of", "@template B of string the bound of the $of"],
			'@param-out' => ["@param-out int \$out the output of the $of", "@param-out string \$out the output of the $of"],
			'@throws' => ["@throws void for the $of", "@throws RuntimeException for the $of"],
			'@phpstan-assert' => [
				"@phpstan-assert int \$value the assertion of the $of",
				"@phpstan-assert string \$value the assertion of the $of",
			],
			'@phpstan-impure' => ["@phpstan-pure the $of", "@phpstan-impure the $of"],
			'a PHPDoc made a comment' => ["/** @return int the returned $of */", "/* @return int the returned $of */"],
		] as $name => [$code, $edited]) {
			yield "$name of a $of" => [$file, $code, $edited, $told, self::Told];
		}

		yield "@phpstan-return of a $of" => [
			$file,
			"@phpstan-return positive-int the specific $of",
			"@phpstan-return negative-int the specific $of",
			$told - 1,
			self::Told,
		];

		yield "the text of a PHPDoc of a $of" => [
			$file,
			"the returned $of",
			"the value the $of returns",
			$same,
			self::Same,
		];

		yield "the layout of a PHPDoc of a $of" => [
			$file,
			"/** @return int the returned $of */",
			"/**\n *  @return   int the returned $of\n */",
			$same,
			self::Same,
		];

		foreach ([
			'@var' => ['/** @var int $inline */', '/** @var string $inline */'],
			'@phpstan-var' => ['/** @phpstan-var int $specific */', '/** @phpstan-var string $specific */'],
			'@phpstan-ignore' => [' // @phpstan-ignore return.type', ''],
		] as $name => [$code, $edited]) {
			yield "$name in a body of a $of" => [$file, $code, $edited, $body, self::Same];
		}

		yield "an assert() in a body of a $of" => [
			$file,
			'assert(is_int($specific))',
			'assert(is_string($specific))',
			$all,
			self::Same,
		];
	}

	/**
	 * The digest of the core as if a PHPDoc were any comment.
	 */
	private function digestWithoutPhpDocs(): string
	{
		$code = (string) file_get_contents(WalkDependencies::digestsCode() . '/DeclarationDigest.php');
		$kept = 'if ($id === T_WHITESPACE || $id === T_COMMENT) {';
		self::assertSame(1, substr_count($code, $kept));
		$file = $this->directory . '/DeclarationDigest.php';
		file_put_contents($file, str_replace(
			$kept,
			'if ($id === T_WHITESPACE || $id === T_COMMENT || $id === T_DOC_COMMENT) {',
			$code,
		));

		return '--require=' . $file;
	}

	/**
	 * @return array{summaries: string, statistics: array{walks: int}}
	 */
	private function build(string $tmp, string ...$options): array
	{
		file_put_contents(
			$this->directory . '/project.neon',
			"parameters:\n\tscanDirectories:\n\t\t- " . $this->directory . "/lib\n",
		);
		$process = proc_open(
			[
				PHP_BINARY,
				__DIR__ . '/build-summaries.php',
				$this->directory . '/' . $tmp,
				'1',
				'--include=' . $this->directory . '/project.neon',
				...array_values($options),
				$this->directory . '/scripts',
			],
			[1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
			$pipes,
		);
		self::assertTrue(is_resource($process));
		$output = (string) stream_get_contents($pipes[1]);
		$errorOutput = (string) stream_get_contents($pipes[2]);
		fclose($pipes[1]);
		fclose($pipes[2]);
		self::assertSame(0, proc_close($process), $output . $errorOutput);

		/** @var array{summaries: string, statistics: array{walks: int}} $result */
		$result = json_decode($output, true);

		return $result;
	}

}
