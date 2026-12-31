<?php declare(strict_types = 1);

namespace OriPhpstan\Spaghetti\Seam\Effects;

use Closure;
use OriPhpstan\Trace\Facts\Reason;
use OriPhpstan\Trace\Facts\VariableEffects;
use OriPhpstan\Trace\Summary\MethodSummaries;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\CallLike;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\Stmt\ClassMethod;
use PhpParser\Node\Stmt\Function_;
use PhpParser\Node\Stmt\Global_;
use PhpParser\NodeFinder;
use PHPStan\Php\PhpVersion;
use PHPStan\Reflection\ClassReflection;
use function array_keys;
use function array_push;
use function implode;

/**
 * The global variables the functions a file calls name, to read or to write them, and what there may use any.
 *
 * @phpstan-type ByName array{string, string|null, list<string>|null}
 * @phpstan-type Named array{array<string, true>, list<ByName>}
 */
final class NamedGlobals
{

	/** How many bodies deep the calls are followed. */
	private const Depth = CalledGlobals::Depth;

	private CalledBodies $called;

	private MethodSummaries $summaries;

	private int $phpVersionId;

	private bool $unseen;

	/** @var array<string, array{Named, list<string>}> by body, class and depth: the globals, the files read */
	private array $bodies = [];

	/**
	 * @param bool $unseen whether to tell the uses by name of the bodies
	 */
	public function __construct(
		CalledBodies $called,
		MethodSummaries $summaries,
		PhpVersion $phpVersion,
		bool $unseen
	)
	{
		$this->unseen = $unseen;
		$this->called = $called;
		$this->summaries = $summaries;
		$this->phpVersionId = $phpVersion->getVersionId();
	}

	/**
	 * By the calls of the file's top level and of the functions it declares there.
	 *
	 * @param Closure(Expr, VariableEffects): list<ClassReflection> $classesOf the classes the object a method of the
	 *     top level is called on may have
	 * @param Closure(string): void $read told the file of each declaration and body read
	 * @return Named the names, the uses by name (the file, what it is, null for an include, the names it may be, null for
	 *     any), the latter only where the option asks for them
	 */
	public function ofFile(string $file, Closure $classesOf, Closure $read): array
	{
		$read($file);
		$script = $this->summaries->scriptNode($file);
		if ($script === null) {
			return [[], []];
		}

		$effects = VariableEffects::of($script, $this->phpVersionId);
		$receiversOf = static fn (Expr $object): array => $classesOf($object, $effects);
		$named = [[], []];
		foreach ($effects->calls() as $site) {
			$named = self::merged($named, $this->ofCall($site->getNode(), $effects, null, $receiversOf, $read, 0));
		}

		return self::merged($named, $this->ofDeclarations($effects, $read));
	}

	/**
	 * @param Closure(string): void $read
	 * @return Named
	 */
	private function ofDeclarations(VariableEffects $effects, Closure $read): array
	{
		$named = [[], []];
		foreach ($effects->declarations() as $declaration) {
			if ($declaration->getClass() === null) {
				$body = $declaration->effects();
				$named = self::merged($named, $this->ofCalls($body, null, $read, 0));
				$named = self::merged($named, $this->ofDeclarations($body, $read));
			}
		}

		return $named;
	}

	/**
	 * @param Closure(string): void $read
	 * @return Named
	 */
	private function ofCalls(VariableEffects $effects, ?ClassReflection $lexicalClass, Closure $read, int $depth): array
	{
		$receiversOf = static fn (Expr $object): array => $lexicalClass !== null
			&& $object instanceof Variable
			&& $object->name === 'this'
				? [$lexicalClass]
				: [];
		$named = [[], []];
		foreach ($effects->calls() as $site) {
			$named = self::merged(
				$named,
				$this->ofCall($site->getNode(), $effects, $lexicalClass, $receiversOf, $read, $depth),
			);
		}

		return $named;
	}

	/**
	 * @param Closure(Expr): list<ClassReflection> $receiversOf
	 * @param Closure(string): void $read
	 * @return Named
	 */
	private function ofCall(
		CallLike $call,
		VariableEffects $effects,
		?ClassReflection $lexicalClass,
		Closure $receiversOf,
		Closure $read,
		int $depth
	): array
	{
		if ($depth >= self::Depth) {
			return [[], []];
		}

		$named = [[], []];
		foreach ($this->called->of($call, $effects, $lexicalClass, $receiversOf, $read) as [$file, $node, $class]) {
			// The globals of a closure are those of the body it is in.
			$named = self::merged($named, $file === null
				? $this->ofCalls(VariableEffects::of($node, $this->phpVersionId), $class, $read, $depth + 1)
				: $this->ofDeclared($file, $node, $class, $read, $depth));
		}

		return $named;
	}

	/**
	 * @param Function_|ClassMethod|Expr\Closure|Expr\ArrowFunction $node
	 * @param Closure(string): void $read
	 * @return Named
	 */
	private function ofDeclared(string $file, $node, ?ClassReflection $class, Closure $read, int $depth): array
	{
		$key = implode(':', [$file, $node->getStartFilePos(), $class !== null ? $class->getName() : '', $depth]);
		if (!isset($this->bodies[$key])) {
			$files = [$file => true];
			$named = $this->unseen || self::usesGlobals($node)
				? $this->ofBody($file, VariableEffects::of($node, $this->phpVersionId))
				: [[], []];
			if ($depth + 1 < self::Depth) {
				$named = self::merged($named, $this->ofCalls(
					VariableEffects::of($node, $this->phpVersionId),
					$class,
					static function (string $file) use (&$files): void {
						$files[$file] = true;
					},
					$depth + 1,
				));
			}

			$this->bodies[$key] = [$named, array_keys($files)];
		}

		foreach ($this->bodies[$key][1] as $dependency) {
			$read($dependency);
		}

		return $this->bodies[$key][0];
	}

	/**
	 * Whether the body has a `global` or `$GLOBALS`; without one its facts have no global to name.
	 *
	 * @param Function_|ClassMethod|Expr\Closure|Expr\ArrowFunction $body
	 */
	private static function usesGlobals($body): bool
	{
		return (new NodeFinder())->findFirst(
			[$body],
			static fn (Node $node): bool => $node instanceof Global_
				|| ($node instanceof Variable && $node->name === 'GLOBALS'),
		) !== null;
	}

	/**
	 * @return Named
	 */
	private function ofBody(string $file, VariableEffects $effects): array
	{
		$reads = Selection::globalsReadBy($effects);
		$names = $reads->values;
		foreach ($effects->globals() as $effect) {
			if ($effect->getName() !== null) {
				$names[$effect->getName()] = true;
			}
		}

		if (!$this->unseen) {
			return [$names, []];
		}

		$byName = [];
		foreach ($reads->dynamicReads as $use) {
			$byName[] = [$file, $use['what'], $use['of']];
		}

		foreach ($effects->effects() as $effect) {
			if ($effect->getReason()->is(Reason::INCLUDE)) {
				$byName[] = [$file, null, null];

				break;
			}
		}

		return [$names, $byName];
	}

	/**
	 * @param Named $named
	 * @param Named $others
	 * @return Named
	 */
	private static function merged(array $named, array $others): array
	{
		$named[0] += $others[0];
		array_push($named[1], ...$others[1]);

		return $named;
	}

}
