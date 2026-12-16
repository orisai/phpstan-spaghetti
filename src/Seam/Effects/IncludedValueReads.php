<?php declare(strict_types = 1);

namespace OriPhpstan\Spaghetti\Seam\Effects;

use Closure;
use OriPhpstan\Trace\Dispatch\ArgumentPassing;
use OriPhpstan\Trace\Facts\Assumptions;
use OriPhpstan\Trace\Facts\ControlFlow;
use OriPhpstan\Trace\Facts\ReachingWrites;
use OriPhpstan\Trace\Facts\Tier;
use OriPhpstan\Trace\Facts\VariableEffect;
use OriPhpstan\Trace\Facts\VariableEffects;
use PhpParser\Node\Arg;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\CallLike;
use PhpParser\Node\Expr\Include_;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\Stmt;
use PHPStan\Reflection\ClassReflection;
use PHPStan\Reflection\ReflectionProvider;
use SplObjectStorage;

/**
 * Whether a read of a body may read the value an include of the body leaves a variable with, by the tracing core's
 * reaching writes of the body.
 */
final class IncludedValueReads
{

	private VariableEffects $effects;

	private ArgumentPassing $passing;

	private ?ControlFlow $flow = null;

	/** @var SplObjectStorage<Variable, array{CallLike, int}>|null */
	private ?SplObjectStorage $arguments = null;

	private function __construct(VariableEffects $effects, ReflectionProvider $reflectionProvider)
	{
		$this->effects = $effects;
		$this->passing = new ArgumentPassing($reflectionProvider);
	}

	/**
	 * @param Stmt\ClassMethod|Stmt\Function_|Expr\Closure|Expr\ArrowFunction $function
	 * @param int|null $phpVersionId the analysed PHP version (`PHP_VERSION_ID` format)
	 */
	public static function ofFunction($function, ?int $phpVersionId, ReflectionProvider $reflectionProvider): self
	{
		return new self(VariableEffects::of($function, $phpVersionId), $reflectionProvider);
	}

	/**
	 * @param array<Stmt> $stmts a file's top level
	 * @param int|null $phpVersionId the analysed PHP version (`PHP_VERSION_ID` format)
	 */
	public static function ofStatements(array $stmts, ?int $phpVersionId, ReflectionProvider $reflectionProvider): self
	{
		return new self(VariableEffects::ofStatements($stmts, $phpVersionId), $reflectionProvider);
	}

	/**
	 * Whether a read of the body, or a later include whose files read the variable first, may read the value the
	 * include leaves it with, on a path no write and no unknown effect replaces it on.
	 *
	 * @param Closure(Include_): (bool|null) $writes whether another include of the body surely writes the variable
	 *     (true), may write it (null) or never does (false)
	 * @param Closure(Include_): bool $readsFirst whether another include's files may read the variable before writing it
	 * @param ClassReflection|null $lexicalClass the class whose code the body is, null for a function or a top level
	 * @param Closure(string): void $read told the file of each declaration of a callee read
	 */
	public function reachRead(
		Include_ $include,
		string $name,
		Closure $writes,
		Closure $readsFirst,
		?ClassReflection $lexicalClass,
		Closure $read
	): bool
	{
		$passing = fn (CallLike $call, int $position): ?bool => $this->passing->declared(
			$call,
			$position,
			$this->effects,
			$lexicalClass,
			static fn (Expr $receiver): ?ClassReflection => $receiver instanceof Variable && $receiver->name === 'this'
				? $lexicalClass
				: null,
			$read,
		);
		$flow = $this->flow ??= $this->effects->flow();
		if ($flow->isOpen()) {
			return false;
		}

		$assumptions = Assumptions::none()->with($include, $name, Tier::CERTAIN);
		$includes = [];
		$reads = [];
		foreach ($this->effects->effectsOn($name) as $effect) {
			$kind = $effect->getKind();
			if (
				$kind === VariableEffect::READ
				|| $kind === VariableEffect::GUARDED_READ
				|| $kind === VariableEffect::EXPOSED
				|| $kind === VariableEffect::UPDATE
				|| $kind === VariableEffect::WRITE_THROUGH
			) {
				$argument = $this->argumentOf($effect->getVariable());
				if ($argument === null || $passing(...$argument) !== true) {
					$reads[] = $effect;
				}

				continue;
			}

			$operation = $effect->getPoint()->getNode();
			if ($kind !== VariableEffect::MAY_WRITE || $operation === $include) {
				continue;
			}

			if ($operation instanceof Include_) {
				$includes[] = $operation;
				$written = $writes($operation);
				$tier = $written === true ? Tier::CERTAIN : ($written === null ? Tier::POSSIBLE : Tier::NEVER);
				$assumptions = $assumptions->with($operation, $name, $tier);
			} elseif ($operation instanceof CallLike) {
				$assumptions = $assumptions->with($operation, $name, $this->callWrites($operation, $effect, $passing));
			} elseif ($operation instanceof Expr\Eval_) {
				$assumptions = $assumptions->with($operation, $name, Tier::CERTAIN);
			}
		}

		foreach ($reads as $read) {
			if (self::reaches($flow->reachingWrites($read->getPoint(), $name, $assumptions), $include)) {
				return true;
			}
		}

		foreach ($includes as $later) {
			if ($readsFirst($later) && self::reaches($flow->reachingWrites($later, $name, $assumptions), $include)) {
				return true;
			}
		}

		return false;
	}

	/**
	 * How surely a call writes a variable it may write: never where its callee's declaration takes every argument
	 * naming it by value, else surely, as it may replace it.
	 *
	 * @param Closure(CallLike, int): (bool|null) $passing
	 */
	private function callWrites(CallLike $call, VariableEffect $effect, Closure $passing): int
	{
		if ($effect->getName() === null) {
			return Tier::CERTAIN;
		}

		$named = false;
		$position = 0;
		foreach ($call->getRawArgs() as $arg) {
			if (!$arg instanceof Arg) {
				continue;
			}

			if ($arg->value instanceof Variable && $arg->value->name === $effect->getName()) {
				$named = true;
				if ($passing($call, $position) !== false) {
					return Tier::CERTAIN;
				}
			}

			$position++;
		}

		return $named ? Tier::NEVER : Tier::CERTAIN;
	}

	/**
	 * The call and position a variable is passed at as a whole argument.
	 *
	 * @return array{CallLike, int}|null
	 */
	private function argumentOf(?Variable $variable): ?array
	{
		if ($this->arguments === null) {
			$this->arguments = new SplObjectStorage();
			foreach ($this->effects->calls() as $site) {
				$position = 0;
				foreach ($site->getNode()->getRawArgs() as $arg) {
					if (!$arg instanceof Arg) {
						continue;
					}

					if ($arg->value instanceof Variable) {
						$this->arguments[$arg->value] = [$site->getNode(), $position];
					}

					$position++;
				}
			}
		}

		return $variable !== null && $this->arguments->contains($variable) ? $this->arguments[$variable] : null;
	}

	/**
	 * Whether the include's value is among the writes, which no unknown write joins.
	 */
	private static function reaches(ReachingWrites $writes, Include_ $include): bool
	{
		if ($writes->getPartial() !== []) {
			return false;
		}

		$reached = false;
		foreach ($writes->getWrites() as $write) {
			$effect = $write->getEffect();
			if ($write->getAssumedAt() === $include) {
				$reached = true;
			} elseif ($effect !== null && $effect->getKind() === VariableEffect::MAY_WRITE) {
				return false;
			}
		}

		return $reached;
	}

}
