<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Spaghetti\Integration;

use Composer\Autoload\ClassLoader;
use Nette\Utils\FileSystem;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use Tests\OriPhpstan\Spaghetti\Toolkit\StoreContents;
use Tests\OriPhpstan\Spaghetti\Toolkit\TempDirectory;
use function array_fill_keys;
use function array_intersect_key;
use function count;
use function dirname;
use function fclose;
use function glob;
use function is_resource;
use function json_decode;
use function proc_close;
use function proc_open;
use function str_replace;
use function stream_get_contents;
use function strpos;
use function substr;
use const PHP_BINARY;

/**
 * A walk that found something absent is redone when it appears, and one that found it when it changes or goes away.
 */
final class AbsentDependenciesTest extends TestCase
{

	/** Known in every build, naming what is absent. */
	private const Library = [
		'Heir.php' => "<?php\nclass Heir extends AbsentParent\n{\n}\n",
		'Realizer.php' => "<?php\nabstract class Realizer implements AbsentInterface\n{\n}\n",
		'User.php' => "<?php\nclass User\n{\n\tuse AbsentTrait;\n}\n",
		'Mixing.php' => "<?php\n/** @mixin AbsentMixin */\nclass Mixing\n{\n}\n",
		'functions.php' => "<?php\n/** @return AbsentResult */\nfunction result()\n{\n}\n",
		'Holder.php' => "<?php\nclass Holder\n{\n\tpublic const Value = AbsentHeld::Value;\n\n"
			. "\tpublic static function heir(): Heir\n\t{\n\t}\n}\n",
		'Generic.php' => "<?php\n/** @template T */\nclass Generic\n{\n\t/** @return T */\n\tpublic function get()\n\t{\n\t}\n}\n",
		'Aliased.php' => "<?php\n/** @phpstan-import-type Row from AbsentAlias */\nclass Aliased\n{\n"
			. "\t/** @return Row */\n\tpublic static function row()\n\t{\n\t}\n}\n",
		'GenericHeir.php' => "<?php\n/** @extends Generic<AbsentArgument> */\nclass GenericHeir extends Generic\n{\n}\n",
	];

	private const Method = "\t/** @return 'made' */\n\tpublic static function make()\n\t{\n\t}\n";

	/** The code of the script, the file added and its code. */
	private const Kinds = [
		'a class' => ['$a = AbsentClass::make();', 'lib/AbsentClass.php', "<?php\nclass AbsentClass\n{\n" . self::Method . "}\n"],
		'a class in a script' => [
			'$a = AbsentInScript::make();',
			'scripts/absentInScript.php',
			"<?php\nclass AbsentInScript\n{\n" . self::Method . "}\n",
		],
		'an instantiated class' => [
			'$a = new AbsentNew(); $b = $a->make();',
			'lib/AbsentNew.php',
			"<?php\nclass AbsentNew\n{\n" . self::Method . "}\n",
		],
		'a class known by its name in a string' => [
			"\$a = class_exists('AbsentNamed') ? 1 : 'none'; \$b = is_a(\$a, 'AbsentNamed', true) ? \$a : null; \$c = ['AbsentNamed', 'make']();",
			'lib/AbsentNamed.php',
			"<?php\nclass AbsentNamed\n{\n" . self::Method . "}\n",
		],
		'a function' => [
			'$a = absent_function();',
			'lib/absent_function.php',
			"<?php\n/** @return 'made' */\nfunction absent_function()\n{\n}\n",
		],
		'a function of the namespace' => [
			"namespace App;\n\n\$a = strlen('a');",
			'lib/length.php',
			"<?php\nnamespace App;\n\n/** @return 'made' */\nfunction strlen(\$a)\n{\n}\n",
		],
		'a constant' => ['$a = ABSENT_CONSTANT;', 'lib/constant.php', "<?php\nconst ABSENT_CONSTANT = 'made';\n"],
		'a defined constant' => ['$a = ABSENT_DEFINED;', 'lib/defined.php', "<?php\ndefine('ABSENT_DEFINED', 'made');\n"],
		'a class constant' => [
			'$a = AbsentConstants::Value;',
			'lib/AbsentConstants.php',
			"<?php\nclass AbsentConstants\n{\n\tpublic const Value = 'made';\n}\n",
		],
		'a parent' => [
			'$a = Heir::make();',
			'lib/AbsentParent.php',
			"<?php\nclass AbsentParent\n{\n" . self::Method . "}\n",
		],
		'a parent of a returned class' => [
			'$a = Holder::heir()->make();',
			'lib/AbsentParent.php',
			"<?php\nclass AbsentParent\n{\n" . self::Method . "}\n",
		],
		'an interface' => [
			'$a = Realizer::Value;',
			'lib/AbsentInterface.php',
			"<?php\ninterface AbsentInterface\n{\n\tpublic const Value = 'made';\n}\n",
		],
		'a trait' => ['$a = User::make();', 'lib/AbsentTrait.php', "<?php\ntrait AbsentTrait\n{\n" . self::Method . "}\n"],
		'a mixin' => [
			'$a = (new Mixing())->make();',
			'lib/AbsentMixin.php',
			"<?php\nclass AbsentMixin\n{\n" . self::Method . "}\n",
		],
		'a class of a PHPDoc' => [
			'$a = result()->make();',
			'lib/AbsentResult.php',
			"<?php\nclass AbsentResult\n{\n" . self::Method . "}\n",
		],
		'a class of a constant of another class' => [
			'$a = Holder::Value;',
			'lib/AbsentHeld.php',
			"<?php\nclass AbsentHeld\n{\n\tpublic const Value = 'made';\n}\n",
		],
		'a class a type is imported from' => [
			'$a = Aliased::row();',
			'lib/AbsentAlias.php',
			"<?php\n/** @phpstan-type Row array{made: int} */\nclass AbsentAlias\n{\n}\n",
		],
		'an argument of an inherited type' => [
			'$a = (new GenericHeir())->get()->make();',
			'lib/AbsentArgument.php',
			"<?php\nclass AbsentArgument\n{\n" . self::Method . "}\n",
		],
		'an included file' => ["\$a = 1; include __DIR__ . '/absentPart.php';", 'scripts/absentPart.php', "<?php\n\$a = 'made';\n"],
		'an included file found before another' => [
			"\$a = 1; include 'shadowed.php';",
			'path/shadowed.php',
			"<?php\n\n/** @orisai-spaghetti-var-out 'made' \$a */\n",
		],
		'an included file by a path of the scope' => [
			"\$a = 1; include __DIR__ . '/../lib/' . strtolower('ABSENTSCOPE') . '.php';",
			'lib/absentscope.php',
			"<?php\n\n/** @orisai-spaghetti-var-out 'made' \$a */\n",
		],
		'an included file outside' => [
			"\$a = 1; include __DIR__ . '/../lib/absentOutside.php';",
			'lib/absentOutside.php',
			"<?php\n\n/** @orisai-spaghetti-var-out 'made' \$a */\n",
		],
	];

	private string $directory;

	protected function setUp(): void
	{
		$this->directory = TempDirectory::inProject('absent');
		foreach (self::Library as $file => $code) {
			FileSystem::write($this->directory . '/lib/' . $file, $code);
		}

		FileSystem::write(
			$this->directory . '/project.neon',
			"parameters:\n\tscanDirectories:\n\t\t- " . $this->directory . "/lib\n\torisai:\n\t\tspaghetti:\n"
			. "\t\t\tincludePath:\n\t\t\t\t- " . $this->directory . "/path\n\t\t\t\t- .\n",
		);
		FileSystem::write($this->directory . '/scripts/shadowed.php', "<?php\n\n\$a = 'found';\n");
	}

	/**
	 * @param list<string> $kinds
	 *
	 * @dataProvider provideKinds
	 */
	public function testWhatAppearsChangesAndGoesAwayGivesWhatABuildWithoutKeptWalksDoes(
		array $kinds,
		string $workers
	): void
	{
		$this->assertSameAsCold($kinds, fn (string $tmp): array => $this->build($tmp, $workers));
	}

	/**
	 * @param list<string> $kinds
	 * @param list<string> $options
	 *
	 * @dataProvider provideAnalysedKinds
	 */
	public function testWhatAppearsChangesAndGoesAwayGivesTheFindingsOfAFirstRun(array $kinds, array $options): void
	{
		$this->assertSameAsCold($kinds, fn (string $tmp): array => $this->analyse($tmp, $options));
	}

	/**
	 * @param list<string> $kinds
	 * @param callable(string): array<string, mixed> $run gives the answer about each file, kept in the directory
	 */
	private function assertSameAsCold(array $kinds, callable $run): void
	{
		$edited = array_intersect_key(self::Kinds, array_fill_keys($kinds, true));
		$scripts = [];
		foreach ($edited as $kind => [$script]) {
			// PHPStan resolves a declaration once in a process, for whichever script comes first.
			foreach (['first', 'second'] as $order) {
				$name = 'kind' . count($scripts);
				$scripts["$kind, the $order script"] = $this->directory . "/scripts/$name-shown.php";
				FileSystem::write(
					$this->directory . "/scripts/$name.php",
					"<?php\n\n$script\ninclude __DIR__ . '/$name-shown.php';\n",
				);
				FileSystem::write(
					$this->directory . "/scripts/$name-shown.php",
					"<?php\n\n\\PHPStan\\dumpType([\$a, \$b ?? null, \$c ?? null]);\n",
				);
			}
		}

		$absent = $run('warm');
		$previous = $absent;
		foreach (['made', 'changed', null] as $step => $value) {
			foreach ($edited as [, $file, $code]) {
				if ($value === null) {
					FileSystem::delete($this->directory . '/' . $file);
				} else {
					FileSystem::write($this->directory . '/' . $file, str_replace('made', $value, $code));
				}
			}

			$cold = $value === null ? $absent : $run('cold-' . $step);
			$warm = $run('warm');
			$untold = [];
			foreach ($scripts as $kind => $script) {
				if ($cold[$script] === $previous[$script]) {
					$untold[] = $kind;
				}
			}

			self::assertSame([], $untold, 'the edit changes nothing: ' . ($value ?? 'removed'));
			self::assertSame($cold, $warm, $value ?? 'removed');
			$previous = $cold;
		}
	}

	/**
	 * @return iterable<string, array{list<string>, list<string>}>
	 */
	public function provideAnalysedKinds(): iterable
	{
		foreach ($this->provideKinds() as $name => [$kinds, $workers]) {
			if ($workers === '1') {
				yield $name => [$kinds, []];
				yield $name . ', in the main process' => [$kinds, ['--debug']];
			}
		}
	}

	/**
	 * @return iterable<string, array{list<string>, string}>
	 */
	public function provideKinds(): iterable
	{
		$outside = [];
		foreach (self::Kinds as $kind => [, $file]) {
			if (strpos($file, 'scripts/') !== 0 && strpos($kind, 'include') === false) {
				$outside[] = $kind;
			} else {
				// These change the include graph or what the whole build depends on, which hides the rest.
				yield $kind => [[$kind], '1'];
			}
		}

		yield 'outside the scripts' => [$outside, '1'];
		yield 'outside the scripts, in workers' => [$outside, '3'];
	}

	/**
	 * @return array<string, mixed> the summary of each file
	 */
	private function build(string $tmp, string $workers): array
	{
		$process = proc_open(
			[
				PHP_BINARY,
				__DIR__ . '/build-summaries.php',
				$this->directory . '/' . $tmp,
				$workers,
				'--include=' . $this->directory . '/project.neon',
				$this->directory . '/scripts',
			],
			[1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
			$pipes,
		);
		self::assertTrue(is_resource($process));
		$output = (string) stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
		fclose($pipes[1]);
		fclose($pipes[2]);
		self::assertSame(0, proc_close($process), $output);

		$stores = glob($this->directory . '/' . $tmp . '/orisai-spaghetti/summaries-*.ser');
		self::assertNotFalse($stores);
		self::assertCount(1, $stores);
		/** @var array<string, mixed> $summaries */
		$summaries = StoreContents::of($stores[0])['summaries'];

		return $summaries;
	}

	/**
	 * @param list<string> $options
	 * @return array<string, mixed> the findings of each file
	 */
	private function analyse(string $tmp, array $options): array
	{
		$directory = $this->directory . '/' . $tmp;
		FileSystem::write(
			$directory . '/phpstan.neon',
			"includes:\n\t- " . dirname(__DIR__, 2) . "/extension.neon\n\t- " . $this->directory . "/project.neon\n\n"
			. "parameters:\n\tlevel: max\n\ttmpDir: $directory/tmp\n\tpaths:\n\t\t- " . $this->directory . "/scripts\n",
		);
		$phpstan = dirname((string) (new ReflectionClass(ClassLoader::class))->getFileName(), 2) . '/bin/phpstan';
		$process = proc_open(
			[
				PHP_BINARY,
				$phpstan,
				'analyse',
				'--no-progress',
				'--error-format=json',
				'-c',
				$directory . '/phpstan.neon',
				...$options,
			],
			[1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
			$pipes,
		);
		self::assertTrue(is_resource($process));
		$output = (string) stream_get_contents($pipes[1]);
		$errorOutput = (string) stream_get_contents($pipes[2]);
		fclose($pipes[1]);
		fclose($pipes[2]);
		proc_close($process);

		$start = strpos($output, '{"totals"');
		self::assertNotFalse($start, $output . $errorOutput);
		/** @var array{errors: list<string>, files: array<string, mixed>} $result */
		$result = json_decode(substr($output, $start), true);
		self::assertSame([], $result['errors']);

		return $result['files'];
	}

}
