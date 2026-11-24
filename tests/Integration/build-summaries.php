<?php declare(strict_types = 1);

// php build-summaries.php <tmpDir> <workers> <path>...: builds the summaries standalone and prints their digest.

use OriPhpstan\Spaghetti\Summary\SummaryBuilder;
use OriPhpstan\Spaghetti\Summary\SummaryStore;
use PHPStan\DependencyInjection\ContainerFactory;

require __DIR__ . '/../bootstrap.php';

$tmpDir = $argv[1] ?? '';
$workers = (int) ($argv[2] ?? 1);
$paths = array_slice($argv, 3);
@mkdir($tmpDir, 0777, true);
$config = $tmpDir . '/build.neon';
file_put_contents(
	$config,
	"includes:\n\t- " . __DIR__ . "/../../extension.neon\n\nparameters:\n\tlevel: max\n\tpaths:\n"
	. implode('', array_map(static fn (string $path): string => "\t\t- $path\n", $paths))
	. "\torisai:\n\t\tspaghetti:\n\t\t\tworkers: $workers\n",
);
$container = (new ContainerFactory((string) getcwd()))->create($tmpDir, [$config], $paths);
$container->getByType(SummaryStore::class)->ensureBuilt();
$data = unserialize(
	(string) file_get_contents(glob($tmpDir . '/orisai-spaghetti/summaries-*.ser')[0] ?? ''),
	['allowed_classes' => false],
);
if (!is_array($data)) {
	exit(1);
}

unset($data['salt'], $data['digest']);
echo json_encode([
	'summaries' => sha1(serialize($data)),
	'files' => is_array($data['summaries'] ?? null) ? count($data['summaries']) : 0,
	'statistics' => $container->getByType(SummaryBuilder::class)->getStatistics(),
]), "\n";
