<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Spaghetti\Unit\PhpstanApi;

use OriPhpstan\Spaghetti\Summary\SummarySalt;
use Phar;
use PHPStan\Analyser\NodeScopeResolver;
use PHPStan\Internal\ComposerHelper;
use PHPUnit\Framework\TestCase;
use RecursiveIteratorIterator;
use ReflectionClass;
use SplFileInfo;
use function count;
use function file_get_contents;
use function preg_match;
use function preg_quote;
use function sprintf;
use function strlen;
use function strpos;
use function substr;

/**
 * The parameters the summaries' salt leaves out are read only in rules, the stub validation and the output.
 */
final class ReportingParametersTest extends TestCase
{

	private const Readers = '~^/(?:src/Rules/|src/Command/|src/Analyser/Ignore/|src/Analyser/ResultCache/|src/Diagnose/'
		. '|src/Testing/|src/Parallel/|src/Analyser/(?:Analyser|AnalyserResultFinalizer|FileAnalyser)\.php$'
		. '|conf/(?:config(?:\.level\d+|\.stubValidator)?|parametersSchema|bleedingEdge)\.neon$)~';

	public function testPhpStanReadsTheReportingParametersOnlyWhereNoSummaryDependsOnThem(): void
	{
		$file = (string) (new ReflectionClass(NodeScopeResolver::class))->getFileName();
		$position = strpos($file, '.phar/');
		self::assertNotFalse($position, 'PHPStan is not loaded from its phar.');
		$phar = substr($file, strlen('phar://'), $position + strlen('.phar') - strlen('phar://'));

		$sources = [];
		foreach (new RecursiveIteratorIterator(new Phar($phar)) as $source) {
			if (!$source instanceof SplFileInfo) {
				continue;
			}

			$path = substr($source->getPathname(), strlen('phar://' . $phar));
			if (strpos($path, '/vendor/') !== 0 && preg_match('~\.(?:php|neon)$~', $path) === 1) {
				$sources[$path] = (string) file_get_contents($source->getPathname());
			}
		}

		self::assertGreaterThan(100, count($sources));
		self::assertNotSame([], self::readers($sources, 'polluteScopeWithBlock'));
		foreach (SummarySalt::ReportingParameters as $parameter) {
			self::assertSame([], self::readers($sources, $parameter), sprintf(
				'PHPStan %s reads %s: it may change what the walks infer, so the salt has to keep it.',
				ComposerHelper::getPhpStanVersion(),
				$parameter,
			));
		}
	}

	/**
	 * @param array<string, string> $sources
	 * @return list<string>
	 */
	private static function readers(array $sources, string $parameter): array
	{
		$readers = [];
		foreach ($sources as $path => $contents) {
			if (
				preg_match(self::Readers, $path) !== 1
				&& preg_match('~(?<![\w-])' . preg_quote($parameter, '~') . '(?![\w-])~', $contents) === 1
			) {
				$readers[] = $path;
			}
		}

		return $readers;
	}

}
