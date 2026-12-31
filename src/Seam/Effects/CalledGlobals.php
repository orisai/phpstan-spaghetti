<?php declare(strict_types = 1);

namespace OriPhpstan\Spaghetti\Seam\Effects;

use Closure;
use OriPhpstan\Trace\Facts\VariableEffect;
use OriPhpstan\Trace\Facts\VariableEffects;
use OriPhpstan\Trace\Summary\MethodSummaries;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\CallLike;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\Scalar\String_;
use PhpParser\Node\Stmt\ClassMethod;
use PhpParser\Node\Stmt\Function_;
use PHPStan\Php\PhpVersion;
use PHPStan\Reflection\ClassReflection;
use function array_keys;
use function implode;
use function in_array;

/**
 * The global variables a call may define (`global $x`, `$GLOBALS['x'] = …` in a body it runs), each with the
 * expressions the body may leave it with, null for a value not seen.
 *
 * @phpstan-type Names array<string, list<Expr|null>>
 */
final class CalledGlobals
{

	/** How many bodies deep the calls are followed. */
	public const Depth = ReferenceArguments::Depth;

	/** Stands among the names for a variable the body does not name: any. */
	private const Any = '';

	private const Reads = [VariableEffect::READ, VariableEffect::GUARDED_READ, VariableEffect::UNSET];

	private CalledBodies $called;

	private UnseenCalls $unseen;

	private MethodSummaries $summaries;

	private int $phpVersionId;

	/** @var array<string, array{Names, list<string>}> by body, class and depth: the names, the files read */
	private array $bodies = [];

	/** @var array<string, array{Names, list<string>}> by file */
	private array $files = [];

	public function __construct(
		CalledBodies $called,
		UnseenCalls $unseen,
		MethodSummaries $summaries,
		PhpVersion $phpVersion
	)
	{
		$this->unseen = $unseen;
		$this->called = $called;
		$this->summaries = $summaries;
		$this->phpVersionId = $phpVersion->getVersionId();
	}

	/**
	 * @param Names $names
	 */
	public static function has(array $names, string $name): bool
	{
		return isset($names[$name]) || isset($names[self::Any]);
	}

	/**
	 * @param string $file the file making the call at its top level
	 * @param VariableEffects $effects the facts of the top level
	 * @param Closure(Expr): list<ClassReflection> $receiversOf the classes an object the call names may have
	 * @param Closure(string): void $read told the file of each declaration and body read
	 * @return Names
	 */
	public function ofCall(
		string $file,
		CallLike $call,
		VariableEffects $effects,
		Closure $receiversOf,
		Closure $read
	): array
	{
		$names = $this->namesOf($call, $effects, null, $receiversOf, $read, 0);

		return $this->unseen->ofCall($file, $call, $effects, $receiversOf, $read) !== []
			? self::merged($names, [self::Any => []])
			: $names;
	}

	/**
	 * The same for an object the top level converts to a string (UnseenCalls::conversionsOf()).
	 *
	 * @return Names
	 */
	public static function ofConversion(): array
	{
		return [self::Any => []];
	}

	/**
	 * The same for every call the file's top level makes.
	 *
	 * @param Closure(string): void $read
	 * @return Names
	 */
	public function ofFile(string $file, Closure $read): array
	{
		if (!isset($this->files[$file])) {
			$files = [$file => true];
			$record = static function (string $file) use (&$files): void {
				$files[$file] = true;
			};
			$script = $this->summaries->scriptNode($file);
			$names = [];
			if ($script !== null) {
				$effects = VariableEffects::of($script, $this->phpVersionId);
				$names = $this->ofCalls($effects, null, $record, 0);
				if ($this->unseen->ofTopLevel($file, $effects, static fn (): array => [], $record) !== []) {
					$names[self::Any] ??= [];
				}
			}

			$this->files[$file] = [$names, array_keys($files)];
		}

		return self::known($this->files[$file], $read);
	}

	/**
	 * @param array{Names, list<string>} $answer
	 * @param Closure(string): void $read
	 * @return Names
	 */
	private static function known(array $answer, Closure $read): array
	{
		foreach ($answer[1] as $file) {
			$read($file);
		}

		return $answer[0];
	}

	/**
	 * @param Closure(string): void $read
	 * @return Names
	 */
	private function ofCalls(VariableEffects $effects, ?ClassReflection $lexicalClass, Closure $read, int $depth): array
	{
		$receiversOf = static fn (Expr $object): array => $lexicalClass !== null
			&& $object instanceof Variable
			&& $object->name === 'this'
				? [$lexicalClass]
				: [];
		$names = [];
		foreach ($effects->calls() as $site) {
			$names = self::merged(
				$names,
				$this->namesOf($site->getNode(), $effects, $lexicalClass, $receiversOf, $read, $depth),
			);
		}

		return $names;
	}

	/**
	 * @param Closure(Expr): list<ClassReflection> $receiversOf
	 * @param Closure(string): void $read
	 * @return Names
	 */
	private function namesOf(
		CallLike $call,
		VariableEffects $effects,
		?ClassReflection $lexicalClass,
		Closure $receiversOf,
		Closure $read,
		int $depth
	): array
	{
		$names = [];
		$bodies = $depth < self::Depth
			? $this->called->of($call, $effects, $lexicalClass, $receiversOf, $read)
			: [];
		foreach ($bodies as [$file, $node, $class]) {
			$names = self::merged($names, $file === null
				? $this->ofBody($node, $class, $read, $depth)
				: $this->ofDeclared($file, $node, $class, $read, $depth));
		}

		return $names;
	}

	/**
	 * @param Function_|ClassMethod|Expr\Closure|Expr\ArrowFunction $node
	 * @param Closure(string): void $read
	 * @return Names
	 */
	private function ofDeclared(string $file, $node, ?ClassReflection $class, Closure $read, int $depth): array
	{
		// A key of the place: the body itself may be freed and parsed again.
		$place = [$file, $node->getStartFilePos(), $class !== null ? $class->getName() : '', $depth];
		$key = implode(':', $place);
		if (!isset($this->bodies[$key])) {
			$files = [$file => true];
			$names = $this->ofBody(
				$node,
				$class,
				static function (string $file) use (&$files): void {
					$files[$file] = true;
				},
				$depth,
			);
			$this->bodies[$key] = [$names, array_keys($files)];
		}

		return self::known($this->bodies[$key], $read);
	}

	/**
	 * @param Function_|ClassMethod|Expr\Closure|Expr\ArrowFunction $node
	 * @param Closure(string): void $read
	 * @return Names
	 */
	private function ofBody($node, ?ClassReflection $class, Closure $read, int $depth): array
	{
		$effects = VariableEffects::of($node, $this->phpVersionId);
		$names = [];
		foreach ($effects->globals() as $effect) {
			if (in_array($effect->getKind(), self::Reads, true)) {
				continue;
			}

			$name = $effect->getName() ?? self::literalName($effect);
			$names[$name ?? self::Any] ??= [];
			if ($name === null) {
				continue;
			}

			// Of a bound variable the values it may leave the global with.
			$writes = $effect->getKind() === VariableEffect::BIND
				? $effects->flow()->reachingWritesAtExit($name)->getEffects()
				: [$effect];
			foreach ($writes as $write) {
				if (
					$write->getName() === $name
					&& in_array($write->getKind(), [VariableEffect::WRITE, VariableEffect::UPDATE], true)
				) {
					$names[$name][] = $write->getKind() === VariableEffect::WRITE ? $write->getValue() : null;
				}
			}
		}

		return self::merged($names, $this->ofCalls($effects, $class, $read, $depth + 1));
	}

	/**
	 * The name of `global ${'x'}`.
	 */
	private static function literalName(VariableEffect $effect): ?string
	{
		$variable = $effect->getVariable();

		return $variable !== null && $variable->name instanceof String_ ? $variable->name->value : null;
	}

	/**
	 * @param Names $names
	 * @param Names $others
	 * @return Names
	 */
	public static function merged(array $names, array $others): array
	{
		foreach ($others as $name => $values) {
			$names[$name] ??= [];
			foreach ($values as $value) {
				if (!in_array($value, $names[$name], true)) {
					$names[$name][] = $value;
				}
			}
		}

		return $names;
	}

}
