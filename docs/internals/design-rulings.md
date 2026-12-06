Maintainer documentation; the user-facing guide is ../../README.md.

# Design rulings

Decisions by the library's owner that bind every area. They are requirements, not descriptions of the current code:
where the code differs, the code is wrong or the migration is not finished. Each ruling names its date so a later one
can supersede it. Read this before designing or reviewing a rule, a finding or a change of the include model.

The coordinator's defaults reported to the owner from 2026-11-29 on, each marked "owner-confirmed 2026-12-04" below,
are owner rulings since 2026-12-04 (owner: "I generally agree with everything including your recommendations").

## Include model

- **An include runs in the including scope** (2026-11-24). An include is modelled as what PHP does: the included file
  runs in the scope of the including code at that point. Variables flow in with the types they have at the include;
  every assignment, new variable and `unset()` in the included file is visible at the include site afterwards. An
  include inside a function or method uses that function's local scope, a top-level include the global one. Functions
  and classes the included file declares are global.
- **Include paths** (2026-11-24). Constant-foldable paths (`__DIR__ . '/x.php'`, constants, literal concatenation)
  resolve statically. A variable in the path may still hold literal strings that can be modelled: a finite set of
  constant strings resolves each string, and the result is their union. A path that cannot be resolved to specific
  files is reported as not discoverable. Such a path breaks the closed-scope assumption, an assumption of the package,
  and is documented as such.
- **Conditional include targets** (2026-11-29, owner: "yes to include conditions"). A path that may name one of a
  few files (`include $c ? 'a.php' : 'b.php';`, `include __DIR__ . ($c ? '/a.php' : '/b.php');`, a variable a branch,
  a `switch`, a `match`, `?:` or `??` gave literal strings) resolves to the set of its targets: each is a target of the
  site, its header is checked at the site against the scope (a finding per target, naming it), the includer continues
  with the join of the targets' exits (as a conditional include joins), and the sibling's include resolver gets every
  target. A union with a member that is not a constant string stays unresolved. After such a `_once` include none of
  the targets certainly ran there. As built (the coordinator's choices, reported to the owner, owner-confirmed 2026-12-04): the bound of a set is
  the existing 32 strings (`IncludePathResolver::MaxCandidates`; above it the site is not discoverable); literal
  branches resolve without a scope in the per-file facts, a variable's strings through the walks' scope and one graph
  round more ([architecture.md](architecture.md#overview)).
- **Conditional include targets, the edges** (coordinator's default, reported 2026-11-29, owner-confirmed 2026-12-04): the bound of a target set
  stays 32 path strings; a ternary whose condition is known still adds both branches to the include graph; an
  `include_once` with several targets none of which has another include site keeps the targets' certain writes; a
  `match` in a path resolves to all its arms.
- **A ternary include with a known condition keeps both branches as targets** (2026-11-29, owner: "Keep it analysed,
  always true report might still be wrong and I'd rather not match a whole file unreachable (and make it entry script
  by coincidence)"). The coordinator's default of the edges above, confirmed; pinned by
  `Typing\ConditionalTypeInferenceTest::testBothBranchesOfAKnownConditionStayTargetsInTheGraph` (both `a.php` and
  `b.php` are the graph's targets of `include $always ? … : …;`, the analysis takes the `a.php` branch).
- **Entry points** (2026-11-24, confirmed). A file with no include site anywhere is an entry point, accessed
  directly. A file with at least one include site is include-only. Documented limitation for now: "an included file
  means that it is not accessed directly". A way to declare a file as both is future work (superseded 2026-11-29,
  below).
- **Entry scripts are configurable** (2026-11-29, owner: "It would likely not hurt to make entry scripts configurable
  instead of relying on automatic recognition (conventional spaghetti like wordpress could use that, not Spring)").
  `orisai.spaghetti.entryScripts` (default `null`: none) lists files analysed as entry scripts, accessed directly with
  no variables, even where something includes them: paths relative to the working directory of the analysis or
  absolute, as `bootstrapFiles`, with `*` and `?` of `fnmatch()` (`FNM_PATHNAME`: `*` does not cross a `/`). The
  option is additive: a file nobody includes stays an entry point by recognition (the coordinator's proposal, owner-confirmed 2026-12-04; a second
  switch "only the listed files are entry scripts", which would make every file nobody includes and nobody lists
  include-only with no entry, is not built until needed: coordinator's default, reported 2026-11-29, owner-confirmed 2026-12-04). Such a file is
  walked as a page (its own entry: nothing, `_once` flags `false`) and is still followed at each include site (its
  exit there is what it does with that site's variables, its header is checked at the site, its requirements are
  reported at the site), but PHPStan analyses it with the entry context: `FileSummary::$included` is false, so PHPStan
  keeps its own `variable.undefined` reports in it and its include sites report the requirements of the files it
  includes (nothing is passed on). Both the report at an includer's site and PHPStan's report in the entry script for
  the same read are kept: running directly, the read is undefined; included from that site, too. As built:
  `SummaryBuilder::isIncludeOnly()` (the graph's include-only minus the configured files) decides the pages, the union
  entries and the summary's `included`; the graph itself is unchanged (ordering, `_once` single-site rule). Pinned by
  `Rule\EntryScriptsRuleTest`.
- **Unresolvable paths** (2026-11-24, confirmed). A path that cannot be resolved is reported as not discoverable; it
  breaks the closed-scope assumption, and the documentation says so.
- **After an include the package cannot follow, nothing is certainly undefined** (2026-11-29, owner, earlier on
  2026-11-28: "Downgrade"; the coordinator's reading). An include whose path is not discoverable
  (`includeNotDiscoverable`) or names no file that exists (`includedFileNotFound`; with `include`, for each path
  string of the site that names no file, `includedFilePossiblyNotFound`) may define anything: on the paths after it,
  the package's certain "undefined" findings are reported in their weaker tier: `includedVariableUndefined` →
  `includedVariablePossiblyUndefined` (header-declared variables and unguarded reads alike; also for a read in an
  included file whose includer, or the file itself, passed such an include before it), and `headerOutputUndefined` →
  `headerOutputPossiblyUndefined` in the file containing it. A `require` of a missing file ends the path, so nothing
  follows it. A target outside the analysed paths without declared outputs is not such an include (ruling of
  2026-11-28: reported, its effects are nil). Type findings (`includedVariableType`, `headerOutputType`,
  `headerVariableAssignType`) keep their tier (coordinator's default, reported 2026-11-29, owner-confirmed 2026-12-04): the scope keeps the known
  types after the include, as PHPStan's own rules do (`$count = 'x'; include $path; include 'header.php';` with `@var
  int $count` still gives `includedVariableType`). What the scope does after such an include is PHPStan's own model of
  a dynamic include: its `IncludeHandler` calls `afterExtractCall()`, so a variable the scope does not know may exist
  (maybe, `mixed`: never certainly undefined), the known ones keep their types; the package gives such an include no
  exit. The fully sound model ("any variable may be defined or overwritten, with `mixed`", the known ones too) is not
  built: it would make every typed variable after such an include `mixed` and the package's type findings diverge from
  PHPStan's own `argument.type` & co., which keep the type. "After it on the path" is a flag of the scope, the type of
  `Seed::included("\0unresolved")`, carried like a `_once` flag: `false` at the start of an entry point, `true` after
  such an include, `bool` after a join where only some paths passed one, passed into included files and back with
  their contexts (so an included file's unresolved include downgrades its includer's later findings). As built, the
  flag exists only when the include graph has a site without a static target (not discoverable without a scope, or
  naming no file); a project whose only such case is a path of which some strings name no file gets no flag, and those
  findings stay certain. A finding after a join where only the other path passed the include is downgraded too (the
  scope merged). Pinned by `Rule\IncludeUnresolvedRuleTest` and `Rule\HeaderOutputEndRuleTest` (`Fixtures/Unresolved`).

## Typing included files

- **The header is the included file's contract** (2026-11-25, supersedes "Header and forwarding" and "Header or site
  precedence is configurable" of 2026-11-24). Owner: "I guess it will be simpler to treat the phpdoc type similarly to
  method param type and throw away the headerPrecedence: site option. My intention with the site source was to narrow
  accepted types to the ones we really work with and remove dead code by removing code for types that never happen.
  But that will have to go through different rules and we will work on it some other day (the same logic applies to
  Latte files, functions and methods)." A PHPDoc at the top of an included file may declare its variables; like a
  method's parameter types, inside the file a declared variable has the declared type, and every include site must
  pass a subtype. `orisai.spaghetti.headerPrecedence` and its `site` mode are removed (no alias: nothing is
  released). A header does not change what the including file sees afterwards unless the file writes the variable.
  Narrowing to the types really passed and dead code for types that never arrive are future work, for templates,
  functions and methods alike ([follow-ups.md](follow-ups.md#deferred-by-the-owner)).
- **Variables no header declares are forwarded** (2026-11-24, unchanged by the ruling above). Every variable the
  header does not declare is forwarded with the type available at the include. Several includers give the union; a
  variable that does not exist at all sites is possibly undefined.
- **A mismatch is reported at the include site** (2026-11-25; the coordinator's proposal answering the owner's
  question "when we include file whose header requires type A but we pass B, where is the type incompatibility
  reported?", **to be confirmed by the owner**). As PHPStan reports `argument.type` at a call, the include statement in
  the including file is reported: the error is in the code that passes the wrong value, it can be ignored or baselined
  per site, and one bad includer does not put findings on the shared file. Identifiers, after PHPStan's argument
  rules: `orisai.spaghetti.includedVariableType` (the site passes a type the header does not accept: "Variable $count
  of included file template/header.php expects int, string given."), `orisai.spaghetti.includedVariableUndefined`
  (the site does not define a declared variable) and the weaker `orisai.spaghetti.includedVariablePossiblyUndefined`
  (the site may not define it; conditional means maybe, the owner's standing rule of the sibling). They replace
  `headerTypeTooNarrow`, `headerVariableUndefined` and `headerVariablePossiblyUndefined`, reported on the header of the
  included file. What is wrong with the header itself (an unknown class in a tag, an invalid type) is PHPStan's own
  PHPDoc checking on the header statement. An including file's result depends on the included file's header (the
  `header:<file>` value dependency), so editing the header re-analyses the includers.
- **Every header variable is checked at the include sites** (2026-11-25, owner; replaces the coordinator's proposal
  of the same day to check only the variables the included file may read). Owner: "If variable in header has
  different type than it has at the call site, it should be reported at the call site and it doesn't matter whether
  the variable is used or not - it is a defined contract and it should be fulfilled." `includedVariableType`,
  `includedVariableUndefined` and `includedVariablePossiblyUndefined` are checked for every variable the header
  declares, read or not.
- **An unguarded read is a requirement, reported at the include site** (2026-11-29, owner: "Alright, build it"). A
  variable an included file reads without a header declaration, unguarded, on a path where the include site's
  variables did not certainly define it and the file did not define it first, is the file's requirement: each include
  site whose scope does not certainly define it is reported, `orisai.spaghetti.includedVariableUndefined` ("Included
  file row.php reads $item, which is not defined here.") where the read sees it undefined, the weaker
  `orisai.spaghetti.includedVariablePossiblyUndefined` ("… which might not be defined here.") where the read sees it
  possibly undefined (the site maybe defines it; for a file defining it on some paths, below); the tip names the read ("It is read in row.php on line 14."). The
  identifiers are the header contract's, whose meaning this is (the site does not provide what the included file
  needs); a header-declared variable keeps the header's message and tip ("Variable $x of included file h.php is not
  defined." / "The header of the included file declares it on line N."), so the message says which kind of
  requirement it is, and a declared variable is never reported twice. "Guarded" is what PHPStan's own
  `variable.undefined` rule (`DefinedVariableRule`) skips: `isset()`, `empty()`, the left side of `??` and `??=`, an
  assignment target (`Scope::isInExpressionAssign()`, `Scope::isUndefinedExpressionAllowed()`); the package's read
  sets are not used for it, since they count a guarded read as a read (it must still receive the value). Only reads at
  the top level of the included file count (a function, method or closure the file declares has its own scope);
  `$this` and superglobals are never requirements. Transitive: a file that passes a variable on to a file it includes,
  without certainly defining it, requires it too (the walk of a context collects the requirements of the contexts it
  includes), and the include site in such a file is not reported when the including file is itself include-only and
  reached, the site is at its top level and its entry does not certainly define the variable: the gap is reported at
  its own includers. Outputs of earlier includes and `@var-out` declarations define the variable (they are in the
  scope). Bootstrap includes are not exempt: the exemption of bootstrap includes concerns `variableDefinedByInclude`
  only, as before. As built: the walk of every included context records, at each top-level `Variable` node PHPStan's
  node callback gives, the unguarded reads of variables the context does not certainly define and the scope does not
  define (`SummaryBuilder::requireRead()`), and at each top-level include site the requirements of the target's
  context the context does not certainly define (`passOnRequirements()`). They are the context result's `requires`
  (name: certain, file, line of the first read; part of the `exit:<file>@<context>` value, so the includers are
  re-analysed when they change); the summary keeps the own reads of its entry's walk (`requirements`, part of the
  `entry:<file>` value) for the drop below. `IncludeHeaderRule` reports them at the site from the site's context
  (`IncludeContexts::after()`). Moved expectations when built: `Rule\IncludeHeaderRuleTest` gained `Included file
  …/hidden.php reads $hidden, which is not defined here.` at `header.php:17`, the include inside `function load()`,
  whose local scope has no `$hidden` (true positive); `Integration\CombinedExtensionsTest`'s `app/MenuControl.php:13`
  included `legacy/widget.php`, which reads `$title`, from a method without `$title` (true positive), so the fixture
  assigns `$title` before the include.
- **A read the file itself may have defined before is its own, not a requirement** (2026-11-29, coordinator's default,
  reported 2026-11-29, owner-confirmed 2026-12-04; refines the ruling above). A file that defines the variable itself on some paths before an
  unguarded read (the reference application's bootstrap defines `$project_id` only when a project is selected and
  later reads `$_GET['project_to_login'] ?? $project_id`) has a possibly undefined read of its own: PHPStan's in-file
  `variable.undefined` ("Variable $project_id might not be defined.") is kept, not dropped, and no include site is
  reported. A read is a requirement only when the file never defines the variable before it on any path, so the
  value can only come from an includer. The mixed case, an includer that defines it at some sites (or maybe defines
  it) and a file that defines it on some paths, is still the file's own report. The right-hand side of `??` is not
  guarded (`??` guards its left operand only): `$_GET['x'] ?? $needed` reads `$needed` unguarded, so with no
  definition in the file it is a requirement, and PHPStan reports it in a file nobody includes. As built
  (`SummaryBuilder::requireRead()`): a read PHPStan's scope sees possibly defined is the file's own when the walk has
  met a top-level write of the variable before it (a `VariableAssignNode`, by-reference arguments included), or when
  the context does not have the variable at all and no unresolved include may have run (then only the file's own
  paths, or what an include of it defined, can have defined it); a read the scope sees undefined is a requirement
  (nothing on its path defined it). Approximation: where the site maybe defines the variable, a write before the read
  in the walk's order counts even when it is on a branch that does not lead to the read (`if ($c) { $x = 1; } else {
  echo $x; }`: the file's own report, not a requirement); kept as built (2026-11-30, owner: "Leave it"). Pinned by `Rule\IncludeRequirementRuleTest` and
  `Rule\IncludeRequirementIgnoreTest` (`Fixtures/Requires`: `self.php` defining `$project` on some paths, included
  with and without a maybe-defining site, keeps PHPStan's one finding and reports no site; `need.php` reading
  `$_GET['x'] ?? $needed` before its own `$needed = 1;` is a requirement at both its sites). No expectation moved.
  On the reference application (the standalone build of `../spring-slot3`, scratch `sp20/count`): the requirement
  findings went from 106 to 8. The 93 sites of `template/init.php`'s `$project_id` collapse to PHPStan's one in-file
  finding, and 5 more reads are the file's own for the same reason (`index_settings.php`'s `$total_points`,
  `new_publishing.php`'s `$date_difference_radio`, `form_update.php`'s `$description` and `$subtraction_array`,
  `overview_subitem_reservations.php`'s `$lockInputValue`: each defined by the file in a branch or a loop before the
  read). The 8 left are reads of variables the file never defines, which the includer defines on some paths only:
  `$show` at `form_edit.php:1499`/`:1501` (defined only with `?show=` or `?hide_all=`), `$date_difference_disabled`,
  `$audio_disabled`, `$form_reward`, `$sm_array` at `overview.php:1957`/`:1959` (defined only under `$new_publishing
  == 1`) and `$skEmploymentType` at `overview.php:1959` (defined for a Slovak project outside the coordinator and
  revision tabs, read for any Slovak project).
- **No double report** (2026-11-29). Inside an included file that is include-only and reached (it has includer
  contexts: `FileSummary::$included`), PHPStan's own `variable.undefined` on a top-level read of a variable that is a
  requirement of the walk PHPStan's analysis of the file mirrors (the walk of its entry, the union of its contexts) is
  dropped (`Rule\RequirementIgnoreExtension`): each includer lacking the variable is reported at its site instead, or,
  passed on, at its includers'. An include-only file no walk reached (analysed with no includer context), an entry
  point and an entry script keep PHPStan's report. A read the file makes undefined itself (`unset($x); echo $x;` with
  every includer passing `$x`) is not a requirement (the context defined it certainly) and keeps PHPStan's report.
  Known imprecision: the drop is by variable name per file, so where one variable is both a requirement and, on
  another path, unset by the file itself, PHPStan's report of the latter is dropped too.
- **A header variable nothing reads is reported on its tag** (2026-11-25, owner: "Keep it per tag, always on.").
  `orisai.spaghetti.headerVariableUnused`, once per tag on the tag's line, in the weaker tier of findings (a tag that
  does nothing, not a bug): the included file, and every file it includes at its top level, transitively, never reads
  the variable's value (at the top level, through a closure's `use` or an arrow function, through `global` or
  `$GLOBALS['x']` in a function or method it declares); a variable only assigned, unset or named by a PHPDoc tag is
  not read, a file included from a function does not see the top level, and where a file reads by name (`extract()`,
  `$$name`, …) nothing is reported. With the ruling above, such a tag gives both this finding and the contract
  findings of the include sites that violate it, as intended: while the tag declares the variable, the includers must
  pass it. The read flags are part of the `header:<file>` value.
- **A call of a dynamic name does not read by name** (2026-11-25, owner: "Drop it"). PHP refuses a dynamic call of
  `extract()`, `compact()`, `get_defined_vars()`, and of `parse_str()`/`mb_parse_str()` with one argument and `assert()` of a string (PHP 7.4: a warning, the call does
  nothing; PHP 8: an `Error`), so `$callback()` reads only `$callback`. The exception PHP makes is kept:
  `call_user_func()` and `call_user_func_array()` of a literal name of such a function compile as a direct call and
  see the caller's scope, so they read every variable (pinned on 7.4 and 8.4 by `Behaviour\DynamicCallBehaviourTest`).
- **The package's rules are always on** (2026-11-28, owner, on `headerVariableAssignType`: "Always on, extensions are
  for users that want extra strictness."). A rule of this package is not gated by PHPStan's level; the new
  `orisai.spaghetti.headerVariableAssignType` is registered as the others are.
- **What an included file gives its includers: both an automatic check and declared outputs** (2026-11-28, owner: "Can
  we adopt both? We want the full analysis out of the box so we don't miss anything, but param-out as a deliberate
  interface tightening what we deliberately allow would be useful too."). Out of the box, every variable an included
  file writes is an output and only the surprising ones are reported, in the weaker tier: a variable not defined in
  the includer before the include, which the includer reads afterwards, at an include that is not a bootstrap
  include. Deliberately, a header may declare outputs after PHPStan's `@param-out` (working name `@var-out Type
  $name`): the file must leave the variable with that type on every path back to the includer, the includer sees the
  declared type, and once a file declares any output its outputs are closed: a new variable it defines that is not
  declared and that an includer reads is reported at that include, with certain wording, bootstrap or not. A file
  without `@var-out` keeps the automatic check.
- **Declared outputs, as built** (2026-11-28, the coordinator's reading of the ruling above, after PHPStan's
  `@param-out`; **to be confirmed by the owner**). The tag is `@phpstan-var-out Type $name` or `@var-out Type $name` in
  the header doc block (the `@phpstan-` spelling wins for the same variable, as everywhere in the package). On every
  path back to the includer (each top-level `return`, the end; a path ending in `exit`, `die` or an uncaught throw does
  not return) a declared output must be defined with a subtype of the declared type: `headerOutputUndefined`,
  `headerOutputPossiblyUndefined` (weaker), `headerOutputType`, reported in the included file at the `return` or the
  last statement (superseded 2026-11-29 for where an output is checked and reported: "A declared output is checked
  where the file goes back to its includer, with PHPStan's type", below). An assignment of an output is checked
  against the out type at the assignment (`headerOutputType`),
  as PHPStan's `ParameterOutAssignedTypeRule` checks a `@param-out` parameter. A wrong last assignment is reported
  once, at the assignment (2026-11-28, owner: "Assignment only"; PHPStan reports both): the finding where the file
  returns is dropped when every part of the exit type the declaration does not accept (`TypeCombinator::remove()` of
  the declared type) is accepted by the union of what the file's reported assignments of the output gave beyond the
  declared type; it stays where no reported assignment explains it (an input's type left on a path through a join, an
  input never assigned, an assignment of `mixed` that is not reported). An input that is also an output (`@var int $count` and `@var-out
  string $count`) has the in-type on entry and the out type for its assignments and at the exit, as a by-reference
  parameter with `@param-out`; an input that is not an output keeps `headerVariableAssignType`. The includer sees
  exactly the declared type, certain, not the narrower inferred one (as a caller sees a `@param-out` type): the
  contract is stable when the file's body changes, at the cost of precision the declaration does not state. Closed
  outputs: at an include of a file declaring any output, a variable the include defines that the includer did not
  define before, that the header declares neither as output nor as input and that the includer reads afterwards is
  reported (`undeclaredIncludeOutput`, certain wording), bootstrap include or not; `variableDefinedByInclude` is not
  reported for such a file. A tag on a file nobody includes does nothing. PHPStan reports an unknown `@phpstan-` tag
  (`phpDoc.phpstanTag`, its `InvalidPHPStanDocTagRule`); the package drops that one error for `@phpstan-var-out` on the
  header statement only (superseded 2026-11-29: the tags are header-only, PHPStan's error is dropped everywhere,
  below).
- **A declared output is checked where the file goes back to its includer, with PHPStan's type** (2026-11-29, owner:
  "I'd report the var-out if it does not match what phpstan thinks is there. Keep narrowing on inline var annotations
  and asserts, phpstan might have its own rules for it and I'd rather not invent another way of narrowing or duplicate
  any of its checks. mixed might stay as is - it is up to user to enable the mixed checking. And I am thinking it would
  make sense to make var-out header-only instead of being inline and validate it against the last writes before a
  stopping point. By stopping point I mean last write to a variable, including conditional and writes in a loop and
  writes before a throw, return etc. Report at the writing line that it does not match header. Report in var-out when
  it is not in header and ignore it. This would match a method with a return type, it also declares contract in a
  header"; supersedes in "Declared outputs, as built" the check at the assignment and "A wrong last assignment is
  reported once, at the assignment"). The stopping points are the end of the file, each top-level `return`, and each
  top-level `throw` statement (also in a top-level branch, loop or `try`) that no top-level `try` catches (an
  includer may catch it and continue in the same scope; which `try` catches it: below). Not stopping points: `exit`/`die`, a call that never returns
  (`never`: PHPStan ends the path, like `exit`), an exception a call throws (as a method's return type is checked at
  its `return` statements only). At each stopping point the output's type in PHPStan's scope there, with all of
  PHPStan's narrowing (`assert()`, an inline `@var`, conditions, by-reference out types), is compared with the
  declared type, `RuleLevelHelper::findTypeToCheck()` as PHPStan's `ParameterOutTypeCheck` does (so `mixed` only with
  `checkExplicitMixed`/`checkImplicitMixed`: the owner's "mixed might stay as is", pinned at the stopping point with
  both settings by `Rule\HeaderOutputStopsRuleTest` and `HeaderOutputStopsExplicitMixedRuleTest`, `$id =
  $_GET['id'];`). An assignment is no longer checked by itself (`headerVariableAssignType` stays for inputs that are
  not outputs): `$result = 'one'; $result = 1;` with `@var-out int $result` is clean, and `$row =
  DateTime::createFromFormat(…); assert($row !== false);` with `@var-out DateTime $row` is clean (it was reported at
  the assignment). As built: `HeaderOutputEndCollector` (end marker, top-level `Return_`, top-level `throw` statement)
  records each stopping point's findings with its position and PHPStan's type; `HeaderOutputAssignCollector` records
  every top-level write of an output (line, position, assigned type) through `HeaderAssignmentCheck::outputWrite()`;
  `HeaderOutputCaughtCollector` (on `FileNode`) the positions of the `throw` statements a top-level `try` catches;
  `HeaderOutputEndRule` attributes. No new notion of a write: the typed writes (`VariableAssignNode`).
- **A wrong type is reported at the writes that give it** (2026-11-29, owner, above: "Report at the writing line").
  For a stopping point whose type the declaration does not accept, the part not accepted (`TypeCombinator::remove()`
  of the declared type) is attributed to the top-level writes of the output (`VariableAssignNode`s, the package's
  typed writes: assignments, operator assignments, offset writes, destructuring, `foreach`, `catch`, by-reference
  arguments PHPStan writes back) that reach the stopping point (below) and whose assigned type is not accepted and
  still
  carries some of that part (`TypeCombinator::intersect()` not `never`, so a part a later narrowing removed does not
  count): one `headerOutputType` per write line and output, the first stopping point naming it: "Variable $label
  declared as output by the file header expects string, string|false given at the throw on line 24, written here."
  When no write explains it (the incoming value never written, a join), it is reported at the stopping point ("…
  expects string, int given at the end of the file."). Undefined and possibly undefined outputs
  (`headerOutputUndefined`, `…PossiblyUndefined`) are reported at the stopping point, also at a `throw` ("… is not
  defined when the file throws."). Moved expectations when built: `Rule\HeaderVariableAssignTypeRuleTest` lost
  `$total` (`inout_bad.php:7`), `$result` (`bad.php:8`), `$wrong` (`bad.php:13`) at the assignment;
  `Rule\HeaderOutputEndRuleTest` reports `$total` and `$wrong` at their write lines ("… given at the end of the file,
  written here."), `$m`, `$n` stay at the end (unattributable).
- **A `throw` is caught only by a `catch` that accepts its class** (2026-11-29, coordinator's default, reported
  2026-11-29, owner-confirmed 2026-12-04; replaces "whatever the caught class" of the stopping points as first built). A top-level `throw`
  statement inside a top-level `try` is not a stopping point only when a `catch` of an enclosing `try` accepts the
  thrown class, as PHPStan decides a catch: the thrown expression's type in PHPStan's scope against the catch's
  classes (a class that accepts the whole type catches it, one that accepts a part catches that part, the rest goes
  on); what the innermost `try` does not catch goes on to the next enclosing one, and what none catches is a stopping
  point. A `finally` does not catch; a `throw` in a `catch` or `finally` block is outside its own `try`. `try { throw
  new LogicException(); } catch (RuntimeException $e) {}` is a stopping point, `throw new UnexpectedValueException()`
  there is not, `throw new Exception()` under `catch (RuntimeException | LogicException $e)` is (an `Exception` may
  be neither). As built: `HeaderOutputCaughtCollector` records each such `throw` with the catch classes of its
  enclosing tries, innermost first (the names PHPStan's name resolution gives), `HeaderOutputEndCollector` the thrown
  type at the `throw`, and `HeaderOutputEndRule` matches them (`ObjectType::isSuperTypeOf()`,
  `TypeCombinator::remove()`). Pinned by `Rule\HeaderOutputCaughtRuleTest` (`Fixtures/Caught`); no expectation moved
  (`Fixtures/Stops` catches the `RuntimeException` it throws).
- **A `throw` expression is a stopping point** (2026-11-30, owner: "Add it"; extends the stopping points above).
  A `throw` expression inside a statement at the file's top level, or inside a top-level statement's condition (`$x =
  $input ?? throw new E();`, `$a ?: throw …`, `if ($ok || throw …)`, a `match` arm) is a stopping point like a
  `throw` statement, with the same rule for a `catch` of an enclosing top-level `try` (it is caught only by a `catch`
  that accepts its class) and the outputs' types in PHPStan's scope at the expression (the right side of `??` sees
  the left side null). A `throw` in a closure or an arrow function (`fn () => throw …`) is not: its body is not the
  file's top level. PHP 8.0 syntax; the package's sources stay PHP 7.4 (they only name PHP-Parser's `Expr\Throw_`,
  which PHP-Parser 5 gives for a throw statement too), PHPStan's parser reads the fixture on PHP 7.4 as well (the
  fixture scans of `Typing\MarkerTortureTest` and `Typing\ContextTypeInferenceTest` pass there), and the rule test is
  skipped below PHP 8.0. As built: `HeaderOutputEndCollector` takes each `Expr\Throw_` (the statement form included;
  until 2026-11-30 through a `Rule\HeaderOutputThrowCollector` of its own), not the statement form itself;
  `HeaderOutputEndRule` takes the stopping points in the order of the file (a write is reported with the first
  one it reaches); `HeaderOutputCaughtCollector` finds the throws of each top-level statement outside its nested
  statements, functions and classes. The known limit as first built (a write in the same statement before the throw
  expression, `($row = f()) || throw …`, counted only after the statement) is closed (2026-11-30, below). Pinned by `Rule\HeaderOutputCaughtRuleTest::testAThrowExpressionAtTheTopLevelIsAStoppingPoint`
  (`Fixtures/ThrowExpression`: after `??`, `?:` and `||`, uncaught by a non-matching `catch`; not in an arrow
  function, not under a matching `catch`). No expectation moved.
- **A write in the statement of a `throw` expression, before it, reaches it** (2026-11-30, owner: "At least document
  it. Is that a limit of phpstan or why do we have that?"). The answer: the package's own, not PHPStan's. PHPStan's
  node callback delivers the `Expr\Throw_` node with the scope of that point: the left operand of `||` already
  assigned and narrowed (in `($row = DateTimeImmutable::createFromFormat('Y', $input)) || throw …` the type of `$row`
  at the throw is `false`, and so the finding said "false given"). What lagged was the package's writer markers
  (`Typing\OutputWriters`), statements inserted after top-level statements: at a point inside an expression
  `Seed::writer('<name>')` still held the writes from before the statement, so the wrong type was attributed to an
  earlier write (`$row = false;` the line before) or to none ("… given when the file throws."). Fixed in the package:
  the parse gives each `throw` expression the writes of its own statement made before it on its path, in PHP's order of
  evaluation, and the stopping point applies them over the scope's writers: a write made on every path to the throw
  replaces the earlier ones (the left operand of `||`, `&&`, `and`, `or`, `??`; a ternary's condition and the branch
  the throw is in; a `match`'s subject and the conditions of the arms before the throw's arm), one that may not be
  made adds to them (the right operand of `$a = f() and $b = g() or throw …`: `$b`'s earlier write still reaches). The
  same evaluation order makes a statement's conditional write add its position after the statement instead of
  replacing (`$input === '' || $c = 1;` keeps `$c = 'early'` reaching the end). Remaining limit, documented: in a
  `for` header a throw sees only the writes of its own expression list before it (not the init writes from the
  condition on the first iteration), and an include inside an expression is not a write (its effects are not applied
  at all). Pinned by `Rule\HeaderOutputReachRuleTest::testAWriteBeforeAThrowExpressionInItsStatementReachesTheThrow`
  (`Fixtures/ThrowWrites`: `||`, `and`/`or`, a `match` arm, a nested ternary, a conditional statement write). No
  expectation moved; on the new fixture the code before reported `$row` at `$row = false;` (`writes.php:12`), `$a` at
  `$a = $b = false;` (`:15`), `$m` and `$t` unattributed ("… given when the file throws.", `:19`, `:24`) and `$c`
  unattributed at the end (`:26`); now `$row` at `:13`, `$a` and `$b` at `:16` and `$b` also at `:15`, `$m` at `:19`
  and `$t` at `:24` ("written here"), `$c` at `:25`.
- **The writes that reach a stopping point are PHPStan's flow, not the source order** (2026-11-29, coordinator's
  default, reported 2026-11-29, owner-confirmed 2026-12-04; replaces the source-order approximation of the ruling above, under which a write
  before the stopping point in the source counted). A write reaches a stopping point when some path from it gets
  there without another write of the variable: a write whose every path ends in `exit`/`die` or a call that never
  returns, or that is overwritten on every path before the stopping point, does not reach it and is not reported
  (`if ($c) { $row = null; exit; } $row = fetch();` with `@var-out Row $row` and `fetch(): ?Row` reports only the line
  of `$row = fetch();`); a write after the stopping point in the source that reaches it on a later iteration of a loop
  does (a `return` in a `foreach` body reached with the previous iteration's write). As built (`Typing\OutputWriters`,
  PHPStan's own machinery): in a file whose header declares outputs, the parse inserts a marker after each top-level
  write of an output (at the start of a loop's or an `if`'s body for a write in its header, of a `catch` body for its
  variable), whose effect makes the type of `Seed::writer('<name>')` the write's position (`0` at the file's start);
  PHPStan's scope at the stopping point then holds the union of the positions of the last writes on its paths, with
  its handling of `exit`, `never`, loops and `try`. A variable passed to a call (by reference or not: the marker does
  not resolve the callee) adds its position to the ones before instead of replacing them, so it never hides an earlier
  write. Where PHPStan generalised the positions (a loop it did not converge on), the source order is used again.
  Known limits as first built (both closed on 2026-11-30, below): a write inside an `elseif` or `switch` condition
  counted only after the statement, not inside its bodies; an include whose target writes the output did not replace
  the writes before it. Pinned by
  `Rule\HeaderOutputReachRuleTest` (`Fixtures/Reach`: writes ending in `exit` and in a `never` call, a write
  overwritten in both branches, a variable passed to `strlen()`, a loop write after a `return`). No expectation moved.
- **An include that writes an output is the last write** (2026-11-30, owner: "Fix that"; closes the two known limits
  above). `$row = null; include 'fill.php';` where `fill.php` assigns `$row`: a wrong type at a stopping point was
  attributed to `$row = null`. Now the include site is a write of every output its targets (may) write: certainly
  written by every target on every path back to the includer (the target's `certainWrites` or a declared `@var-out`
  of it, a target that certainly runs there, every target of the site, no path string naming a missing file) it
  replaces the writes before; possibly written (some target may write it: in its write set, or it writes by name) it
  is added to them, so both the earlier write and the include reach. The message at the site names the targets, the
  tip says the line is in them: "Variable $row declared as output by the file header expects int, int|null given at
  the end of the file, written by included file fill.php." ("… written by included files fill.php, either.php." for a
  conditional target), tip "… The line of the write is in the included file." (superseded on 2026-11-30: the message
  names the lines, below). The type attributed to the site is the
  join of the targets' exits for the variable. An include the package cannot follow is not such a write (as before:
  it gives no exit). Also a write in a condition now counts inside the bodies it leads to: an `if` condition's at the
  start of the `elseif` and `else` bodies too, an `elseif` condition's at the start of its own body and of the later
  ones, a `switch` subject's before the statement (it is evaluated before any case, and a marker at a case's start
  would hide a write of the case falling through into it). As built: the same marker mechanism as before
  (`Typing\OutputWriters`): the parse tags each include statement of a file declaring outputs with the output names,
  and the effect of its leave marker (`SeedEffects::wroteByInclude()`, with the scope before the include's effects,
  so a `_once` flag still says whether the target runs there) sets `Seed::writer('<name>')` to the include's position,
  replacing or adding; `Rule\HeaderOutputIncludeCollector` records the site's writes (line, position, the exits' type,
  the targets) for `HeaderOutputEndRule`. (That an include the package cannot follow is no such write is superseded
  on 2026-11-30, below.) Pinned by `Rule\HeaderOutputReachRuleTest::testAnIncludeIsTheLastWriteOfWhatItsTargetsWrite`
  (`Fixtures/IncludeReach`). No existing expectation moved; on the new fixture, run against the code before: `$row`
  was reported at `$row = null;` (`out.php:7`), `$either` unattributed at the end (`:12`, "… at the end of the
  file."), `$cond` and `$switched` unattributed at their `return` statements (`cond.php:11`, `:18`, "… when the file
  returns.": the condition's write did not reach them), `$maybe` at `$maybe = null;` (`out.php:9`) only; now `$row` is
  at the includes (`out.php:8`, and `:12` for the conditional include of `fill.php`), `$either` at the include
  (`:12`), `$maybe` at `:9` and at the include of `maybe.php` (`:10`), `$cond` at the `elseif` (`cond.php:10`),
  `$switched` at the `switch` (`:14`).
- **An include the package cannot follow is a possible write of every declared output** (2026-11-30, owner:
  "Alright"; supersedes "An include the package cannot follow is not such a write" above). An include whose path is
  not discoverable (`includeNotDiscoverable`) or names no file (`includedFileNotFound`) may define anything (the ruling
  "After an include the package cannot follow, nothing is certainly undefined"), so in a file declaring outputs it is a
  write of each of them that may happen: it is added to the writes reaching the stopping points after it (never
  replacing them), with the type `mixed`, and a wrong type there is reported at the include too: "Variable $row
  declared as output by the file header expects int, null given at the end of the file, possibly written by an include
  the package cannot follow." (the header's tip, no "line in the included file"). Exactly where the downgrade's flag is
  set: an include of a file outside the analysed paths without declared outputs does nothing (ruling of 2026-11-28),
  a `require` of a missing file ends the path, and a site of which only some path strings name no file is not such an
  include (no flag). The undefined outputs after it stay as the downgrade makes them (`headerOutputPossiblyUndefined`
  at the stopping point). As built: `SeedEffects::includeWrites()` gives such a site every output name, possible,
  `mixed`, without targets (null), so the leave marker adds its position to `Seed::writer('<name>')` and
  `HeaderOutputIncludeCollector` records it. Pinned by
  `Rule\HeaderOutputReachRuleTest::testAnIncludeThePackageCannotFollowPossiblyWritesEveryOutput`
  (`Fixtures/UnresolvedReach`: a path not discoverable twice, a missing file, a file outside the analysed paths); no
  expectation moved; on the new fixture the code before reported only the writes before the includes (`out.php:7`,
  `gone.php:3`, `outside_page.php:3`), now also the two includes of `$path` (`out.php:8`, `:10`) and the missing file's
  (`gone.php:4`).
- **The writes that reach a stopping point are the tracing core's control flow** (2026-11-30, migration step 3 for this
  package; replaces the marker mechanism of the three rulings above, whose user-visible answers stay but where the
  core's facts correct them). `Typing\OutputWriters` (the writer markers, `Seed::writer()`, the throw writes computed
  at parse time) is deleted; the reaching writes are `ControlFlow::reachingWrites($stop, $name, $assumptions,
  throughs: true)` of the file's top level at the scope tier, fed by the analysis' own walk (`ScopeFeed` in
  `HeaderOutputEndCollector`). What stays PHPStan's: whether a stopping point is reached, the output's definedness and
  type there, the assigned types of the writes. What the package states through `Assumptions`: per include site and
  output, CERTAIN where every target writes it on every path, POSSIBLE where one may or the package cannot follow the
  include, NEVER otherwise (the rulings above, unchanged); per by-reference argument, CERTAIN where PHPStan's own model
  writes it back without an out type (`sort()`, `array_push()`: the scope tier says may-write POSSIBLE with a CERTAIN
  read, i.e. a `readsArgument` parameter) — the ruling "a by-reference argument is a certain write only where the
  callee promises it" below, kept over the core's proposal to leave such writes possible; an out type, `@param-out` or
  a parameter-out extension is CERTAIN at the scope tier already; a by-reference parameter without one
  (`getimagesize()`'s `$image_info`, a user function without `@param-out`) stays POSSIBLE. Corrected answers (the
  pins of `HeaderOutputReachRuleTest` flipped): `unset()` ends the write before it (`$gone = 1.5; unset($gone);
  similar_text('a', 'b', $gone);` blames line 7 only, was 5 and 7); `??=` is a possible write (`$title ??= 'none'`
  after `$title = … ? 1 : null` blames line 5, was nothing named); a binding (`$alias = &$bound`, `static $s`,
  `global $g`) is the reaching write of what it binds, named at its line with a new wording ("…, bound here.", it has
  no assigned type of its own; the culprit written through the alias needs identity, the core's step 6; owner-confirmed 2026-12-04:
  the binding line is named "bound here" until identity can blame the real write); a property
  write on an undefined variable reaches (no visible change: definedness is PHPStan's); a `match`'s first arm condition
  always runs (no visible change on the fixtures); a by-value argument is no write (the marker added every variable
  passed to any call; invisible, no `VariableAssignNode`); a call that never returns ends its path at the scope tier
  (PHPStan's flow ended it already). **Appends** (coordinator's default, reported to the owner, owner-confirmed 2026-12-04): `$seen = []; $seen[] =
  $x;` both reach with `$throughs` (the append is a write through the defined array); the append is blamed when its
  assigned type carries the offending part, the base write only when its own does (the type-carrying filter decides,
  as for any write). Differential before the deletion (old markers against the new queries, every stopping point
  and output of every fixture directory with a `@var-out` header, 116 on PHP 8.4, 95 in the PHP 7.4 profile's suite):
  12 differences, all in the classes above plus one tier difference (`foreach ([1, 2] as …)` after `$total = 0`:
  PHPStan knows the loop runs, the syntax tier does not, so `$total = 0` reaches too; blamed only if its type carried
  the offending part); user-visible: the three flipped pins only. Pinned by `Seam\OutputFlowsTest` (`sort`,
  `preg_match`, `getimagesize`, a user function with and without `@param-out`, a `never` call) and
  `Integration\HeaderInvalidationTest::testEditingWhatAnIncludedFileWritesChangesTheIncludersAttribution`.
  **Dead branches and loops that run** (2026-11-30, the core's step 5; coordinator's default for the PHPDoc question,
  reported to the owner, owner-confirmed 2026-12-04: the attribution follows the project's `treatPhpDocTypesAsCertain`): the collector hands the core every node of the top level, so a condition
  PHPStan decides removes the dead way and a loop PHPStan knows runs loses its zero-iteration way (`$total = 0; foreach
  ([1, 2] as $v) { $total += $v; }` reaches the loop's write only: the tier difference above is exact). A decision only
  PHPDoc types make (`is_string($s)` of a header's `@var string $s`, PHPStan's "Because the type is coming from a
  PHPDoc" tip) removes its dead way only when the project sets `treatPhpDocTypesAsCertain` (PHPStan's default `true`):
  the attribution agrees with what PHPStan reports of the same file (the core's `ScopeFeed` takes the parameter and
  `ScopeFacts::flow()` follows it by default since core `c93d702`; the package passed it explicitly until 2026-12-04,
  same answers). Pinned by `Seam\OutputFlowsTest` and `Seam\OutputFlowsNativeTypesTest`
  (`Fixtures/Flow/decided.php` under both settings). Moved expectation: `ThrowWrites/writes.php`'s `$input === '' ||
  $c = 1` on line 26: line 16's `strpos()` made `$input` a non-falsy string (PHPDoc types; PHPStan reports "Strict
  comparison … will always evaluate to false" there), so the right side always runs and line 25's `$c = 'early'` no
  longer reaches the end; PHPStan's scope still gives `int|string` (its `||` keeps the dead side's scope), so the finding
  stays, at the end, with no write named (was line 25, "written here"). Kept (2026-12-04, owner: agree): the type
  PHPStan's scope gives at the end is reported although PHPStan calls the condition always false; PHPStan's side is
  in [phpstan-upstream.md](phpstan-upstream.md) (unchanged on 2.4.0).
  **A stopping point the facts prove unreachable reports nothing** (2026-11-30, coordinator's default, reported to the
  owner, owner-confirmed 2026-12-04): PHPStan's walk visits a `throw` in a dead arm (`$input ?? throw …` after an earlier
  `$input ?? throw …` made `$input` non-null; `if (!is_string($s)) { throw …; }` of a header's string), where the core's
  reaching set is empty. Where `ControlFlow::runs()` is NEVER at the tier the project's `treatPhpDocTypesAsCertain`
  selects (`FileFlow::neverRuns()`), no finding of a declared output is reported there (a wrong type at a throw that
  can never run would be a false finding); a stop dead only by PHPDoc types under `treatPhpDocTypesAsCertain: false`
  stays reported. Moved expectation: `HeaderOutputCaughtRuleTest`, `ThrowExpression/throws.php` line 25's throw (line
  7's `??` made `$input` non-null, natively too): its "written here" on line 23 is gone. Pinned by
  `HeaderOutputCaughtRuleTest` and `HeaderOutputCaughtNativeTypesRuleTest` (`Fixtures/DeadStops`: nothing under
  PHPDoc-certain types, the finding at line 6 without).
  **An include the package knows never returns ends its path** (2026-12-04, coordinator's default, reported to the
  owner; the core's terminating operations, `454d476`): where the package types an include as an explicit
  `never` (`IncludeTypeExtension`: every target's top level certainly ends in `exit`, a `never` call or a throw on
  every path, its summary's `includeType` `never`; a `require` of no file), PHPStan's walk already ends the path there
  (the statements after it are unreachable, so no requirement, no stopping point and no write after it is judged);
  the collector now states it to the core too (`FileFlow::assumeTerminating()`,
  `Assumptions::withCall($include, CallEffect::unknown()->terminating())`, the flow asked with it), so a write before
  it no longer reaches a later stopping point through it. Without a class the include is a never-returning operation;
  its implicit throw edge into an enclosing `catch` stays (`try { $caught = 'caught'; require 'throws.php'; } catch
  (RuntimeException $e) {}` still blames line 29: PHPStan's scope takes the catch too). The thrown class of a file
  that always throws is not carried by the summaries, so a `catch` of another class is not told apart. Moved
  expectation: none in the suite; new pins `HeaderOutputReachRuleTest::testAnIncludeThatNeverReturnsEndsThePath`
  (`Fixtures/TerminatingInclude/writes.php`: `$left = 'stopped'; require 'die.php';` in a branch on lines 17–18 was
  blamed at the end, "written here", line 17; now only line 15) and
  `…::testNothingAfterAnIncludeThatNeverReturnsIsJudged`, `IncludeRequirementRuleTest::testNoReadAfterAnIncludeThatNeverReturnsIsARequirement`
  (`ends.php`: `$after` read after `require 'die.php'` is no requirement, `$before` is).
  **A file that always throws carries the thrown classes** (2026-12-04, owner: "Add it", to tell `try { require
  'throws.php'; } catch (OtherException $e) {}` apart from a matching catch). The summary of a file whose top level
  never returns (`includeType` `never`) records how every path ends, per context and for the file
  (`FileSummary::$ends`, `Result['ends']`, `Typing\IncludeEnds`): `''` for an `exit`, a call PHPStan types as an
  explicit `never` or a `require` of no file; otherwise each class a `throw` leaves the file with, as PHPStan types the
  thrown expression (a rethrown caught variable keeps the catch's class; a union gives each class; a type with no
  class, `Throwable` included, gives `Throwable`, i.e. any), less what an enclosing top-level catch of the file
  accepts (`Includes\TopLevelTries`, PHPStan's catch decision as for the stopping points); through an include that
  never returns, its targets' ends (several targets: it never returns only when none does, the ends are the union),
  less the file's own catches around it. Over-approximation: PHPStan walks an `if` whose condition is always false, so
  a throw there adds its class (`context.php` with `$flag` false keeps `LogicException`): a class too many, never one
  too few. The collector states it to the core: `terminating($class)` where every path throws one class, else
  `terminating(null)` (an exit, or several classes: the core takes one class). **What it changes: nothing yet, every
  finding stays** (`HeaderOutputReachRuleTest::testACatchAroundAnIncludeThatAlwaysThrowsIsReachedWhateverItsClass`,
  `IncludeRequirementRuleTest::…WhateverItsClass`, `IncludeDefinedVariableRuleTest::…WhateverItsClass`,
  `Fixtures/ThrowingInclude`: a matching catch, a catch of a supertype, a non-matching one, `Throwable`, an exit-only
  file, two targets of different classes, a transitive throw with a `finally`). Two things decide them and neither
  can be told the class: PHPStan's `IncludeHandler` gives every include an implicit throw point, which reaches every
  catch (also after `exits.php`), so a read in the catch is a requirement, a write there a closed output, and the
  output's type at the end carries the catch path; and the core keeps the include's throw edge into every catch
  whatever the class (`ControlFlow`: a termination replaces the block's successors, never its throw edge), using the
  class only for the stopping point's `getCaught()` by name (exactly the class or `Throwable`: CERTAIN, any other
  catch POSSIBLE, no hierarchy, so `catch (Exception)` around a `RuntimeException` is POSSIBLE). What each would need:
  [follow-ups.md](follow-ups.md#blocked-on-upstream). Pinned by `Summary\IncludeEndsTest`.
  **A by-reference argument without an out type defines the variable** (2026-11-30, the core's step 5 default): after
  `getimagesize('x.png', $info);` no undefined value reaches (`Seam\WriteBackTest`: `$fresh` reaches the call only, a
  call in a branch `0, 60`). Every user-visible consequence checked: definedness at a stopping point stays PHPStan's
  scope (`headerOutputUndefined`/`headerOutputPossiblyUndefined`), which defines the variable after such a call too, so
  wording and tiers agree (`CreatedByReference/created.php`: `$info` defined, no finding, PHPStan's write-back is an
  implicit `mixed`; `$maybe` in a branch "might not be defined"; both with and without `checkExplicitMixed`); the
  reaching set's undefined entry named no write before, so no message changes; the summaries' certain writes and the
  closed-outputs check do not read it (`getimagesize()` stays a possible write, "may be overwritten").
- **The include-site finding names the line in the included file** (2026-11-30, owner: "Alright"; replaces the tip
  "The line of the write is in the included file"). "Variable $row declared as output by the file header expects int,
  int|null given at the end of the file, written by included file fill.php on line 2." Several targets or lines name
  each, at most three in all, then "and N more" ("… written by included files fill.php on line 3, either.php on line
  2.", "… written by included file many.php on lines 3, 7, 11 and 1 more."); a target whose write has no line kept (a
  by-reference argument, a write by name) is named without one; a write by a file the target includes names the
  include's line in the target and where it goes ("… written by included file outer.php on line 2 (an include of
  inner.php).", superseded on 2026-11-30 below: the real line). The tip is the header's alone. What a line is (coordinator's reading, owner-confirmed 2026-12-04): the top-level writes of the
  variable that may be the last one on a path back to the includer, in the order of the statements: a statement that
  assigns, unsets or declares global the variable directly, before any statement that may return, replaces the lines
  before (as an include statement there whose every target certainly writes it, not `_once`); any other write (in a
  branch, a loop, a condition, after a possible return) is added. Kept per file only for what is needed: the names an
  includer declares as outputs (`@var-out`), and transitively the names a file passing them on through a top-level
  include needs, for the files that may write them. As built: the per-file facts keep the write events of the top
  level (`writeLines`: line, name or an include, whether it replaces; the write set's selection records the lines of
  its targets and the include lines), `SummaryBuilder::writeLines()` reduces them after the build into
  `FileSummary::$writeLines` (name: list of line and the files an include there runs, in `header:<file>`, so an
  includer re-analyses when the lines change), and `HeaderOutputIncludeCollector` names them. The summary's size cost,
  counted on the rule fixtures (every directory of `tests/Unit/Rule/Fixtures` built alone): 7 of 122 summaries carry
  lines, 598 of 112,983 serialized bytes (0.5 %), 51–156 bytes for such a file (about 50 bytes per variable and line
  of its own, an include's line adds the absolute paths of its files); a file no includer with outputs reaches costs
  nothing (an empty array). The summary format changes: the store invalidates itself, the facts cache
  (`facts-<salt>`), the walks and the summaries file (`summaries-<salt>`) being keyed by salts that hash every file of
  `src/` (`SummarySalt::parse()`, `'code'`). Moved expectations: `Rule\HeaderOutputReachRuleTest::testAnIncludeIsTheLastWriteOfWhatItsTargetsWrite`
  names the lines (`fill.php on line 2` at `out.php:8` and `:12`, `maybe.php on line 3` at `:10`, `fill.php on line
  3, either.php on line 2` at `:12`) and lost the tip's sentence; `Fixtures/IncludeReach` gained `deep.php`
  (`outer.php` including `inner.php`, and `many.php` writing in four branches).
- **A write through an include is named at its real line** (2026-11-30, coordinator's default reported to the owner,
  owner-confirmed 2026-12-04; replaces "(an include of inner.php)" above). "… written by included file inner.php on line 2,
  through outer.php on line 2." The includes are followed from the site's target at most three deep, the nearest
  include last ("hop4.php on line 2 … and deeper, through hop3.php on line 2, through hop2.php on line 2, through
  hop1.php on line 2." for a write a fourth include further down); an include back into a file already followed ends
  the descent the same way, so a cycle terminates. Lines of one file reached through the same includes share a
  mention ("inner.php on lines 2, 5, through outer.php on line 2"); the limit of three named lines and "and N more"
  counts the real lines. A line marked as going deeper has no decided type, so with the ruling below it is named only
  when no decided line explains the type. As built: `HeaderOutputIncludeCollector` descends through the targets'
  `FileSummary::$writeLines` (tracking each file's header value, so an edit of a file further down re-analyses the
  includer), `HeaderOutputEndRule` renders. Moved expectations
  (`Rule\HeaderOutputReachRuleTest::testAnIncludeIsTheLastWriteOfWhatItsTargetsWrite`): `deep.php:7` now "written by
  included file inner.php on line 2, through outer.php on line 2"; new on `Fixtures/IncludeReach`: `hops.php`
  (`hop1.php` … `hop5.php`, cut after three includes) and `looped.php` (`loop1.php` and `loop2.php` including each
  other with `include_once`: the include back is not named, `loop2.php` line 4 is).
- **One finding for a write and an include the package cannot follow** (2026-11-30, coordinator's default reported
  to the owner, owner-confirmed 2026-12-04; narrows "An include the package cannot follow is a possible write of every declared
  output" above, where both were reported). In `$row = null; include $path;`
  with `@var-out int $row` only the write giving the type is reported, and the include is named in the finding's
  tip: "Variable $row declared as output by the file header expects int, null given at the end of the file, written
  here." with the tips "The header declares it on line 4; …" and "Includes the package cannot follow on lines 8, 10
  may also have written it." (one include: "An include the package cannot follow on line 8 may also have written
  it."). When no write of the file explains the type and only such includes do, one finding stays, at the first of
  them ("… possibly written by an include the package cannot follow.", the others in its tip). As built:
  `HeaderOutputEndRule` sets the includes the package cannot follow apart from the offending writes of a stopping
  point. Moved expectations (`Rule\HeaderOutputReachRuleTest::testAnIncludeThePackageCannotFollowPossiblyWritesEveryOutput`):
  the findings at `gone.php:4`, `out.php:8` and `:10` are gone, `gone.php:3` and `out.php:7` name them in their tip;
  new `Fixtures/UnresolvedReach/only.php` (an output given its type only on entry, two includes of `$path`: one
  finding at line 7, line 8 in its tip).
- **Only the lines whose write carries the offending type are named** (2026-11-30, coordinator's default reported to
  the owner, owner-confirmed 2026-12-04). For `fill.php` = `$part = 1; if ($c) { $part = null; }` included by a file declaring
  `@var-out int $part`: "… expects int, int|null given at the end of the file, written by included file partly.php on
  line 4." (line 2 assigns an `int`, which the declaration accepts). A line is named when the type its write assigns is
  not accepted by the declaration and shares a part with what is (the given type without the declared one, as for the
  file's own writes); a line whose type is not decided (`mixed`, no typed write there: `unset()`, `global`, `static`,
  a target that keeps no line such as a by-reference argument or a write by name) is named only when no decided line
  is, and every line when neither is. As built: the walks record, for the names an includer declares as outputs
  (directly or through top-level includes, `SummaryBuilder::lineNames()`, part of the walk key), the union of the
  types PHPStan assigns on each line (`VariableAssignNode`, the variable's line), in the walk's `lineTypes` as guarded
  descriptions; `FileSummary::$writeLines` carries per line the union over the file's contexts (null for an include's
  line and a line without a typed write); `HeaderOutputIncludeCollector` passes the lines with their types and
  `HeaderOutputEndRule` filters and names them. The size, counted on the rule fixtures (every directory of
  `tests/Unit/Rule/Fixtures` built alone, scratch `sp23/size.php`): 9 of 125 summaries carry lines, 787 → 1,006 of
  115,842 → 116,061 serialized bytes (0.68 % → 0.87 %, +0.19 % in all), about 14 bytes per line for a short literal
  type; the walk cache 160,419 → 164,711 bytes (+2.7 %: the key on every context, the types where an includer needs
  them). Moved expectations: none; new on `Fixtures/IncludeReach`: `part.php` including `partly.php` (line 4 only) and
  `dropped.php` (`unset()` on line 4 not named, lines 2 and 5 are).
- **`@var-out` and `@var-optional` are header-only** (2026-11-29, owner, above: "Report in var-out when it is not in
  header and ignore it"). Either tag (also the `@phpstan-` spellings) in any doc block but the header (an inline doc on
  a later statement, inside a function, method or class) is reported on its line and ignored:
  `orisai.spaghetti.outputTagNotInHeader` / `orisai.spaghetti.optionalTagNotInHeader`, "PHPDoc tag @var-out is only
  read in the file's header doc block; here it is ignored." (`Rule\HeaderTagPlacementRule`, on `FileNode`, every
  file, included or not; a tag is a line of the doc starting with it). PHPStan's own `phpDoc.phpstanTag` "Unknown
  PHPDoc tag: @phpstan-var-out" (and `-var-optional`) is dropped everywhere, so a misplaced tag has one finding, the
  package's; this also closes the known gap of a header kept on a first `foreach`/`static`/`global` statement, which
  kept PHPStan's error (`Integration\OutputTagTest`: the package's `outputTagNotInHeader` replaces PHPStan's error on
  a misplaced `@phpstan-var-out`).
- **An optional input is declared with `@var-optional`** (2026-11-29, owner: "With explicit syntax, yes. Callbacks
  have ?: instead of : for optional parameters. We could do something similar that could not be mistaken for something
  else. Perhaps ?$example ? I don't know whether precedence for this case exists"; the tag is the coordinator's choice
  after the investigation below, reported 2026-11-29, owner-confirmed 2026-12-04). `@var-optional Type $name` (or `@phpstan-var-optional`, which
  wins for the same variable) in the header declares an input the include sites need not define: a site that does not
  define it is not reported (no `includedVariableUndefined` family); a site that defines it, certainly or possibly,
  passes a type checked as for a mandatory input (`includedVariableType`). Inside the file the variable is possibly
  defined with the declared type, whatever the sites pass: an unguarded read is PHPStan's own "Variable $x might not be
  defined." (`variable.undefined`, kept: not a requirement, not dropped), a guarded read or a default (`$x = $x ??
  false;`, `if (!isset($x)) { $x = …; }`) is clean and after it the variable is certainly defined. It may also be an
  output (`@var-out`), it counts as a declared input for the closed outputs, for `headerVariableAssignType` and for
  `headerVariableUnused`. A tag without a type and a variable is `headerOutputInvalid` ("PHPDoc tag @var-optional has
  invalid value ($nothing): it needs a type and a variable.", tip "Declare an optional input of the included file as
  @var-optional Type $name."), an unknown class or an unresolvable type `class.notFound`/`varTag.unresolvableType`, as
  for `@var-out`. Not supported for a file outside the analysed paths (its header's `@var-optional` is ignored there).
  The syntax investigation (PHPStan 2.3.6 and 2.3.7, the same results on both; a header doc of each candidate on a file
  read in an `echo` and a `??`, analysed by PHPStan alone at level max):

  | Candidate | PHPStan's own findings | How PHPStan types the variable | Package can read it | Mistaken for nullable |
  |---|---|---|---|---|
  | (a) `@var bool ?$name` | `varTag.noVariable` "PHPDoc tag @var does not specify variable name." (the parser reads `bool` with no variable and `?$name` as the description) | not declared: "might not be defined", `mixed` | only by its own text parsing, against PHPStan's reading | yes: `?` before a name reads as `?Type` |
  | (b) `@var bool $name?` | none | a plain `@var bool $name`: certainly defined, `bool` (`nullCoalesce.variable` "always exists and is not nullable" on `$name ?? …`); the `?` is silently a description | yes, but PHPStan without the package (and any other tool) reads the opposite: a mandatory, certainly defined variable; the package would have to undo PHPStan's own `@var` | less (array-shape `key?:`), but silent |
  | (c) `@var-optional bool $name` / `@phpstan-var-optional bool $name` | none for `@var-optional` (an unknown generic tag); `phpDoc.phpstanTag` "Unknown PHPDoc tag: @phpstan-var-optional" for the prefixed spelling, which the package drops | not declared ("might not be defined", `mixed`) | yes, exactly as `@var-out`: PHPStan's PHPDoc parser gives a generic tag whose value is parsed again as `@var <value>` | no |

  Chosen: (c), mirroring `@var-out`: the only one that parses cleanly on the whole range, that PHPStan alone reads as
  "not declared" (the conservative meaning) and that cannot be read as a nullable type. As built:
  `SourceFacts::tagged()` reads both tag families (`optionals` in the per-file facts), `HeaderTypes::outputs()`
  resolves them, the walk and the summary add them to the header map (`FileSummary::$optional` names them, the raw tags
  are `$optionalTags`, both in `header:<file>`), `SeedEffects::entryVariables()` enters them possibly defined with the
  declared type (also in the walks, through the temporary summary), the requirement collection skips them,
  `IncludeHeaderRule` skips their undefined checks, `HeaderOutputTagRule` checks their tags. Pinned by
  `Rule\OptionalInputRuleTest`, `Rule\OptionalInputInsideTest`, `Rule\HeaderOutputTagRuleTest` (`Fixtures/Optional`).
  Limitation as first built (PHPStan's): a possibly undefined variable at the top level is `mixed`, so inside the file
  the declared type did not survive the read or the default: after `$x = $x ?? false;` the variable was `mixed`, and
  the includers continued with `mixed` (superseded for the default, below).
- **A defaulted optional input has its declared type joined with the default's** (2026-11-29, coordinator's default,
  reported 2026-11-29, owner-confirmed 2026-12-04; its shapes superseded on 2026-11-30, owner: "I'd rather implement it now", below). After the
  file's default of an optional input at its top level the variable is certainly defined with the declared type
  without `null` (`??` and `isset()` replace `null` too) joined with the type of the default, and the includers
  continue with that: `@var-optional int<1, 5> $limit` and `if (!isset($limit)) { $limit = 10; }` give `10|int<1, 5>`
  in the file and after the include, `@var-optional string|null $title` and `$title ??= 'none';` give `string`. At the
  file's entry the variable stays possibly defined and, read there, `mixed`: PHPStan's `MutatingScope::getVariableType()`
  returns `mixed` for any variable whose certainty is maybe while `canAnyVariableExist()` holds (the top level of a
  file, or after `extract()`), whatever type the scope holds for it
  ([phpstan-upstream.md](phpstan-upstream.md#a-maybe-defined-variable-at-the-top-level-reads-as-mixed)). As first
  built, a marker after the three shapes recognised by syntax set the type; moved then: `Rule\OptionalInputRuleTest`
  lost "Variable $limit of included file init.php expects int, mixed given." at `page_maybe.php:8` (after the first
  include, `$limit` is `int`, which the header accepts).
- **Every common shape of a default counts** (2026-11-30, owner: "I'd rather implement it now"; replaces the three
  shapes recognised by syntax). Derived from PHPStan's scope where it can: after each top-level statement naming an
  optional input, a marker asks PHPStan's scope whether the statement left the input certainly defined for the first
  time (a pending flag, `Seed::optional('<name>')`, is `false` once it was) and still reads it as `mixed`; then the
  input gets the declared type the statement kept, without `null`, or without the falsy values
  (`TypeCombinator::removeFalsey()`) where the statement tests the input with `empty()`, `!` or `?:`, joined with the
  values the statement assigns it (the right side of a `??`, the other branch of a ternary with the input in one, else
  the whole assigned expression, typed in the scope after the statement). So every shape PHPStan's scope understands
  counts: `$x = $x ?? D;`, `$x ??= D;`, `if (!isset($x)) { $x = D; }` with or without braces, `if (isset($x) ===
  false)`, a default in the `else` of an `isset()` test, `$x = isset($x) ? $x : D;`, `isset($x) || exit;` (no default:
  the declared type without `null`), `if (empty($x)) { $x = D; }` and `$x = $x ?: D;` (the declared type without its
  falsy values, joined with `D`'s: `@var-optional int` and `'d'` give `'d'|int<min, -1>|int<1, max>`), several inputs
  in one `if (!isset($a, $b)) { $a = …; $b = …; }`. That last one is sound only for the inputs the body assigns: it
  runs when any of them is not set, so an input it does not assign may still be undefined afterwards, which PHPStan's
  scope says (it stays possibly undefined and `mixed`), and an input that was set keeps its value, non-null. The
  syntax decides only where the scope cannot: `isset($x) || $x = D;`, `isset($x) or $x = D;` and `!isset($x) && $x =
  D;` (an expression statement's `||` merges the scope after its left operand, not its truthy one, so PHPStan keeps
  the variable possibly defined) are recognised as such and make it certainly defined. Out, as PHPStan's scope says:
  `if (!array_key_exists('x', get_defined_vars())) { $x = D; }` (PHPStan does not narrow by it: possibly undefined,
  `mixed`) and `extract($defaults + get_defined_vars())` (variables written by name: a statement with an include,
  `extract()`, `parse_str()` or `$$name` is never read as a default, since what it gives a variable is not its
  syntax). A statement that writes the input in another way (by reference, an operator, a destructuring, `foreach`,
  `catch`, `global`, `static`, `unset()`) leaves PHPStan's type. Approximation: the kept part is the declared type
  without `null` even where the statement narrowed it further (`if (!isset($x) || $x > 10) { $x = 10; }` keeps `int`);
  the type after a default may so be wider than exact (2026-11-30, owner: "ok").
  As built: `Typing\OptionalDefaults` (the markers and their attribute: per name the assigned values, the falsy test,
  the guarded assignment shape), `SeedEffects::defaulted()`. Pinned by `Typing\OptionalTypeInferenceTest`
  (`Fixtures/OptionalShapes`, every shape above, in the file and after the include). No expectation moved.
- **A later include reading a variable counts as a read** (2026-11-28, owner: "Count it."). For
  `variableDefinedByInclude`, a variable an include defines is read after it also when a later include of the same
  body has a target that may read it before writing it (transitively over that target's top-level includes).
- **A later include reads first by the order PHP evaluates its statement** (2026-11-30, the core's variable effects,
  migration step 3b; owner-confirmed 2026-12-04: "Keep it. We might reduce it to explicit in/out variables later to
  stop reporting common patterns as the one with $i you have noted"). Whether a target "may read it before writing
  it" compares the first mentions in the order PHP evaluates the statement (the right side of an assignment before
  its target), not in source order: an included file doing `$count = $count + 1;` reads `$count` first, so
  `variableDefinedByInclude` is reported at the earlier include that defined `$count` (`Rule\Fixtures\FirstMention`:
  `define.php` defines it, `count.php` continues it; in source order the target came first and nothing was
  reported). The reference application's include reach did not change by it (its counters are `$i++`, a read first in
  either order): `content/form_edit.php` includes `form_edit_javascript.php` (line 799, a loop counter `$i = 0; …
  $i++;`) and later `index_settings.php`, whose `$i++` (line 177, no write of `$i` before it) continues that counter:
  reported at line 799, the "$i" of the owner's note. The possible reduction is a follow-up
  ([follow-ups.md](follow-ups.md#deferred-by-the-owner)); no behaviour changes until the owner decides it.
- **What one included file defines reaches a later include through an includer that never names it** (2026-11-28,
  owner's hypothesis, checked: no bug). Owner: "this is a case that might easily be a hidden bug. Main file includes
  A and B. We check variables from A in main and from main in A, but not variables from A in B. If they are not in
  the main file, they are likely invisible to both user and our analysis that filters out unused variables from
  cross-boundary." The exit filter keeps what the includer's other include targets may read (the demand set, closed
  over their top-level includes and the includer's own includers), so `$x` that `a.php` defines reaches `b.php`
  with its type and certainty, also through a further hop (`b.php` including `c.php` which reads it), after a
  conditional include of `a.php` (possibly defined), after `_once`, and when `b.php` overwrites it for a later
  `c.php`; `b.php`'s header is checked against it at `b.php`'s include site (`includedVariableType`, or
  `includedVariableUndefined` when nothing defines it). Pinned by `Typing\LaterIncludeTypeInferenceTest`,
  `Rule\IncludeHeaderRuleTest` and `Behaviour\IncludeBehaviourTest` (PHP: `$x` is `1` in `b.php`). On the reference
  application 2,452 (include site, variable) pairs have a variable defined by one included file and read first by a
  later include of the same body that the including script never names: 2,448 at the bootstrap `template/init.php`
  (its services read by `header.php`, `menu.php`, `footer.php`), and 4 elsewhere: the two `variableDefinedByInclude`
  reports (`$i`, `$status_array`) and two the check rightly does not report because the variable was already defined
  (`$i` again, passed on by `index_settings.php` to `form_reporting.php`; `$translator` redefined by `form_update.php`
  and read by `footer.php`); the typing carries all of them.
- **Closed outputs also cover overwrites** (2026-11-28, owner: "Yes", asked whether an undeclared write of a variable
  the includer already has, which it reads afterwards, is reported, e.g. the included file's `foreach ($rows as $i =>
  …)` clobbering the includer's `$i`). At an include of a file declaring any output, a variable the includer had
  (defined or possibly defined) that the file writes, is not declared (neither output nor input: an input keeps
  `headerVariableAssignType`) and that the includer reads afterwards is reported at the include site: "Variable $i read
  after the include is overwritten by included file loop.php, which does not declare it as an output." What is a
  write (the coordinator's reading, **to be confirmed**): what the file itself, or a file it includes at its top
  level, writes syntactically at the top level: an assignment (also an operator assignment or a write through an
  offset or a property of the variable), a destructuring, `foreach` key and value, `catch`, `static`, `global`, a
  reference, `++`/`--`, and `unset()` ("… is unset by …", the same surprise: the includer's variable is gone). A file
  that writes by name (`extract()`, `$$name`) is not checked for overwrites. Two tiers after the package's
  convention: certain ("is overwritten", "is unset", `undeclaredIncludeOutput`) when the write is on every path back
  to the includer, otherwise possible ("may be overwritten", "may be unset", `possiblyUndeclaredIncludeOutput`):
  inside a branch or a loop (a `foreach` that may not iterate), after a possible `return`.
- **A by-reference argument is a write** (2026-11-28, owner: "Yes, count it. And not just internal ones, all
  param-out are writes. Also check whether they can be conditional in phpdoc and whether that is resolved"). A
  variable passed to a by-reference parameter of a callee PHPStan resolves (a function, a method, a static method, a
  constructor, a closure or callable whose signature PHPStan knows; internal and user-land alike) is a write of the
  closed-outputs check. It comes from PHPStan itself: after a call it writes each by-reference argument back with the
  parameter's out type (its `ArgumentsHandler`: a parameter-out extension's type, else `@param-out`, else the
  declared type of a user-land parameter, else `mixed`) through `AssignHandler::processVirtualAssign()`, which reports
  the write to the node callback as a `VariableAssignNode`. The summary build collects those nodes at the top level of
  each walk (`typedWrites`, unioned over the file's contexts and closed over its top-level includes), so it costs no
  reflection lookup of the package's own: PHPStan resolved the callee anyway. A call PHPStan cannot resolve (a
  dynamic name, `$fn($x)` with `$fn` unknown) writes nothing, as in PHPStan's scope. Certain when the variable is
  passed directly to a call that is a top-level statement (or the value one assigns) before any possible `return`:
  PHPStan's scope treats the argument as assigned after the call, whether the callee assigns it or not; otherwise
  possible (superseded for the certainty on 2026-11-29: only where the callee promises the write, below). The same node already made a by-reference write visible elsewhere: `headerVariableAssignType` and the
  output assignment check see it (a declared variable passed by reference is checked against the out type PHPStan
  resolved for that call), and the exit, `variableDefinedByInclude` and the include resolver followed it before
  (the exit is PHPStan's scope; the syntactic write set counts every call argument). **The `@param-out` type is
  resolved per call**: `ResolvedFunctionVariantWithOriginal::getParameters()` resolves an out type's conditional
  types for parameters (`($flag is true ? string : int)`) with the call's arguments and its template types with the
  call's inferred template map, and the write-back uses that resolved acceptor (pinned by
  `Typing\ParamOutTypeInferenceTest` and `Rule\HeaderVariableAssignTypeRuleTest`: `string` and `int` by the flag,
  `'x'` and `5` by the template, the mismatches reported at those calls only).
- **A by-reference argument is a certain write only where the callee promises it** (2026-11-29, owner: "yes" to the
  coordinator's recommendation; supersedes the certainty of the ruling above). `function maybeFill(array &$into) { if
  (rand()) { $into[] = 1; } }` called as a top-level statement on the includer's `$rows` was "is overwritten"; it is
  "may be overwritten" (`possiblyUndeclaredIncludeOutput`). The position rule stays (passed directly to a call that is a
  top-level statement, or the value one assigns, before any possible `return`; anywhere else possible), and in that
  position the write is certain only when the callee promises it: the parameter has an out type (a user-land
  `@param-out`, resolved per call as before, or an internal function's from PHPStan's stubs and signature maps), a
  parameter-out extension claims the parameter, or the write is PHPStan's own model of the function. Everything else
  passed by reference is possible: a user-land parameter without `@param-out` (PHPStan writes back its declared type),
  an internal one without an out type (PHPStan writes back `mixed`). As built (`Summary\ByReferencePromise`; since
  2026-11-30 the tracing core's scope tier, `Seam\Effects\FileFlow::promises()`, the same three sources), from what
  PHPStan 2.3 exposes (pinned by `Unit\PhpstanApi\ParameterOutTypeTest`): `ExtendedParameterReflection::getOutType()`
  is not `null` for a `@param-out` and for an internal parameter PHPStan's stubs give one (`preg_match()`'s
  `$matches`, a type conditional on the flags; `parse_str()`'s `$result`; `exec()`'s `$output`), and `null` for a
  plain by-reference internal parameter (`getimagesize()`'s `$image_info`; 71 of the 106 such `createsNewVariable`
  parameters of the internal functions of the PHP 8.4 build here, `openssl_sign()`, `dns_get_mx()`, `mb_ereg()` among them) and for a user-land one without `@param-out`;
  the signature map's `&w_` prefix is only how the parameter is passed (`PassedByReference::createsNewVariable()`).
  `preg_match()` and `parse_str()` are also claimed by PHPStan's parameter-out extensions; the package asks the
  extensions of the call's kind (`isFunctionSupported()`, `isMethodSupported()`, `isStaticMethodSupported()`) and does
  not ask them for the type, so an extension that claims a parameter promises the write even where it gives no type
  for the call (`preg_match($pattern, …)` of an unknown pattern; the stub's out type promises it there anyway).
  `sort()`'s `$array` has no out type and is passed as `&rw_` (`readsArgument`), which PHPStan never writes back from
  the signature; PHPStan writes it, and `rsort()`, `usort()`, the other sorts, `array_push()`, `array_pop()`,
  `array_shift()`, `array_unshift()`, `array_splice()`, `shuffle()` and `array_walk()`, by its own model of the function
  after the call; such a write is certain (a `readsArgument` parameter PHPStan wrote back). The cost: nothing for an
  argument outside that position and nothing for an argument PHPStan does not write back; for each by-reference write of
  an argument in that position, one callee resolution (a function look-up, `Scope::getMethodReflection()` of the
  receiver's type, or a class and its constructor), a variant selection only for a callee with several variants, and
  one `is*Supported()` call per registered parameter-out extension of the call's kind when the parameter has no out
  type. PHPStan's virtual assignment node does not say where the type came from; since 2026-11-30 the walk hands
  the call and the virtual assignment to the tracing core's feed, whose `ArgumentScope::isWrittenBack()` says PHPStan
  wrote the argument back, and asks once the walk is done (`FileFlow::promises()`: written back, and an out type or a
  `readsArgument` parameter). Pinned on PHPStan 2.3 by `Unit\Seam\WriteBackTest`: written back and certain for
  `sort()`, `rsort()`, `usort()`, `uasort()`, `uksort()`, `asort()`, `arsort()`, `ksort()`, `krsort()`, `natsort()`,
  `natcasesort()`, `array_push()`/`array_unshift()` with a value to add, `array_pop()`, `array_shift()`, `shuffle()`,
  `array_splice()`, `array_walk()` with a closure taking its first parameter by reference; not written back and
  possible for `array_push()` with no value, `array_walk()` with a callback taking the value by value, `end()`,
  `reset()`, `settype()` (until 2026-11-30 a `readsArgument` parameter counted as written back, so these three were
  certain in the attribution of a declared output: `$pointed = ['a']; end($pointed);` named no write at the end, now line
  5, `Rule\HeaderOutputReachRuleTest`); `preg_match()`'s `$matches` (an out type) certain, `getimagesize()`'s
  `$image_info` and a user-land parameter without `@param-out` written back and possible. Pinned by `Rule\IncludeDefinedVariableRuleTest` on `Fixtures/Overwrites`. Two of these choices are
  the coordinator's defaults, reported to the owner on 2026-11-29 without objection, owner-confirmed 2026-12-04: `sort()` and
  PHPStan's other modelled by-reference functions stay certain writes, and an internal function's by-reference
  parameter without an out type stays a possible write, with no hand-kept list of internal functions that always
  write. `end()`, `reset()` and `settype()` are possible writes since PHPStan does not write them back
  (owner-confirmed 2026-12-04; PHPStan 2.4.0's `SideEffects` names their argument `writes-args`, a may-write, and
  `Unit\Seam\WriteBackTest` pins the same set on 2.4.0).
- **A closure's by-reference binding is a possible write** (2026-11-29, owner: "yes" to the coordinator's
  recommendation). `$f = function () use (&$total) { $total++; };` in a closed file writes the includer's `$total` only
  if `$f` is called: "may be overwritten" (`possiblyUndeclaredIncludeOutput`), whether or not anything calls it; a
  `static function` alike, a closure passed to a call (`array_map(function ($v) use (&$total) { … }, $rows)`) alike;
  an arrow function cannot bind by reference. Also an immediately invoked closure, `(function () use (&$total) {
  $total = 2; })();`, is possible: PHPStan's scope treats it as run (after it `$total` is `2`, with a conditional
  write in the body `1|2`, and after a closure that is only bound also `1|2`, the body may have run), but whether the
  body writes the variable on every path is not in that scope (a body writing the old value again leaves the same
  type), and knowing it needs the package's own analysis of the body; not built. As built, nothing changed: the binding
  is in the file's write set (`Seam\Effects\Selection::writtenAsPerFileFacts()`, a closure's `use (&$x)`), never in the certain region, and
  PHPStan's virtual assignments of by-reference arguments are certain only for a variable passed directly to a call;
  pinned by `Rule\IncludeDefinedVariableRuleTest` on `Fixtures/Overwrites` (a bound, a `static`, an immediately
  invoked closure and one passed to `array_map()`). A variable the includer did not have keeps the certain wording
  ("is defined by"), as every new variable does: PHP creates it, `null`, when the closure is created, called or not.
  Both, the immediately invoked closure whose body certainly writes staying possible and a new variable a
  by-reference binding creates keeping "is defined by", are the coordinator's defaults, reported to the owner on
  2026-11-29 without objection, owner-confirmed 2026-12-04.
- **Certainty carries through unconditional includes** (2026-11-28, owner: "ok"). A write of a file the closed file
  includes by an include statement at its top level before any possible `return` is certain when the included file
  writes it on every path itself: for every target of the site (all of them write it), the path naming no missing
  file, and a `_once` include only where the target has no other include site (the package's "a file with a single
  include site runs there"); otherwise possible. A fixpoint over the graph, so cycles end.
- **The declared out type replaces the inferred one** (2026-11-28, owner: "Keep it"). Recorded as built.
- **A `@var-out` type is checked as PHPStan checks a `@var` type** (2026-11-28, owner: "Yes", asked whether an unknown
  class in a `@var-out` type is reported). A header's `@var` tags are checked by PHPStan's own
  `InvalidPhpDocVarTagTypeRule`, with its messages and identifiers; PHPStan does not read `@var-out`, so
  `HeaderOutputTagRule` mirrors two of those checks with the same messages and identifiers: "PHPDoc tag @var-out for
  variable $x contains unknown class Foo." (`class.notFound`, with PHPStan's tip) and "… contains unresolvable type."
  (`varTag.unresolvableType`: an error type or an implicit `never` inside). Not mirrored: generics, missing iterable
  value types, a trait as a type and class-name case, PHPStan's own helpers for them being outside its promise.
- **Which includes are bootstrap includes** (2026-11-28, owner, unsure beyond his application: "Works in our case, not
  sure about other users. I'd either pre-filter used variables so we can limit what is passed to includer to prevent
  the scope from exploding on long chains and with many files including the same one or make the bootstrap
  configurable. Not sure at this moment"). The automatic criterion stays the default (the site is the includer's first
  include and before it the includer assigns only variables the target reads); a parameter listing bootstrap files
  replaces it when set.
- **An inline `@var` on a variable outside the header contract is checked against the exact type** (2026-11-25).
  Owner: "That's alright as it is. If it is not in the header contract, then we work with the exact values and wrong
  inline tag is reported." A variable no header declares keeps the exact type the include site passes (or the
  included file wrote), and PHPStan's `varTag.type` on a more general inline `@var` stays: no generalisation, no
  suppression.
- **PHPStan's `varTag.nativeType` on a header is not reported** (2026-11-24, kept). Forwarded types are PHPDoc types
  over a native `mixed`; the package suppresses PHPStan's native-type check of a header, and the include-site rule
  reports the conflicts.
- **`unset()` in an included file is modelled exactly** (2026-11-24; route accepted 2026-11-25). After the include the
  variable is undefined, or possibly undefined when the unset is conditional or the file maybe runs. Owner: "Internal
  handler. We could also widen to never, in case the handler does not work." Accepted on 2026-11-25 in place of the
  internal handler: the public `IssetExpr` route removes the variable, and where removing it does not work it is
  `never` (a read is an error), never `mixed` and defined.
- **A possibly undefined forwarded variable may stay `mixed`** (2026-11-24, confirmed 2026-11-25). Owner: "Try to find
  a workaround. If not possible, document limitation and accept it." PHPStan types every possibly undefined variable at
  the top level of a file as `mixed` (and so does narrowing it); no workaround keeps narrowing working, so this is a
  documented limitation of PHPStan.
- **PHPStan's limitations are written up to be raised upstream** (2026-11-30, owner, on the top-level `mixed` of an
  optional input before its default: "Document it as a known limitation so we can later pass it up to phpstan devs.
  We have already discussed it once and apparently both forgot."). [phpstan-upstream.md](phpstan-upstream.md) holds,
  each as a self-contained report (a reproduction with PHPStan alone, what it infers and what one would want, why it
  matters, the smallest change, what the package does meanwhile): a maybe-defined variable at the top level reads as
  `mixed`; an `||`/`&&` expression statement does not define its right side's variable; an include gives its includer
  nothing; `__DIR__`/`__FILE__` are not constant strings; unknown `@phpstan-` tags of an extension are reported; a
  by-reference write-back does not say whether the callee promised it; a PHPDoc-only type for a variable needs
  internal API; no public hook runs once before the workers; and what public API would replace the rest of the
  internal symbols ([phpstan-internals.md](phpstan-internals.md)). The README's known limitations point there.
- **Fallback when forwarding is not feasible** (2026-11-24). If forwarding undeclared variables into PHPStan's own
  analysis is not feasible, the owner accepts: the header is required for every variable the file reads, missing and
  too narrow declarations are reported, and a fixer generates and updates the header from the include sites. Then
  both the analysis and the fixer process files in include order (an including file before the files it includes);
  otherwise fixing one file breaks another and many passes are needed.

- **Descriptions stay stable for recursive types, which are not adopted** (2026-11-30, owner, the study's item for
  this package, `orisai/phpstan-trace` `docs/internals/recursive-types-study.md`; PHPStan's recursive types,
  phpstan-src#7257, unreleased then, released in 2.4.0). Correct on the PHPStan of then too: (i) a recursive alias describes as its body, so the
  description read back describes one level deeper on each include hop: `TypeDescriptions::describe()` keeps the
  precise description unless its reading describes longer (or it does not read back), and then takes the type's
  printed PHPDoc node (`__recursive<…>`) when that reads back as a supertype and prints the same again (behind the
  existing guard: never another type); the exit's comparison of a variable with its entry (`SummaryBuilder::exit`)
  asks `equals()` first. On today's PHPStan no description changes (the PHPDoc path fires in the suite only for
  `mixed~null` and `mixed~int`, giving the same `mixed` as before; `(float|int)` reads back shorter and stays);
  (ii) an anonymous recursive type (`*RECURSION*` in its description) or a class-local alias in an included file's
  types degrades to `mixed` at the include boundary unless its PHPDoc form reads back as a supertype (with nested
  binders or mutual aliases it may read back wider, or not at all: `mixed`), sound and documented; (iii) the package
  has no hand-written descent over value or offset types (`getIterableValueType()`, `getOffsetValueType()`,
  `getValueTypes()`, `getConstantArrays()` and the like appear nowhere in `src/`); its type walks are
  `TypeTraverser::map()` in `TypeDescriptions::describe()` and `HeaderOutputTagRule::isUnresolvable()`, which stop at a
  recursive reference, and `IncludePathResolver` asks `getConstantStrings()` once; (iv)
  `Summary\RecursiveAliasTest` (`Fixtures/Recursive`: a global `typeAliases` `Json` through a page's `@var`, a header
  `@var` and `@var-out` of `a.php`, `b.php` forwarding, `c.php`'s header) asserts the build finishes, the description
  reads back as itself, is the same in the three files and each has one context (on 2.3.7 the alias was a circular
  definition, PHPStan's `ShouldNotHappenException` from `FileTypeMapper`, and the test was skipped).
  **Run on PHPStan 2.4.0** (2026-12-04: #7257 is released in 2.4.0, the package's floor since): the build finishes
  and every file has one context, but the description did not read back as itself. A named alias (`Json`, a
  `RecursiveType`) describes as its body (`array<Json>|bool|…`, which reads back one level deeper), so the PHPDoc form
  was taken, `__recursive<(array<__recursion> | bool | float | int | string | null)>`; that reads back as an anonymous
  recursive type, whose own precise description is `__recursive<array<__recursion>|bool|float|int|string|null>`, so
  describing what was read back gave another string. Fixed: where the PHPDoc form is taken, the description of what it
  reads back as is used when that reads back as a supertype and does not grow (the form an anonymous recursive type
  describes itself in); `TypeDescriptionsTest`'s zoo adds a local recursive alias (`@phpstan-type` above a function,
  also new in 2.4.0) and a union holding one. `__recursive<…>` parses outside stubs (a `@var` of a user file,
  checked with PHPStan 2.4.0 alone), and the package reads it back through `TypeStringResolver`, which takes it too.

## Traced facts across includes

The owner's answers of 2026-11-28 to the open questions of [forms-bridge.md](forms-bridge.md). Its first step (the
include resolver) is built; these bind the rest of its design.

- **The header constrains the type, traced facts flow regardless** (2026-11-28, owner). A header `@var Form $form` does
  not cut the form's shape off: the class is the contract, what the form holds still flows in from the includers.
  Owner: "That goes against the 'header is contract', but there is only so much the contract can define. With form
  values, query builders and others we will have same problem of values that can't be in contract. So it is a no [to
  cutting]." The general principle: a header constrains the variable's PHPStan type (checked at every include site);
  facts a trace knows about the value (a form's fields, later a query builder's calls) cross the include whatever the
  header declares, as a method parameter declared `Form $form` takes its callers' shapes in the sibling.
- **A form mismatch of one includer is reported at the include site** (2026-11-28, owner: "I'd say at the include site
  too for consistency"). The owner doubted it with a counter-example, an included file doing
  `if (!isset($form['email'])) { $form->addText('email'); }`. Resolved this way (the coordinator's reading, to be
  confirmed by the owner, still open on 2026-11-28): a file that guards its read requires nothing, so nothing is
  reported anywhere; only what an included file reads unguarded, on a path where the name is required to exist, is its
  requirement. An include site
  passing a form that certainly or possibly lacks a required name gets the finding ("Form component 'email' read by
  included file shared/fields.php does not exist." / "… may not exist."). The included file itself is never reported
  for what an includer passes. The owner's "too" treats the variable ruling of 2026-11-25 ("A mismatch is reported at
  the include site", above) as settled.
- **Certain findings in an included file are downgraded under unresolved includes** (2026-11-28, owner: "Downgrade").
  While the project has an include this package cannot resolve (reported as not discoverable) that could reach an
  included file, a certain finding there is reported as possible: an unseen includer might pass what the known ones do
  not. Consistent with the closed-scope assumption and the report of what breaks it.
- **The include resolver's answers are trusted for certain findings** (2026-11-28, owner: "I guess it should. I don't
  know what would the opposite mean - everything below include being uncertain?"). What `Seam\IncludeResolver` tells
  the sibling's trace (an include of a file that does not touch a local leaves it as it was) is a fact of the model,
  as a body model is: a finding the trace derives through such an answer keeps its certain wording. Only an include
  the package cannot resolve weakens findings (above).
- **A file outside the analysed paths is reported, and only its header counts** (2026-11-28, owner, supersedes the
  coordinator's "A file outside the analysed paths reaches no local" of the same day, which it confirms for a file
  without a header). Owner: "Report it is outside analysed paths and ignore whatever it does. We don't need it at this
  moment and following whole files in vendor would likely be costly. Most that I'd do is following the header in and
  out definitions (report file outside analysed paths even with these definitions)". So:
  - an include site whose resolved target is a file outside the analysed paths is reported there,
    `orisai.spaghetti.includedFileNotAnalysed`, once per site and target, in the weaker tier ("Included file
    vendor/lib/x.php is outside the analysed paths: what it does is not followed."), whether the file has a header or
    not;
  - what such a file does is ignored: it is not walked, nothing it reads or writes flows, its value is PHPStan's own;
    only its header contract counts: its `@var` tags are checked at the include site as for an analysed file (the
    incoming contract), and its `@var-out` tags are what the includer sees after the include (exactly those, certain,
    with the declared types); without `@var-out` the includer's variables are unchanged by it;
  - the sibling's include resolver: such a target reaches no local, unless its header names variables (`@var` or
    `@var-out`), then exactly those.

  **Confirmed by the owner** (2026-11-28, the coordinator's reading; owner: "yes, don't report it"): the report
  applies only to a target that contains PHP code. A file of inline HTML only (a static `.html` or `.txt`; the reference application includes nine static
  `.html` files in one script) does nothing when included, by construction, and is not reported. "Contains PHP code"
  is decided by PHP's own lexer, `token_get_all()` of the file's content: a file whose every token is `T_INLINE_HTML`
  has none, any other token (`<?php`, `<?=`, and `<?` where `short_open_tag` is on, as the lexer of the running PHP
  takes it; the setting is in the parse salt) is code. It is cheap (one lexer pass, cached with the per-file facts
  under the content's hash) and deterministic, and the file's content is part of what the include depends on (its
  hash among the summaries' dependencies, its facts in the includer's walk key and in the `header:<file>` value), so
  adding PHP to a static file reports its include sites on the next run, warm cache or not
  (`Integration\NotAnalysedFilesTest`). **"Analysed paths"** is the package's universe: the files PHPStan's analyse
  file finder gives for `paths` and the command line's paths (`excludePaths` and `fileExtensions` applied). So a file
  under `paths` but excluded by `excludePaths`, a file of `scanDirectories` or `scanFiles`, a file in `vendor/` not
  under `paths`, and a file under `paths` with an extension PHPStan does not analyse (`legacy.inc`) are outside; each
  is pinned by `NotAnalysedFilesTest`.
- **Composer's autoloader is never reported** (2026-11-28, owner: "Composer's autoload files specifically should be
  always excluded (based on the path to vendor/ which is configurable)"). An include of `<vendor-dir>/autoload.php` gets
  no `includedFileNotAnalysed`; like any file outside the analysed paths it changes no variable. The vendor
  directories (`Summary\ComposerVendorDirectories`) are the union of what the running process knows, the class
  loaders Composer registered (`ClassLoader::getRegisteredLoaders()`, keyed by their vendor directory), and, under each
  project root (PHPStan's `composerAutoloaderProjectPaths`, the roots whose Composer autoloader its binary loaded, and
  the working directory), the directory the project's `composer.json` configures (`config.vendor-dir`, read from the
  file `COMPOSER` names as Composer and PHPStan do, `vendor` without one) and `COMPOSER_VENDOR_DIR`. A union, because
  each source alone misses a case (a PHPStan installed outside the project registers only its own loader; a project
  never installed has no loader) and a wrong extra candidate only spares a file named `autoload.php` there. Only
  `autoload.php` itself: the `vendor/composer/autoload_*.php` files are included by it, not by application code, and
  `vendor/bin` holds executables. The list is in the summaries' salt and the decision in the outside file's record
  (the `header:<file>` value), so editing `composer.json` re-analyses the includers
  (`Integration\NotAnalysedFilesTest`: the default `vendor/`, a configured `vendor-dir`, `COMPOSER_VENDOR_DIR`, an
  `autoload.php` outside a vendor directory and another file of the vendor directory stay reported). The static-file
  reading above (no PHP code, no report) is confirmed.
- **No PHPDoc syntax for a form's shape** (2026-11-28, owner: "Not needed"). A header declares the form's class only.
- **The reference application's forms across includes are custom legacy code** (2026-11-28, owner, context for
  later). The forms the application passes across includes do not use nette/forms; the bridge's value there depends on
  tracing or models of those classes, not on nette/forms
  ([forms-bridge.md](forms-bridge.md#how-common-it-is-in-the-reference-application)).

## Cross-file analysis

- **Entry types up front** (2026-11-24). The entry types of each file are computed up front, in PHPStan's main process,
  and cached. They follow include chains of realistic depth, for example `template/init.php -> template/header.php ->
  template/menu.php -> content/form_edit.php -> content/form_reporting.php -> template/footer.php`.
- **Cycles** (2026-11-24, confirmed). Through `include_once` and `require_once` a back edge is "already included", a
  no-op at runtime. Only a cycle through plain `include` or `require` is reported, by a rule, and files on such a cycle
  are skipped by the tracing.
- **`_once` is path-dependent** (2026-11-24, confirmed). Whether a `_once` file runs at a site depends on the path: it
  "maybe runs here" unless the trace proves a first or a repeated include. When it is the only include site of that
  file, it is assumed to run. Both are documented assumptions.
- **Exits are per include site; each page is inferred once** (2026-11-25; owner: "we can try that", "Segment-wise
  build also makes sense"). A page's walk stops at each include, takes the included file's exit for the variables it
  passes there (the file walked once per such context, restricted to what it may read) and continues. The exit at a
  site is exactly what PHP does with that site's variables; the entry PHPStan analyses an include-only file with stays
  the union over its sites.
- **The walk cache shares no mutable file between builds** (2026-11-30, owner: "Is lock used so they don't write the
  same data or are the data they write unrelated? Lock solves conflicts, but I'd check whether the entries should and
  be shared. If they can't, they should likely get their own separate directories."). The answer: the writers of the
  shared `index` were never the workers of one analysis (they only lock, read and write walk files of their keys; the
  cleanup runs once, in the main process, after the build) but separate analyses sharing one tmpDir: the test suite's
  paratest workers (every `PHPStanTestCase` container uses `sys_get_temp_dir()/phpstan-tests`, so all of them build
  into one walk cache, each over its own files), two configurations of one project, or PHPStan's own analysis workers
  building as a fallback when they find no valid summaries file. The index held one entry per walked file, its path
  under the hash naming its directory, over all generations: an entry is a function of its key, so the entries of
  different writers never conflict, they are about different files (or the same file with the same value); the race
  was one shared read-modify-write file. So nothing is shared now: each walked file's directory names its file and
  each generation names the time its last build started (each created whole, renamed into place with that file), the
  directory listing is the index, the cleanup is idempotent deletions with no lock (another process's temporary is
  left alone for an hour), and nothing is locked on the hot path but the per-key walk lock (as before). The cleanup's
  counted cost per build, with D walked-file directories in the kept generations, W walk files, I index entries (every
  file ever walked, all generations) and G kept generations: before 2 file reads, 3 + W + 2D + I stats, 1 + G + 2D
  globs, 2 writes and 2 renames, a lock; after (G − 1) + D reads (the small name files), 1 + W + D stats, 2 + G + 2D
  globs, 1 write and 1 rename at the build's start, no lock; on the 5-file fixture of `Integration\StoreReuseTest`
  (one generation) 2 → 5 reads, 23 → 11 stats, 12 → 13 globs; the first walk of a file in a generation writes its
  name file once (a write and a rename). Pinned by `Unit\Summary\WalkCacheTest` (builds interleaved in a fixed
  order, the walks of a deleted file whose only writer was killed before its cleanup are deleted by another build;
  six forked builds of two generations behind a barrier lose no walk and keep no stale one, twice). Kept lock-free
  (2026-11-30, owner: "I'd prefer locking, but if you consider it safe, then leave it"): why it is safe, what two
  concurrent builds can and cannot do to each other and the one residual cost (a key may be walked twice) are in
  [architecture.md](architecture.md#overview) ("Why the lock-free cleanup is safe").
- **Not followed, documented** (2026-11-25). Owner: "Document these limitations": an include reached through a
  called function is not followed from the caller; a wrapper that takes a path and `extract()`s variables (a
  `render($phpFile, $vars)` helper) is not followed and is reported as not discoverable.
- **A hook in PHPStan is the way forward, not a precondition** (2026-11-25). Owner: "Therefore, solution is a hook
  inside phpstan? We won't wait for it, but adding it might be the way forward." What such a hook would be is in
  [phpstan-hook-proposal.md](phpstan-hook-proposal.md), a design note; nothing is submitted.
- **Adoption waits for build performance** (2026-11-25). The package is adopted in the reference application only once
  the cost of the summary build is settled.

## Acceptance

- **Tests pin PHP's real behaviour** (2026-11-24). Tests execute real includes and pin what PHP does, as the ground
  truth the model follows: the header PHPDoc; passing variables into an included file; how the included file changes
  the including site's variables (plain assignment, new variables, `unset()`, objects, references); return values
  (`return` in the included file; `1` by default; `true` for a repeated `_once`; `false` and a warning for a failed
  `include`, a fatal error for a failed `require`); terminating calls (`exit()` and never-returning calls in the
  included file end the including path too); includes inside conditions, loops and functions.

## Dependencies

- **The tracing engine of orisai/phpstan-nette, for now** (2026-11-24). The package may rely on the tracing engine of
  `orisai/phpstan-nette` (its framework-neutral `src/Tracing` core, summaries, scripts, the scope-based value typing,
  its caches). The dependency is temporary (confirmed 2026-11-24): the tracing core will be extracted into its own
  package. Every use of
  phpstan-nette stays behind a thin seam, one namespace of this package that touches it.
- **A shared `phpstan-trace` package, walks with several consumers** (2026-11-28, owner). Once both libraries are
  done, the tracing core is extracted into a `phpstan-trace` repository both depend on. Later domains (the owner named
  SQL query builders: "our tracing feeding a query resolver", not replacing one) are expected to overlap with the walks
  done here, so a new seam must not assume a walk has a single consumer
  ([architecture.md](architecture.md#the-seam-to-orisaiphpstan-nette)).
- **Own keys under `orisai.spaghetti`, the core's under `orisai.trace`** (2026-11-29, owner: "rename the tracing keys in
  config to orisai.trace.* as proposed. phpstan-spaghetti should have its own keys under orisai.spaghetti"). Every
  option, service and rule identifier this package defines is `orisai.spaghetti.*` (they already were); what it
  registers for the tracing core uses the core's names, the include resolver the tag `orisai.trace.includeResolver`.
- **The tracing core is a dependency of its own, phpstan-nette a dev one** (2026-11-29, the cut-over of the core into
  `orisai/phpstan-trace`): the seam uses only the core (`OriPhpstan\Trace\Support\{BootstrapFilesLoader,
  PhpstanRuntimeStubs}`, the include resolver contract), so the package requires `orisai/phpstan-trace` and requires
  `orisai/phpstan-nette` only for the combined tests (`Integration\CombinedExtensionsTest`) and the pin of the sibling's
  summaries (`Typing\SiblingTracingTest`, through the core).
