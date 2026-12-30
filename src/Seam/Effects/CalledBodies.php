<?php declare(strict_types = 1);

namespace OriPhpstan\Spaghetti\Seam\Effects;

use Closure;
use OriPhpstan\Trace\Dispatch\ArgumentPassing;
use OriPhpstan\Trace\Facts\VariableEffects;
use OriPhpstan\Trace\Summary\MethodSummaries;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\CallLike;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Stmt\ClassMethod;
use PhpParser\Node\Stmt\Function_;
use PHPStan\Reflection\ClassReflection;
use PHPStan\Reflection\FunctionReflection;
use PHPStan\Reflection\ReflectionProvider;

/**
 * The body a call runs, as the callee is declared.
 */
final class CalledBodies
{

	private ArgumentPassing $passing;

	private MethodSummaries $summaries;

	public function __construct(ReflectionProvider $reflectionProvider, MethodSummaries $summaries)
	{
		$this->passing = new ArgumentPassing($reflectionProvider);
		$this->summaries = $summaries;
	}

	/**
	 * @param VariableEffects $effects the facts of the body making the call
	 * @param Closure(Expr): (ClassReflection|null) $receiverOf
	 * @param Closure(string): void $read told the file of each declaration read
	 * @return array{string|null, Function_|ClassMethod|Expr\Closure, ClassReflection|null}|null the file (null: the
	 *     caller's), the body and the class of its code; null for a callee without a body or not known
	 */
	public function of(
		CallLike $call,
		VariableEffects $effects,
		?ClassReflection $lexicalClass,
		Closure $receiverOf,
		Closure $read
	): ?array
	{
		if ($call instanceof FuncCall && $call->name instanceof Expr\Closure) {
			return [null, $call->name, $lexicalClass];
		}

		$callee = $this->passing->callee($call, $effects, $lexicalClass, $receiverOf, $read);
		$body = $callee !== null && $callee !== false ? $this->summaries->bodyOf($callee) : null;
		if ($callee === null || $callee === false || $body === null) {
			return null;
		}

		return [$body[0], $body[1], $callee instanceof FunctionReflection ? null : $callee->getDeclaringClass()];
	}

}
