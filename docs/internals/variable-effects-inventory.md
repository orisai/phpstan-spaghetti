Maintainer documentation; the user-facing guide is ../../README.md.

# Variable reads and writes as this package defines them today

For the owner's generalisation in the tracing core (2026-11-29: "To make reads and writes of variables consistent and
to track local shape references and modifications to them, this should be generalized in the tracing"); the core's
study and its migration plan are orisai/phpstan-trace `docs/internals/general-semantics.md` (sections 1a and 5).
The mechanisms, each at the top level of a file only (a function, method or class body is skipped unless stated):

| Id | Mechanism | Since step 2 of the migration (2026-11-30) |
|---|---|---|
| W-syn | the syntactic write set of the per-file facts (`names`, `unset`, `arguments`; may write = names + arguments, `null` = anything), closed over top-level includes (`SummaryBuilder::closeOverIncludes()`); used by the exit filter, the include resolver, the closed-outputs check (without call arguments: `FileSummary::$writes`) | **a selection**: `Seam\Effects\Selection::writtenAsPerFileFacts()` over the core's `VariableEffects` of the file's top level (was `Summary\WrittenVariablesVisitor`) |
| W-lines | the writes per top-level statement in order, each `[line, name, whether it replaces]`, an include `[line, null, …]` (`SourceFacts::writeLines()`, item 5's "written on line N"; **undocumented before**) | **a selection** for which variables and includes a statement writes (`writtenAsPerFileFacts()` of one statement, `FileVariables::writtenIn()`); whether it replaces stays the certain region's |
| W-typed | PHPStan's `VariableAssignNode`s seen by the walk (`SummaryBuilder::walk()`, `typedWrites`) and by `HeaderAssignmentCheck` (`headerVariableAssignType`, item 5's output writes) | unchanged (PHPStan's own definition) |
| W-certain | the certain region, `SourceFacts::certainRegion()` (top-level statements before the first that may return), plus the callee's promise for by-reference arguments, closed over the region's includes (`SummaryBuilder::writtenByFiles()`): the certain tier of the closed-outputs check | the promise is **the core's scope tier** since step 3 (`OutputFlows::promised()`, `FileFlow::promises()`; was `Summary\ByReferencePromise`); the region unchanged until step 4 (stopping points) |
| W-reach | which top-level writes of a declared output reach a stopping point (was `Typing\OutputWriters`, by markers; **undocumented before**) | **a consumer of the core** since step 3: `FileFlow::reaching()`, `ControlFlow::reachingWrites()` at the scope tier with the package's `Assumptions` (below) |
| IDX | `Rule\IncludeDefinedVariableRule::indexOf()`/`readsAfter()`: reads and assignments by byte offset, every function-like its own body (**undocumented before**) | unchanged until step 3 (reaching writes, `changedBetween()`) |
| R-names | the names a file mentions (what flows into it; `null` = everything) | **a selection**: `Selection::readAsPerFileFacts()` (was `Summary\ReadVariablesVisitor::$names`) |
| R-values | the value-read set (`headerVariableUnused`, the include resolver) | **a selection**: `readAsPerFileFacts()` (was `ReadVariablesVisitor::$values`) |
| R-req | item 1's requirements, `SummaryBuilder::requireRead()`: PHPStan's node callback on `Variable`, minus PHPStan's own guards (`Scope::isInExpressionAssign()`, `isUndefinedExpressionAllowed()`) | unchanged until step 4 (the scope tier) |
| First | whether a name's first top-level mention is not a write target (`IncludeReach::readsFirst()`, `variableDefinedByInclude`) | **a selection**: part of `writtenAsPerFileFacts()` (was `WrittenVariablesVisitor::readFirst()`) |
| Assigned | the names a statement assigns, binds or updates, for the header's placement (`Typing\SeedVisitor::assignedNames()`; **undocumented before**) | **a selection**: `Selection::assignedAsHeaderPlacement()` (was a `NodeFinder` over the target) |

The undocumented mechanisms the core's study found are W-lines, W-reach, IDX, Assigned, `IncludeReach::readsFirst()`'s
closure of First over the includes (order-free, A15) and the by-reference promise inside W-certain; they are listed above
or under their mechanism.

## Step 2: the selections

Each selection reproduces the visitor it replaced answer for answer, including the answers the worklist below calls
wrong; the corrections are step 3b's. They live in `Seam\` (the only namespace naming the core, `Architecture\SeamTest`):
`Seam\Effects\FileVariables::of($nodes, $phpVersionId)` asks `VariableEffects::of()` once for the file's top level (a
`{main}` function around the statements, as the core's own differential test does), with the analysed PHP version
(PHPStan's `PhpVersion`, which `SourceFacts` passes; not the running PHP), and sorts the core's doc tags
(`annotations()`) and declarations (`declarations()`) by the top-level statement they are in (`FilePart`); `written()`,
`writtenIn($stmt)` and `read()` are the selections. What a visitor met in source order (the order of the names in the
sets, the first mention) is taken from the effects' variables and points by their positions, an enclosing node first;
the sets are byte-identical arrays, order included.

### The leftover pass retired (2026-11-30)

Step 2 kept a traversal of each top-level statement (`Seam\Effects\Residue`) for six cases the effects could not answer;
the core answers them since `a2e177e` and the pass is deleted. No code of this package walks a body's syntax for
variable effects any more: the selections read the effects and, as before, the node an effect hands (an assignment's
target, a call's arguments, a `foreach`'s key and value) to tell the old constructs apart.

| Case | Answered by |
|---|---|
| `@var` tags at the top level | `VariableEffects::annotations()` of the top level and of its arrow functions, each by the statement it is in |
| `global $x`, `$GLOBALS['x']` in a function, method or closure | `declarations()`, every body's effects (`Declaration::effects()`, computed for `read()` only), the nested declarations of each: an effect on `$GLOBALS` reads the global its place's first step names with a literal string key (`VariableEffect::getPlace()`), unless it is the direct target of `=` (`$GLOBALS['x'] = …`), and every global otherwise (`$GLOBALS[$k]`, `$GLOBALS[1]`, `$GLOBALS->p`, `$GLOBALS` itself); `global $x` (`EXPOSED`, reason `global`) reads `x`, `global $$x` every global. An arrow function's capture of `$GLOBALS` is not counted (it is the body's own effect). |
| `assert('code')`, `call_user_func('extract', …)`, `call_user_func_array('compact', …)` | the call is located by the effects the core gives it at every version (reasons `assert` and `callUserFunc`, at the tier the PHP version gives, `never` included), then judged as the old read set did; the version does not change the old answer |
| a qualified `Foo\extract()`, `Foo\compact('a')` (quirk until 2026-11-30, corrected in 3b) | located by `VariableEffects::calls()` (since the core's `4677fc0` such a look-alike has no effect at all), judged by the whole resolved name since 3b: a user function, no access to the variables |
| destructuring targets | located by the effects with reason `list`, a rootless target (`[$o->m()->p] = $x`) by its `STORE`; the variables a target mentions are those of the statement's effects inside it and, of a closure, arrow function or anonymous class inside it (quirk, kept until 3b), every variable of the declared body's effects |
| an argument whose place is an array literal, `f([$a][0])` (quirk, kept until 3b) | the call's `STORE` (reason `byReference`) whose place's base is the literal; the variables inside it as for a target |
| the arrow functions at the top level | `declarations()`, the parameters of the arrow functions around passed down |

**Located since the core's `4677fc0`** (the 11 cases `SelectionEdgeCaseTest` pinned as differing are in its identical
set now, with property hooks added; the pinned-gap list is empty):

- a call with no effect at it of a function the old sets judge by name (`Foo\extract();`, `Foo\parse_str('a');`,
  `Foo\compact('a');`, `Foo\extract(f($a));`, `call_user_func('compact');`, `call_user_func('assert', 1);`,
  `call_user_func_array('compact', []);`): the selections locate every function call by `VariableEffects::calls()`
  (sorted by the statement it is in, `FilePart::$calls`; an arrow function's from its own body) and judge it by the
  last segment of its name as before. The old answers stay (A16, the 3b worklist): the core now gives such a look-alike
  no effect at all, so the quirk selections are what keeps them;
- a doc tag on a call argument, a match arm, an arrow function's parameter, an array item: `annotations()` lists a tag on
  every node the body evaluates;
- a property hook's body (PHP 8.4): `declarations()` lists hooks (`Declaration::PROPERTY_HOOK`, a promoted property's
  after its constructor), so `globalReads()` scans their `global` and `$GLOBALS` as a method's
  (`ReadVariablesSelectionTest::testPropertyHooksReadTheTopLevelByGlobalAndGlobals`, `SelectionEdgeCaseTest::
  testPropertyHooksAreReadAsTheVisitorsReadThem`, both parsed for PHP 8.4 since the PHP 7.4 host lexer does not take
  the syntax).

**Proof** (until step 3b, 2026-12-04, which deleted the visitors and the test). `Unit\Seam\Effects\SelectionDifferentialTest`
ran the old visitors (kept in `tests/Unit/Seam/Effects/Legacy`) beside the selections over every PHP file of `tests`, `src` and the installed vendor directory: 4,371
files (9 more do not parse), 4,385 bodies, 36,046 top-level statements, 421,155 decisions on PHP 8.4; 4,132 files
(4,139 bodies, 34,517 statements, 402,292 decisions) with the PHP 7.4 profile's `vendor-php74` on PHP 7.4;
**0 differences**. `SelectionEdgeCaseTest` adds 78 constructs the corpus lacks (the leftover cases, `$GLOBALS` in every
place of a function, declarations nested in classes, anonymous classes and enums, closures, arrow functions and
anonymous classes inside targets and literal arguments, scope functions called by a literal name, in a namespace,
qualified with an argument, a repeated `compact()` name) and the 11 cases above, which differed until the core's
`4677fc0`. Not reproduced, both a compile error
in PHP: `list($a, [$b])` and a variable in an arrow function's parameter default. The reference application's
standalone build (scratch `sp24/digest.php`, the build only, `phpVersion: 70400`): its 137 files' per-file facts
(md5 `cbc2ea4fe394a05e2251f87f43d8ee6f`) and its 126 summaries (`1eb24c344b71bd7401d65987c4ab363a`) are identical before
and after. The facts store's identity changes once (the parse salt hashes `src/`); the salt's `effects` part hashes
the core's whole `Facts/` directory, the flow (`ControlFlow`, `ReachingWrites`, `StoppingPoint`) included, and nothing
in it reads core code outside it but `Facts\Selection` (the core's own checks).

**Visits** (`SelectionComparison`: the old visitors with a counting visitor beside them; the new side the core's own
counter, `VariableEffectsBuilder::visits()`, which counts `walk()` calls and so fewer than the nodes: names, identifiers
and direct variable arguments are not walks). Over the corpus of 1,849,412 nodes: the old visitors 2,208,840 (1.19
passes), step 2 a full residue traversal (1.0 pass) plus the top level's effects (0.09 of the core's counter, 1.10 in
nodes), now the core's passes only: 1,025,401 counted visits (0.55), every node in exactly one body's pass (1.00 in
nodes: the top level's, an arrow function's, or a declared body's, the latter computed for `read()` only). Over the
530 files under `tests` (scripts and fixtures, 60,182 nodes): 1.61 → 1.31 (step 2) → 1.00 (0.68 counted). The
remaining cost is the declared bodies' passes the R-values of `global` and `$GLOBALS` need; they are kept on the nodes
for whoever asks next.

## Step 3: the output writers onto the core's reaching writes (done 2026-11-30)

`Typing\OutputWriters` is deleted: no marker statement (`Seed::Wrote`, the entry markers), no `Seed::writer()` type,
no throw writes computed at parse time. The writes that reach a stopping point are the core's:

- **Facts.** `SeedVisitor` attaches a `Seam\Effects\FileFlow` to the enter marker of every script: the top-level
  statements as seeded (the end marker left out since 2026-11-30's step 5 round: the end is the core's `END` stopping
  point; the marker stays in the tree only because PHPStan's scope there is the scope at the end), the declared outputs, the analysed
  PHP version; the core's `VariableEffects` of a `{main}` function around them are computed on first use.
- **Feeding.** `HeaderOutputEndCollector` (now on every node) registers the flow of the file being analysed where the
  header declares outputs (`Seam\Effects\OutputFlows`, per container, the last file only) and feeds the scope tier
  with each top-level call and its scope (`ScopeFeed::feed()`, the core's autowired `orisai.trace.scopeFeed` injected into `OutputFlows`; once per call): by-value
  arguments write nothing, a promised by-reference argument is a CERTAIN write, a call that never returns ends its path.
  Since the core's step 5 every node of the top level is fed (conditions at their expression nodes, loops, PHPStan's
  write-backs): dead ways are removed at the scope tier, by the project's `treatPhpDocTypesAsCertain`, which the
  core's `ScopeFeed` hands the facts it feeds (`ScopeFacts::flow()` follows it by default, 2026-12-04). Where the walk
  of the top level ends (the end marker, or the `UnreachableStatementNode` holding it), `ScopeFeed::completeFile()`
  completes the top level and the closures it declares.
- **Assumptions.** At each include's leave marker, per output: `SeedEffects::includeWrites()` certain → CERTAIN
  (replaces), possible or an include the package cannot follow → POSSIBLE (adds), not written → NEVER (the include is
  no write). At an include the package types as an explicit `never` (it never returns),
  `Assumptions::withCall($include, CallEffect::unknown()->terminating())`: the flow is asked with it, so the include
  ends its path (2026-12-04). Per query, a by-reference argument the scope tier answers as may-write POSSIBLE that PHPStan wrote back
  through a `readsArgument` parameter (`ArgumentScope::isWrittenBack()`, `getPassing()`: PHPStan's own model, `sort()`;
  not `end()`, `reset()`, `settype()`, which until 2026-11-30 were inferred as written back from "write POSSIBLE, read
  CERTAIN") is stated CERTAIN: the package's ruling, kept over the core's proposal (its open question 2). The set is
  pinned by `Unit\Seam\WriteBackTest`.
- **Query.** At a top-level `return`, a `throw` statement or expression: `reachingWrites($stop, $name, $assumptions,
  throughs: true)` (before the node, where PHPStan's scope the types are read from is); at the end marker
  `reachingWritesAtStop()` of the flow's `END` stopping point (no node of the body needed); each write mapped to the position the collectors record
  (a variable's start, an include's start, the argument variable of an assumed call; 0 for the undefined entry) and
  whether it binds (`BIND`, `EXPOSED`). The rule adds a reaching binding without a typed write as a write of type
  `mixed` ("…, bound here.").
- **What stays PHPStan's**: whether a stopping point is reached (the collector runs only where PHPStan's flow arrives),
  the output's definedness and type there, the assigned types (`VariableAssignNode`, an include's exit type), the
  catch filter.
- **Appends** (coordinator's default, reported to the owner, owner-confirmed 2026-12-04): `$seen = []; $seen[] = $x;` both reach; each is blamed
  only when its own assigned type carries the offending part.

**Differential** (before the deletion: both answers at every stopping point and output, `HeaderOutputEndCollector`
recording the old marker type and the new query side by side, scratch only; over every fixture directory with a
`@var-out` header analysed on its own, and the whole suite on PHP 8.4 and on the PHP 7.4 profile):
116 stopping point × output pairs (125 in the 8.4 suite, 95 in the 7.4 suite), **12 differences** (10 on 7.4: the
throw-expression fixture is 8.0+); user-visible differences: the three flipped pins only.

| Class | Count | Example | Old | New | Visible |
|---|---|---|---|---|---|
| `unset()` ends the write (old wrong) | 1 | `ReachingWrites/unset.php` | lines 5 and 7 blamed | line 7 | yes |
| `??=` a possible write (old wrong) | 1 | `ReachingWrites/coalesce.php` | no write named | line 5 named | yes |
| a binding is the reaching write (old wrong; wording) | 3 | `ReachingWrites/bindings.php`: `$alias = &$bound`, `static $kept`, `global $shared` | the write before reaches | the binding; `$bound` "…, bound here." on line 8 | `$bound` only (`mixed` accepted for the others) |
| a property write on an undefined variable (old wrong) | 1 | `ReachingWrites/property.php` | the entry | the write through | no (definedness is PHPStan's) |
| a `match`'s first arm condition always runs (old imprecise) | 2 | `ThrowWrites/writes.php` `$m` at the throw on line 24 and the end | `$m = 0` (line 11) reaches | only line 19's | no (`0` does not carry `false`) |
| a by-value argument is no write (tier) | 2 | `Reach/reach.php`: `echo strlen($passed);` | the argument added | nothing | no (no `VariableAssignNode`) |
| a loop PHPStan knows runs (tier: dead paths are step 5; exact since step 5, the loop's write only) | 2 | `Overwrites/loop.php`: `$total = 0; foreach ([1, 2] as …) { $total += … }` | the loop's write only | `$total = 0` too | no (`0` is an `int`) |

Not met in the fixtures: a by-reference argument into a place (`preg_match($p, $s, $_GET['m'])`), a promised
by-reference write replacing the write before (`preg_match()` after `$m = …`: PHPStan's type replaces too, so the old
added position never carried the offending part). The reference application's standalone build (scratch
`sp24/digest.php`, build only): its 126 summaries are identical before and after (`1eb24c344b71bd7401d65987c4ab363a`,
the W-certain promise now the scope tier's); its attribution runs only in its analysis, not run (one file of it declares
outputs).

**Store keys.** No store of the package keeps a scope-tier or assumption answer: the attribution is collector data in
PHPStan's result cache, invalidated by the value dependencies `includeWrites()` tracks (`headerKey` of every target:
its `writes`, `certainWrites` and `writeLines` are in `headerDigest()`, and the graph), which are exactly what the
assumptions are computed from; the walks' certain by-reference writes are answered by a fresh flow per walk from that
walk's own feeding, so they are a function of the walk's inputs (the parse salt hashes the core's `Facts/`, the scope
feed included). Pinned by `Integration\HeaderInvalidationTest::testEditingWhatAnIncludedFileWritesChangesTheIncludersAttribution`
(an included file's write turned from possible to certain moves the includer's finding to the include and back,
in workers and in the main process).

**Cost, counted** (scratch counters over the same fixture directories, one process each): marker statements inserted
for outputs: before 111 write markers + 72 entry markers in the 39 files with a `@var-out` header, per parse; now 0.
Visits: before 1,386 `OutputWriters::visit()` calls per parse of those files (plus a `NodeFinder` traversal of every
statement for its throws); now one core pass per analysed output file, computed on first use (31 passes, 1,040
counted visits), and one per summary walk that asks a promise (4 passes, 298 visits). Reflection look-ups per
by-reference argument: the summary walks asked 30 promises, before 30 callee look-ups, now 30 (one feed per call, kept
for the call's other arguments); the analysis feeds every top-level call of a file with outputs (86 calls), which the
markers did not resolve at all.

**What stays package-specific**: the include assumptions (from the summaries), the by-reference ruling above, the
type-carrying filter and the wording (`HeaderOutputEndRule`), the include places with their lines and through-chains
(`HeaderOutputIncludeCollector`, `FileSummary::$writeLines`), the unresolved-include tip, the catch filter.

## Per construct (corrected 2026-11-30)

Rows marked **corrected** were wrong in the earlier version of this table (the core's study, section 1a, and the
selections' differential test).

| Construct | W-syn | W-typed | W-certain | R-names | R-values | R-req | First |
|---|---|---|---|---|---|---|---|
| `$a = …` | write | write (the assigned type) | certain (statement) | mention | not a read of `$a` | not a read (assign target) | target |
| `$a .= …`, `$a += …` (operator assignment) | write (`AssignOp`) | write | certain (statement) | mention | read | read (PHPStan reads the left side) | read |
| `$a ??= …` | write (`AssignOp`) | write | certain (statement) | mention | read | guarded (not a requirement) | read |
| `$a['k'] = …`, `$o->p = …` (through an offset or property) | write of `$a`/`$o` (the root variable) | write of the variable (PHPStan assigns the new array; a property write of an object is not a `VariableAssignNode`) | **never (corrected)**: the region keeps only variables and destructuring targets | mention | read (the root is not marked a target) | **not a read for `=` (corrected)**: PHPStan enters an expression assign | read |
| `[$a, $b] = …`, `list(…) = …` | write of each and of the root of an offset in it: `[$r[$i]] = …` writes `$r`, reads `$i` (since 3b; before, every variable the target mentions) | write of each | certain (statement) | mention | not a read; `$r` and `$i` of `$r[$i]` read | not a read | target (`$r`, `$i`: read) |
| `foreach ($x as $k => $v)`, `as &$v` | write of `$k`, `$v` (by reference too) | write | possible (may not iterate) | mention | not a read | not a read | target |
| `catch (E $e)` | write | write | possible | mention | not a read | not a read | target |
| `static $a` | write | — | possible | mention | not a read | not a read | target |
| `global $a` | write | — | certain (statement) | mention | not a read at the top level; in a function a read of the top level's `$a` | — | target |
| `$a = &$b` | write of `$a` and `$b` | write of `$a` | certain for `$a` (statement) | mention both | `$a` not a read, `$b` a read | **`$b` not a read (corrected)** | `$a` target, `$b` read |
| `$a++`, `--$a` | write | write | not in the region (not an assignment statement) | mention | read | read | read |
| `unset($a)` | write (`unset`) | — | certain (statement) | mention | not a read | — | not a read (since 3b; before, a read) |
| by-reference argument `f($a)`, `$o->m($a)`, `C::m($a)`, `new C($a)`, `$closure($a)` | every argument of every call (`arguments`, by reference or not); an array literal, `f([$a][0])`, is a temporary: no write (since 3b; before, a write of `$a`) | only where PHPStan writes back a resolved by-reference parameter (out type, declared type or `mixed`) | certain only passed directly in a statement-level call before any return and the callee promises it (out type, parameter-out extension, PHPStan's own model) | mention | read (passed) | read when PHPStan's rule reads it (a by-reference parameter that creates the variable is an assign target) | read |
| closure `use (&$x)` | write | — | never certain (possible) | mention | read | not a node at the top level the walk sees as a read | — (not a mention) |
| closure `use ($x)` | — | — | — | mention | read | **a requirement (corrected)**: PHPStan walks `use` in the outer scope | — (not a mention) |
| arrow function body | — | — | — | mention (its parameters too) | read, not its parameters | not collected (inside an anonymous function) | — |
| `compact('a')` | — | — | — | mention `a` | read `a` | — | — |
| `compact($x)`, `extract()`, `$$name`, `get_defined_vars()`, `parse_str($s)`, `eval`, `$GLOBALS[$k]` | `null` (anything) for `extract`, `parse_str` of one argument, `eval`, `$GLOBALS` by a non-literal key, **`$$name` only as a target or an argument (corrected: `echo $$name` writes nothing)** | — | — | all | all | `$$name` not collected (no string name) | — |
| `isset($a)`, `empty($a)`, `$a ?? …` | — | — | — | mention | read | guarded | read |
| `"…$a…"`, `"{$a}"` | — | — | — | mention | read | read | read |
| `@var int $a` in a doc comment at the top level | — | — | — | mention | — | — | — |
| include of a file that writes `$a` | write when the target writes it (closed over top-level includes); `null` for an unresolved include | the target's typed writes, closed over its top-level includes | certain when the include is in the region and every target certainly writes it (fixpoint) | the target's names (closed) | the target's values (closed) | the target's requirements, passed on (item 1) | the target's First, order-free over its targets (A15) |

First compares mentions in the order PHP evaluates the statement since 3b (before, in source order): `$count = $count
+ 1` reads first (A14).

Where they disagree today:
- Call arguments: W-syn counts every argument of every call (any may be by reference), W-typed only the by-reference
  ones PHPStan resolves and writes back, W-certain only those whose callee promises the write.
- Offset and property writes: W-syn counts `$a['k'] = …` as a write of `$a`; W-certain never does; R-values counts it
  as a read of `$a`, R-req not (PHPStan's expression assign); a property write of an object variable is a W-syn write
  but not a W-typed one.
- `static`, `global`, `unset()`: W-syn writes, no W-typed node (PHPStan does not emit `VariableAssignNode` for them).
- Closure `use (&$x)`: a W-syn write and an R-values read; no W-typed write; never certain.
- Guarded reads: R-names and R-values count `isset($a)` as a read (the value must flow); R-req does not (PHPStan's
  guards), First counts it as a read-first mention.
- `$a++`: W-syn write, but outside the certain region (which knows statement assignments, `unset()`, `global` and
  statement-level calls only).
- Item 5 adds no notion: it uses W-typed (`VariableAssignNode`).

## The disagreement worklist for step 3b

Each selection keeps its old answer unless marked corrected; what PHP does is in the core's section 1a.

**Corrected** (2026-11-30, the owner's "the core models what PHP does"): a qualified `Foo\extract()`,
`Foo\compact()`, `Foo\parse_str()` is a user function (`Selection::isWritingCall()`, `callReads()` judge the whole
resolved name: `extract`, `\extract` and an unqualified call in a namespace, PHP's runtime fallback, stay scope
functions). User-visible: a header variable such a file only names in `Foo\compact('compacted')` or hides behind
`Bar\extract([])` is reported by `headerVariableUnused` (`HeaderReads/qualified.php`); the file's write set no longer
says "anything" (so the closed-outputs check and the include resolver see its real writes; `variableDefinedByInclude`
and the requirements read the same sets). The 7 qualified cases of `SelectionEdgeCaseTest` moved to
`testTheSelectionsCorrectWhatTheVisitorsAnsweredWrong` (they differ from the visitors); the differential corpus has no
such call but the new fixture, which it skips (`SelectionComparison::Corrected`): 0 differences over the rest. The
reference application's summaries are unchanged (`1eb24c344b71bd7401d65987c4ab363a`). Not corrected this round (the
legacy visitors and the differential test stay for them): `call_user_func('extract', …)` per analysed PHP version,
`compact('a', 'b', 'a')`'s order, and the rows above.

**Corrected** (2026-11-30): `parse_str()`/`mb_parse_str()` of one argument and `assert()` of code reach the variables
by name only where the core's name-less effect at the call is not NEVER (`Selection::reachesTheScope()`): below PHP
8.0 (or with no version) as before, from 8.0 nothing (an `ArgumentCountError`; a string is a value); `parse_str()` of
no argument and `parse_str(...)` (a first-class callable, it calls nothing) reach nothing at any version. User-visible
on a project analysed for PHP 8.0 or later: a file whose only scope access was `parse_str($query)` reads `$query` only,
so another header variable it never reads is reported by `headerVariableUnused` (`HeaderReads/parsed.php`, the
expectation by `PHP_VERSION_ID`, PHPStan's default `phpVersion`), and its write set is its arguments (the
closed-outputs check and the include resolver see it). Pinned per version by `ReadVariablesSelectionTest::
testTheScopeFunctionsOfAnAnalysedPhpVersionReadAsPhpDoes` and `WrittenVariablesSelectionTest::
testParseStrOfOneArgumentWritesEveryVariableOnlyBelowPhp8`; the two arity cases moved to the corrected set of
`SelectionEdgeCaseTest`. The differential corpus is parsed without a version: unchanged, 0 differences. The reference
application is analysed for PHP 7.4: its summaries are unchanged.

The worklist as it was before step 3b (the old answers; what PHP does in the last column):

| Construct | `writtenAsPerFileFacts` (W-syn) | First | `readAsPerFileFacts` (R-values) | `assignedAsHeaderPlacement` | PHP |
|---|---|---|---|---|---|
| `$count = $count + 1` (A14) | write | write first (source order) | read | `count` | read first: the right side runs first |
| `[$rows[$i]] = $x` (A18) | writes `$rows` and `$i` | both read | both read | `rows`, `i` | `$i` read, `$rows` modified |
| `$a[$i] = 1` | writes `$a` | `$a` read | `$a` read | `a`, `i` | `$a` modified (created if undefined), `$i` read |
| `$o->p = 1` | writes `$o` | `$o` read | `$o` read | `o` | the object modified, `$o` unchanged |
| `f($a)` with a by-value parameter | may write `$a` (any call) | read | read | — | read only |
| `f([$a][0])` | writes `$a` (not even "may") | read | read | — | read only: a temporary is passed |
| `unset($a)` | write | read first | not a read | — | unset, no read |
| `$a = &$b` | writes `$b` | `$b` read | `$b` read | `a` | bind: `$b` created if undefined, not read |
| `function () use (&$b) {}` | writes `$b` | no mention | `$b` read | — | bind for the closure's lifetime, not read |
| `isset($a)`, `$a ?? 1` | — | read | read | — | guarded read: no value needed |
| `call_user_func('extract', $row)` (A16) | may write `$row` only | — | everything | — | writes anything |
| `Foo\extract()`, `Foo\compact('a')` (**corrected 2026-11-30**: as PHP) | was everything (located by `calls()`); now its arguments only | — | was everything (`a` for compact); now its arguments | — | another function: no scope access |
| `call_user_func('assert', $x)`, `call_user_func('compact', 'a')` | — | — | everything | — | compiled as a direct call: `assert($x)` (no code: nothing), `compact('a')` reads `a` |
| `call_user_func('extract', $a)` on PHP ≥ 7.1 in a namespace (`call_user_func` unqualified) | `a` an argument only | — | everything | — | a dynamic call: a warning (7.1–7.4) or an `Error` (8.0+), no scope access; the core: never-tier |
| `assert('$x = 2')` analysed for PHP ≥ 8.0 (**corrected 2026-11-30**) | — | — | was everything; now nothing | — | a string is a value: nothing (the core: never-tier); below 8.0 reads and may write everything |
| `parse_str($s)` analysed for PHP ≥ 8.0 (**corrected 2026-11-30**) | was everything; now `s` (an argument) | — | was everything; now `s` | — | `ArgumentCountError`: nothing |
| `compact('a', 'b', 'a')` | — | — | `a`, `b` in the old stack order (last literal first) | — | reads `a`, `b` (the core: in source order) |
| `@var int $a` in a doc comment | — | — | a mention (R-names) | — | nothing (PHPStan's type assertion) |
| a closure or arrow function inside a destructuring target | every variable it mentions is written | — | — | every variable it mentions | its own scope |

## Step 3b: the corrections (done 2026-12-04)

The owner confirmed the worklist and the recommendations on 2026-12-04 ("I generally agree with everything including
your recommendations"). Each correction is one commit; the selections now give the core's answer, the visitors, the
differential test (`SelectionDifferentialTest`, `SelectionComparison`, `ComparisonResult`), the 78 edge cases pinned
against the visitors (`SelectionEdgeCaseTest`) and the quirk selections (`compactedNames()`'s stack order,
`callsScopeFunction()`, `literalArgumentOps()`, `variablesIn()`/`bodyVariables()` of targets) are deleted.

**Counted** against the old visitors (the differential harness, kept in scratch after its deletion, over the corpus of
the PHP 8.4 suite: 4,417 files of `tests`, `src` and `vendor`, 36,500 top-level statements, 426,687 decisions, parsed
without a PHP version as the test did): each row's changed answers, a difference being one file × facet (the whole
file's write set, read set, one statement's write set or one statement's assigned names) whose answer changed, order
ignored unless said. The reference application's standalone build (scratch `spaghetti/ref/digest.php`: its `content/`
and `template/` with `phpVersion: 70400`, the core's and the package's configuration only, `scanDirectories` its
`app/`) gives 122 summaries, md5 `b85b78128e93350e681bb3b31c9b2015`, identical before and after every commit; its
include reach (`IncludeReach::toArray()`, which holds `readsFirst()`), md5 `6fd6c93d955cb7ef5e0b5d642d3a99b8`, changes
once (the `unset()` row) to `94d08d7e052807bbb5260ad556a4d8a4`. Its per-file facts and the analysis itself (the header
placement, the findings) are not measured: the build is the only part run there.

| Row | Corrected truth | User-visible (fixture) | Corpus | Reference application |
|---|---|---|---|---|
| `compact('a', 'b', 'a')` | names in source order, as the core gives them (`compact('b', ['a', ['c']], 'd', 'b')` reads `b`, `a`, `c`, `d`) | none: only the order of the read set | 0 (no multi-name `compact()` at a top level) | unchanged |
| `call_user_func('extract', …)`, `call_user_func_array(…)` of a literal scope-function name | the core's table: compiled as a direct call where PHP does (an unqualified call outside a namespace or a fully qualified one, a name without a leading `\`): `compact` reads its names, `assert` of no code nothing, `extract` writes and reads everything; otherwise a dynamic call, which reaches the variables only below PHP 7.1 | `HeaderReads/called.php` (`call_user_func('compact', 'named')`: `$other` is `headerVariableUnused`), `HeaderReads/dynamic.php` (`call_user_func('\extract', $row)`: `$missing` is reported); before, both read everything | 1 file (`Typing/Fixtures/ReadSet/call_user_func.php`: reads `unrelated`, not everything) | unchanged |
| `f([$a][0])` | the literal is a temporary: `$a` read, not written | `TargetWrites/reads.php` (`count([$rows][0])`: `$rows` no longer "may be overwritten") | 0 | unchanged |
| `[$rows[$i]] = $x`, a closure, arrow function or anonymous class in a destructuring target | the target writes `$rows`; `$i` and what the closure mentions are read (or the closure's own) | `TargetWrites/reads.php` (`[$list[$i]]`, `[$list[(fn () => $key)()]]`: only `$list` is reported, not `$i`, `$key`) | 0 | unchanged |
| `$a[$i] = 1` (assigned names), `$$a = 1`, `$a::$b = 1`, `$GLOBALS[$k] = 1`, `$o->m()->p = 1` | the assignment assigns what its target writes (`a`; nothing for the rest) | `HeaderOnOffset` (a first statement `/** @var int $b */ $a[$b] = 1;`: the doc is the header, so the site passing a string gets `includedVariableType`; before, it stayed on the statement as PHPStan's inline `@var`, "PHPDoc tag @var with type int is not subtype of type 'x'.") | 1 (`vendor/nette/neon/examples/editing/removing.php`: `$doc->findItem(…)->nullable = true` assigns no `doc`) | unchanged (the build does not hold the placement) |
| `unset($a)` as the first mention | no read | `FirstMention` (`clean.php`'s `unset($tmp)`: `$tmp` is no longer `variableDefinedByInclude` at `define.php`'s include) | 31 differences in 14 files, all fixtures | include reach changed: 8 files no longer read first what they first unset (`content/form_edit.php`, `form_edit_javascript.php`, `form_list.php`, `form_update.php`: `$subtraction_array`; `export_reporting_question.php`: `$filter_array`, `$total_form_count_filtered_array`; `export_overview_payments.php`: `$array`; `reporting_update.php`: `$category_array`; `user_info_show.php`: `$temp_array`) |
| `$count = $count + 1` (A14) | the first mention in the order PHP evaluates the statement (the core's effects: the right side before the target): read first | `FirstMention` (`count.php`: `$count` is now `variableDefinedByInclude` at `define.php`'s include) | 33 differences in 18 files (2 in `vendor`: `phpunit/php-code-coverage`'s and `sebastian/resource-operations`' build scripts), and 125 more where only the order of the first mentions changed | unchanged |

**Kept, the core agrees or the set means something else:**

- `$o->p = 1` writes `$o` (W-syn): the core's `WRITE_THROUGH` of `$o` (below PHP 8.0 an empty `$o` even becomes an
  object).
- `f($a)` with a by-value parameter may write `$a` (W-syn): at the syntax tier the callee is not resolved; the core's
  effect is the same `MAY_WRITE` (POSSIBLE). The analysis' attribution (the scope tier) already knows it is no write.
- `$a = &$b` and `function () use (&$b) {}` read `$b` (R-values, First): the core binds (`BIND`, `EXPOSED`), but what is
  read through the alias later is `$b`'s value; dropping the read would report a header variable read only through an
  alias as `headerVariableUnused`. Until identity (the core's step 6) names the reads through an alias.
- `isset($a)`, `$a ?? 1` read `$a` (R-values, First): the core's `GUARDED_READ`; the value must still reach the file
  (the set is "what must flow in"), unlike the requirements, which skip guarded reads as PHPStan does.
- `@var int $a` mentions `$a` (R-names): the includer's type flows in so that PHPStan checks the tag; it is no value
  read (R-values), as before.

