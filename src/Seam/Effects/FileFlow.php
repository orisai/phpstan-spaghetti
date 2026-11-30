<?php declare(strict_types = 1);

namespace OriPhpstan\Spaghetti\Seam\Effects;

use OriPhpstan\Trace\Facts\ArgumentScope;
use OriPhpstan\Trace\Facts\Assumptions;
use OriPhpstan\Trace\Facts\ReachingWrites;
use OriPhpstan\Trace\Facts\StoppingPoint;
use OriPhpstan\Trace\Facts\Tier;
use OriPhpstan\Trace\Facts\VariableEffect;
use OriPhpstan\Trace\Facts\VariableEffects;
use PhpParser\Node;
use PhpParser\Node\Expr\Include_;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\Identifier;
use PhpParser\Node\Stmt;
use function is_string;
use function spl_object_id;

// The control flow of a file's top level as the tracing core gives it, for one parse of the file: its variable effects
// (computed on first use, for the analysed PHP version), what a PHPStan walk of the file feeds them, and what the
// package knows each top-level include writes of the declared outputs.
final class FileFlow
{

	public const Attribute = 'orisai.spaghetti.fileFlow';

	/** @var list<Stmt> */
	private array $stmts;

	/** @var array<string, true> */
	private array $outputs;

	private ?int $phpVersionId;

	private ?VariableEffects $effects = null;

	private Assumptions $includes;

	/** @var array<int, Variable> */
	private array $arguments = [];

	/**
	 * @param list<Stmt> $stmts
	 * @param array<string, true> $outputs
	 */
	public function __construct(array $stmts, array $outputs, ?int $phpVersionId)
	{
		$this->stmts = $stmts;
		$this->outputs = $outputs;
		$this->phpVersionId = $phpVersionId;
		$this->includes = Assumptions::none();
	}

	// The same statements with nothing fed or assumed: one PHPStan walk's answers apart from another's.
	public function fresh(): self
	{
		return new self($this->stmts, $this->outputs, $this->phpVersionId);
	}

	public function hasOutputs(): bool
	{
		return $this->outputs !== [];
	}

	// What an include statement writes of an output: on every path (it replaces what reached), possibly (it adds), or not.
	public function assumeInclude(Include_ $include, string $name, int $tier): void
	{
		if ($this->effects()->flow()->knows($include) && $this->includes->tierAt($include, $name) !== $tier) {
			$this->includes = $this->includes->with($include, $name, $tier);
		}
	}

	public function includes(): Assumptions
	{
		return $this->includes;
	}

	// The walk has fed the whole top level.
	public function complete(): void
	{
		$this->effects()->scope()->complete();
	}

	public function effects(): VariableEffects
	{
		return $this->effects ??= VariableEffects::of(
			new Stmt\Function_(new Identifier('{main}'), ['stmts' => $this->stmts]),
			$this->phpVersionId,
		);
	}

	/**
	 * The writes of an output that may be the last before the node runs, with the package's knowledge: what the scope
	 * tier was fed (a decision only PHPDoc types make removes its dead edges only when they are taken as certain, as
	 * PHPStan's own constant-condition rules take them), the includes as assumed, a by-reference argument PHPStan's own model writes back without an out type
	 * (`sort()`) as a certain write; a write through an offset or property besides the write it modifies. Each as its
	 * position (the variable's, an include's; 0: the value the file started with) and whether it binds the variable
	 * (`=&`, `static`, `global`, a closure's `use (&$x)`: no assigned type of its own); null when the node is not of the
	 * top level.
	 *
	 * @return list<array{int, int, bool}>|null position, line, binding
	 */
	public function reaching(Node $at, string $name, bool $phpDocTypesAsCertain): ?array
	{
		$flow = $this->effects()->scope()->flow($phpDocTypesAsCertain);
		if (!$flow->knows($at)) {
			return null;
		}

		return $this->positions($flow->reachingWrites($at, $name, $this->assumptions($name), true));
	}

	// Whether the facts prove the stopping point never runs (a throw in an arm PHPStan decides is dead), though PHPStan's
	// walk visits it; the end when $at is null.
	public function neverRuns(?Node $at, bool $phpDocTypesAsCertain): bool
	{
		$flow = $this->effects()->scope()->flow($phpDocTypesAsCertain);
		if ($at !== null) {
			return $flow->knows($at) && $flow->runs($at) === Tier::NEVER;
		}

		foreach ($flow->stoppingPoints() as $stop) {
			if ($stop->getKind() === StoppingPoint::END) {
				return $stop->getRuns() === Tier::NEVER;
			}
		}

		return false;
	}

	/**
	 * The same where the file's top level ends after its last statement.
	 *
	 * @return list<array{int, int, bool}> position, line, binding
	 */
	public function reachingAtEnd(string $name, bool $phpDocTypesAsCertain): array
	{
		$flow = $this->effects()->scope()->flow($phpDocTypesAsCertain);
		foreach ($flow->stoppingPoints() as $stop) {
			if ($stop->getKind() === StoppingPoint::END) {
				return $this->positions($flow->reachingWritesAtStop($stop, $name, $this->assumptions($name), true));
			}
		}

		return [];
	}

	private function assumptions(string $name): Assumptions
	{
		$scope = $this->effects()->scope();
		$assumptions = $this->includes;
		foreach ($this->effects()->calls() as $call) {
			$known = $scope->callAt($call->getNode());
			if ($known === null) {
				continue;
			}

			foreach ($call->getArguments() as $index => $arg) {
				$argument = $known->getArgument($index);
				if (
					$argument !== null
					&& $argument->getWrite() === Tier::POSSIBLE
					&& self::promises($argument)
					&& $arg->value instanceof Variable
					&& $arg->value->name === $name
				) {
					$assumptions = $assumptions->with($call->getNode(), $name, Tier::CERTAIN);
					$this->arguments[spl_object_id($call->getNode())] = $arg->value;
				}
			}
		}

		return $assumptions;
	}

	/**
	 * @return list<array{int, int, bool}>
	 */
	private function positions(ReachingWrites $writes): array
	{
		$reaching = [];
		foreach ($writes->getWrites() as $write) {
			$effect = $write->getEffect();
			$assumed = $write->getAssumedAt();
			if ($assumed !== null) {
				$node = $this->arguments[spl_object_id($assumed)] ?? $assumed;
				$reaching[] = [$node->getStartFilePos(), $node->getStartLine(), false];
			} elseif ($effect === null) {
				$reaching[] = [0, 0, false];
			} else {
				$node = $effect->getVariable() ?? $effect->getPoint()->getNode();
				$kind = $effect->getKind();
				$reaching[] = [
					$node->getStartFilePos(),
					$node->getStartLine(),
					$kind === VariableEffect::BIND || $kind === VariableEffect::EXPOSED,
				];
			}
		}

		return $reaching;
	}

	/**
	 * The variables passed directly at the positions (their starts) whose by-reference write the callee promises.
	 *
	 * @param array<int, mixed> $positions
	 * @return array<string, true>
	 */
	public function promised(array $positions): array
	{
		$scope = $this->effects()->scope();
		$names = [];
		foreach ($this->effects()->calls() as $call) {
			$known = $scope->callAt($call->getNode());
			if ($known === null) {
				continue;
			}

			foreach ($call->getArguments() as $index => $arg) {
				$argument = $known->getArgument($index);
				if (
					$argument !== null
					&& $arg->value instanceof Variable
					&& is_string($arg->value->name)
					&& isset($positions[$arg->value->getStartFilePos()])
					&& self::promises($argument)
				) {
					$names[$arg->value->name] = true;
				}
			}
		}

		return $names;
	}

	// Whether the callee promises the by-reference write of the argument PHPStan wrote back: an out type, `@param-out`, a
	// parameter-out extension (a certain write of the scope tier), or PHPStan's own model of a by-reference parameter
	// that reads the variable (`sort()`, `array_push()`; not `end()`, `settype()`, which PHPStan does not write back).
	public static function promises(ArgumentScope $argument): bool
	{
		return $argument->isWrittenBack()
			&& (
				$argument->getWrite() === Tier::CERTAIN
				|| $argument->getPassing() === ArgumentScope::READS_ARGUMENT
			);
	}

	public static function tier(bool $written, bool $certain): int
	{
		if (!$written) {
			return Tier::NEVER;
		}

		return $certain ? Tier::CERTAIN : Tier::POSSIBLE;
	}

	/**
	 * A copy of the tree (a serialized one) does not carry the flow of the parse it was made from.
	 *
	 * @return array{}
	 */
	public function __serialize(): array
	{
		return [];
	}

	/**
	 * @param array<mixed> $data
	 */
	public function __unserialize(array $data): void
	{
		$this->stmts = [];
		$this->outputs = [];
		$this->phpVersionId = null;
		$this->includes = Assumptions::none();
		$this->arguments = [];
	}

}
