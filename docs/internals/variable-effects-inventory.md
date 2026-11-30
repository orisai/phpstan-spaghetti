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
| W-reach | `Typing\OutputWriters::mark()`/`writes()`: which top-level writes of a declared output reach a point, by markers (**undocumented before**) | unchanged until step 3 (reaching writes) |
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
`Seam\Effects\FileVariables::of($nodes)` asks `VariableEffects::of()` once for the file's top level (a `{main}`
function around the statements, as the core's own differential test does) and reads the residue (below) of each
top-level statement once; `written()`, `writtenIn($stmt)` and `read()` are the selections. What a visitor met in source
order (the order of the names in the sets, the first mention) is taken from the effects' variables and points by their
positions, an enclosing node first; the sets are byte-identical arrays, order included.

**The residue** (`Seam\Effects\Residue`, one traversal of each top-level statement): what the core's effects do not
say, kept as the old code for exactly those cases. Each is a request to the core (the report of 2026-11-30):

| Case | Why the effects cannot answer it | Old answer kept |
|---|---|---|
| `@var` tags in doc comments at the top level | no effect for a PHPDoc mention | R-names: the tag's name |
| `global $x` and `$GLOBALS['x']` in a function, method or closure declared in the file | the effects do not enumerate a body's declarations (functions, class methods); a read's effect has no place, so the key of `$GLOBALS['x']` is unknown | R-values: `x`; all for another key |
| `assert('code')`, `call_user_func('extract', …)`, `call_user_func_array('compact', …)` | no scope access for them | R: everything |
| a qualified call `Foo\extract()`, `Foo\compact('a')` | the core matches the function's full name (right), the visitors its last segment | W-syn and R as for the unqualified name |
| destructuring targets (`[...] = `, `foreach (… as [...])`) | a target whose items hold no variable root (`[$o->m()->p] = $x`) has no effect naming it; a closure in a target is a body of its own | located only; the variables inside come from the effects (with a closure inside: every variable the target mentions, as before) |
| an argument whose place is an array literal (`f([$a][0])`) | not a place, no effect at the call | W-syn: `a` a target |
| the arrow functions at the top level and the parameters of those around them | `VariableEffects::closures()` computes every closure's body; the residue locates the arrow functions, whose effects the core already computed | — |

Where the effects do answer, the selection reads the point a fact happens at (an assignment's target, an `unset()`'s
operands, a call's arguments, an array item, a `foreach`'s key and value) to find the place of a write through
(`$GLOBALS['x'] = 1` writes `$x` at the top level) and the call a scope function's arity is decided on; that is reading
the node the core hands, not walking a body.

**Proof.** `Unit\Seam\Effects\SelectionDifferentialTest` runs the old visitors (kept in `tests/Unit/Seam/Effects/Legacy`
until step 3b) beside the selections over every PHP file of `tests`, `src` and the installed vendor directory: 4,342
files (9 more do not parse), 4,356 bodies (each file's top level and its 14 arrow functions), 35,770 top-level
statements, 417,945 decisions (each name of each compared set, each flag: the file's W-syn with First, its R-names and
R-values, each statement's W-syn and Assigned) on PHP 8.4; 4,103 files and 399,082 decisions with the PHP 7.4
profile's `vendor-php74`; **0 differences**. `SelectionEdgeCaseTest` adds 64 constructs the corpus lacks (the
residue's cases, `$GLOBALS` in every place, destructuring with offsets, keys, references, closures and arrow functions
inside, qualified and first-class scope functions, chained calls, namespaces with doc tags). Not reproduced, both a
compile error in PHP: `list($a, [$b])` (mixed list syntaxes: PHP-Parser makes the inner one an array, which the core
reads) and a variable in an arrow function's parameter default (the core does not walk defaults). The reference
application's standalone build (scratch `sp23/digest.php`, the build only): the per-file facts of its 137 files and
its 126 summaries are identical before and after (md5 of the summaries `1eb24c344b71bd7401d65987c4ab363a`). The facts
store's identity changes once: the parse salt hashes `src/`, and now also the core's `Facts/` code the selections
read (`SummarySalt::parse()`, `effects`), so a core update that changes the effects invalidates the stored facts.

**Visits** (the nodes a traversal enters, counted by the differential test: the old visitors with a counting visitor
beside them, the residue by its counter, the effects pass as the nodes of the top level outside declarations and
closure bodies, an arrow function's body its own pass): over the corpus 2,193,656 → 2,014,824 (1.20 → 1.10 passes of
its 1,835,810 nodes); over the 502 files under `tests` (scripts and fixtures) 46,284 → 32,195 (2.56 → 1.78 passes).
The saving is the write visitor's top-level pass and `writeLines()`' second one per statement; the residue is still a
full traversal (its in-function and doc-comment cases), so most of the read visitor's pass remains until the requests
are met. The header's `assignedNames()` now runs the effects of its one statement instead of a finder over the target
(a few nodes more per file).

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
| `Foo\extract()`, `Foo\compact('a')` | everything | — | everything (`a` for compact) | — | another function: no scope access |
| `@var int $a` in a doc comment | — | — | a mention (R-names) | — | nothing (PHPStan's type assertion) |
| a closure or arrow function inside a destructuring target | every variable it mentions is written | — | — | every variable it mentions | its own scope |
