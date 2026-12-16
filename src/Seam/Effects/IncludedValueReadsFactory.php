<?php declare(strict_types = 1);

namespace OriPhpstan\Spaghetti\Seam\Effects;

use OriPhpstan\Trace\Summary\MethodSummaries;
use PhpParser\Node\Expr;
use PhpParser\Node\Stmt;
use PHPStan\Php\PhpVersion;
use PHPStan\Reflection\ReflectionProvider;

/**
 * The read checks of the bodies of one file, sharing what they learn of the callees taking a variable by reference.
 */
final class IncludedValueReadsFactory
{

	private ReflectionProvider $reflectionProvider;

	private MethodSummaries $summaries;

	private PhpVersion $phpVersion;

	public function __construct(
		ReflectionProvider $reflectionProvider,
		MethodSummaries $summaries,
		PhpVersion $phpVersion
	)
	{
		$this->reflectionProvider = $reflectionProvider;
		$this->summaries = $summaries;
		$this->phpVersion = $phpVersion;
	}

	/**
	 * @param array<Stmt> $stmts the file's top level
	 * @param list<Stmt\ClassMethod|Stmt\Function_|Expr\Closure|Expr\ArrowFunction|null> $functions the bodies, null for
	 *     the top level
	 * @return list<IncludedValueReads> in the order of the bodies
	 */
	public function ofFile(array $stmts, array $functions): array
	{
		$version = $this->phpVersion->getVersionId();
		$arguments = new ReferenceArguments($this->reflectionProvider, $this->summaries, $version);
		$reads = [];
		foreach ($functions as $function) {
			$reads[] = $function === null
				? IncludedValueReads::ofStatements($stmts, $version, $arguments)
				: IncludedValueReads::ofFunction($function, $version, $arguments);
		}

		return $reads;
	}

}
