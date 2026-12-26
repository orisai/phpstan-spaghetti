<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Spaghetti\Benchmark;

use FilesystemIterator;
use PHPStan\Analyser\Analyser;
use PHPStan\Analyser\AnalyserResultFinalizer;
use PHPStan\Analyser\ResultCache\ResultCacheManagerFactory;
use PHPStan\DependencyInjection\Container;
use PHPStan\DependencyInjection\ContainerFactory;
use PHPStan\File\FileFinder;
use PHPStan\Parser\PathRoutingParser;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use Tests\OriPhpstan\Spaghetti\Extension;
use function array_map;
use function array_values;
use function assert;
use function copy;
use function count;
use function dirname;
use function file_get_contents;
use function file_put_contents;
use function is_dir;
use function is_file;
use function json_encode;
use function mkdir;
use function realpath;
use function rmdir;
use function strlen;
use function substr;
use function unlink;
use const FILE_APPEND;
use const JSON_THROW_ON_ERROR;

/**
 * A generated application in a directory of its own and PHPStan over its analysed files, in this process, with the
 * library and the tracing core as the only extensions.
 */
final class BenchProject
{

	private const Root = __DIR__ . '/../..';

	private string $directory;

	/** @var array{int, int, int, int} */
	private array $sizes;

	/**
	 * @param array{int, int, int, int} $sizes pages, parts, libraries and classes
	 */
	public function __construct(string $directory, array $sizes)
	{
		$this->directory = $directory;
		$this->sizes = $sizes;
	}

	/** Writes the files of the application that are not as generated. */
	public function write(): void
	{
		foreach (LegacyApplication::files(...$this->sizes) as $path => $contents) {
			$file = $this->directory . '/' . $path;
			if (is_file($file) && file_get_contents($file) === $contents) {
				continue;
			}

			if (!is_dir(dirname($file))) {
				mkdir(dirname($file), 0777, true);
			}

			file_put_contents($file, $contents);
		}
	}

	/** Adds an assignment at the end of a file of the application. */
	public function edit(string $path): void
	{
		file_put_contents($this->directory . '/' . $path, "\$edited = 1;\n", FILE_APPEND);
	}

	/** Removes what the library and PHPStan persisted, except the compiled container. */
	public function forget(): void
	{
		$tmp = $this->directory . '/tmp';
		if (!is_dir($tmp . '/cache/nette.configurator')) {
			return;
		}

		self::copy($tmp . '/cache/nette.configurator', $this->directory . '/container');
		self::remove($tmp);
		self::copy($this->directory . '/container', $tmp . '/cache/nette.configurator');
		self::remove($this->directory . '/container');
	}

	/** Keeps what the library and PHPStan persisted for resume(). */
	public function keep(): void
	{
		self::copy($this->directory . '/tmp', $this->directory . '/kept');
	}

	public function isKept(): bool
	{
		return is_dir($this->directory . '/kept');
	}

	public function resume(): void
	{
		self::remove($this->directory . '/tmp');
		self::copy($this->directory . '/kept', $this->directory . '/tmp');
	}

	public function boot(): Container
	{
		$tmpDir = $this->directory . '/tmp';
		$analysed = $this->directory . '/app';
		$root = (string) realpath(self::Root);
		$config = $this->directory . '/phpstan.neon';
		file_put_contents($config, json_encode([
			'includes' => array_map('realpath', Extension::configs()),
			'parameters' => [
				'level' => 8,
				'paths' => [$analysed],
				'tmpDir' => $tmpDir,
				'parallel' => ['maximumNumberOfProcesses' => 1],
			],
		], JSON_THROW_ON_ERROR));

		$factory = new ContainerFactory($this->directory);

		return $factory->create(
			$tmpDir,
			[$factory->getConfigDirectory() . '/config.level8.neon', $config],
			[$analysed],
			[$root],
			[$analysed],
			'8',
		);
	}

	/**
	 * What `phpstan analyse` does in one process: the result cache restored, with the build of the summaries, the files
	 * it leaves analysed, the rules on collected data and the result cache saved.
	 *
	 * @return array{int, int} the number of the analysed files and of the errors
	 */
	public function analyse(Container $container): array
	{
		$fileFinder = $container->getService('fileFinderAnalyse');
		assert($fileFinder instanceof FileFinder);
		$files = array_values($fileFinder->findFiles([$this->directory . '/app'])->getFiles());
		$parser = $container->getService('pathRoutingParser');
		assert($parser instanceof PathRoutingParser);
		$parser->setAnalysedFiles($files);

		$output = new QuietOutput();
		$cache = $container->getByType(ResultCacheManagerFactory::class)->create([]);
		$restored = $cache->restore($files, false, false, null, $output);
		$analysed = $container->getByType(Analyser::class)->analyse(
			$restored->getFilesToAnalyse(),
			null,
			null,
			false,
			$files,
		);
		$processed = $cache->process($analysed, $restored, $output, false, true);
		$finalized = $container->getByType(AnalyserResultFinalizer::class)->finalize(
			$processed->getAnalyserResult(),
			false,
			false,
			null,
			null,
			$restored->getCollectedDataRuleResults(),
			$restored->getAppearedSymbols(),
		);
		$processed->save($finalized);

		return [count($restored->getFilesToAnalyse()), count($finalized->getAnalyserResult()->getErrors())];
	}

	private static function copy(string $from, string $to): void
	{
		mkdir($to, 0777, true);
		foreach (self::entries($from, RecursiveIteratorIterator::SELF_FIRST) as $entry) {
			$target = $to . substr($entry, strlen($from));
			if (is_dir($entry)) {
				mkdir($target);
			} else {
				copy($entry, $target);
			}
		}
	}

	private static function remove(string $directory): void
	{
		foreach (self::entries($directory, RecursiveIteratorIterator::CHILD_FIRST) as $entry) {
			if (is_dir($entry)) {
				rmdir($entry);
			} else {
				unlink($entry);
			}
		}

		rmdir($directory);
	}

	/**
	 * @param RecursiveIteratorIterator::SELF_FIRST|RecursiveIteratorIterator::CHILD_FIRST $mode
	 * @return list<string>
	 */
	private static function entries(string $directory, int $mode): array
	{
		$iterator = new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS);
		$entries = [];
		foreach (new RecursiveIteratorIterator($iterator, $mode) as $entry) {
			assert($entry instanceof SplFileInfo);
			$entries[] = $entry->getPathname();
		}

		return $entries;
	}

}
