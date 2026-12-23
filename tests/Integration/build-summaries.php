<?php declare(strict_types = 1);

// php build-summaries.php <tmpDir> <workers|-> [--include=<config>] [--require=<file>] [--composer=<root>]
//     [--package=<name>@<reference>[@<install path>]] [--fault=segv|kill|exit|truncate|all] <path>...
// Builds the summaries standalone, from the result-cache meta hook as PHPStan's main process does, and prints their
// digest; '-' leaves the workers default, a number is forced past the CPU cores of the machine, --composer gives PHPStan the Composer project of <root> as
// `phpstan analyse` does with the project's (a file of its installed packages is then a package dependency), --package adds an installed package as Composer
// would record it, --fault ends the first worker (all: every worker) at its first file of every run.

use Composer\InstalledVersions;
use OriPhpstan\Spaghetti\Seam\BuildWorkers;
use OriPhpstan\Spaghetti\Summary\SummaryBuilder;
use OriPhpstan\Spaghetti\Summary\SummaryResultCacheMeta;
use OriPhpstan\Spaghetti\Summary\SummaryStore;
use OriPhpstan\Trace\Support\ForkedRunner;
use PHPStan\DependencyInjection\ContainerFactory;
use Tests\OriPhpstan\Spaghetti\Extension;

require __DIR__ . '/../bootstrap.php';

$tmpDir = $argv[1] ?? '';
$workers = $argv[2] ?? '1';
$includes = [];
$paths = [];
$packages = [];
$fault = null;
$composer = [];
foreach (array_slice($argv, 3) as $argument) {
	if (strpos($argument, '--include=') === 0) {
		$includes[] = substr($argument, strlen('--include='));
	} elseif (strpos($argument, '--require=') === 0) {
		require substr($argument, strlen('--require='));
	} elseif (strpos($argument, '--composer=') === 0) {
		$composer = [substr($argument, strlen('--composer='))];
	} elseif (strpos($argument, '--fault=') === 0) {
		$fault = substr($argument, strlen('--fault='));
	} elseif (strpos($argument, '--package=') === 0) {
		$package = explode('@', substr($argument, strlen('--package=')), 3);
		$packages[$package[0]] = [
			'pretty_version' => '1.0.0',
			'version' => '1.0.0.0',
			'reference' => $package[1] ?? null,
			'type' => 'library',
			'install_path' => $package[2] ?? $tmpDir,
			'aliases' => [],
			'dev_requirement' => true,
		];
	} else {
		$paths[] = $argument;
	}
}

if ($packages !== []) {
	InstalledVersions::reload([
		'root' => [
			'name' => 'acme/fake-root',
			'pretty_version' => '1.0.0',
			'version' => '1.0.0.0',
			'reference' => null,
			'type' => 'project',
			'install_path' => $tmpDir,
			'aliases' => [],
			'dev' => true,
		],
		'versions' => $packages,
	]);
}

@mkdir($tmpDir, 0777, true);
$config = $tmpDir . '/build.neon';
file_put_contents(
	$config,
	"includes:\n"
	. implode('', array_map(static fn (string $include): string => "\t- $include\n", Extension::configs()))
	. implode('', array_map(static fn (string $include): string => "\t- $include\n", $includes))
	. "\nparameters:\n\tlevel: max\n\tpaths:\n"
	. implode('', array_map(static fn (string $path): string => "\t\t- $path\n", $paths))
	. ($workers === '1' ? "\tparallel:\n\t\tmaximumNumberOfProcesses: 1\n" : ''),
);
$container = (new ContainerFactory((string) getcwd()))->create($tmpDir, [$config], $paths, $composer);
if ((int) $workers > 1) {
	$forked = $container->getService('orisai.spaghetti.forkedRunner');
	assert($forked instanceof ForkedRunner);
	$forced = new ReflectionProperty(ForkedRunner::class, 'workers');
	$forced->setAccessible(true);
	$forced->setValue($forked, (int) $workers);
}

$runner = $container->getByType(BuildWorkers::class);
if ($fault !== null) {
	$runner->injectWorkerFault(static function (string $file, int $worker, string $resultFile) use ($fault): void {
		if ($fault !== 'all' && $worker !== 1) {
			return;
		}

		if ($fault === 'exit') {
			exit(3);
		}

		if ($fault === 'truncate') {
			file_put_contents($resultFile, 'a:2:{s:7:"results";a:1:{');
		}

		posix_kill((int) getmypid(), $fault === 'segv' || $fault === 'all' ? SIGSEGV : SIGKILL);
		sleep(5);
	});
}

foreach ($container->getServicesByTag('phpstan.resultCacheMetaExtension') as $meta) {
	if ($meta instanceof SummaryResultCacheMeta) {
		$meta->getHash();
	}
}

$store = $container->getByType(SummaryStore::class);
$data = unserialize((string) file_get_contents($store->getCacheFile()), ['allowed_classes' => false]);
if (!is_array($data)) {
	exit(1);
}

unset($data['salt'], $data['digest'], $data['dependencies']);
echo json_encode([
	'summaries' => sha1(serialize($data)),
	'files' => is_array($data['summaries'] ?? null) ? count($data['summaries']) : 0,
	'builds' => $store->getBuildCount(),
	'statistics' => $container->getByType(SummaryBuilder::class)->getStatistics(),
	'workerFailures' => count($runner->getWorkerFailures()),
	'redone' => $runner->getRedone(),
]), "\n";
