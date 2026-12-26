<?php declare(strict_types = 1);

namespace OriPhpstan\Spaghetti\Seam\Effects;

use Closure;
use OriPhpstan\Trace\Facts\Assumptions;
use OriPhpstan\Trace\Facts\ControlFlow;
use OriPhpstan\Trace\Facts\ReachingWrites;
use OriPhpstan\Trace\Facts\Tier;
use OriPhpstan\Trace\Facts\VariableEffect;
use OriPhpstan\Trace\Facts\VariableEffects;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\CallLike;
use PhpParser\Node\Expr\Include_;
use PhpParser\Node\Stmt;
use PhpParser\NodeFinder;
use PHPStan\Reflection\ClassReflection;
use function in_array;
use function max;

/**
 * Whether a read of a body may read the value an include of the body leaves a variable with, by the tracing core's
 * reaching writes of the body.
 */
final class IncludedValueReads
{

	private const Writes = [
		VariableEffect::WRITE,
		VariableEffect::MAY_WRITE,
		VariableEffect::BIND,
		VariableEffect::UPDATE,
		VariableEffect::WRITE_THROUGH,
	];

	private VariableEffects $effects;

	private ReferenceArguments $arguments;

	private bool $topLevel;

	/** @var array<Node> */
	private array $body;

	/** @var ControlFlow|null asked through copies, which keep the state of every block for each question */
	private ?ControlFlow $flow = null;

	/** @var list<array{int, int}>|null */
	private ?array $loops = null;

	/**
	 * @param array<Node> $body
	 */
	private function __construct(VariableEffects $effects, array $body, ReferenceArguments $arguments, bool $topLevel)
	{
		$this->body = $body;
		$this->effects = $effects;
		$this->arguments = $arguments;
		$this->topLevel = $topLevel;
	}

	/**
	 * @param Stmt\ClassMethod|Stmt\Function_|Expr\Closure|Expr\ArrowFunction $function
	 * @param int|null $phpVersionId the analysed PHP version (`PHP_VERSION_ID` format)
	 */
	public static function ofFunction(
		$function,
		?int $phpVersionId,
		ReferenceArguments $arguments
	): self
	{
		return new self(VariableEffects::of($function, $phpVersionId), [$function], $arguments, false);
	}

	/**
	 * @param array<Stmt> $stmts a file's top level
	 * @param int|null $phpVersionId the analysed PHP version (`PHP_VERSION_ID` format)
	 */
	public static function ofStatements(
		array $stmts,
		?int $phpVersionId,
		ReferenceArguments $arguments
	): self
	{
		return new self(VariableEffects::ofStatements($stmts, $phpVersionId), $stmts, $arguments, true);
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
		$flow = $this->flow();
		if ($flow->isOpen()) {
			return false;
		}

		$flow = clone $flow;
		$assumptions = Assumptions::none()->with($include, $name, Tier::CERTAIN);
		$includes = [];
		$reads = [];
		foreach ($this->effects->effectsOn($name) as $effect) {
			if ($this->arguments->isRead($effect, $this->effects, $lexicalClass, $read)) {
				$reads[] = $effect;

				continue;
			}

			$operation = $effect->getPoint()->getNode();
			if ($effect->getKind() !== VariableEffect::MAY_WRITE || $operation === $include) {
				continue;
			}

			if ($operation instanceof Include_) {
				$includes[] = $operation;
				$written = $writes($operation);
				$tier = $written === true ? Tier::CERTAIN : ($written === null ? Tier::POSSIBLE : Tier::NEVER);
				$assumptions = $assumptions->with($operation, $name, $tier);
			} elseif ($operation instanceof CallLike) {
				$assumptions = $assumptions->with(
					$operation,
					$name,
					$effect->getName() === null
						? Tier::CERTAIN
						: $this->arguments->writes($operation, $name, $this->effects, $lexicalClass, $read),
				);
			} elseif ($operation instanceof Expr\Eval_) {
				$assumptions = $assumptions->with($operation, $name, Tier::CERTAIN);
			}
		}

		$calls = [];
		foreach ($this->topLevel ? $this->effects->calls() : [] as $site) {
			$call = $site->getNode();
			[$readsGlobal, $writes] = $this->arguments->global($call, $name, $this->effects, $lexicalClass, $read);
			if ($writes !== Tier::NEVER) {
				$tier = max($assumptions->tierAt($call, $name) ?? Tier::NEVER, $writes);
				$assumptions = $assumptions->with($call, $name, $tier);
			}

			if ($readsGlobal) {
				$calls[] = $call;
			}
		}

		foreach ($reads as $effect) {
			if (self::reaches($flow->reachingWrites($effect->getPoint(), $name, $assumptions), $include)) {
				return true;
			}
		}

		foreach ($calls as $call) {
			if (self::reaches($flow->reachingWrites($call, $name, $assumptions), $include)) {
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
	 * Whether every variable the body may have assigned (`Selection::isTarget()`) when the include runs is one of the
	 * names: false where another include or a write of a variable the body does not name may run before it.
	 *
	 * @param array<string, true>|null $names null for any
	 */
	public function assignsOnly(Include_ $include, ?array $names): bool
	{
		$flow = clone $this->flow();
		$others = [];
		foreach ($this->effects->effects() as $effect) {
			$name = $effect->getName();
			if ($name !== null) {
				if ($names !== null && !isset($names[$name]) && Selection::isTarget($effect)) {
					$others[$name] = $name;
				}

				continue;
			}

			if (
				in_array($effect->getKind(), self::Writes, true)
				&& $effect->getTier() !== Tier::NEVER
				&& $effect->getPoint()->getNode() !== $include
				&& $flow->ranBefore($effect->getPoint(), $include) !== Tier::NEVER
			) {
				return false;
			}
		}

		foreach ($this->mayRunBefore($include, $others) as $name) {
			$writes = $flow->reachingWrites($include, $name);
			if ($writes->getPartial() !== []) {
				return false;
			}

			foreach ($writes->getEffects() as $effect) {
				if ($effect->getName() === $name && Selection::isTarget($effect)) {
					return false;
				}
			}
		}

		return true;
	}

	/**
	 * The names without those the body names only where it is after the include and any loop around it.
	 *
	 * @param array<string, string> $names
	 * @return array<string, string>
	 */
	private function mayRunBefore(Include_ $include, array $names): array
	{
		if ($this->flow()->isOpen()) {
			return $names;
		}

		$end = $include->getEndFilePos();
		foreach ($this->loops() as [$from, $to]) {
			if ($from <= $include->getStartFilePos() && $to > $end) {
				$end = $to;
			}
		}

		$before = [];
		foreach ($this->effects->effects() as $effect) {
			$name = $effect->getName();
			if (
				$name !== null
				&& isset($names[$name])
				&& (
					in_array($effect->getKind(), [VariableEffect::BIND, VariableEffect::EXPOSED], true)
					|| $effect->getPoint()->getNode()->getStartFilePos() <= $end
				)
			) {
				$before[$name] = $name;
			}
		}

		return $before;
	}

	/**
	 * @return list<array{int, int}> the start and end of each loop of the body
	 */
	private function loops(): array
	{
		if ($this->loops === null) {
			$this->loops = [];
			$isLoop = static fn (Node $node): bool => $node instanceof Stmt\For_
				|| $node instanceof Stmt\Foreach_
				|| $node instanceof Stmt\While_
				|| $node instanceof Stmt\Do_;
			foreach ((new NodeFinder())->find($this->body, $isLoop) as $loop) {
				$this->loops[] = [$loop->getStartFilePos(), $loop->getEndFilePos()];
			}
		}

		return $this->loops;
	}

	private function flow(): ControlFlow
	{
		return $this->flow ??= $this->effects->flow();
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
