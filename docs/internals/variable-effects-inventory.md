Maintainer documentation; the user-facing guide is ../../README.md.

# Variable reads and writes as this package defines them today

For the owner's generalisation in the tracing core (2026-11-29: "To make reads and writes of variables consistent and
to track local shape references and modifications to them, this should be generalized in the tracing"). The
mechanisms, each at the top level of a file only (a function, method or class body is skipped unless stated):

- **W-syn**: the syntactic write set of the per-file facts, `Summary\WrittenVariablesVisitor` (`names`, `unset`,
  `arguments`; `mayWrite()` = names + arguments, `null` = anything), closed over top-level includes
  (`SummaryBuilder::closeOverIncludes()`). Used by the exit filter (what an include may write), the include resolver,
  the closed-outputs check (without call arguments: `FileSummary::$writes`).
- **W-typed**: PHPStan's `VariableAssignNode`s seen by the walk (`SummaryBuilder::walk()`, `typedWrites`) and by
  `HeaderAssignmentCheck` (`headerVariableAssignType`, item 5's output writes).
- **W-certain**: the certain region, `SourceFacts::certainRegion()` (top-level statements before the first that may
  return), plus `ByReferencePromise::promised()` for by-reference arguments, closed over the region's includes
  (`SummaryBuilder::writtenByFiles()`): the certain tier of the closed-outputs check.
- **R-names**: `ReadVariablesVisitor::$names` (what flows into the file; `null`/`all` = everything).
- **R-values**: `ReadVariablesVisitor::$values` (the value-read set: `headerVariableUnused`).
- **R-req**: item 1's requirements, `SummaryBuilder::requireRead()`: PHPStan's node callback on `Variable`, minus
  PHPStan's own guards (`Scope::isInExpressionAssign()`, `isUndefinedExpressionAllowed()`).
- **First**: `WrittenVariablesVisitor::readFirst()`, whether a name's first top-level mention is not a write target
  (`IncludeReach::readsFirst()`, `variableDefinedByInclude`).

| Construct | W-syn | W-typed | W-certain | R-names | R-values | R-req |
|---|---|---|---|---|---|---|
| `$a = …` | write | write (the assigned type) | certain (statement) | mention | not a read of `$a` | not a read (assign target) |
| `$a .= …`, `$a += …` (operator assignment) | write (`AssignOp`) | write | certain (statement) | mention | read | read (PHPStan reads the left side) |
| `$a ??= …` | write (`AssignOp`) | write | certain (statement) | mention | read | guarded (not a requirement) |
| `$a['k'] = …`, `$o->p = …` (through an offset or property) | write of `$a`/`$o` (the root variable) | write of the variable (PHPStan assigns the new array; a property write of an object is not a `VariableAssignNode`) | certain for `$a[…] =` as a statement (root collected) | mention | read (the root is not marked a target) | read of the root for an offset (PHPStan reads `$a` to write into it: a requirement) — undecided whether a modification of the held value should be a write |
| `[$a, $b] = …`, `list(…) = …` | write of each | write of each | certain (statement) | mention | not a read | not a read |
| `foreach ($x as $k => $v)`, `as &$v` | write of `$k`, `$v` (by reference too) | write | possible (may not iterate) | mention | not a read | not a read |
| `catch (E $e)` | write | write | possible | mention | not a read | not a read |
| `static $a` | write | — | possible | mention | not a read | not a read |
| `global $a` | write | — | certain (statement) | mention | not a read at the top level; in a function a read of the top level's `$a` | — |
| `$a = &$b` | write of `$a` and `$b` | write of `$a` | certain for `$a` (statement) | mention both | `$a` not a read, `$b` a read | `$b` a read |
| `$a++`, `--$a` | write | write | not in the region (not an assignment statement) | mention | read | read |
| `unset($a)` | write (`unset`) | — | certain (statement) | mention | not a read | — |
| by-reference argument `f($a)`, `$o->m($a)`, `C::m($a)`, `new C($a)`, `$closure($a)` | every argument of every call (`arguments`, by reference or not) | only where PHPStan writes back a resolved by-reference parameter (out type, declared type or `mixed`) | certain only passed directly in a statement-level call before any return and the callee promises it (out type, parameter-out extension, PHPStan's own model) | mention | read (passed) | read when PHPStan's rule reads it (a by-reference parameter that creates the variable is an assign target) |
| closure `use (&$x)` | write | — | never certain (possible) | mention | read | not a node at the top level the walk sees as a read |
| closure `use ($x)`, arrow function body | — | — | — | mention | read | not collected (inside an anonymous function) |
| `compact('a')` | — | — | — | mention `a` | read `a` | — |
| `compact($x)`, `extract()`, `$$name`, `get_defined_vars()`, `parse_str($s)`, `eval`, `$GLOBALS[$k]` | `null` (anything) for `extract`, `parse_str` of one argument, `$$name`, `eval`, `$GLOBALS` by a non-literal key | — | — | all | all | `$$name` not collected (no string name) |
| `isset($a)`, `empty($a)`, `$a ?? …` | — | — | — | mention | read | guarded |
| `"…$a…"`, `"{$a}"` | — | — | — | mention | read | read |
| include of a file that writes `$a` | write when the target writes it (closed over top-level includes); `null` for an unresolved include | the target's typed writes, closed over its top-level includes | certain when the include is in the region and every target certainly writes it (fixpoint) | the target's names (closed) | the target's values (closed) | the target's requirements, passed on (item 1) |

Where they disagree today:
- Call arguments: W-syn counts every argument of every call (any may be by reference), W-typed only the by-reference
  ones PHPStan resolves and writes back, W-certain only those whose callee promises the write.
- Offset and property writes: W-syn and W-certain count `$a['k'] = …` as a write of `$a`; R-values and R-req also
  count it as a read of `$a` (PHPStan reads the array to write into it); a property write of an object variable is a
  W-syn write but not a W-typed one.
- `static`, `global`, `unset()`: W-syn writes, no W-typed node (PHPStan does not emit `VariableAssignNode` for them).
- Closure `use (&$x)`: a W-syn write and an R-values read; no W-typed write; never certain.
- Guarded reads: R-names and R-values count `isset($a)` as a read (the value must flow); R-req does not (PHPStan's
  guards), First counts it as a read-first mention.
- `$a++`: W-syn write, but outside the certain region (which knows statement assignments, `unset()`, `global` and
  statement-level calls only).
- Item 5 adds no notion: it uses W-typed (`VariableAssignNode`).
