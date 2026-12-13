<?php declare(strict_types = 1);

namespace OriPhpstan\Spaghetti\Seam;

use OriPhpstan\Spaghetti\Includes\SourceFacts;
use OriPhpstan\Spaghetti\Summary\SummaryBuilder;
use OriPhpstan\Spaghetti\Summary\SummaryStore;
use OriPhpstan\Trace\Support\SpawnedJob;
use OriPhpstan\Trace\Support\SpawnedRunner;
use PHPStan\DependencyInjection\Container;
use function explode;
use function getenv;

// A file of a step of the summary build (BuildWorkers): its facts, or the walk of a job of the builder. A spawned worker
// starts the build first from the state the main process wrote (SummaryStore::resume()).
final class BuildJob implements SpawnedJob
{

	public const Facts = 'facts';

	public const Walk = 'walk';

	private Container $container;

	public function __construct(Container $container)
	{
		$this->container = $container;
	}

	/**
	 * @param self::* $kind
	 */
	public static function name(string $kind, string $state, string $file): string
	{
		return $kind . "\0" . $state . "\0" . $file;
	}

	/**
	 * @return array<mixed>
	 */
	public function run(string $job): array
	{
		[$kind, $state, $file] = explode("\0", $job, 3);
		if ($kind === self::Facts) {
			return $this->container->getByType(SourceFacts::class)->extract($file);
		}

		if ($state !== '' && getenv(SpawnedRunner::ENVIRONMENT) !== false) {
			$this->container->getByType(SummaryStore::class)->resume($state);
		}

		return $this->container->getByType(SummaryBuilder::class)->runJob($file);
	}

}
