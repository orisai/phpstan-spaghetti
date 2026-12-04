<?php declare(strict_types = 1);

namespace OriPhpstan\Spaghetti\Seam\Effects;

use OriPhpstan\Trace\Facts\ScopeFeed;
use PhpParser\Node;
use PhpParser\Node\Expr\CallLike;
use PHPStan\Analyser\Scope;

// The flows of the files a PHPStan walk is in: the file being analysed (its parse's FileFlow, from the enter marker),
// and the tracing core's scope feed, which answers a call's by-reference arguments and whether it returns. The feed
// follows the project's treatPhpDocTypesAsCertain: the package's dead branches agree with what PHPStan reports of the
// file.
final class OutputFlows
{

	private ScopeFeed $feed;

	private ?string $file = null;

	private ?FileFlow $flow = null;

	public function __construct(ScopeFeed $feed)
	{
		$this->feed = $feed;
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

	// A node of the top level: a call once (its callee, whether it returns, what it does to each argument), a condition's
	// value, whether a loop runs, PHPStan's write-back of a by-reference argument.
	public function feed(FileFlow $flow, Node $node, Scope $scope): void
	{
		$effects = $flow->effects();
		if (!$node instanceof CallLike || $effects->scope()->callAt($node) === null) {
			$this->feed->feed($node, $scope, $effects);
		}
	}

	// The walk has fed the whole top level.
	public function complete(FileFlow $flow): void
	{
		$flow->complete($this->feed);
	}

}
