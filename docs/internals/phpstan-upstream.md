Maintainer documentation; the user-facing guide is ../../README.md.

# Limitations to raise with PHPStan

What this package works around in PHPStan (or reports as PHPStan's scope says), each written to be handed to a
PHPStan developer as it is: a reproduction with PHPStan alone (no extension, no configuration but the level), what
PHPStan infers and what one would want, why it matters, the smallest change that would lift it, and what the package
does meanwhile. Each reproduction gives the same on PHPStan 2.3.7, 2.4.0 and 2.4.1 at level max, run with the released
`phpstan.phar` alone; the source locations name 2.4.0's files. The entries are known limitations, none is filed with
PHPStan ([follow-ups.md](follow-ups.md#blocked-on-upstream)). The internal symbols the package relies on are listed one
by one in [phpstan-internals.md](phpstan-internals.md); [Other internal API](#other-internal-api) groups what public
API would replace them.

## A maybe-defined variable at the top level reads as `mixed`

```php
<?php // top-level.php, analysed alone at level max

if (rand(0, 1) === 1) {
	$a = 1;
}

\PHPStan\dumpType($a ?? null);  // mixed       (wanted: 1|null)
if (isset($a)) {
	\PHPStan\dumpType($a);      // mixed~null  (wanted: 1)
}

function inFunction(): void
{
	if (rand(0, 1) === 1) {
		$a = 1;
	}

	\PHPStan\dumpType($a ?? null);  // 1|null
	if (isset($a)) {
		\PHPStan\dumpType($a);      // 1
	}
}

$values = [];
extract($values);
$b = rand(0, 1) === 1 ? 'b' : null;
if (rand(0, 1) === 1) {
	unset($b);
}

\PHPStan\dumpType($b ?? 'none');  // mixed~null (wanted: 'b'|'none')
```

**What happens.** `MutatingScope::getVariableType()` (`src/Analyser/MutatingScope.php`) returns the stored type only
for a certainly defined variable; for a maybe-defined one it returns `new MixedType()` whenever
`canAnyVariableExist()` holds, which is `$this->function === null && !$this->isInAnonymousFunction() ||
$this->afterExtractCall`: the top level of every file, and anything after `extract()` (or an include, which calls
`afterExtractCall()`). The scope does hold the type assigned on the paths that define the variable (`1` above), but no
public method reads it back, and every read goes through `getVariableType()`: `ExprHandler\VariableHandler`'s type
callback calls `$readScope->getVariableType($expr->name)` directly, so no `ExpressionTypeResolverExtension` is asked,
and from 2.3.6 `isset()`, `??` and comparisons narrow from that same state, so a resolver that types the read cannot
type the narrowed one either. A type-specifying extension or a statement handler can store any type for the variable;
the read still says `mixed` while its certainty is maybe.

**Why PHPStan does it.** At a file's top level a variable this file never assigned may come from an includer, so
`mixed` is the sound answer for a variable with no holder. For a variable with a holder it discards what the file
itself says: on the paths where it is defined it has the stored type.

**Why it matters.** Every script, template or configuration file with a variable defined in some branches loses its
type at the first guarded read: `isset($a)`, `$a ?? D`, `empty($a)` give `mixed`, so the rest of the file is analysed
with `mixed` (no `argument.type`, no method checks on it) unless `checkImplicitMixed` reports every use. Legacy code
and plain-PHP templates are full of this shape. For this package, an optional input of an included file
(`/** @orisai-spaghetti-var-optional int $limit */`, possibly defined with the declared type) reads as `mixed`
unguarded and, without the package's own typing, also guarded.

**Smallest change that would lift it.** One of:

1. A per-file "closed top level" for extensions: an extension (or a parameter) states that a file's top level starts
   with exactly the variables the scope has (as a function's body does); `canAnyVariableExist()` is then false there
   until an `extract()` or include sets `afterExtractCall`. `getVariableType()` already returns the holder's type in
   that case. Surface: a method on an extension interface, e.g. `TopLevelScopeExtension::isClosed(string $file):
   bool`, read when the file's top-level scope is created (`ScopeContext`/`ScopeFactory`).
2. Honour a stored holder: in the maybe branch, return the holder's type when `$this->expressionTypes['$name']`
   exists and was set by a type-specifying extension or a statement handler (not by PHPStan's own merge), e.g. a flag
   on `ExpressionTypeHolder`. Narrower, but needs the holder to remember its origin.
3. An extension asked for the type of a maybe-defined variable at the top level (`TopLevelVariableTypeExtension::
   getType(string $name, Scope $scope): ?Type`), consulted in `getVariableType()` before returning `mixed`, so the
   narrowing paths that read the same method see it too.

Option 1 is the smallest and keeps PHPStan's default; it is also what a host project with a closed set of entry
scripts would set for all its scripts. The issue text, ready to file, is
[upstream-reports/top-level-variable-type-request.md](upstream-reports/top-level-variable-type-request.md).

**Meanwhile.** Inside an included file a possibly defined variable stays `mixed` (README, "Known limitations"). An
optional input gets its type back after its default: `Typing\OptionalDefaults` puts a marker after each top-level
statement naming it, and where PHPStan's scope says the statement left it certainly defined (then
`getVariableType()` returns the holder), the marker sets the declared type joined with the default's
([design.md](design.md#optional-inputs), "Every common shape of a default counts"). A guarded read before it gets
the declared type from `Typing\OptionalReadTypeExtension`, which types the narrowed variable and the guarded forms
themselves while a marker says the input keeps the value it entered the file with ("A guarded read has the declared
type").

## A global keeps its type across a call that writes it

```php
<?php

function set(): void
{
	global $x;
	$x = 'text';
}

$x = 1;
set();
\PHPStan\dumpType($x);  // 1  (wanted: 'text', or mixed)
if ($x === 'text') {}     // "Strict comparison using === between 1 and 'text' will always evaluate to false."
```

**What happens.** No call changes the caller's variables but through its arguments by reference, and no extension is
asked for more. An `unset($GLOBALS['x'])` in the function is not seen either: `isset($x)` "always exists".

**Why it matters.** Pages that keep their state in globals: PHPStan's own conditions after the call are false, and the
type of this package's `includedVariableType` and `headerOutputType` is the one from before the call.

**Smallest change.** The type of a global a called function writes forgotten after the call, or an extension point naming
the globals a call may have changed with their types. The issue text, ready to file, is
[upstream-reports/global-after-call-request.md](upstream-reports/global-after-call-request.md).

**Meanwhile.** Only whether a call may define a global counts (`Seam\Effects\CalledGlobals`), not its type
([design.md](design.md#phpstans-limits)).

## An `||` or `&&` expression statement does not define its right side's variable

```php
<?php // or-statement.php

function orStatement(): void
{
	if (rand(0, 1) === 1) {
		$x = 1;
	}

	isset($x) || $x = 2;
	\PHPStan\dumpType($x);  // 1|2, and "Variable $x might not be defined." (wanted: no error)
}

function ifStatement(): void
{
	if (rand(0, 1) === 1) {
		$x = 1;
	}

	if (!isset($x)) {
		$x = 2;
	}

	\PHPStan\dumpType($x);  // 1|2, no error
}
```

**What happens.** For `A || B` as an expression, the scope after it is the merge of the scope after `A` and the scope
after `B`; the `if` uses the truthy and falsey scopes of its condition. After `A` alone, `isset($x)` has not narrowed
anything, so `$x` keeps its maybe certainty although on that path `isset($x)` was true. The same for `A or B`, `!A &&
B`, `A and B`.

**Why it matters.** `isset($x) || $x = D;` and `$cond && $x = D;` are a common idiom in older code for defaults; each
gives a false "might not be defined" on every later read.

**Smallest change.** In the `BooleanOr`/`LogicalOr` (and `BooleanAnd`/`LogicalAnd`) handler, merge the left
operand's truthy scope (falsey for `&&`) with the scope after the right operand, as `if` does, when the result is not
used (an expression statement), or always (the left result scope only matters when the right side does not run).

**Meanwhile.** For an optional input the package recognises the three shapes by their syntax and makes the variable
certainly defined there (`OptionalDefaults::guardedAssignment()`); elsewhere PHPStan's report stays.

## A condition reported as always false still gives its scope after `||`

```php
<?php // dead-or.php

/** @param non-falsy-string $input */
function deadOr(string $input): void
{
	$c = 'early';
	$input === '' || $c = 1;  // "Strict comparison using === between non-falsy-string and '' will always evaluate to false."
	\PHPStan\dumpType($c);    // 1|'early'  (wanted: 1)
}

/** @param non-falsy-string $input */
function deadIf(string $input): void
{
	$c = 'early';
	if (!($input === '')) {
		$c = 1;
	}
	\PHPStan\dumpType($c);    // 1
}

function nativeOr(int $n): void
{
	$c = 'early';
	$n > 5 || $n <= 5 || $c = 1;  // "Result of || is always true." (and "<=" always true)
	\PHPStan\dumpType($c);        // 1|'early'  (wanted: 'early')
}
```

**What happens.** The same merge as the entry above: the scope after `A || B` joins the scope after `A` (not its
truthy scope) with the scope after `B`. Where `A` is always false the truthy side is dead, yet the scope after `A`
keeps `$c = 'early'`; where the whole `||` is always true the right side never runs, yet its write is joined in. The
rule reporting the condition and the scope disagree; an `if` gives the answer the rule implies. Native types alone
(`nativeOr()`) do the same, so it is not about `treatPhpDocTypesAsCertain`.

**Why it matters.** A type after such a statement includes a value no path can have; for this package, a declared
output's type at the end of a file is checked against PHPStan's scope while the tracing core, which removes the dead
side, names no write that gives the offending part.

**Smallest change.** The one above: join the left operand's truthy scope (falsey for `&&`) with the scope after the
right operand; a never-truthy left operand then contributes nothing, and a right operand that never runs is not
joined.

**Meanwhile.** The package reports the type PHPStan's scope gives at the stopping point, with no write named ("…
given at the end of the file."),
[design.md](design.md#which-writes-are-blamed-for-a-declared-output), `ThrowWrites/writes.php` line 26.

## An include gives its includer nothing of what the file does

```php
<?php // include.php
$a = 1;
include __DIR__ . '/sets-a.php';     // sets-a.php: $a = 'changed'; $fromFile = 2;
\PHPStan\dumpType($a);               // 1        (wanted: 'changed')
\PHPStan\dumpType($fromFile ?? null); // mixed    (wanted: 2)
```

**What happens.** `ExprHandler\IncludeHandler` evaluates the path and then calls `afterExtractCall()` on the scope:
known variables keep their types, any other name may exist with `mixed` (inside functions too). Nothing analyses the
included file in the including scope, and the included file is analysed on its own with no variables.

**Why it matters.** Script-style PHP (templates, `require 'config.php'`, bootstrap files) is analysed as if includes
did nothing: wrong types after an include, and in the included file every variable from the includer is undefined.

**Smallest change.** An extension point asked at an `Include_` PHPStan can resolve to files, returning the scope after
it (and the include's value), with `null` keeping PHPStan's behaviour;
[A hook in PHPStan for includes](#a-hook-in-phpstan-for-includes) describes it and the entry direction (analysing an
include-only file with the union of its includers' scopes). Registering an own `phpstan.exprHandler` for `Include_`
does not work: handlers are matched by node class in registration order and the core `IncludeHandler` is asked first
(a prototype on 2.3.7: never called). In 2.4.0 `IncludeHandler` ends with `afterExtractCall()` followed by
`invalidateVolatileExpressions()`.

**Meanwhile.** The package's up-front build walks every file in its includers' scopes (`Summary\SummaryBuilder`) and
inserts marker statements after each include whose statement handler applies the included file's exit
([architecture.md](architecture.md#overview)).

## `__DIR__` and `__FILE__` are not constant strings

```php
\PHPStan\dumpType(__DIR__ . '/sets-a.php');  // literal-string&lowercase-string&non-falsy-string
                                             // (wanted: '/path/to/sets-a.php')
```

**What happens.** Path constants are constant strings only with `usePathConstantsAsConstantString` (off by default, so
that results do not depend on where the project lives). An extension resolving include paths through
`Scope::getType()` therefore cannot resolve the usual `include __DIR__ . '/x.php';`.

**Smallest change.** None needed in the type system: a public helper resolving an include path expression to its
possible files, as `RequireFileExistsRule` does internally (it folds `__DIR__`, `__FILE__` and `dirname()` itself),
would let every extension share it.

**Meanwhile.** `Includes\IncludePathResolver` folds `__DIR__`, `__FILE__`, `dirname()` and constants itself and asks the
scope only for the other parts.

## A by-reference write-back does not say whether the callee promised it

```php
<?php // byref.php
/** @param array<int> $into */
function maybeFill(array &$into): void { if (rand(0, 1) === 1) { $into[] = 1; } }

/** @param-out list<int> $into */
function fill(?array &$into): void { $into = [1]; }

$rows = [];
maybeFill($rows);  // VariableAssignNode for $rows, array<int>: the declared type written back
fill($other);      // VariableAssignNode for $other, list<int>: the @param-out type
```

**What happens.** After a call, `ArgumentsHandler` writes each by-reference argument back through
`AssignHandler::processVirtualAssign()` with the parameter's out type: a parameter-out extension's type, else
`@param-out`, else the declared type of a user-land parameter, else `mixed`. The rule-visible result is one
`PHPStan\Node\VariableAssignNode` per argument, the same for all four sources; it does not say which one it was, nor
which call it belongs to. The node itself is not covered by the backward compatibility promise.

**Why it matters.** "Does this call certainly write the variable?" (a promised out type) and "may it?" (the parameter
is only passed by reference) are different facts for any rule about writes; a rule has to resolve the callee again
and ask the extensions itself.

`Reflection\SideEffects` (`@api` from 2.4.0, a reflection's `getSideEffects()`) does not answer it either: its
`writesParameter()` says whether a call may write a parameter (`writes-args($array)` for `sort()`, and also for
`end()`, `reset()`, `next()`, `settype()`, which move or change their argument), "may write", not "promises an out
type".

**Smallest change.** Make `VariableAssignNode` `@api` and give the virtual one the call and the source of its type
(`isPromised(): bool`, or the `ParameterReflection` and whether an out type or an extension supplied it).

**Meanwhile.** The tracing core's scope feed (`ScopeFeed`, fed by the package's walk) resolves the callee again, once
per call, and asks the parameter-out extensions of the call's kind (`is*Supported()`). Whether PHPStan wrote an
argument back is the core's `ArgumentScope::isWrittenBack()` (its one adapter, `Facts\WriteBackAdapter`, reads the
virtual node and pairs it with the call's argument by node identity); the package hands the node to the core's feed.
The package itself reads `VariableAssignNode` for the assigned types (what a finding blames, the walks' typed writes)
([design.md](design.md#closed-outputs), "A by-reference argument is a certain write only where the callee promises
it").

## A statement-level effect with a PHPDoc type separate from the native type needs internal API

**What happens.** A `StaticMethodTypeSpecifyingExtension` (public) can give a variable a type, but its
`SpecifiedTypes` with `setAlwaysOverwriteTypes()` set the native type too, so PHPStan then believes PHP itself
guarantees the type. Reproduction: a marker call whose extension specifies the type an includer passes makes the
variable's native type that type, and PHPStan's checks of inline `@var` tags against native types report correct tags
as false `varTag.nativeType`/`varTag.type` findings, many on a real-world application
([architecture.md](architecture.md#the-spike-how-site-types-reach-phpstan)). Only
`MutatingScope::assignVariable(string, Type $type, Type $nativeType, TrinaryLogic)` keeps them apart, reachable from an
internal `StmtHandler` (`phpstan.stmtHandler`) returning an internal `InternalStatementResult`.

**Smallest change.** A flag on `SpecifiedTypes` (or `TypeSpecifier::create()`) to specify the PHPDoc type only, leaving
the native type as it is.

**Meanwhile.** `Typing\SeedStatementHandler` handles the marker statements (a PHP-Parser class no core handler claims,
`Stmt\TraitUseAdaptation\Alias`), and the consequences of markers in the AST are handled one by one
([architecture.md](architecture.md#what-sees-the-inserted-statements)).

## No public hook runs once in the main process before the workers

**What happens.** The package computes every file's entry and exits before any file is analysed; the only hook PHPStan
runs once in the main process, before the files go to the workers, is the deprecated `ResultCacheMetaExtension`.

**Smallest change.** An `@api` "before analysis" extension in the main process (with the analysed files), whose result
the workers can read.

**Meanwhile.** `Summary\SummaryResultCacheMeta` builds the summaries in `getHash()`; a worker that finds none builds
them itself (correct, slower).

## A file dependency is hashed from the disk in editor mode

A dependency declared by `trackFileDependency()` is a value of PHPStan's `FileResultCacheValueExtension`, which hashes the
saved file also where `--tmp-file` replaces it, so a file depending on the edited one only this way keeps its findings
from the result cache. Here these are the bodies of the functions a script calls (`Seam\Effects\Dependencies`): a header
variable a called function reads as a global since the edit is still `headerVariableUnused`, and the other way round. The
includes are not concerned, their values are the package's own. What to do about it:
[follow-ups.md](follow-ups.md#blocked-on-upstream). The report to post:
[upstream-reports/editor-mode-file-dependency-report.md](upstream-reports/editor-mode-file-dependency-report.md).

## No node after a file's top-level walk

```php
<?php // script.php, analysed with the rule below at level 0 (`rules: [EndRule]`, `-a EndRule.php`)

$a = 1;
if (rand(0, 1) === 1) {
	$a = 2;
}

function f(): int
{
	$b = 1;
	return $b;
}

echo $a;
```

```php
<?php // EndRule.php: reports every node of PHPStan's own (PHPStan\Node\…) with the function it is in

/** @implements \PHPStan\Rules\Rule<\PhpParser\Node> */
final class EndRule implements \PHPStan\Rules\Rule
{
	public function getNodeType(): string
	{
		return \PhpParser\Node::class;
	}

	public function processNode(\PhpParser\Node $node, \PHPStan\Analyser\Scope $scope): array
	{
		$name = get_class($node);
		if (strpos($name, 'PHPStan\\Node\\') !== 0) {
			return [];
		}

		return [\PHPStan\Rules\RuleErrorBuilder::message(sprintf('%s in %s', substr($name, 13), $scope->getFunctionName() ?? '{main}'))
			->identifier('repro.node')->build()];
	}
}
```

On 2.4.0 (`--error-format=raw`, sorted by line):

```
3:FileNode in {main}
3:NoopExpressionNode in {main}
3:VariableAssignNode in {main}
4:FunctionCallExpressionNode in {main}
5:NoopExpressionNode in {main}
5:VariableAssignNode in {main}
8:FunctionReturnStatementsNode in f
8:InFunctionNode in f
8:VariableWritesNode in f
10:NoopExpressionNode in f
10:VariableAssignNode in f
11:ExecutionEndNode in f
```

(wanted: a node after line 14 for `{main}`, as `f` gets `ExecutionEndNode` and `FunctionReturnStatementsNode` with
its final scope.)

**What happens.** `FileNode` is delivered before the walk, so it carries nothing of it.
`StatementsHandler::doProcessStmtNodes()` emits `ExecutionEndNode` only when the parent node is a `Function_`,
`ClassMethod`, `PropertyHookStatementNode` or `Closure` (`$shouldCheckLastStatement`), and the return statements
nodes exist for function-likes only; `NodeScopeResolver::processFileNodes()` returns after the last top-level
statement with no node. `CollectedDataNode` comes once, after the whole analysis, without a scope and not per file.

**Why it matters.** A rule that follows what a script does at its top level (a template, a configuration file, a
bootstrap script included by other code) has no point where the walk of the file is over: a fact that is "possible"
at some statement becomes final only when no later statement can change it, the variables the script leaves for its
includer are in the final scope, and what the whole script did is reported once, at its end.

**Smallest change.** A node emitted once after a file's top-level statements were walked, carrying the scope after
the last statement and the statement result (always terminating, exit and throw points), as the function-likes get:
a `FileEndNode`, or an `ExecutionEndNode` whose statement is the file's last one. The issue text, ready to file, is
the tracing core's
[upstream-reports/file-end-node-request.md](https://github.com/orisai/phpstan-trace/blob/v1.x/docs/internals/upstream-reports/file-end-node-request.md)
(in a checkout: `vendor/orisai/phpstan-trace/docs/internals/upstream-reports/file-end-node-request.md`).

**Meanwhile.** The parse appends an end marker statement to every script (`Typing\SeedVisitor`, `Seed::End`);
`HeaderOutputEndCollector` takes the walk as ended at that marker, or at PHPStan's `UnreachableStatementNode` whose
statements hold it when the end is not reached, and then completes the top level's facts through the core
(`ScopeFeed::completeFile()`) and asks them. The marker also gives PHPStan's scope at the end, which such a node
would carry.

## An extension cannot give an include a throw type

```php
<?php // main.php, analysed with throws.php and exits.php at level max
// throws.php: <?php throw new RuntimeException();
// exits.php:  <?php exit(1);

$a = 1;
try {
	$a = 'before';
	require __DIR__ . '/throws.php';
} catch (LogicException $e) {
	\PHPStan\dumpType($a);   // 'before'    (wanted: no catch walked, as throws.php only throws RuntimeException)
}

\PHPStan\dumpType($a);       // 'before'

try {
	require __DIR__ . '/exits.php';
} catch (Throwable $e) {
	\PHPStan\dumpType($e);   // Throwable   (wanted: no catch walked, exits.php never throws)
}
```

**What happens.** `ExprHandler\IncludeHandler` gives every include one implicit throw point
(`InternalThrowPoint::createImplicit($scope, $expr)`), whatever the file does. `TryCatchHandler` sends implicit throw
points into every catch that has no matching explicit throw point, so each catch around an include is reachable with
the scope before the include. The dynamic throw-type extensions (`DynamicFunctionThrowTypeExtension` and the method
ones) are asked for calls only, and an expression type resolver can type the include (an explicit `never` for a file
that never returns ends the path after it) but not its throw point.

Nor can it give the scope at the throw: with `throws.php` doing `$a = 'text'; throw new RuntimeException();`, a
`catch (RuntimeException $e)` has `$a` as before the include (`'before'`), while PHP has `'text'` there.

**Why it matters.** An extension that knows the included file (this package's summaries know that `throws.php` throws
only `RuntimeException` and that `exits.php` only exits) cannot tell PHPStan, so a catch that cannot take what the
file throws is walked: a read there is reported as a requirement of the includer's own includers, a write there as a
closed output, and the variables at a later stopping point carry the catch path.

**Smallest change.** A throw-type extension for includes (`DynamicIncludeThrowTypeExtension::getThrowType(Include_,
Scope): ?Type`, `null` keeping the implicit throw point, an explicit throw point of the type otherwise, `never` for
none), at best with the types of the variables at the throw, or an explicit throw point taken from what an expression type resolver states with the include's type. The issue
text, ready to file, is
[upstream-reports/include-throw-type-request.md](upstream-reports/include-throw-type-request.md).

**Meanwhile.** PHPStan takes the throw points of any statement from a `@throws` above it, so an include statement gets the
`@throws` of the included file's header as such a comment (`Typing\IncludedThrows`,
[design.md](design.md#what-a-header-says-the-file-throws-and-returns)); an include inside a larger statement does not.
The summaries keep how a file that never returns ends (`FileSummary::$ends`, the thrown classes or an
exit; [design.md](design.md#which-writes-are-blamed-for-a-declared-output), "A file that always throws carries the
thrown classes"), and the analysis states a single class to the tracing core; every finding stays as PHPStan's walk
gives it ([follow-ups.md](follow-ups.md#blocked-on-upstream), "A catch an always-throwing include does not reach").

## Not this package's: `clone` cannot be given a throw type by an extension

From orisai/phpstan-nette (its `docs/internals/phpstan-workarounds.md`, "Upstream wishlist", item 13: `ExprHandler\CloneHandler` passes
on only the throw points of the cloned expression, and the dynamic throw-type extensions are asked for calls only, so
a `catch` around `clone $form` of a class whose `__clone()` always throws is `catch.neverThrown`). It does not concern
this package: an exception a `clone`, a call or an include throws is no stopping point of a declared output (only a
`throw` is, [design.md](design.md#declared-outputs)), and no package rule reads a clone's throw
points. Listed here only so that the two packages' lists point at each other.

## Other internal API

Listed with the fallback for each in [phpstan-internals.md](phpstan-internals.md) and checked by
`Unit\PhpstanApi\ApiFreshnessTest` on the oldest and the newest supported PHPStan (none is `@api` in 2.4.0). What
public API would replace each:

- the files and packages a walk reflected (`NodeScopeResolver::processFileNodes()`, `DependencyResolver::
  resolveFileDependencies()`, `ResolvedDependencies`): a public "dependencies of this analysis" result of
  `processNodes()`, as the result cache records for an analysed file;
- a nested `NodeScopeResolver::processNodes()` started inside a running one (an included file walked in the middle of
  its includer's walk): a documented guarantee that it is re-entrant;
- the rich parser with the extension's node visitors (service `currentPhpVersionRichParser`, tag
  `phpstan.parser.richParserNodeVisitor`): an `@api` parser service and visitor tag;
- the analysed files with `excludePaths` applied (service `fileFinderAnalyse`, `FileFinderResult`): an `@api` list of
  the analysed files;
- the worker count of the parallel analysis (`CpuCoreCounter`, `parallel.maximumNumberOfProcesses` as the scheduler
  caps it): an `@api` resolved value;
- reading a configuration file as PHPStan does (`NeonAdapter::load()`) and PHPStan's version
  (`Internal\ComposerHelper::getPhpStanVersion()`), for the package's cache salts: `@api` accessors;
- a fix not made through nodes (`RuleErrorTransformer::createFixedErrorDiff()`, `TransformedRuleError`), as PHPStan's
  own removal of a comment is: a method of `RuleErrorBuilder` taking the new code of the file, or of a comment;
- whether a core rule is registered (`UnreachableStatementRule`, to mirror `deadCode.unreachable` past the markers):
  not needed with a statement hook that does not put nodes into the AST.

## A hook in PHPStan for includes

What PHPStan would have to offer for this package to need no up-front build, how it maps onto PHPStan 2.4.0's
internals, and the smallest part worth raising. Why the build exists is in
[architecture.md](architecture.md#what-is-slow-in-plain-terms).

### What the package needs

Two directions, which PHPStan's model of "every file analysed on its own, in any order, in any worker" cannot give:

1. **Return** (the including file). At `include $path`, continue with the scope the included file leaves when it runs
   with the current scope, and type the expression with its `return`. This is local: everything needed is the current
   scope and the included file's statements.
2. **Entry** (the included file). Analyse an include-only file with the union of the scopes of its include sites. This
   is global: it needs every includer inferred up to its site before the file's own analysis starts.

### The hook

1. **An include extension point**, asked by the analyser when it meets an `Include_` expression it can resolve:

   ```php
   interface IncludeExpressionExtension
   {
       /** null: PHPStan's default (mixed, afterExtractCall()) */
       public function processInclude(Include_ $include, string $file, MutatingScope $scope, IncludeProcessor $processor): ?IncludeResult;
   }

   interface IncludeProcessor
   {
       /** Runs $file's statements in $scope: the resulting scope, the return type, whether it always terminates. */
       public function process(string $file, MutatingScope $scope): IncludeResult;
   }
   ```

   The default implementation of the processor is what PHP does: parse the file, run
   `NodeScopeResolver::processStmtNodes()` over its statements with the given scope (its functions and classes are
   global, its `return` statements give the value), and hand back the merged exit scope. The extension decides
   whether and how (`_once` state, memoising per entry restricted to what the file reads, cycles), as this package's
   builder does.

   Mapping: `ExprHandler\IncludeHandler::processExpr()` processes the path, calls `afterExtractCall()` and returns
   `mixed`; it would ask the registered extensions first and use the returned scope and type. Rules must not run on
   the included file's nodes during the includer's analysis (the node callback would be a no-op wrapper, as the
   build's walks use), and the included file's errors stay with the included file. Re-entering `processNodes()` from
   an extension works (it suspends the running walk's gatherers), so the processor is mostly plumbing.

   Result cache: the includer's result depends on the included file's content (and, transitively, on what that file
   includes). `IncludeHandler` records the included files as dependencies (`Dependencies::create(...,
   $includedFiles)`), so an edit of the included file re-analyses the includers; the extension could add value
   dependencies for anything else it reads.

   Parallelism: none lost; each worker infers what its own files include, memoised in memory. A cache shared between
   workers (a file per entry digest) would avoid inferring a shared template in every worker.

2. **An initial-scope provider for the entry direction**, fed by a project-wide pre-pass:

   ```php
   interface FileScopeProvider
   {
       /** Called once in the main process, before the files go to the workers. */
       public function prepare(list<string> $analysedFiles): void;

       /** The scope a file's analysis starts with; null: an empty scope. */
       public function initialScope(string $file, MutatingScope $empty): ?MutatingScope;
   }
   ```

   `prepare()` takes the place of the deprecated `ResultCacheMetaExtension` the package uses
   ([No public hook runs once in the main process before the workers](#no-public-hook-runs-once-in-the-main-process-before-the-workers));
   `initialScope()` replaces the entry markers. Mapping: `FileAnalyser::analyseFile()` creates the file's scope with
   `ScopeFactory::create(ScopeContext::create($file))`; it would ask the providers first. With the include extension
   point, `prepare()` reduces to inferring each entry point up to its last include site and taking the scopes there,
   one pass over the entry scripts, which is what the build does, minus the return direction's walks it would no
   longer have to persist.

   The alternative, a way to declare "analyse B after A, with data from A's analysis", would need the parallel
   scheduler (`ParallelAnalyser`, which hands out files in batches) to order batches and pass data between workers,
   and the result cache to invalidate B when A's data changes; a much larger change for the same effect.

### Files analysed after others

A pre-pass infers every page and PHPStan's analysis infers it again. To infer each page once, PHPStan would analyse the
include-only files after all the others, from a scope built of what collectors gathered at the include sites, with the
include extension point giving the exits meanwhile. The request to post, with both points:
[upstream-reports/include-order-request.md](upstream-reports/include-order-request.md).

### The smallest part worth raising

The include extension point alone (1), with the default processor. It is local, keeps PHPStan's model of independent
files, and is useful beyond this package (any project with `require`d configuration or templates that return values).
It removes the walks of the return direction and the markers' leave statements; the entry direction would still need
the pre-pass, which PHPStan could later offer as (2), or which a project avoids with headers declaring every variable
an include-only file reads (the header is then the entry, and nothing global remains).
