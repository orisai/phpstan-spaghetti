<?php declare(strict_types = 1);

namespace OriPhpstan\Spaghetti\Rule;

use PhpParser\Node;
use PhpParser\Node\Expr\Throw_;
use PHPStan\Analyser\DependencyTracker;
use PHPStan\Analyser\Scope;
use PHPStan\Collectors\Collector;

/**
 * A throw at the top level of an included file, a statement or an expression inside one (`$x ?? throw …`), is a
 * stopping point as HeaderOutputEndCollector checks it.
 *
 * @phpstan-import-type Finding from HeaderOutputEndCollector
 *
 * @implements Collector<Throw_, list<Finding>>
 */
final class HeaderOutputThrowCollector implements Collector
{

	private HeaderOutputEndCollector $end;

	public function __construct(HeaderOutputEndCollector $end)
	{
		$this->end = $end;
	}

	public function getNodeType(): string
	{
		return Throw_::class;
	}

	/**
	 * @param Scope&DependencyTracker $scope
	 * @return list<Finding>|null
	 */
	public function processNode(Node $node, Scope $scope): ?array
	{
		return $this->end->stop($node, $scope);
	}

}
