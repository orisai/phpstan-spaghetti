<?php declare(strict_types = 1);

namespace OriPhpstan\Spaghetti\Seam;

use OriPhpstan\Spaghetti\Summary\SummarySalt;
use OriPhpstan\Spaghetti\Summary\SummaryStore;
use OriPhpstan\Trace\Includes\IncludeAnswer;
use OriPhpstan\Trace\Includes\IncludeResolver as TracingIncludeResolver;
use OriPhpstan\Trace\Includes\IncludeSite;
use OriPhpstan\Trace\Support\FileReplacement;
use function serialize;
use function sha1;

/**
 * Answers the tracing core's question what an include may reach of the including scope, from the include graph.
 */
final class IncludeResolver implements TracingIncludeResolver
{

	private SummaryStore $store;

	private SummarySalt $salt;

	/** @var array{string|null, list<string>|null} */
	private array $paths;

	private FileReplacement $replacement;

	/**
	 * @param list<string>|null $includePath
	 */
	public function __construct(
		SummaryStore $store,
		SummarySalt $salt,
		?string $workingDirectory,
		?array $includePath,
		FileReplacement $replacement
	)
	{
		$this->replacement = $replacement;
		$this->store = $store;
		$this->salt = $salt;
		$this->paths = [$workingDirectory, $includePath];
	}

	public function resolve(IncludeSite $site): ?IncludeAnswer
	{
		$answer = $this->store->getIncludeReach()->at(
			$this->replacement->toProject($site->getFile()),
			$site->getPosition(),
		);
		if ($answer === null) {
			return null;
		}

		[$targets, $variables, $dependencies] = $answer;

		return IncludeAnswer::of($targets, $variables, $dependencies);
	}

	public function fingerprint(): string
	{
		return sha1(serialize([$this->salt->parse(), $this->paths]));
	}

}
