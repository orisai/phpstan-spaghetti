Maintainer documentation; the user-facing guide is ../../README.md.

# Follow-ups

Open work only, by area, the most valuable first. Each item names what exists to build on; re-check it against the
code before acting on it. The rules in force are in [design.md](design.md); work on the tracing core itself is in
orisai/phpstan-trace `docs/internals/follow-ups.md`.

## Includes

- **A name assigned before every read, but not on every path to the end** (`if ($c) { $x = 1; echo $x; }`, the value
  of a `foreach` that may not iterate) still flows in ([architecture.md](architecture.md#assigned-before-any-read)): the
  exit joins the entry's type at the end. The leave markers join a possibly undefined exit variable with the includer's
  own, so it could be dropped from the read set too, once the exits of both contexts are shown to give the includer the
  same scope.
- **Path-following through calls** (the core's `Composer::invokeScript()`, wired through `Seam\`): an include in a
  function called from a script (the caller's `_once` flags, `global` variables of the caller's global scope, writes
  through `global`); `chdir()` and `set_include_path()` followed along the path; members of `$this` in a file included
  in a method (the file analysed in the class, like a trait; internal API).
- **Context sensitivity.** Exits are per site, but the `_once` flags of a maybe-included file lose the correlation
  between the branches (an `include_once` after a conditional one leaves its variables possibly assigned), and an
  include-only file is analysed once, with the union of its contexts.
- **Type findings after an unresolved include** ([design.md](design.md#include-model)) keep their tier; dropping or
  weakening them would need the fully sound model of such an include.
- **Globals reached through the methods of objects.** What a call does with a global of the page is known where its callee is
  ([design.md](design.md#unused-header-variables-and-reads-by-name), `Seam\Effects\NamedGlobals`, `CalledGlobals`): a function, a
  static method, `new`, a method of an object whose class the page itself shows, four bodies deep. Not followed, so that a
  header variable only such a body uses is reported as never read and one only it defines as not defined, or neither is
  judged with `orisai.spaghetti.unseenCallsMayRead`:
  - a method of an object a called body holds in a property or gets as an argument, also of a known class;
  - a method of an interface, an abstract or an overridden one;
  - `__call()`, `__callStatic()`, `__toString()`, and what PHP runs without a call in the code: a destructor, an
    autoloader, `__get()`, `ArrayAccess`, an iterator (the option does not cover these);
  - a callback held in a variable, an array or a property;
  - bodies deeper than four, each one read makes the page depend on one more file;
  - what the functions of a file outside the analysed paths include.

  The way there: each of these gets expensive fast, so a fast check comes first. The most primitive one: whether the
  codebase uses the `global` keyword or `$GLOBALS` at all (the tokens of the followed files and of the project's classes);
  without them no call can reach a global and nothing of this is needed. Next, only the names used this way. Searching the
  known implementations of an interface's method would be an option of its own, off by default.
- **The header of an analysed file included by a file outside the analysed paths** is not checked at that include, as
  nothing is reported there; what the file reads without declaring it is required of the analysed includer.
- **The header of a file nobody includes in the analysis** of an open project is checked only for the variables it has to
  name: its outputs, `@throws` and `@return` are not, and a variable it reads without declaring it is only PHPStan's "might
  not be defined". The walk of a file without include sites (from its header alone) would tell them.
- **A variable a file of an open project reads without declaring it** is not reported where every include in the analysis
  passes it, though an includer outside is not told of it (`IncludeReach::readsFirstUndeclared()` knows such reads).
- **The number of followed files outside the analysed paths** has no limit, only the size of each.
- **Files that use variables by name** pass every variable on to their includes and are taken to read any where
  `variableDefinedByInclude` and the forms ask (`mentions`, `reads` and `writes` of the facts `null`), also where the
  names are known.
- **`unset($x)` after a write by name** leaves the "not defined" of a later include site in the weaker tier, although
  the variable is certainly undefined; the per-file facts know it (`includeOrigins`, `unset`).
- **A site in an arrow function** is in the weaker tier wherever the project writes by name: PHPStan's arrow function
  scope drops the flag of the enclosing scope.
- **A header split by lines.** The header on the first assignment is split off the assignment's own `@var` tags by
  lines (`Typing\SeedVisitor::split()`); a doc with a tag on its first or last line (`/** @var int $a */`, two tags on
  one line) stays whole with the statement, its other variables applied after the sites' types.
- **Include resolution.** Constants of a file outside the analysed paths that no include runs (an autoloaded class) or that
  is not followed (a header, `excludePaths`) resolve only through the scope, so one built from `__DIR__` (no constant
  string for PHPStan) does not; one a file of `bootstrapFiles` defines has its value there. `static::NAME` is taken to be the constant of the class it stands in. A
  path that may hold a non-literal string (a parameter, a function's return value, `$_GET`) or more than 32 strings
  stays unresolved by design.
- **Cycles.** A plain back edge of a cycle that also has a `_once` edge is not followed: its value is `mixed`, it
  changes nothing and gives its target no context.
- **The return direction.** References created by the included file are not linked at the include site; an include
  inside a larger expression (`if ((include 'x.php') === false)`) applies its value only.

## Forms across includes

- **Step 2 of the bridge** ([forms-bridge.md](forms-bridge.md#test-plan)): the trace running an included file in the
  including frame, and an included file's form the join of the traces running it. The work is in the tracing core and
  orisai/phpstan-nette's forms domain (its follow-ups); here it needs the roots of a file and the enclosing body of an
  include site ([forms-bridge.md](forms-bridge.md#what-it-needs-from-the-sibling)). The `testGap…` methods of
  `Integration\CombinedExtensionsTest` wait for it: an included file's own reads need the join, the includer's reads of
  what the target adds need the inlining; `built/main.php` stays open because `built/handler.php` reaches `$form`.
- **Dependencies of a scope-resolved path**: such an answer names only the includer as its dependency, not the files
  that gave the variable its strings (`Seam\IncludeResolver`,
  [architecture.md](architecture.md#the-seam-to-orisaiphpstan-nette)).

## Cost and cache keys

- **Cold build time** ([architecture.md](architecture.md#a-cold-build-is-bound-by-its-largest-page-walk)): bound by
  the largest page walk, of which PHPStan's loop inference (`ForeachHandler`, `ForHandler`) is most. The walk cannot
  be shared between processes, so only a faster inference of PHPStan's loops shortens the critical path; without an up-front pass, a hook in PHPStan
  ([phpstan-upstream.md](phpstan-upstream.md#a-hook-in-phpstan-for-includes)) or headers declaring every variable an
  include-only file reads (the exits could then be computed lazily in PHPStan's workers).
- **Cache keys, remaining precision** ([architecture.md](architecture.md#caches-and-what-invalidates-them)):
  - the internal symbols in the walk keys are those the running PHP defines among the names the walked files mention,
    so the first mention of an internal function no walked file named before (`array_key_last()`) changes every walk
    key; restricting the set to the symbols PHPStan's stubs lack (`PhpStormStubsMap`, scoped in its phar) would make
    such an edit walk only the edited file;
  - every type-affecting service's package is in the salt; leaving out the method and static method extensions whose
    `getClass()` no walk reflects would keep an update of such a package from rebuilding (orisai/phpstan-nette's
    expression type resolvers apply to any expression, so its update would still rebuild);
  - the level's configuration files register rule services and conditional tags; leaving out rule and collector
    services would make a change of the level build nothing.

## The core's facts, the consumers left

The package reads most variable effects from the core ([architecture.md](architecture.md#variable-reads-and-writes));
still its own:

- `SourceFacts::certainRegion()` (W-certain's region, the top-level statements before the first that may return): to
  move onto the stopping points (a name the entry's value reaches no end with), together with the statement-level
  calls whose arguments the walk feeds to the scope tier (`SummaryBuilder::walk()`) and the replacing writes of
  W-lines;
- a read through an alias (`$a = &$b`, `use (&$b)`) counts as a read of `$b` until the core's identity names the reads
  through an alias;
- First counts a read by a function the file declares (`global $x`, `$GLOBALS['x']`) nowhere: whether the file calls it
  before writing the variable needs the call order of the declared bodies.

## CI and PHPStan releases

- orisai/phpstan-nette's exact findings on the form fixtures (`CombinedExtensionsTest::testFormsAcrossIncludes` and the
  `testGap…` tests, group `sibling-output`) run on CI in a job no status check requires; they belong to the shared
  benchmark application as the cross-package test, leaving here the seam's behaviour.
- Bleeding edge's witnessed `mixed` (`checkMixedWitnessTypes`, level 5) reads the same scope as the package's type
  findings, so a user may see PHPStan's `argument.type` where a forwarded variable is `mixed` on some sites; the rule
  fixtures run without bleeding edge, to be compared when it becomes the default (`Integration\TrialTest` and
  `Integration\MarkerLeakTest` report the same on PHPStan 2.4.0).

## Blocked on upstream

The requests are in [phpstan-upstream.md](phpstan-upstream.md).

- **An edited function in editor mode**: the files calling it keep the findings that rest on its body until the edit is
  saved, as PHPStan's `FileResultCacheValueExtension` hashes the saved file behind `trackFileDependency()`
  ([the report](phpstan-upstream.md#a-file-dependency-is-hashed-from-the-disk-in-editor-mode)). A prototype in the core,
  giving that one service a `FileContentHasher` of its own whose memo holds the hash of the copy for the edited file, had
  the same files analysed again as the saved edit. The shared hasher must not be changed: the source locators keep what
  they read from the disk under its hash. The test then belongs to `Integration\EditorModeTest`: a called function that no
  longer reads a global, `headerVariableUnused` in the caller.
- **A catch an always-throwing include does not reach**: `try { require 'throws.php'; } catch (LogicException $e) {}`
  with the file throwing a `RuntimeException` should skip the catch. With the `@throws` of a header it is reported
  ([design.md](design.md#what-a-header-says-the-file-throws-and-returns)). For a file without one the summaries carry the ends
  (`FileSummary::$ends`), and the core's side exists (`CallEffect::throwing()` with `ThrownClass`es and `$orExit`,
  `exiting()`, `CatchResolver`/`PhpstanCatchResolver`; orisai/phpstan-trace `general-semantics.md`, "The catches a
  termination reaches, by class"). Blocked on PHPStan typing an include's throws
  ([the request](phpstan-upstream.md#an-extension-cannot-give-an-include-a-throw-type)): `TryCatchHandler` takes an
  include's implicit throw point into every catch without a matching explicit one. Then `FileFlow::assumeTerminating()`
  states `throwing()` instead of `terminating()`: the classes of `Typing\IncludeEnds` as `ThrownClass::orSubclass()`
  (they come from PHPStan's types of the thrown expressions; `Throwable` any), an `''` entry as `$orExit`, only `''` as
  `exiting()`, with a resolver over PHPStan's classes or through the scope tier's flow. Both sides together only: with
  the core alone the write before the include stops reaching the end while PHPStan's type there still carries the catch
  path, so the finding loses its line.
- **The end of a file's top-level walk**: the core's `ScopeFeed::completeFile()` completes the top level
  (`OutputFlows::complete()`), but when the walk ended is inferred (the end marker, or the `UnreachableStatementNode`
  holding it); with a node after a file's top-level walk
  ([the request](phpstan-upstream.md#no-node-after-a-files-top-level-walk)) the collector's `UnreachableStatementNode`
  inference goes, and the end marker too if the node carries the final scope.
- **A variable possibly undefined at the top level** is `mixed`
  ([the request](phpstan-upstream.md#a-maybe-defined-variable-at-the-top-level-reads-as-mixed); PHPStan's
  `projectType: closed` is no closed top level): with a closed one the markers of `Typing\OptionalDefaults` and the types
  of `Typing\OptionalReadTypeExtension` go.
- **The type a called function gives a global** ([design.md](design.md#phpstans-limits), with examples): a false
  `includedVariableType` or `headerOutputType` after a call that changes the type, a wrong type not reported after it, an
  `unset()` not seen. `CalledGlobals` has the values such a body leaves; using them needs PHPStan's scope to take a type
  after a call ([the request](phpstan-upstream.md#a-global-keeps-its-type-across-a-call-that-writes-it)), else each finding
  would contradict PHPStan's own next to it.

## Deferred

- **Narrowing to the types really passed**: narrow accepted types to the ones the code really works with and remove
  dead code for types that never arrive. That needs rules of its own (a header type wider than every site's type, a
  branch for a type no site passes), and the same logic applies to Latte templates, functions and methods; the
  summaries' entries (the union of the sites' types) are what such rules would compare against.
- **Only the listed files are entry scripts** (`orisai.spaghetti.entryScripts` exists and is additive,
  [design.md](design.md#include-model)): a switch making every file nobody includes and nobody lists include-only with
  no entry, not built until needed.
