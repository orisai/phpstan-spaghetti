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
| W-certain | the certain region, `SourceFacts::certainRegion()` (top-level statements before the first that may return), plus `ByReferencePromise::promised()` for by-reference arguments, closed over the region's includes (`SummaryBuilder::writtenByFiles()`): the certain tier of the closed-outputs check | unchanged until step 4 (stopping points) |
| W-reach | `Typing\OutputWriters::mark()`/`writes()`: which top-level writes of a declared output reach a point, by markers (**undocumented before**) | unchanged; the rewrite onto the core's `ControlFlow` is planned below (step 3) |
| IDX | `Rule\IncludeDefinedVariableRule::indexOf()`/`readsAfter()`: reads and assignments by byte offset, every function-like its own body (**undocumented before**) | unchanged until step 3 (reaching writes, `changedBetween()`) |
| R-names | the names a file mentions (what flows into it; `null` = everything) | **a selection**: `Selection::readAsPerFileFacts()` (was `Summary\ReadVariablesVisitor::$names`) |
| R-values | the value-read set (`headerVariableUnused`, the include resolver) | **a selection**: `readAsPerFileFacts()` (was `ReadVariablesVisitor::$values`) |
| R-req | item 1's requirements, `SummaryBuilder::requireRead()`: PHPStan's node callback on `Variable`, minus PHPStan's own guards (`Scope::isInExpressionAssign()`, `isUndefinedExpressionAllowed()`) | unchanged until step 4 (the scope tier) |
| First | whether a name's first top-level mention is not a write target (`IncludeReach::readsFirst()`, `variableDefinedByInclude`) | **a selection**: part of `writtenAsPerFileFacts()` (was `WrittenVariablesVisitor::readFirst()`) |
| Assigned | the names a statement assigns, binds or updates, for the header's placement (`Typing\SeedVisitor::assignedNames()`; **undocumented before**) | **a selection**: `Selection::assignedAsHeaderPlacement()` (was a `NodeFinder` over the target) |

The undocumented mechanisms the core's study found are W-lines, W-reach, IDX, Assigned, `IncludeReach::readsFirst()`'s
closure of First over the includes (order-free, A15) and `ByReferencePromise` inside W-certain; they are listed above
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
| a qualified `Foo\extract()`, `Foo\compact('a')` (quirk, kept until 3b) | located by any effect at the call (a by-reference argument's may-write, a store), then judged by the last name segment as before |
| destructuring targets | located by the effects with reason `list`, a rootless target (`[$o->m()->p] = $x`) by its `STORE`; the variables a target mentions are those of the statement's effects inside it and, of a closure, arrow function or anonymous class inside it (quirk, kept until 3b), every variable of the declared body's effects |
| an argument whose place is an array literal, `f([$a][0])` (quirk, kept until 3b) | the call's `STORE` (reason `byReference`) whose place's base is the literal; the variables inside it as for a target |
| the arrow functions at the top level | `declarations()`, the parameters of the arrow functions around passed down |

**What the core does not locate**, so the selections cannot give the old answer there (`SelectionEdgeCaseTest::
testTheSelectionsCannotYetAnswerWhatTheEffectsDoNotLocate` pins which sets differ; none occurs in the corpus or the
reference application):

- a call with no effect at it of a function the old sets judge by name: a qualified scope function without a variable
  argument (`Foo\extract();`, `Foo\parse_str('a');`, `Foo\compact('a');`, `Foo\extract(f($a));`: old "writes and
  reads everything" or "reads `a`", now nothing), and `call_user_func()` of a scope function the core models as doing
  nothing there (`call_user_func('compact');`, `call_user_func('assert', 1);`, `call_user_func_array('compact', []);`:
  old "reads everything", now nothing). The old answers are wrong (A16; the 3b worklist), so this moves them early to
  what PHP does. What the core would need to locate them: a point (a never-tier look-alike, as for a first-class
  `extract(...)`) at every call whose name's last segment is a scope function or `call_user_func(_array)`;
- a doc tag on a node the core's pass does not walk itself: a call argument (`f(/** @var int $a */ $x)`), a match arm, an
  arrow function's parameter, an array item (`[/** @var int $d */ 1]`); PHP-Parser hands the comment to that node only,
  and `annotations()` annotates the nodes `walk()` enters. Old: R-names mentions the name, now not. The request: annotate
  those nodes too;
- a property hook's body (PHP 8.4, `public int $p { get { return $GLOBALS['h']; } }`): not a declaration of
  `declarations()`, so its `global`/`$GLOBALS` reads are not seen (old: R-values `h`). The request: list hooks as
  declarations (kind `method` or their own).

**Proof.** `Unit\Seam\Effects\SelectionDifferentialTest` runs the old visitors (kept in `tests/Unit/Seam/Effects/Legacy`
until step 3b) beside the selections over every PHP file of `tests`, `src` and the installed vendor directory: 4,371
files (9 more do not parse), 4,385 bodies, 36,046 top-level statements, 421,155 decisions on PHP 8.4; 4,132 files
(4,139 bodies, 34,517 statements, 402,292 decisions) with the PHP 7.4 profile's `vendor-php74` on PHP 7.4;
**0 differences**. `SelectionEdgeCaseTest` adds 78 constructs the corpus lacks (the leftover cases, `$GLOBALS` in every
place of a function, declarations nested in classes, anonymous classes and enums, closures, arrow functions and
anonymous classes inside targets and literal arguments, scope functions called by a literal name, in a namespace,
qualified with an argument, a repeated `compact()` name), and the 11 cases above. Not reproduced, both a compile error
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

## Step 3: the output writers onto the core's reaching writes (plan, 2026-11-30)

Not done yet: `Typing\OutputWriters` is unchanged. Today it puts a marker statement after each top-level write of a
declared output (`@var-out`), whose effect on the type of `Seed::writer('<name>')` is the write's position (0: the
value the file started with; a write that may happen, a by-reference argument, adds its position to those before);
PHPStan's own flow then unites the positions over the paths, and `HeaderOutputEndCollector` reads that type at each
stopping point (`OutputWriters::reaching()`). `HeaderOutputEndRule` blames the reaching writes whose assigned type
(PHPStan's `VariableAssignNode`s, `HeaderOutputAssignCollector`; an include's, `HeaderOutputIncludeCollector`) carries
what the declaration does not accept. The core's validation (its general-semantics.md, "Validated against the
consumers") found 57 statement-level differences between these markers and its syntax-tier reaching writes over this
package's fixtures.

**Pinned as they are today** (`Unit\Rule\HeaderOutputReachRuleTest`, fixtures `tests/Unit/Rule/Fixtures/ReachingWrites`),
one test per group the core calls wrong, each with the corrected finding in a comment:

| Test | Fixture | Today | After step 3 |
|---|---|---|---|
| `testUnsetIsNotYetAReachingWriteSoTheWriteItEndedIsStillBlamed` | `$gone = 1.5; unset($gone); similar_text('a', 'b', $gone);` (lines 5–7) | "expects string, float given … written here" on lines 5 **and** 7 | line 7 only: the unset ends line 5's write |
| `testCoalesceAssignmentIsNotYetAPossibleWriteSoTheWriteItKeepsIsNotBlamed` | `$title = rand(0, 1) === 1 ? 1 : null; $title ??= 'none';` (lines 5–6) | "expects string, int\|string given at the end of the file." at line 6, no write named (the `??=` replaced line 5; its own assigned type is `'none'`) | "…, written here." on line 5, whose `1` the `??=` keeps |
| `testReferenceStaticAndGlobalBindingsAreNotYetReachingWritesSoNothingIsBlamed` | `$bound = 'ok'; $alias = &$bound; $alias = 1;`, `static $kept;`, `global $shared;` | `$bound`: "expects string, int given at the end of the file." at the end (line 13), no write named; `$kept`, `$shared`: no finding (mixed, accepted at this level) | the bind on line 8 is `$bound`'s reaching write (partial: bound by reference); named only once the binding statement has a typed write (below), the true culprit `$alias = 1` needs identity (the core's step 6); `static`/`global` likewise reach from their lines |
| `testAPropertyWriteOnAnUndefinedVariableIsNotYetAReachingWrite` | `$object->property = 'x';` on an undefined `$object` | "is not defined at the end of the file." | unchanged: definedness stays PHPStan's; only the reaching set changes (the write through defines the variable: stdClass below PHP 8, an `Error` from 8.0) |

**The rewrite** (step 3 for this package; byte-identical but for the list below, proven by a differential of the old
markers against the new queries over every fixture, as the core's validation ran it, kept as a test):

1. Becomes `ControlFlow` queries: `mark()`, `start()`, `marker()`, `entry()`, the walk (`writes()`, `visit()`,
   `visitMatch()`, `targets()`), `beforeThrows()` and the `ThrowAttribute`, the `Seed::Wrote` markers, their branch in
   `SeedStatementHandler` and the `Seed::writer()` type. `reaching($scope, $name, $at)` becomes
   `VariableEffects::of(<the file's top level>, <analysed PHP version>)->flow()->reachingWrites($stop, $name)` at the
   collector's stopping node (the `Seed::End` statement, a top-level `return`, a throw statement or expression: the
   core orders the writes inside a statement as `beforeThrows()` does, 0 differences on the 18 throws). A reaching
   write maps to the position the collectors record: a write, update, bind or may-write to its variable's start; the
   undefined entry (`ReachingWrite::isUndefined()`) to `OutputWriters::Entry`; an include's effect to the include's
   start. The effects of the top level are computed once per file from the statements `SeedVisitor` sees (kept with
   the file's `Seed::End` node, as `FileVariables` keeps them for the facts), for the analysed PHP version.
2. Stays PHPStan-scope-based (the owner's ruling: no narrowing of the package's own): whether a stopping point is
   reached at all (the collector runs only where PHPStan's flow arrives: never-returning calls, dead branches), the
   output's definedness and type there (`getDefinedVariables()`, `getType()`), the assigned types of the writes
   (`VariableAssignNode`), what an include leaves (`SeedEffects::includeWrites()`), the scope markers (`Seed::Enter`,
   `Seed::Leave`, …). The syntax tier sees paths PHPStan knows dead (`if (false)`, after a `never` call): such a write
   can only be blamed when PHPStan also typed it (a `VariableAssignNode`) and its type carries the wrong part; the
   differential is to show whether any fixture has one.
3. Include markers: the core makes an include a may-write of every variable (it adds). Per output name the include's
   own answer (`includeWrites()`: certain, type, targets) decides: not written by any target → the include is dropped
   from the reaching set (exact: a may-write only adds); possibly written, or an include the package cannot follow →
   kept, adding (today's `[name, position, false]`); written by every target on every path → it replaces (today's
   `[name, position, true]`), which the core's API cannot express yet. **Request to the core**: `reachingWrites($at,
   $name, bool $throughs = false, array $replacing = [])` (the effects the consumer knows to write the variable on
   every path), or a public "is there a path from A to B avoiding C" query; plus the `$throughs` flag on
   `reachingWrites()` (today only `changedBetween()` has it), for the ruling below.
4. A write through an offset (`$a[] = …`, `$a['k'] = …`): today the write that gives the variable its type (it
   replaces). Coordinator's default, pending the owner: the core keeps "a modification", attribution opts in with
   `$throughs`, so this answer does not change.

**The answers step 3 changes** (the 3b list of this package, each to be reviewed by the owner on its example):

| Group (core's count) | Example | Today | After |
|---|---|---|---|
| `unset()` ignored (12) | `ReachingWrites/unset.php` | lines 5 and 7 blamed | line 7 |
| `??=` an overwrite (2) | `ReachingWrites/coalesce.php` | no write named | line 5 named |
| `global`, `static`, `$b = &$t` of `$t` ignored (7) | `ReachingWrites/bindings.php` | no write named / no finding | the binding is the reaching write; named once the binding statement records a typed write (the variable's type after the statement, a collector of its own) |
| `$o->p = …` on an undefined `$o` (1) | `ReachingWrites/property.php` | not defined | not defined (no visible change) |
| a `match`'s first arm condition always runs (1, old imprecise) | `ThrowWrites/writes.php` line 19, `($m = strpos(…)) === false => throw …` | the write before (`$m = 0`, line 11) still reaches the throw | only line 19's: no visible change there (`0` does not carry `false`) |
| include may write anything (19) | `UnresolvedReach/page.php` and the include fixtures | include markers | the mapping in 3: no change |
| a by-reference argument into a place, `dumpType($form['email'])` (11) | `preg_match($p, $s, $_GET['m'])` | nothing | possibly written through, adding: visible only where PHPStan types the write-back of the root; none in the fixtures |
| `$seen[] = $x` on a defined `$seen` (4, needs a ruling) | `$seen = []; $seen[] = $x;` | the append replaces: only it blamed | with `$throughs`: unchanged; without: both lines blamed |

## Per construct (corrected 2026-11-30)

Rows marked **corrected** were wrong in the earlier version of this table (the core's study, section 1a, and the
selections' differential test).

| Construct | W-syn | W-typed | W-certain | R-names | R-values | R-req | First |
|---|---|---|---|---|---|---|---|
| `$a = …` | write | write (the assigned type) | certain (statement) | mention | not a read of `$a` | not a read (assign target) | target |
| `$a .= …`, `$a += …` (operator assignment) | write (`AssignOp`) | write | certain (statement) | mention | read | read (PHPStan reads the left side) | read |
| `$a ??= …` | write (`AssignOp`) | write | certain (statement) | mention | read | guarded (not a requirement) | read |
| `$a['k'] = …`, `$o->p = …` (through an offset or property) | write of `$a`/`$o` (the root variable) | write of the variable (PHPStan assigns the new array; a property write of an object is not a `VariableAssignNode`) | **never (corrected)**: the region keeps only variables and destructuring targets | mention | read (the root is not marked a target) | **not a read for `=` (corrected)**: PHPStan enters an expression assign | read |
| `[$a, $b] = …`, `list(…) = …` | write of each, **and of every variable the target mentions: `[$r[$i]] = …` writes `$r` and `$i` (corrected)** | write of each | certain (statement) | mention | not a read; `$r` and `$i` of `$r[$i]` read | not a read | target (`$r`, `$i`: read) |
| `foreach ($x as $k => $v)`, `as &$v` | write of `$k`, `$v` (by reference too) | write | possible (may not iterate) | mention | not a read | not a read | target |
| `catch (E $e)` | write | write | possible | mention | not a read | not a read | target |
| `static $a` | write | — | possible | mention | not a read | not a read | target |
| `global $a` | write | — | certain (statement) | mention | not a read at the top level; in a function a read of the top level's `$a` | — | target |
| `$a = &$b` | write of `$a` and `$b` | write of `$a` | certain for `$a` (statement) | mention both | `$a` not a read, `$b` a read | **`$b` not a read (corrected)** | `$a` target, `$b` read |
| `$a++`, `--$a` | write | write | not in the region (not an assignment statement) | mention | read | read | read |
| `unset($a)` | write (`unset`) | — | certain (statement) | mention | not a read | — | **read (corrected: not a target)** |
| by-reference argument `f($a)`, `$o->m($a)`, `C::m($a)`, `new C($a)`, `$closure($a)` | every argument of every call (`arguments`, by reference or not); **an argument whose place is an array literal, `f([$a][0])`, a write of `$a` (corrected)** | only where PHPStan writes back a resolved by-reference parameter (out type, declared type or `mixed`) | certain only passed directly in a statement-level call before any return and the callee promises it (out type, parameter-out extension, PHPStan's own model) | mention | read (passed) | read when PHPStan's rule reads it (a by-reference parameter that creates the variable is an assign target) | read |
| closure `use (&$x)` | write | — | never certain (possible) | mention | read | not a node at the top level the walk sees as a read | — (not a mention) |
| closure `use ($x)` | — | — | — | mention | read | **a requirement (corrected)**: PHPStan walks `use` in the outer scope | — (not a mention) |
| arrow function body | — | — | — | mention (its parameters too) | read, not its parameters | not collected (inside an anonymous function) | — |
| `compact('a')` | — | — | — | mention `a` | read `a` | — | — |
| `compact($x)`, `extract()`, `$$name`, `get_defined_vars()`, `parse_str($s)`, `eval`, `$GLOBALS[$k]` | `null` (anything) for `extract`, `parse_str` of one argument, `eval`, `$GLOBALS` by a non-literal key, **`$$name` only as a target or an argument (corrected: `echo $$name` writes nothing)** | — | — | all | all | `$$name` not collected (no string name) | — |
| `isset($a)`, `empty($a)`, `$a ?? …` | — | — | — | mention | read | guarded | read |
| `"…$a…"`, `"{$a}"` | — | — | — | mention | read | read | read |
| `@var int $a` in a doc comment at the top level | — | — | — | mention | — | — | — |
| include of a file that writes `$a` | write when the target writes it (closed over top-level includes); `null` for an unresolved include | the target's typed writes, closed over its top-level includes | certain when the include is in the region and every target certainly writes it (fixpoint) | the target's names (closed) | the target's values (closed) | the target's requirements, passed on (item 1) | the target's First, order-free over its targets (A15) |

First compares mentions in **source order (corrected)**, not in the order PHP evaluates: `$count = $count + 1` is a
write first (A14).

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

Each selection keeps its old answer; what PHP does is in the core's section 1a.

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
| `Foo\extract()`, `Foo\compact('a')` | everything (located calls only, see above) | — | everything (`a` for compact) | — | another function: no scope access |
| `call_user_func('assert', $x)`, `call_user_func('compact', 'a')` | — | — | everything | — | compiled as a direct call: `assert($x)` (no code: nothing), `compact('a')` reads `a` |
| `call_user_func('extract', $a)` on PHP ≥ 7.1 in a namespace (`call_user_func` unqualified) | `a` an argument only | — | everything | — | a dynamic call: a warning (7.1–7.4) or an `Error` (8.0+), no scope access; the core: never-tier |
| `assert('$x = 2')` analysed for PHP ≥ 8.0 | — | — | everything | — | a string is a value: nothing (the core: never-tier); below 8.0 reads and may write everything |
| `parse_str($s)` analysed for PHP ≥ 8.0 | everything | — | everything | — | `ArgumentCountError`: nothing |
| `compact('a', 'b', 'a')` | — | — | `a`, `b` in the old stack order (last literal first) | — | reads `a`, `b` (the core: in source order) |
| `@var int $a` in a doc comment | — | — | a mention (R-names) | — | nothing (PHPStan's type assertion) |
| a closure or arrow function inside a destructuring target | every variable it mentions is written | — | — | every variable it mentions | its own scope |
