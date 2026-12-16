<?php declare(strict_types = 1);

namespace OriPhpstan\Spaghetti\Seam\Effects;

use Closure;
use OriPhpstan\Trace\Facts\Assumptions;
use OriPhpstan\Trace\Facts\ControlFlow;
use OriPhpstan\Trace\Facts\ReachingWrites;
use OriPhpstan\Trace\Facts\Tier;
use OriPhpstan\Trace\Facts\VariableEffect;
use OriPhpstan\Trace\Facts\VariableEffects;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\Include_;
use PhpParser\Node\Stmt;

/**
 * Whether a read of a body may read the value an include of the body leaves a variable with, by the tracing core's
 * reaching writes of the body.
 */
final class IncludedValueReads
{

	private VariableEffects $effects;

	private ?ControlFlow $flow = null;

	private function __construct(VariableEffects $effects)
	{
		$this->effects = $effects;
	}

	/**
	 * @param Stmt\ClassMethod|Stmt\Function_|Expr\Closure|Expr\ArrowFunction $function
	 * @param int|null $phpVersionId the analysed PHP version (`PHP_VERSION_ID` format)
	 */
	public static function ofFunction($function, ?int $phpVersionId): self
	{
		return new self(VariableEffects::of($function, $phpVersionId));
	}

	/**
	 * @param array<Stmt> $stmts a file's top level
	 * @param int|null $phpVersionId the analysed PHP version (`PHP_VERSION_ID` format)
	 */
	public static function ofStatements(array $stmts, ?int $phpVersionId): self
	{
		return new self(VariableEffects::ofStatements($stmts, $phpVersionId));
	}

	/**
	 * Whether a read of the body, or a later include whose files read the variable first, may read the value the
	 * include leaves it with: on a path from the include no write and no unknown effect (`extract()`, a call taking it
	 * by reference) replaces it.
	 *
	 * @param Closure(Include_): (bool|null) $writes whether another include of the body surely writes the variable
	 *     (true), may write it (null) or never does (false)
	 * @param Closure(Include_): bool $readsFirst whether another include's files may read the variable before writing it
	 */
	public function reachRead(Include_ $include, string $name, Closure $writes, Closure $readsFirst): bool
	{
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
				$reads[] = $effect;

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
			} elseif ($operation instanceof Expr\CallLike || $operation instanceof Expr\Eval_) {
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
