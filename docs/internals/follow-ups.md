Maintainer documentation; the user-facing guide is ../../README.md.

# Follow-ups

Open work only, by area, the most valuable first. Each item names what exists to build on; re-check it against the
code before acting on it. The rules in force are in [design.md](design.md); work on the tracing core itself is in
orisai/phpstan-trace `docs/internals/follow-ups.md`.

## Includes

- **A definite-assignment pass over the top level.** A file's read set is every name it mentions, so names a file
  always assigns before reading them still count: they multiply the contexts of shared templates and keep a
  `headerVariableUnused` from being reported for a header variable read only after the file's own assignment
  (`$x = 1; echo $x;`). Dropping them from the read set and the contexts alike would cut the contexts walked from inside
  the pages and part of the largest page's walk, which bounds a cold build
  ([architecture.md](architecture.md#a-cold-build-is-bound-by-its-largest-page-walk)). Start at the read sets of
  `Includes\SourceFacts`.
- **Path-following through calls** (the core's `Composer::invokeScript()`, wired through `Seam\`): an include in a
  function called from a script (the caller's `_once` flags, `global` variables of the caller's global scope, writes
  through `global`); `chdir()` and `set_include_path()` followed along the path; members of `$this` in a file included
  in a method (the file analysed in the class, like a trait; internal API).
- **Context sensitivity.** Exits are per site, but the `_once` flags of a maybe-included file lose the correlation
  between the branches (an `include_once` after a conditional one leaves its variables possibly assigned), and an
  include-only file is analysed once, with the union of its contexts.
- **A header kept on an assignment.** A first statement assigning a variable its doc names keeps the whole doc, so the
  other variables it declares are applied after the include sites' types, by that statement, and the exit sees them as
  written by the file; a declared output assigned there gets the `@var` type, not what is assigned. Splitting such a
  doc into the assignment's tags and the header's would keep the header out of the exit.
- **Requirements by name** ([design.md](design.md#requirements-unguarded-reads)): the drop of PHPStan's
  `variable.undefined` inside an included file (`Rule\RequirementIgnoreExtension`) is by variable name per file, so
  where one variable is both a requirement and, on another path, unset by the file itself, PHPStan's report of the
  latter is dropped too. Dropping the type findings after an unresolved include as well would need the fully sound
  model of such an include.
- **Include resolution.** Constants defined in bootstrap files or outside the analysed paths, and class constants
  inherited from a parent or an interface (`parent::`, `static::` of a subclass), resolve only through the scope (as
  edges the walks find, one more graph round), not in the constant table. A path that may hold a non-literal string (a
  parameter, a function's return value, `$_GET`) or more than 32 strings stays unresolved by design.
- **Cycles.** A plain back edge of a cycle that also has a `_once` edge is not followed: its value is `mixed`, it
  changes nothing and gives its target no context.
- **The return direction.** References created by the included file are not linked at the include site; an include
  inside a larger expression (`if ((include 'x.php') === false)`) applies its value only.
- `assert($string)` of a variable holding code (PHP 7 evaluates it) is not read by name.
- **A by-reference argument of the project's own function.** `variableDefinedByInclude` does not count
  `bump($result)` with `function bump(&$value)` as a read, as the callee may only write it (an out parameter); before
  the core decided argument passing it did. The callee's body decides: its parameter is read when the value it enters
  with reaches a read, the core's `VariableEffects::of($callee)->flow()->reachingWrites()` at the parameter's reads
  (the entry binding among the writes). Start in `Seam\Effects\IncludedValueReads::reachRead()`, where an argument
  `ArgumentPassing::declared()` takes by reference is skipped: find the callee's node from the declaration it read
  (the core's method and function summaries), ask the flow, and track the callee's file as a dependency.
- **Fixer and ordering** (not required by the design): if wanted as documentation of the contract, generate or update
  the header from the summaries, in include order, as a PHPStan fixable error on the header.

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
  the largest page walk, of which PHPStan's loop inference (`ForeachHandler`, `ForHandler`) is most. Besides the
  definite-assignment pass (above), the walk cannot be shared between processes, so only a faster inference of
  PHPStan's loops shortens the critical path; without an up-front pass, a hook in PHPStan
  ([phpstan-upstream.md](phpstan-upstream.md#a-hook-in-phpstan-for-includes)) or headers declaring every variable an
  include-only file reads (the exits could then be computed lazily in PHPStan's workers).
- **Cache keys, remaining precision** ([architecture.md](architecture.md#caches-and-what-invalidates-them)):
  - the internal symbols in the walk keys are those the running PHP defines among the names the walked files mention,
    so the first mention of an internal function no walked file named before (`array_key_last()`) changes every walk
    key; restricting the set to the symbols PHPStan's stubs lack (`PhpStormStubsMap`, scoped in its phar) would make
    such an edit walk only the edited file;
  - a walk's dependencies are what `processFileNodes()` records; PHPStan's `FileAnalyser` also follows the symbols the
    reflection layer found by name (`ValueDependencyCollector::getFoundSymbols()`, more internal API);
  - every type-affecting service's package is in the salt; leaving out the method and static method extensions whose
    `getClass()` no walk reflects would keep an update of such a package from rebuilding (orisai/phpstan-nette's
    expression type resolvers apply to any expression, so its update would still rebuild);
  - the level's configuration files register rule services and conditional tags; leaving out rule and collector
    services would make a change of the level build nothing.

## The core's facts, the consumers left

The package reads most variable effects from the core ([architecture.md](architecture.md#variable-reads-and-writes));
still its own:

- `Rule\IncludeDefinedVariableRule::indexOf()`/`readsAfter()` (IDX): reads and assignments by byte offset, to move onto
  the core's reaching writes and `changedBetween()`;
- `SummaryBuilder::requireRead()` (R-req) and `SourceFacts::certainRegion()` (W-certain's region): to move onto the
  scope tier and the stopping points;
- a read through an alias (`$a = &$b`, `use (&$b)`) counts as a read of `$b` until the core's identity names the reads
  through an alias.

## CI and PHPStan releases

- A guard failing on a PHPStan release newer than the newest one checked, as orisai/phpstan-nette has.
- orisai/phpstan-nette's exact findings on the form fixtures (`CombinedExtensionsTest::testFormsAcrossIncludes` and the
  `testGap…` tests, group `sibling-output`) run on CI in a job no status check requires; they belong to the shared
  benchmark application as the cross-package test, leaving here the seam's behaviour.
- Bleeding edge's witnessed `mixed` (`checkMixedWitnessTypes`, level 5) reads the same scope as the package's type
  findings, so a user may see PHPStan's `argument.type` where a forwarded variable is `mixed` on some sites; the rule
  fixtures run without bleeding edge, to be compared when it becomes the default (`Integration\TrialTest` and
  `Integration\MarkerLeakTest` report the same on PHPStan 2.4.0).

## Blocked on upstream

The requests are in [phpstan-upstream.md](phpstan-upstream.md).

- **A catch an always-throwing include does not reach**: `try { require 'throws.php'; } catch (LogicException $e) {}`
  with the file throwing a `RuntimeException` should skip the catch. The summaries carry the ends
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
- **A closed top level**: PHPStan's `projectType: closed` is no closed top level; the per-file "closed top level" of
  [phpstan-upstream.md](phpstan-upstream.md#a-maybe-defined-variable-at-the-top-level-reads-as-mixed) is still to be
  proposed upstream.

## Deferred

- **`variableDefinedByInclude` reduced to explicit in/out variables**
  ([design.md](design.md#what-an-included-file-gives-its-includers)), to stop reporting common patterns such as a
  counter continued by a later include. Nothing built. The rule (`IncludeDefinedVariableRule`): at an include of a file
  declaring no output, a variable the include defines is reported when the includer reads it afterwards or a later
  include of the same body may read it before writing it (`IncludeReach::readsFirst()`); neither file's header is
  consulted (a file declaring an output exempts what its header declares and reports the rest as
  `undeclaredIncludeOutput`).
  - **The change.** Hidden coupling is reported only for a variable neither file declares: the defining file's
    `@orisai-spaghetti-var-out`, or the reading file's `@var`/`@orisai-spaghetti-var-optional` (for a later include, the
    target reading it first). A declared variable is a contract checked by the header rules instead
    (`includedVariableType`/`includedVariableUndefined` at the reader's site, `headerOutput*` at the definer's end).
    Variant A stops there: an undeclared counter stays reported until one of the two files declares it. Variant B, which
    silences the common patterns without an edit: a later include's first mention counts as a read only for a variable
    its header declares, so an undeclared continuation is never reported.
  - **The patterns it silences**: a counter or accumulator continued by a later include (`$i++`, `$i += 1`, `$count =
    $count + 1` as in `Rule\Fixtures\FirstMention/count.php`, `$total += $x`, `$html .= …`). For example one include
    fills a JavaScript array with `$i = 0;` and `$i++` in a loop, a later include does `$i++` with no write before it;
    under A it stays reported until the later file declares `@var int $i` (or initialises `$i`), under B it is silent
    as it stands.
  - **What would be lost**: under B, every later-include coupling in files without headers, which is most legacy code:
    a counter starting at what an unrelated loop left and an accumulator silently carrying an earlier page part's total
    are the bugs the rule exists for, and the rule would answer differently for `include 'a.php'; $i++;` (kept) and a
    later `b.php` doing `$i++` (silent). Under A nothing is lost in detection, but a declared input does not say where
    the value should come from (the leftover counter satisfies `@var int $i` too). Either way `$count = $count + 1`
    and `$count++` stay one notion (both read first).
  - **To build**: the headers of both ends are in the summaries (`SummaryStore::contractOf()`); A is a condition in
    `IncludeDefinedVariableRule` plus `readsFirst()` per target with the target's declared inputs; B moves the header
    test into `IncludeReach` (a declared-inputs set per file), changing the include-reach digest. Pins: `FirstMention`
    with a header on `count.php`, and an undeclared counter kept or dropped per variant.
- **Narrowing to the types really passed**: narrow accepted types to the ones the code really works with and remove
  dead code for types that never arrive. That needs rules of its own (a header type wider than every site's type, a
  branch for a type no site passes), and the same logic applies to Latte templates, functions and methods; the
  summaries' entries (the union of the sites' types) are what such rules would compare against.
- **Only the listed files are entry scripts** (`orisai.spaghetti.entryScripts` exists and is additive,
  [design.md](design.md#include-model)): a switch making every file nobody includes and nobody lists include-only with
  no entry, not built until needed.
