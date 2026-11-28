<?php declare(strict_types = 1);

namespace OriPhpstan\Spaghetti\Seam;

use OriPhpstan\Nette\Tracing\Includes\IncludeAnswer;
use OriPhpstan\Nette\Tracing\Includes\IncludeResolver as TracingIncludeResolver;
use OriPhpstan\Nette\Tracing\Includes\IncludeSite;
use OriPhpstan\Spaghetti\Summary\SummarySalt;
use OriPhpstan\Spaghetti\Summary\SummaryStore;
use function serialize;
use function sha1;

// The sibling's trace asks what an include may reach of the including scope; the answer is the include graph's.
final class IncludeResolver implements TracingIncludeResolver
{

	private SummaryStore $store;

	private SummarySalt $salt;

	/** @var array{string|null, list<string>|null} */
	private array $paths;

	/**
	 * @param list<string>|null $includePath
	 */
	public function __construct(SummaryStore $store, SummarySalt $salt, ?string $workingDirectory, ?array $includePath)
	{
		$this->store = $store;
		$this->salt = $salt;
		$this->paths = [$workingDirectory, $includePath];
	}

	public function resolve(IncludeSite $site): ?IncludeAnswer
	{
		$answer = $this->store->getIncludeReach()->at($site->getFile(), $site->getPosition());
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
