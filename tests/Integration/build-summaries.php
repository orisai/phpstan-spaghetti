<?php declare(strict_types = 1);

// php build-summaries.php <tmpDir> <workers|-> [--include=<config>]... <path>...: builds the summaries standalone, from
// the result-cache meta hook as PHPStan's main process does, and prints their digest; '-' leaves the workers default.

use OriPhpstan\Spaghetti\Summary\SummaryBuilder;
use OriPhpstan\Spaghetti\Summary\SummaryResultCacheMeta;
use OriPhpstan\Spaghetti\Summary\SummaryStore;
use PHPStan\DependencyInjection\ContainerFactory;

require __DIR__ . '/../bootstrap.php';

$tmpDir = $argv[1] ?? '';
$workers = $argv[2] ?? '1';
$includes = [];
$paths = [];
foreach (array_slice($argv, 3) as $argument) {
	if (strpos($argument, '--include=') === 0) {
		$includes[] = substr($argument, strlen('--include='));
	} else {
		$paths[] = $argument;
	}
}

@mkdir($tmpDir, 0777, true);
$config = $tmpDir . '/build.neon';
file_put_contents(
	$config,
	"includes:\n\t- " . __DIR__ . "/../../extension.neon\n"
	. implode('', array_map(static fn (string $include): string => "\t- $include\n", $includes))
	. "\nparameters:\n\tlevel: max\n\tpaths:\n"
	. implode('', array_map(static fn (string $path): string => "\t\t- $path\n", $paths))
	. ($workers !== '-' ? "\torisai:\n\t\tspaghetti:\n\t\t\tworkers: $workers\n" : ''),
);
$container = (new ContainerFactory((string) getcwd()))->create($tmpDir, [$config], $paths);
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
]), "\n";
