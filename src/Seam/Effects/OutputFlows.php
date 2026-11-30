<?php declare(strict_types = 1);

namespace OriPhpstan\Spaghetti\Seam\Effects;

use OriPhpstan\Trace\Facts\ScopeFeed;
use PhpParser\Node\Expr\CallLike;
use PHPStan\Analyser\Scope;
use PHPStan\DependencyInjection\Container;
use PHPStan\Reflection\ReflectionProvider;

// The flows of the files a PHPStan walk is in: the file being analysed (its parse's FileFlow, from the enter marker),
// and the tracing core's scope feed, which answers a call's by-reference arguments and whether it returns.
final class OutputFlows
{

	private ScopeFeed $feed;

	private ?string $file = null;

	private ?FileFlow $flow = null;

	public function __construct(ReflectionProvider $reflectionProvider, Container $container)
	{
		$this->feed = new ScopeFeed($reflectionProvider, $container);
	}

	public function enter(string $file, FileFlow $flow): void
	{
		$this->file = $file;
		$this->flow = $flow;
	}

	public function of(string $file): ?FileFlow
	{
		return $this->file === $file ? $this->flow : null;
	}

	// A call of the top level, once: its callee, whether it returns, what it does to each argument.
	public function feed(FileFlow $flow, CallLike $call, Scope $scope): void
	{
		$effects = $flow->effects();
		if ($effects->scope()->callAt($call) === null) {
			$this->feed->feed($call, $scope, $effects);
		}
	}

	// Whether the callee promises the by-reference write of the argument at the position (its value's start).
	public function promised(FileFlow $flow, CallLike $call, Scope $scope, int $position): bool
	{
		$this->feed($flow, $call, $scope);
		$scope = $flow->effects()->scope();
		$known = $scope->callAt($call);
		$site = $scope->callOf($call);
		if ($known === null || $site === null) {
			return false;
		}

		foreach ($site->getArguments() as $index => $arg) {
			if ($arg->value->getStartFilePos() === $position) {
				$argument = $known->getArgument($index);

				return $argument !== null && FileFlow::promises($argument);
			}
		}

		return false;
	}

}
