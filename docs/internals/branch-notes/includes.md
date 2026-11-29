Branch notes of `wip/includes` for the coordinator: the owner's decisions of 2026-11-29 and what was built, with the
texts to integrate into design-rulings.md, README.md and CHANGELOG.md (not edited on this branch).

# 1. Unguarded requirements at the include site

Owner (2026-11-29): "Alright, build it".

Ruling text for design-rulings.md (Typing included files):

- **An unguarded read is a requirement, reported at the include site** (2026-11-29, owner: "Alright, build it"). A
  variable an included file reads without a header declaration, unguarded, on a path where the include site's
  variables did not certainly define it and the file did not define it first, is the file's requirement: each include
  site whose scope does not certainly define it is reported, `orisai.spaghetti.includedVariableUndefined` ("Included
  file row.php reads $item, which is not defined here.") where the read sees it undefined, the weaker
  `orisai.spaghetti.includedVariablePossiblyUndefined` ("… which might not be defined here.") where the read sees it
  possibly undefined (the site maybe defines it, or the file defines it before the read on some paths only); the tip
  names the read ("It is read in row.php on line 14."). The identifiers are the header contract's, whose meaning this
  is (the site does not provide what the included file needs); a header-declared variable keeps the header's message
  and tip ("Variable $x of included file h.php is not defined." / "The header of the included file declares it on
  line N."), so the message says which kind of requirement it is, and a declared variable is never reported twice.
  "Guarded" is what PHPStan's own `variable.undefined` rule (`DefinedVariableRule`) skips: `isset()`, `empty()`, the
  left side of `??` and `??=`, an assignment target (`Scope::isInExpressionAssign()`,
  `Scope::isUndefinedExpressionAllowed()`); the package's read sets are not used for it, since they count a guarded
  read as a read (it must still receive the value). Only reads at the top level of the included file count (a function,
  method or closure the file declares has its own scope); `$this` and superglobals are never requirements.
  Transitive: a file that passes a variable on to a file it includes, without certainly defining it, requires it too
  (the walk of a context collects the requirements of the contexts it includes), and the include site in such a file
  is not reported when the including file is itself include-only and reached, the site is at its top level and its
  entry does not certainly define the variable: the gap is reported at its own includers. Outputs of earlier includes
  and `@var-out` declarations define the variable (they are in the scope). Bootstrap includes are not exempt: the
  exemption of bootstrap includes concerns `variableDefinedByInclude` only, as before.
- **No double report** (2026-11-29). Inside an included file that is include-only and reached (it has includer
  contexts: `FileSummary::$included`), PHPStan's own `variable.undefined` on a top-level read of a variable that is a
  requirement of the walk PHPStan's analysis of the file mirrors (the walk of its entry, the union of its contexts) is
  dropped (`Rule\RequirementIgnoreExtension`): each includer lacking the variable is reported at its site instead, or,
  passed on, at its includers'. An include-only file no walk reached (analysed with no includer context), an entry
  point and an entry script keep PHPStan's report. A read the file makes undefined itself (`unset($x); echo $x;` with
  every includer passing `$x`) is not a requirement (the context defined it certainly) and keeps PHPStan's report.
  Known imprecision: the drop is by variable name per file, so where one variable is both a requirement and, on
  another path, unset by the file itself, PHPStan's report of the latter is dropped too.

As built: the walk of every included context records, at each top-level `Variable` node PHPStan's node callback
gives, the unguarded reads of variables the context does not certainly define and the scope does not define
(`SummaryBuilder::requireRead()`), and at each top-level include site the requirements of the target's context the
context does not certainly define (`passOnRequirements()`). They are the context result's `requires` (name: certain,
file, line of the first read; part of the `exit:<file>@<context>` value, so the includers are re-analysed when they
change); the summary keeps the own reads of its entry's walk (`requirements`, part of the `entry:<file>` value) for the
drop. `IncludeHeaderRule` reports them at the site from the site's context (`IncludeContexts::after()`).

Moved expectations:
- `Rule\IncludeHeaderRuleTest::testEveryHeaderVariableIsCheckedWhetherTheFileReadsItOrNot`: new
  `Included file …/hidden.php reads $hidden, which is not defined here.` at `header.php:17`, the include inside
  `function load()`, whose local scope has no `$hidden` (true positive).
- `Integration\CombinedExtensionsTest`: `app/MenuControl.php:13` included `legacy/widget.php`, which reads `$title`,
  from a method without `$title` (a true positive; the test requires no finding of the package outside `legacy/`):
  the fixture now assigns `$title` before the include.

# 2. Downgrade after an unresolved include

Owner (earlier, 2026-11-28): "Downgrade".

What the scope does after an unresolved include, today and kept: PHPStan's own model of a dynamic include. Its
`IncludeHandler` calls `afterExtractCall()` after any include, so a variable the scope does not know may exist (maybe,
`mixed`: PHPStan never calls such a read certainly undefined, "might not be defined"), and the variables it knows keep
their types (PHPStan does not invalidate them). The package gives an unresolved include no exit, so the including code
continues exactly with PHPStan's model. The fully sound model ("any variable may be defined or overwritten, with
`mixed`", also the known ones) was not built: it would make every typed variable after such an include `mixed`,
silence the type findings after it (the package's and PHPStan's own `argument.type` & co. alike would diverge: PHPStan
keeps the type for its own rules), and on the fixtures it would change nothing that the downgrade below does not
already cover. So the scope stays PHPStan's; what the package itself claims as certain is downgraded.

Ruling text for design-rulings.md (Include model), the coordinator's reading of "Downgrade", to be confirmed:

- **After an include the package cannot follow, nothing is certainly undefined** (2026-11-29). An include whose path
  is not discoverable (`includeNotDiscoverable`) or names no file that exists (`includedFileNotFound`; with `include`,
  for each path string of the site that names no file, `includedFilePossiblyNotFound`) may define anything: on the
  paths after it, the package's certain "undefined" findings are reported in their weaker tier:
  `includedVariableUndefined` → `includedVariablePossiblyUndefined` (header-declared variables and unguarded reads
  alike; also for a read in an included file whose includer, or the file itself, passed such an include before it), and
  `headerOutputUndefined` → `headerOutputPossiblyUndefined` in the file containing it. A `require` of a missing file
  ends the path, so nothing follows it. A target outside the analysed paths without declared outputs is not such an
  include (ruling of 2026-11-28: reported, its effects are nil). Type findings (`includedVariableType`,
  `headerOutputType`, `headerVariableAssignType`) keep their tier: the scope keeps the known types after the include,
  as PHPStan's own rules do. "After it on the path" is a flag of the scope, the type of `Seed::included("\0unresolved")`,
  carried like a `_once` flag: `false` at the start of an entry point, `true` after such an include, `bool` after a
  join where only some paths passed one, passed into included files and back with their contexts (so an included
  file's unresolved include downgrades its includer's later findings). As built, the flag exists only when the include
  graph has a site without a static target (not discoverable without a scope, or naming no file); a project whose only
  such case is a path of which some strings name no file (all others found) gets no flag, and those findings stay
  certain. A finding after a join where only the other path passed the include is downgraded too (the scope merged).

Cost on the fixtures: no expectation of the unit or integration suites moved; the package's own analysis of its tests
moved one: `tests/Unit/Behaviour/IncludeBehaviourTest.php`, which executes real includes after an unresolved one, now
gets `includedVariablePossiblyUndefined` where it got `includedVariableUndefined` (`tools/phpstan.neon` ignores the
weaker identifier there instead). New pins: `Rule\IncludeUnresolvedRuleTest`, `Rule\HeaderOutputEndRuleTest`
(`Fixtures/Unresolved`).

# 3. Optional header inputs

Owner (2026-11-29): "With explicit syntax, yes. Callbacks have ?: instead of : for optional parameters. We could do
something similar that could not be mistaken for something else. Perhaps ?$example ? I don't know whether precedence
for this case exists".

The syntax investigation (PHPStan 2.3.6, the floor of `vendor-lowest`/`vendor-php74-lowest`, and 2.3.7, the newest of
`vendor`/`vendor-php74`; the same results on both; a header doc of each candidate on a file read in an `echo` and a
`??`, analysed by PHPStan alone at level max, scratch `sp19/syntax`):

| Candidate | PHPStan's own findings | How PHPStan types the variable | Package can read it | Mistaken for nullable |
|---|---|---|---|---|
| (a) `@var bool ?$name` | `varTag.noVariable` "PHPDoc tag @var does not specify variable name." (the parser reads `bool` with no variable and `?$name` as the description) | not declared: "might not be defined", `mixed` | only by its own text parsing, against PHPStan's reading | yes: `?` before a name reads as `?Type` |
| (b) `@var bool $name?` | none | a plain `@var bool $name`: certainly defined, `bool` (`nullCoalesce.variable` "always exists and is not nullable" on `$name ?? …`); the `?` is silently a description | yes, but PHPStan without the package (and any other tool) reads the opposite: a mandatory, certainly defined variable; the package would have to undo PHPStan's own `@var` | less (array-shape `key?:`), but silent |
| (c) `@var-optional bool $name` / `@phpstan-var-optional bool $name` | none for `@var-optional` (an unknown generic tag); `phpDoc.phpstanTag` "Unknown PHPDoc tag: @phpstan-var-optional" for the prefixed spelling, which the package drops on the header statement as it drops the one of `@phpstan-var-out` | not declared ("might not be defined", `mixed`) | yes, exactly as `@var-out`: PHPStan's PHPDoc parser gives a generic tag whose value is parsed again as `@var <value>` | no |

Chosen: (c), mirroring `@var-out`: the only one that parses cleanly on the whole range, that PHPStan alone reads as
"not declared" (the conservative meaning) and that cannot be read as a nullable type.

Ruling text for design-rulings.md (Typing included files):

- **An optional input is declared with `@var-optional`** (2026-11-29, owner: "With explicit syntax, yes. …"; the tag
  is the coordinator's choice after the investigation above, to be confirmed). `@var-optional Type $name` (or
  `@phpstan-var-optional`, which wins for the same variable) in the header declares an input the include sites need
  not define: a site that does not define it is not reported (no `includedVariableUndefined` family); a site that
  defines it, certainly or possibly, passes a type checked as for a mandatory input (`includedVariableType`). Inside
  the file the variable is possibly defined with the declared type, whatever the sites pass: an unguarded read is
  PHPStan's own "Variable $x might not be defined." (`variable.undefined`, kept: not a requirement, not dropped), a
  guarded read or a default (`$x = $x ?? false;`, `if (!isset($x)) { $x = …; }`) is clean and after it the variable
  is certainly defined. It may also be an output (`@var-out`), it counts as a declared input for the closed outputs,
  for `headerVariableAssignType` and for `headerVariableUnused`. A tag without a type and a variable is
  `headerOutputInvalid` ("PHPDoc tag @var-optional has invalid value ($nothing): it needs a type and a variable.",
  tip "Declare an optional input of the included file as @var-optional Type $name."), an unknown class or an
  unresolvable type `class.notFound`/`varTag.unresolvableType`, as for `@var-out`. Not supported for a file outside
  the analysed paths (its header's `@var-optional` is ignored there).
- **Limitation** (documented, PHPStan's): a possibly undefined variable at the top level is `mixed`, so inside the file
  the declared type does not survive the read or the default: after `$x = $x ?? false;` the variable is `mixed`, and the
  includers then continue with `mixed` (a later site of the same includer gets "Variable $limit of included file
  init.php expects int, mixed given.", pinned by `Rule\OptionalInputRuleTest`). Question for the owner below.

As built: `SourceFacts::tagged()` reads both tag families (`optionals` in the per-file facts), `HeaderTypes::outputs()`
resolves them, the walk and the summary add them to the header map (`FileSummary::$optional` names them, the raw tags
are `$optionalTags`, both in `header:<file>`), `SeedEffects::entryVariables()` enters them possibly defined with the
declared type (also in the walks, through the temporary summary), the requirement collection skips them,
`IncludeHeaderRule` skips their undefined checks, `HeaderOutputTagRule` checks their tags. Pins:
`Rule\OptionalInputRuleTest`, `Rule\OptionalInputInsideTest`, `Rule\HeaderOutputTagRuleTest` (`Fixtures/Optional`).
No expectation moved.

# 5. Declared outputs checked at the stopping points, header-only

Owner (2026-11-29): "I'd report the var-out if it does not match what phpstan thinks is there. Keep narrowing on
inline var annotations and asserts, phpstan might have its own rules for it and I'd rather not invent another way of
narrowing or duplicate any of its checks. mixed might stay as is - it is up to user to enable the mixed checking. And
I am thinking it would make sense to make var-out header-only instead of being inline and validate it against the last
writes before a stopping point. By stopping point I mean last write to a variable, including conditional and writes in
a loop and writes before a throw, return etc. Report at the writing line that it does not match header. Report in
var-out when it is not in header and ignore it. This would match a method with a return type, it also declares
contract in a header".

The two questions prepared for the owner (5a, 5b of the round) are answered by it: (a) a `mixed` value given to a
declared non-mixed `@var-out int $id` stays unreported unless PHPStan's `checkExplicitMixed`/`checkImplicitMixed` asks
(as before; now pinned at the stopping point with both settings: `Rule\HeaderOutputStopsRuleTest` and
`HeaderOutputStopsExplicitMixedRuleTest`, `$id = $_GET['id'];`); (b) `$row = DateTime::createFromFormat(…);
assert($row !== false);` with `@var-out DateTime $row` is clean (it was reported at the assignment).

Ruling text for design-rulings.md (Typing included files), superseding in "Declared outputs, as built" (2026-11-28)
the check at the assignment and "A wrong last assignment is reported once, at the assignment":

- **A declared output is checked where the file goes back to its includer, with PHPStan's type** (2026-11-29, owner,
  above). The stopping points are the end of the file, each top-level `return`, and each top-level `throw` statement
  (also in a top-level branch, loop or `try`) that no top-level `try` with a `catch` encloses (an includer may catch it
  and continue in the same scope; a `throw` in a `try` block with a `catch` continues in the file, whatever the caught
  class: the class is not matched, as built). Not stopping points: `exit`/`die`, a call that never returns (`never`:
  PHPStan ends the path, like `exit`), an exception a call throws (as a method's return type is checked at its
  `return` statements only). At each stopping point the output's type in PHPStan's scope there, with all of PHPStan's
  narrowing (`assert()`, an inline `@var`, conditions, by-reference out types), is compared with the declared type,
  `RuleLevelHelper::findTypeToCheck()` as PHPStan's `ParameterOutTypeCheck` does (so `mixed` only with
  `checkExplicitMixed`/`checkImplicitMixed`). An assignment is no longer checked by itself (`headerVariableAssignType`
  stays for inputs that are not outputs): `$result = 'one'; $result = 1;` with `@var-out int $result` is clean.
- **A wrong type is reported at the writes that give it** (2026-11-29). For a stopping point whose type the
  declaration does not accept, the part not accepted (`TypeCombinator::remove()` of the declared type) is attributed to
  the top-level writes of the output (`VariableAssignNode`s, the package's typed writes: assignments, operator
  assignments, offset writes, destructuring, `foreach`, `catch`, by-reference arguments PHPStan writes back) that stand
  before the stopping point in the source and whose assigned type is not accepted and still carries some of that part
  (`TypeCombinator::intersect()` not `never`, so a part a later narrowing removed does not count): one
  `headerOutputType` per write line and output, the first stopping point naming it: "Variable $label declared as output
  by the file header expects string, string|false given at the throw on line 24, written here." When no write
  explains it (the incoming value never written, a join), it is reported at the stopping point as before ("… expects
  string, int given at the end of the file."; on the fixtures 2 of 6 type findings: `join.php`'s `$n`, an input left on
  a path, and `$m`). Undefined and possibly undefined outputs (`headerOutputUndefined`, `…PossiblyUndefined`) are
  reported at the stopping point, now also at a `throw` ("… is not defined when the file throws.").
  "Before in the source" is the coordinator's approximation of the owner's reaching writes: a write on a path that
  cannot reach the stopping point (`if ($c) { $x = null; exit; }` before the end) whose type carries the wrong part
  is reported too; a write after the stopping point in a loop that reaches it on a later iteration is not. Question
  for the owner below.
- **`@var-out` and `@var-optional` are header-only** (2026-11-29, owner: "Report in var-out when it is not in header
  and ignore it"). Either tag (also the `@phpstan-` spellings) in any doc block but the header (an inline doc on a later
  statement, inside a function, method or class) is reported on its line and ignored:
  `orisai.spaghetti.outputTagNotInHeader` / `orisai.spaghetti.optionalTagNotInHeader`, "PHPDoc tag @var-out is only
  read in the file's header doc block; here it is ignored." (`Rule\HeaderTagPlacementRule`, on `FileNode`, every
  file, included or not; a tag is a line of the doc starting with it). PHPStan's own `phpDoc.phpstanTag` "Unknown
  PHPDoc tag: @phpstan-var-out" (and `-var-optional`) is dropped everywhere, so a misplaced tag has one finding, the
  package's; this also closes the known gap of a header kept on a first `foreach`/`static`/`global` statement, which
  kept PHPStan's error.

As built: `HeaderOutputEndCollector` (end marker, top-level `Return_`, top-level `throw` statement) records each
stopping point's findings with its position and PHPStan's type; `HeaderOutputAssignCollector` records every top-level
write of an output (line, position, assigned type) through `HeaderAssignmentCheck::outputWrite()`;
`HeaderOutputCaughtCollector` (on `FileNode`) the positions of the `throw` statements a top-level `try` with a `catch`
encloses; `HeaderOutputEndRule` attributes. No new notion of a write: the typed writes (`VariableAssignNode`).

Moved expectations:
- `Rule\HeaderVariableAssignTypeRuleTest` (the output test, now `testAnOutputIsCheckedWhereTheFileGoesBackToTheIncluderNotWhereItIsAssigned`):
  `$total` (`inout_bad.php:7`), `$result` (`bad.php:8`), `$wrong` (`bad.php:13`) at the assignment are gone from this
  rule. `$result = 'one'` is overwritten by `$result = 1` before any stopping point: clean.
- `Rule\HeaderOutputEndRuleTest`: `$total` and `$wrong` are now reported by it at their write lines ("… given at the end
  of the file, written here."); `$m`, `$n` stay at the end (unattributable).
- `Integration\OutputTagTest`: PHPStan's `phpDoc.phpstanTag` on a misplaced `@phpstan-var-out` is gone, the package's
  `outputTagNotInHeader` replaces it (see the commit).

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

# 4. Configurable entry scripts

Owner (2026-11-29): "It would likely not hurt to make entry scripts configurable instead of relying on automatic
recognition (conventional spaghetti like wordpress could use that, not Spring)".

Ruling text for design-rulings.md (Include model), replacing "A way to declare a file as both is future work" of
"Entry points":

- **Entry scripts are configurable** (2026-11-29, owner, above). `orisai.spaghetti.entryScripts` (default `null`:
  none) lists files analysed as entry scripts, accessed directly with no variables, even where something includes
  them: paths relative to the working directory of the analysis or absolute, as `bootstrapFiles`, with `*` and `?` of
  `fnmatch()` (`FNM_PATHNAME`: `*` does not cross a `/`). The option is additive: a file nobody includes stays an
  entry point by recognition (the coordinator's proposal; a second switch "only the listed ones", which would make
  every file nobody includes and nobody lists include-only with no entry, is proposed, not built). Such a file is
  walked as a page (its own entry: nothing, `_once` flags `false`) and is still followed at each include site (its
  exit there is what it does with that site's variables, its header is checked at the site, its requirements are
  reported at the site), but PHPStan analyses it with the entry context: `FileSummary::$included` is false, so PHPStan
  keeps its own `variable.undefined` reports in it (item 1) and its include sites report the requirements of the files
  it includes (nothing is passed on). Both the report at an includer's site and PHPStan's report in the entry script
  for the same read are kept: running directly, the read is undefined; included from that site, too.
- **A ternary include with a known condition keeps both branches as targets** (2026-11-29, owner: "Keep it analysed,
  always true report might still be wrong and I'd rather not match a whole file unreachable (and make it entry script
  by coincidence)"). Already the behaviour (the coordinator's default reported earlier); now pinned by
  `Typing\ConditionalTypeInferenceTest::testBothBranchesOfAKnownConditionStayTargetsInTheGraph` (both `a.php` and
  `b.php` are the graph's targets of `include $always ? … : …;`, the analysis takes the `a.php` branch).

README.md, Configuration, after `bootstrapFiles`:

```neon
			# Files analysed as entry scripts (accessed directly, starting with no variables) even where something
			# includes them, in addition to the files nobody includes (relative to the working directory or absolute,
			# * and ? as in fnmatch()); null: none
			entryScripts: null
```

As built: `SummaryBuilder::isIncludeOnly()` (the graph's include-only minus the configured files) decides the pages,
the union entries and the summary's `included`; the graph itself is unchanged (ordering, `_once` single-site rule).
Pinned by `Rule\EntryScriptsRuleTest`. No expectation moved.

# Counts on the reference application

The standalone build of the earlier rounds (`content/`, `template/`, `index.php`, `maintenance.php`, `scanDirectories`
`app/`, `libs/` and the vendor packages, `phpVersion: 70400`, level 8, 6 workers) of `../spring-slot3` at `143fe7672`
(read-only), then `IncludeHeaderRule`, `HeaderVariableAssignTypeRule`, `IncludeDefinedVariableRule` and the output
collectors and rule run in-process through PHPStan's `FileAnalyser` over the universe (scratch `sp19/count/count.php`;
`count-base.php` the same over `8bc5816`, the base of the branch). Not PHPStan's analysis of the application with
its own configuration.

| Identifier | Base | Branch |
|---|---|---|
| `includedVariableUndefined` (header) | 305 | 305 |
| `includedVariablePossiblyUndefined` (header) | 4 | 4 |
| `includedVariablePossiblyUndefined` (unguarded read, item 1) | — | 106 |
| `includedVariableUndefined` (unguarded read, item 1) | — | 0 |
| `includedVariableType` | 68 | 68 |
| `variableDefinedByInclude` | 9 | 9 |
| `headerOutput*`, `headerVariableAssignType` | 0 | 0 |

- Item 1: 106 sites, all in the possible tier. By target: `template/init.php` 93 (every include of it: `$project_id`,
  read at line 279 `$tmp_project_id = $_GET["project_to_login"] ?? $project_id;` where init.php itself defined it on
  some paths only), `content/overview/overview_subitem_forms.php` 4, `overview_subitem_reservations.php` 3,
  `content/index_settings.php` 2, `content/form_update.php` 2, `content/form_reporting.php` 1,
  `content/new_publishing.php` 1. By variable: `$project_id` 93, `$show` 2, `$date_difference_disabled` 2, then one
  each (`$total_points`, `$date_difference_radio`, `$description`, `$subtraction_array`, `$lockInputValue`,
  `$audio_disabled`, `$skEmploymentType`).
- Item 2: 0 downgraded: the standalone universe has no site the package cannot follow (the unresolved flag is not
  tracked there at all).
- Item 3: `$requiresLoggedInUser` gives 0 of the 89 bootstrap sites already: init.php reads it guarded
  (`if (!isset($requiresLoggedInUser)) { $requiresLoggedInUser = true; }`, line 179), so it is no requirement; as
  `@var-optional bool $requiresLoggedInUser` it stays 0 by construction (an optional input is never a requirement nor
  checked for definedness at a site) and the 89 sites that set it get their type checked.
- Item 5: the standalone setup reports no `headerOutput*` finding at `template/init.php`, neither on the base nor on
  the branch (so the one `headerOutputType` of `$projectInfo = $sqlFluent->fetch();` + `assert($projectInfo !==
  null)` and the 12 `headerOutputPossiblyUndefined` of the application's own run are not reproduced here: the
  standalone configuration types them differently). By construction the `$projectInfo` one is gone (the assignment is
  no longer checked; at the stopping points the asserted type is accepted); the 12 possibly undefined stay where
  they were (end and returns), plus any at a top-level `throw`.

# Questions for the owner

1. Item 1, a variable the included file itself defines on some paths: `template/init.php` defines `$project_id` only
   when a project is selected and later reads `$_GET["project_to_login"] ?? $project_id` unguarded. As built (your
   "requirement only on the paths that read it first"), all 93 include sites get "Included file template/init.php
   reads $project_id, which might not be defined here.", and PHPStan's own one finding in init.php is dropped. Keep
   that, or report such a read (no includer defines the variable, the file defines it on some paths) once in the file
   as PHPStan does, and only a read the file never defines before at the sites?
2. Item 2: type findings after an unresolved include keep their tier (PHPStan keeps the known types after a dynamic
   include, `$count = 'x'; include $path; include 'header.php';` with `@var int $count` still gives
   `includedVariableType`). Should those be dropped (the include may have assigned an `int`)?
3. Item 3: with PHPStan's top-level rule a possibly undefined variable is `mixed`, so after `$limit = $limit ?? 10;` an
   optional `@var-optional int $limit` is `mixed` in the file and the includers continue with `mixed` (a later site
   of the same includer: "Variable $limit of included file init.php expects int, mixed given."). Should the package
   give the includers the declared type of an optional input the file defaults (as for an output), i.e. treat a
   defaulted optional input as an output of the declared type?
4. Item 4: build the second switch ("only the listed files are entry scripts; every other file is include-only")?
5. Item 5, which writes are offending: the writes before the stopping point in source order whose type carries the
   rejected part. `if ($c) { $row = null; exit; } $row = fetch(); /* end */` with `@var-out Row $row` and `fetch():
   ?Row` reports both write lines, though `$row = null` cannot reach the end. Is the source-order approximation
   acceptable, or should the package compute reaching writes (its own top-level flow analysis)?
6. Item 5, a `throw` in a `try` with a `catch` is never a stopping point, whatever the caught class (`try { throw new
   LogicException(); } catch (RuntimeException $e) {}` escapes to the includer but is not checked). Match the classes?
