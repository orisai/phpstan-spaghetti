Maintainer documentation; the user-facing guide is ../../README.md.

# Design

Rules that bind every area. They are requirements, not descriptions of the current code: where the code differs, the
code is wrong. Read this before designing or reviewing a rule, a finding or a change of the include model.

## Include model

- **An include runs in the including scope.** An include is modelled as what PHP does: the included file runs in the
  scope of the including code at that point. Variables flow in with the types they have at the include; every
  assignment, new variable and `unset()` in the included file is visible at the include site afterwards. An include
  inside a function or method uses that function's local scope, a top-level include the global one. Functions and
  classes the included file declares are global.
- **An include in a trait's body is a site of the trait's file.** Its relative paths start at the trait's directory,
  as PHP compiles `__DIR__` and resolves a relative path there, whichever class uses the trait (`Includes\SiteFile`;
  PHPStan's scope names the using class's file). PHPStan analyses the body once per using class, so the site's findings
  are reported once per using class, as PHPStan reports the trait body's other errors; a changed trait file is
  analysed again in every using class (`Integration\TraitIncludeTest`).
- **Include paths.** Constant-foldable paths (`__DIR__ . '/x.php'`, constants, literal concatenation) resolve
  statically. A variable in the path holding a finite set of constant strings resolves each string, and the result is
  their union. A path that cannot be resolved to specific files is reported as not discoverable
  (`includeNotDiscoverable`): it breaks the closed-scope assumption of the package, and the user documentation says so.
- **Conditional include targets.** A path that may name one of a few files (`include $c ? 'a.php' : 'b.php';`,
  `include __DIR__ . ($c ? '/a.php' : '/b.php');`, a variable a branch, a `switch`, a `match`, `?:` or `??` gave
  literal strings) resolves to the set of its targets: each is a target of the site, its header is checked at the site
  against the scope (a finding per target, naming it), the includer continues with the join of the targets' exits (as a
  conditional include joins), and the sibling's include resolver gets every target. A `match` resolves to all its arms.
  A union with a member that is not a constant string stays unresolved. The bound of a set is 32 strings
  (`IncludePathResolver::MaxCandidates`; above it the site is not discoverable). Literal branches resolve without a
  scope in the per-file facts, a variable's strings through the walks' scope and one graph round more
  ([architecture.md](architecture.md#overview)). After a `_once` include with several targets none of them certainly
  ran there; an `include_once` with several targets none of which has another include site keeps the targets' certain
  writes.
- **A ternary include with a known condition keeps both branches as targets.** The always-true report may be wrong,
  and dropping a branch would make a whole file unreachable (and an entry point by coincidence). Pinned by
  `Typing\ConditionalTypeInferenceTest::testBothBranchesOfAKnownConditionStayTargetsInTheGraph` (both `a.php` and
  `b.php` are the graph's targets of `include $always ? … : …;`, the analysis takes the `a.php` branch).
- **Entry points.** A file with no include site anywhere is an entry point, accessed directly. A file with at least one
  include site is include-only, unless it is a configured entry script.
- **Entry scripts are configurable.** Automatic recognition is reliable only for conventional frameworks.
  `orisai.spaghetti.entryScripts` (default `null`: none) lists files analysed as entry scripts, accessed directly with no
  variables, even where something includes them: paths relative to the working directory of the analysis or absolute,
  as `bootstrapFiles`, with `*` and `?` of `fnmatch()` (`FNM_PATHNAME`: `*` does not cross a `/`). The option is
  additive: a file nobody includes stays an entry point by recognition; a switch "only the listed files are entry
  scripts" is not built ([follow-ups.md](follow-ups.md#deferred)). An entry script is walked as a page (its own entry:
  nothing, `_once` flags `false`) and is still followed at each include site (its exit there is what it does with that
  site's variables, its header is checked at the site, its requirements are reported at the site), but PHPStan analyses
  it with the entry context: `FileSummary::$included` is false, so PHPStan keeps its own `variable.undefined` reports in
  it and its include sites report the requirements of the files it includes (nothing is passed on). Both the report at
  an includer's site and PHPStan's report in the entry script for the same read are kept: running directly, the read is
  undefined; included from that site, too. `SummaryBuilder::isIncludeOnly()` (the graph's include-only minus the
  configured files) decides the pages, the union entries and the summary's `included`; the graph itself does not change
  (ordering, `_once` single-site rule). Pinned by `Rule\EntryScriptsRuleTest`.
- **After an include the package cannot follow, nothing is certainly undefined.** An include whose path is not
  discoverable (`includeNotDiscoverable`) or names no file that exists (`includedFileNotFound`; with `include`, for each
  path string of the site that names no file, `includedFilePossiblyNotFound`) may define anything. On the paths after
  it the package's certain "undefined" findings are reported in their weaker tier: `includedVariableUndefined` →
  `includedVariablePossiblyUndefined` (header-declared variables and unguarded reads alike; also for a read in an
  included file whose includer, or the file itself, passed such an include before it), and `headerOutputUndefined` →
  `headerOutputPossiblyUndefined` in the file containing it. A `require` of a missing file ends the path, so nothing
  follows it. A target that is not followed and declares no outputs is not such an include: it is reported and
  its effects are nil ([Traced facts across includes](#traced-facts-across-includes)).
  - Type findings (`includedVariableType`, `headerOutputType`, `headerVariableAssignType`) keep their tier: the scope
    keeps the known types after the include, as PHPStan's own rules do (`$count = 'x'; include $path; include
    'header.php';` with `@var int $count` still gives `includedVariableType`). The scope after such an include is
    PHPStan's own model of a dynamic include: its `IncludeHandler` calls `afterExtractCall()`, so a variable the scope
    does not know may exist (maybe, `mixed`: never certainly undefined), the known ones keep their types; the package
    gives such an include no exit. The fully sound model (any variable may be defined or overwritten with `mixed`, the
    known ones too) is not built: every typed variable after such an include would be `mixed` and the package's type
    findings would diverge from PHPStan's own `argument.type` & co., which keep the type.
  - "After it on the path" is a flag of the scope, the type of `Seed::included("\0unresolved")`, carried like a `_once`
    flag: `false` at the start of an entry point and of a function, `true` after such an include, `bool` after a join
    where only some paths passed one, passed into included files and back with their contexts (so an included file's
    unresolved include downgrades its includer's later findings). A finding after a join where only the other path
    passed the include is downgraded too (the scope merged). The flag exists only when the include graph has a site
    without a static target (not discoverable without a scope, or naming no file) or a file of it writes by name; a
    project whose only such case is a path of which some strings name no file gets no flag, and those findings stay
    certain. Pinned by `Rule\IncludeUnresolvedRuleTest` and `Rule\HeaderOutputEndRuleTest` (`Fixtures/Unresolved`).
- **After a write by name, only what it cannot have defined is certainly undefined.** `extract($row); include
  'part.php';`: the including code may have defined what `part.php` needs, so the findings above are reported in the
  same weaker tier on the paths after it, at the top level and in a function, a closure or a method (each sees its own
  writes only), in the file and across includes both ways. The same flag carries it.
  - A write by name is `extract()`, a write of `$$name` (an assignment, `list()`, a target of `foreach`, a reference,
    `global $$name`, an argument the callee may take by reference), below PHP 8.0 `parse_str()` of one argument and
    `assert()` of code, these by `call_user_func()` of a literal name, `eval`, and in the global scope a write of a key
    of `$GLOBALS`. Reading `$$name`, `compact()` and `unset($$name)` define nothing. An include in a larger expression
    (`if ((include 'a.php') === false)`), which gives the scope its value only, counts as a write of what it defines.
  - **The names are exact where PHPStan's type of the name is one**: a constant string or a union of them, the keys of
    a constant array for `extract()` (at most 32, `WrittenNames`). PHPStan's scope then has the variable; where it does
    not (a key of `$GLOBALS`), the flag's type holds the name, and only the findings about that variable are weaker.
    Every other finding stays certain.
  - An arrow function's scope keeps no flag (PHPStan drops what a static call gave there), so a site in one is in the
    weaker tier once the flag exists. A write that depends on a variable its own statement assigns counts as one of any
    name. `unset($x)` after `extract()` does not make `$x` certainly undefined again.
  - Pinned by `Rule\ByNameSitesRuleTest`.
- **`$argc` and `$argv` are PHP's own in the global scope.** Where the PHP running PHPStan registers them
  (`cliArgumentsVariablesRegistered`, PHPStan's own condition), a site of the global scope has them, with PHPStan's types
  (`int`, `list<string>`), however many files it includes them through; in a function, a method or a closure they are
  undefined; after `unset()` too. A file included from both gets the weaker tier in its own reads. A flag per variable
  (`OnceFlags::Arguments`), only where a file of the graph names it. Pinned by `Rule\ArgumentsSitesRuleTest`.

## Typing included files

### The header contract

- **The header is the included file's contract.** A PHPDoc at the top of an included file may declare its variables.
  As with a method's parameter types, inside the file a declared variable has the declared type, and every include
  site must pass a subtype. There is no mode in which the site's type wins. A header does not change what the
  including file sees afterwards unless the file writes the variable. What the file does to variables the header does
  not name is reported where the includer reads them afterwards (below). Narrowing to the types really passed and dead
  code for types that never arrive need rules of their own ([follow-ups.md](follow-ups.md#deferred)).
- **A doc comment is a header by what it declares.** The header is the first doc comment up to the first statement
  (before or on `declare`, `namespace`, inline HTML, an import; of several on one statement the last) that has an
  `@orisai-spaghetti-var-out` or `@orisai-spaghetti-var-optional` tag, or a `@var` (`@phpstan-var`, `@psalm-var`,
  `@phan-var`) naming a variable. A doc without them (a licence, a description, a `@var` naming nothing) says nothing
  about variables, so the file has no header because of it and the next doc is looked at. A `@var` naming what the
  first statement itself writes (an assignment, `foreach`, `static`, `global`) is that statement's own doc, as PHPStan
  reads it: it stays there, with all of PHPStan's checks. `HeaderTags::declares()` decides it for every reader:
  analysed files and files outside the analysed paths (`SourceFacts`), the markers, the rules and the fix. Pinned by
  `Summary\HeaderTagsTest` and `Rule\IncludeHeaderRuleTest` (`Fixtures/HeaderByContent`).
- **Variables no header declares are forwarded** with the type available at the include. Several includers give the
  union; a variable that does not exist at all sites is possibly undefined.
- **A mismatch is reported at the include site.** As PHPStan reports `argument.type` at a call, the include statement in
  the including file is reported: the error is in the code that passes the wrong value, it can be ignored or baselined
  per site, and one bad includer does not put findings on the shared file. Identifiers, after PHPStan's argument rules:
  `orisai.spaghetti.includedVariableType` (the site passes a type the header does not accept: "Variable $count of
  included file template/header.php expects int, string given."), `orisai.spaghetti.includedVariableUndefined` (the
  site does not define a declared variable) and the weaker `orisai.spaghetti.includedVariablePossiblyUndefined` (the
  site may not define it: conditional means maybe). What is wrong with the header itself (an unknown class in a tag, an
  invalid type) is PHPStan's own PHPDoc checking on the header statement. An including file's result depends on the
  included file's header (the `header:<file>` value dependency), so editing the header re-analyses the includers.
- **Every header variable is checked at the include sites**, read or not: the header is a defined contract and must be
  fulfilled. `includedVariableType`, `includedVariableUndefined` and `includedVariablePossiblyUndefined` are checked
  for every variable the header declares.
- **An inline `@var` on a variable outside the header contract is checked against the exact type.** A variable no
  header declares keeps the exact type the include site passes (or the included file wrote), and PHPStan's
  `varTag.type` on a more general inline `@var` stays: no generalisation, no suppression.
- **PHPStan's `varTag.nativeType` on a header is not reported.** Forwarded types are PHPDoc types over a native
  `mixed`; the package suppresses PHPStan's native-type check of a header, and the include-site rule reports the
  conflicts.
- **The package's rules are always on.** A rule of this package is not gated by PHPStan's level: extensions are for
  users that want extra strictness.

### Requirements: unguarded reads

- **An unguarded read is a requirement, reported at the include site.** A variable an included file reads without a
  header declaration, unguarded, on a path where the include site's variables did not certainly define it and the file
  did not define it first, is the file's requirement. Each include site whose scope does not certainly define it is
  reported: `orisai.spaghetti.includedVariableUndefined` ("Included file row.php reads $item, which is not defined
  here.") where the read sees it undefined, the weaker `orisai.spaghetti.includedVariablePossiblyUndefined` ("… which
  might not be defined here.") where the read sees it possibly undefined; the tip names the file reading it ("It is
  read in row.php."). The identifiers are the header contract's, whose meaning this is (the site does not provide
  what the included file needs); a header-declared variable keeps the header's message and tip ("Variable $x of
  included file h.php is not defined." / "The header of the included file declares it."), so the message says
  which kind of requirement it is, and a declared variable is never reported twice.
  - "Guarded" is what PHPStan's own `variable.undefined` rule (`DefinedVariableRule`) skips: `isset()`, `empty()`, the
    left side of `??` and `??=`, an assignment target (`Scope::isInExpressionAssign()`,
    `Scope::isUndefinedExpressionAllowed()`). The package's read sets are not used for it: they count a guarded read as
    a read (it must still receive the value). The right-hand side of `??` is not guarded: `$_GET['x'] ?? $needed` reads
    `$needed` unguarded, so with no definition in the file it is a requirement, and PHPStan reports it in a file nobody
    includes.
  - Only reads at the top level of the included file count (a function, method or closure the file declares has its
    own scope); `$this` and superglobals are never requirements.
  - Transitive: a file that passes a variable on to a file it includes, without certainly defining it, requires it too
    (the walk of a context collects the requirements of the contexts it includes). The include site in such a file is
    not reported when the including file is itself include-only and reached, the site is at its top level and the file
    requires the variable from its own includers (`FileSummary::$requires`): the gap is reported there. A file that
    defines the variable itself on some paths before the include, unsets it, or declares it an optional input does not
    pass the requirement on: its include site is the one not always passing the variable, and is reported.
  - Outputs of earlier includes and `@orisai-spaghetti-var-out` declarations define the variable (they are in the
    scope). Bootstrap includes are not exempt: their exemption concerns `variableDefinedByInclude` only.
  - The walk of every included context records, at each top-level `Variable` node PHPStan's node callback gives, the
    unguarded reads of variables the context does not certainly define and the scope does not certainly define
    (`RequirementRead`), and at each top-level include site the requirements of the target's context the context does
    not certainly define (`SummaryBuilder::readByIncluded()`). Those the includer has to satisfy
    (`SummaryBuilder::requires()`, the rules below) are the context result's `requires` (name:
    certain, file of the first read; part of the `exit:<file>@<context>` value, so the includers are re-analysed
    when they change). `IncludeHeaderRule` reports them at the site from the site's context
    (`IncludeContexts::after()`).
- **What a function called before may define as a global is not certainly undefined.** `global $x` or
  `$GLOBALS['x'] = …` in a called function defines `$x` for the files running in the global scope, and PHPStan's scope has
  nothing of it. Where such a call may run before, a variable the included file needs, declared by its header or read
  unguarded, is reported in the weaker tier (`includedVariablePossiblyUndefined`), and the tip says why. It stays
  reported: what the function does with the variable is not followed, so nothing says it is defined there.
  - "Before" is by the source, along every way to the need: the calls that may run before the include in its file (a
    loop included), those of the files included before it, those before the includes that lead to this file (one
    includer is enough, as for any variable only some includers pass). For an unguarded read also those before the read
    in the included file; one read nothing precedes keeps the certain finding.
  - Which calls count is said at the
    [declared outputs](#declared-outputs) (`CalledGlobals`). The object of a method call
    before the include has the type it has at the include.
  - The finding stays certain where the function is not called or is called later, in a file that only runs in functions
    and, without `orisai.spaghetti.unseenCallsMayRead`, for a callee not known or deeper than followed.
  - Pinned by `Integration\CalledGlobalsTest`.
- **A read no value of the includer reaches is the file's own.** PHPStan's scope certainly defines the variable there
  (the file wrote it on every path, an argument PHPStan saw written back included), or only the file's own `unset()` may
  leave it undefined there (the tracing core's reaching writes of the top level, `ReadVariables::$readOrigins`).
- **A variable the file defines itself on some paths is reported in the file only.** `if ($c) { $x = 1; } echo $x;`: the
  file produces `$x` and misses a path, so no includer is known to be meant to pass it, and one read in a file many
  pages include would be reported at each of them. PHPStan's report in the file is the finding, whatever the sites pass.
  A header that declares the variable says the includers pass it, and then the sites are judged by the header.
  - A definition is a write that names the variable, leaves it defined and may be the last before the read: an
    assignment (also of an offset, a destructuring, `foreach`, `catch`), a binding (`=&` on either side, `static`,
    `global`, a closure's `use (&$x)`), an argument PHPStan saw written back, an include of a file that itself defines
    it (the `defines` of its walk, transitively). `Summary\OwnDefinitions` decides from the origins in the per-file
    facts and what the walk saw. Passing the variable or its offset by value (`f($x)`, `f($x[0])`), writing its property
    (`$x->p = 1`) and `unset()` define nothing.
  - A definition only after the read, or on a branch that does not lead to it, does not count:
    `echo $x; if ($c) { $x = 1; }` requires `$x`.
  - **A write that does not name the variable is no such definition.** `extract()`, `$$name`, `parse_str()` of one
    argument, `eval`, an unresolved include, and an included file with one of these may define any variable: nothing
    says it is this one, and the site that forgot to pass it would lose its finding. So the read stays reported at the
    sites and in the file, in the weaker tier, which is right in both cases.
    One of known names (`extract(['x' => 1])`) is a definition of these and of no other.
  - **The site keeps the finding where PHPStan reports none in the file**, so that no such read is silent: without
    `checkMaybeUndefinedVariables` (level 0), and for `$argc` and `$argv` in a file run in a function where the PHP
    running PHPStan registers them (`cliArgumentsVariablesRegistered`): PHPStan takes the file for one of the global
    scope.
  - The top level of a file with `goto` is not followed: its reads stay reported at both places.
- **A read of a variable the file never defines is reported in the file too.** PHPStan's own `variable.undefined`
  ("Variable $x might not be defined.") on a read in an included file is kept beside the findings of the sites, as for
  an included template in orisai/phpstan-nette: the file reads a variable nothing in it promises, and the sites are
  where the value is missing.
  - A header declaring the variable is the promise: inside the file the variable is certainly defined, so PHPStan
    reports no read of it, and a site that does not pass it is reported by the header contract. A read after the file's
    own `unset()` stays reported.
  - Pinned by `Rule\IncludeRequirementRuleTest` (the sites), `Rule\IncludeRequirementInFileTest` (the file) and
    `Rule\IncludeRequirementNotReportedInFileTest` (the sites where PHPStan reports nothing in the file) on the same
    fixtures: `Fixtures/Requires`, `Fixtures/RequiresOwn` (the file's own `unset()`, what does not define a variable),
    `Fixtures/RequiresPartly` and `Fixtures/RequiresDefined` (every kind of definition on some paths, the header
    declarations, a file passing the requirement on).

### What a header says the file throws and returns

- **`@throws` and `@return` of a header are the include's.** They are PHPStan's own tags with their meaning for a function:
  the include throws what `@throws` names (`void`: nothing) and gives the type of `@return` (`never`: the path ends).
  A tag the header does not have says nothing: anything may be thrown, the value is the one of the file's code
  (`mixed` for a file outside the analysed paths). `@return void` keeps the computed value too, as an include always gives one.
  The declared types win over the code, which is judged in the file.
  - The two tags do not make a doc comment a header, only a variable does: a licence or a doc comment of the file with
    a `@return` is no contract. In a header that is the doc comment of a function or a class they are of that declaration.
  - A `@throws` that is no `Throwable` and a `@return` that cannot be resolved count as absent; PHPStan reports the first,
    `HeaderOutputTagRule` the second and unknown classes of `@return`.
  - The tags stay with a header whose last variable tag is reported as unused: the fix would leave no header.
- **PHPStan reads a `@throws` on any statement**, so the marker before an include statement gives it one with the classes
  of all its targets (`SeedEffects::includeThrows()`, `Typing\IncludedThrows`). One target that says nothing leaves
  PHPStan's implicit throw point. Not touched: a statement with an own `@throws`, and one that does more than the
  include (`$v = include …` and `return include …` do not, a path with a call does, except `dirname()`), as the tag would
  speak for all of it.
  - The comment is synthetic: it goes first, where PHPStan takes it, at the position of the statement's first comment,
    so `--fix` never writes it. Each walk sets it anew, as a file of several contexts and a trait are walked more
    than once.
- **An analysed file is judged against its header as PHPStan judges a function**, with PHPStan's checks, identifiers,
  levels and `exceptions` parameters; the package has no setting of its own.

  | Setting | The code throws what `@throws` does not name | `@throws` names what the code does not throw |
  |---|---|---|
  | the defaults | nothing, for `@throws void` `throws.void` (level 3) | `throws.unusedType` (level 4) |
  | `check.missingCheckedExceptionInThrows: true` | `missingType.checkedException` for a checked exception on every level, also in a header without `@throws` | `throws.unusedType` |
  | `check.tooWideThrowType: false` | as without it | nothing |
  | `implicitThrows: false` | as without it | also reported where a call without `@throws` or an include could throw it |
  | `checkedException…`, `uncheckedException…` | which exceptions `missingType.checkedException` is about | no change |

  - `HeaderThrowsRule` walks the top level again for its throw points, as PHPStan gives rules no node with those of a file.
    It does so only for an included file with a header and a check that applies. PHPStan's rules themselves need
    the reflection of a function, so their checks are called; the few lines of the `void` rule are mirrored.
  - `HeaderReturnRule` calls the check of PHPStan's `ReturnTypeRule` at each top-level `return`. The end of the file is
    `return.never` with `@return never`, and `return.missing` where the type does not accept the `1` PHP gives there.
  - A file without a header has no contract and gets neither check.
  - Pinned by `Integration\HeaderThrowsTest`, which compares each setting with functions of the same code.

### Unused header variables and reads by name

- **A header variable nothing reads is reported on its tag.** `orisai.spaghetti.headerVariableUnused`, once per tag on
  the tag's line, always on, in the weaker tier of findings (a tag that does nothing, not a bug): the included file, and
  every file it includes at its top level, transitively, never reads the variable's value (at the top level, through a
  closure's `use` or an arrow function, through `global` or `$GLOBALS['x']` in a function or method it declares). A
  variable only assigned, unset or named by a PHPDoc tag is not read, nor one read only after the file assigned it on
  every path (`$title = 'Home'; echo $title;`, an include after the assignment included). Such a tag
  gives both this finding and the contract findings of the include sites that violate it: while the tag declares the
  variable, the includers must pass it. The read flags are part of the `header:<file>` value.
- **The line is the tag's first**, that of `@phpstan-var` before `@psalm-var`, `@phan-var` and `@var`
  (`Summary\HeaderTags`), also where its type takes several lines.
- **`--fix` removes the variable's tags and nothing else**: whole lines with a multi-line type and the description up to
  the first blank line, every byte beside them kept. `@orisai-spaghetti-var-optional` goes with the `@var` tags,
  `@orisai-spaghetti-var-out` stays: it declares something else. An empty doc comment goes with one of the blank lines
  around it. A tag on the same line as another one is not removed: the parser reads the second as the first's
  description.
- **Several tags are fixed in one round, the comment in the next.** Each finding removes only its own tag, as an ignored
  one must stay. Where all of them together empty the comment (or leave it declaring nothing while another would become the header), the last one's diff covers every line of it: PHPStan
  skips a fix overlapping an applied one, and in the next round the last tag is alone and takes the comment with it.
- **A fix never gives another finding.** `FileSummary::$removableTags` leaves out a variable
  - the file, or what it includes, writes without declaring it as an output, where the file declares outputs (an
    includer reading it would get `undeclaredIncludeOutput`) or no includer is sure to have it afterwards
    (`variable.undefined` of PHPStan);
  - a file included at its top level declares too (its include site would no longer define it; that file is fixed first,
    this one in the next round);
  - that keeps an include a bootstrap include, for which a variable a `@var` names counts as read
    (`variableDefinedByInclude`).

  The rule adds the doc comment whose last declaring tag has to stay because another one would become the header.
- **A variable a file with outputs only writes may be an output with the wrong tag.** The tag hides
  `undeclaredIncludeOutput` at the includers reading the variable afterwards. The finding stays, as the input is not
  used, and its tip names `@orisai-spaghetti-var-out`.
- The fix is pinned by `Rule\HeaderVariableUnusedRuleTest`, `Rule\HeaderTagRemovalTest` and
  `Integration\CliHeaderFixTest` (`Fixtures/HeaderFix`).
- **A file run in a function reads the header's variables as globals.** What a function, method or closure of the file
  (or of a file it includes at its top level) includes sees that function's variables, so a plain read of the name there
  is no read; `global $x`, `$GLOBALS['x']` and the functions it declares reading either are (`ReadVariables::$globals`),
  followed through its own includes. A `global $x` counts also where the function only writes the variable, as in a
  function the file calls (below). A file that itself runs only in functions has no global header variables: none of
  this applies to it, and `global $x` or `$GLOBALS['x']` in it is no read of them (`ReadVariables::$onlyGlobals`).
  What its top level, or that of a file it includes there, cannot name (an unresolved include, `get_defined_vars()`,
  `$$name`, `eval`) sees the function's variables and is a cause as elsewhere; `$GLOBALS` is not.
- **A function called may use the variable as a global** (`Rule\CalledReads`, `Seam\Effects\NamedGlobals`). Of a file
  whose variables may be the globals the calls are followed at its top level, in the functions and closures it declares
  and in the files it includes, `NamedGlobals::Depth` bodies deep: functions, static methods, constructors, closures
  and names called in place or from a variable the file gave them (`$name = 'read'; $name()`), callbacks and methods of
  an object whose class the top level tells (`Seam\Effects\ScriptTypes`: the
  file's entry, an assignment and its `@var`, the values of a `foreach`, a `catch`, a declared return type; in a called
  body only `$this`). A call or an include the object is passed to is taken to leave its class.
  - **A callback given in the call is taken to run** (`Seam\Effects\CalledBodies`): a closure given to any call, a literal
    name (`'read'`, `'Reader::read'`, `['Reader', 'read']`, `[$reader, 'read']`) given to a parameter whose type is a
    callable. One in a variable or an array of callbacks, or given to a callee that is not known, is not followed.
  - A body that names the variable (`global $x`, `$GLOBALS['x']`), to read or only to write it, makes the finding go: a
    tag the fix removes must be one nothing needs. The order of the calls and the file's own writes does not count.
  - **What a call does not show leaves the finding certain, with its fix**: a use by name in a called body, an include
    there, a call of the top level whose callee is not known (`$callback()`, `new $class`, a method of a `mixed`). Such a
    read is rare (a file a helper includes that has `global $x` itself), and one helper with an include would weaken the
    finding in every file that reaches it.
  - With `orisai.spaghetti.unseenCallsMayRead` on (default `false`) these make it not judged
    (`headerVariableReadsOpaque`), and with them all else a call may run that no followed body shows
    (`Seam\Effects\UnseenCalls`), so no finding is certain only because a call was not followed:
    - a callee that is not one body: a method of an interface, an abstract one, one a subclass in the scanned files
      overrides (`Hierarchy\Finality` of the core; not of an object made there), one answered by `__call()`,
    - in a called body, or in a function the file declares, any callee not known, and a method of an object other than
      `$this`, also where a declared type names its class: such a method is not followed. One of a class of PHP is known,
    - a callback given to a function of PHP that is no closure and no literal name,
    - an object converted to a string by a `__toString()` that is not PHP's: `echo`, `print`, `.`, `"$x"`, `(string)`, an
      argument for a string parameter. Its class is that of the declared types (`Seam\Effects\BodyTypes`); a value of no
      known class counts as no object, or nearly each `echo` would be such a call,
    - a call of a body deeper than followed, unless that body is reached by fewer calls too (a recursion hides nothing).

    A name that is not found does not count, as an include of a missing file. What PHP runs without a call in the code (a
    destructor, an autoloader, `__get()`, an iterator) is not looked for. The option changes nothing for the uses by name
    and the includes of the file, of its own functions and of the files it includes (below).
  - The same option weakens "is not defined" to "might not be defined" for an input, a read and an output where such a
    call may run before (`CalledGlobals`); an include or an `eval()` in a called body counts there too.
  - Without the option a body is looked at only for `global` and `$GLOBALS`, the last one followed without its facts.
  - The rule asks this only for a variable nothing else reads, so the walk costs nothing elsewhere; each file read is a
    dependency of the file with the header. Pinned by `Integration\CalledReadsTest`.
- **Where unknown code may read the variable, "never read" is not judged.** A header variable no known code reads is
  reported on its tag as `orisai.spaghetti.headerVariableReadsOpaque` instead where the file, or what it includes, has
  - an include of the top level that cannot be resolved ("… is not read by the known code, but an include in
    lib/load.php cannot be resolved to a file, which may read it."); one the file assigns the variable before
    on every path does not count, as it cannot see the value passed;
  - such an include in a function, which may run a file reading the variable through `global` ("… which may read it
    through global.");
  - such an include, of either kind, of a file that is not followed and whose code cannot tell ("… but lib/load.php
    includes vendor/lib/x.php, which is outside the analysed paths and cannot be parsed, so it may read it."): the next
    rule;
  - a use of variables by name that may read it, in the top level or, of the globals, in a function ("… but
    get_defined_vars() in lib/debug.php may use it by name."): the table below.
- **A file outside the analysed paths is judged by its header, without one by its code, as an analysed file is**, the
  files it includes at its top level too. What its functions include is not followed: of a global such an include is not
  judged ("… includes a further file, which may read it through global."). Of a file that is not followed, in this
  order:

  | The file | The includer's header variable |
  |---|---|
  | has no PHP code, does not exist or is Composer's autoloader | not read |
  | reads it at its top level (in a function that includes it: reads the global) | read |
  | is left out by `excludePaths`, or too large | by its tokens, below |
  | does not parse | not judged |
  | has a header declaring it, `@var` or `@orisai-spaghetti-var-optional` | read |
  | has a header not declaring it, or only as `@orisai-spaghetti-var-out` | not read, whatever the file does by name or includes |

  - **An excluded file is never parsed into a syntax tree**: it may be left out because it is broken or too large for an
    analysis. `Includes\ExcludedCode` reads its tokens where it has at most 512 KiB and PHP's own parser accepts it
    (`TOKEN_PARSE`: linear, without a tree). A variable or a string literal with the name anywhere in it is a read, a write or
    another function's variable too; `$$name`, `$GLOBALS`, `eval`, `compact()`, `extract()`, `get_defined_vars()` and an
    include are not judged; a larger, unreadable or broken file is not judged either, so its variables are never "unused"
    and `--fix` keeps their tags. Whether it has code is told by its opening tag, searched for in chunks. Pinned by
    `Unit\Includes\ExcludedCodeTest` and `Integration\NotAnalysedFilesTest`.
  - The declaration counts as a use although nothing checks it there: no finding reports an unused `@var` of a file that
    is not analysed. In an analysed file it does not count, only the code does; the unused tag is reported there first.
  - A plain read of a variable the header leaves out counts, as in an analysed file: a certain finding must hold for the
    code that runs. An optional input may be used, so it counts as `@var` does; an output is what the file gives.
  - A header describes the variables of the scope including the file. For an include in a function it says nothing about
    the globals, which are judged by the code (`global $x`, `$GLOBALS`; an include in it is not judged).
  - An edit of the file changes the answer: its hash is a dependency of the summaries, the answer a part of the
    `header:<file>` value of the file with the header. Pinned by `Fixtures/HeaderReadsOutside` and
    `Integration\NotAnalysedFilesTest`.
- **A use by name is judged by what PHP does with it.** What only writes reads nothing; a known name is a read of that
  variable and of no other; only a read of a name not known may be of any.

  | Use | Reads |
  |---|---|
  | `$$name = …`, `[$$name] = …`, `foreach (… as $$name)`, `$$name = &$x`, `unset($$name)`; the same of `$GLOBALS[$key]` | nothing |
  | `extract($row)`, with `EXTR_OVERWRITE`, `EXTR_PREFIX_ALL`, `EXTR_PREFIX_INVALID`, each with `EXTR_REFS` | nothing |
  | `extract()` with `EXTR_SKIP`, `EXTR_IF_EXISTS`, `EXTR_PREFIX_SAME`, `EXTR_PREFIX_IF_EXISTS` | the keys of the array: what it writes depends on whether they exist |
  | `$$name` as a value, in `isset()` and `??`, with an operator (`.=`, `++`), an offset or a property of it written, a reference to it, an argument | the names of its type |
  | `compact($names)` | the names of its type, nested arrays included |
  | `$GLOBALS[$key]` read, updated or its offset written | the global of that name |
  | `$GLOBALS` as a whole, `get_defined_vars()`, `eval`; below PHP 8.0 `assert()` of an expression that may be a string | any |
  | `global $$name` in a function | the global of that name, where the body reads a variable of that name (any, where it reads by name or includes a file); nothing at the top level |
  | `parse_str($query)` below PHP 8.0 | a variable declared as an array, which it may append to (`a[]=1`) |

  - A name is known where PHPStan's type of the expression is a constant string or a union of them (at most 32), in
    every context the file is included in; a trait's body is not judged by the walk of its file. A type of a variable a
    write by name may have changed since is not trusted (`$name = 'a'; extract($row); echo $$name;` may read any).
  - A use after the file assigned the variable on every path does not count: it cannot see the value passed.
  - An arrow function sees no variable around it by name, `compact('x')` of a literal name included; `eval` and `$GLOBALS` in one reach the globals.
  - Pinned by `Rule\HeaderReadsExactRuleTest` and `Integration\HeaderInvalidationTest` (a name that changes).
- **One finding per variable, naming the first such place**: the file's own by position, then those of the files it
  includes by path and position. A variable a known read uses is not reported.
- **Never silent**: a finding of its own identifier can be ignored apart from the certain one. The suffix is the one
  orisai/phpstan-nette gives what its analysis cannot judge (`…Opaque`). `SummaryBuilder::headerRead()`,
  `FileSummary::$opaqueReads` (part of the `header:<file>` value). Pinned by `Rule\HeaderVariableUnusedRuleTest`
  (`Fixtures/HeaderReadsOpaque`, `Fixtures/HeaderReadsByName`, `Fixtures/HeaderReadsOutside`),
  `Integration\HeaderInvalidationTest` and `Integration\NotAnalysedFilesTest`.
- **A call of a dynamic name does not read by name.** PHP refuses a dynamic call of `extract()`, `compact()`,
  `get_defined_vars()`, and of `parse_str()`/`mb_parse_str()` with one argument and `assert()` of a string (PHP 7.4: a
  warning, the call does nothing; PHP 8: an `Error`), so `$callback()` reads only `$callback`. The exception PHP makes
  is kept: `call_user_func()` and `call_user_func_array()` of a literal name of such a function compile as a direct
  call and see the caller's scope, so they read every variable (pinned on 7.4 and 8.4 by
  `Behaviour\DynamicCallBehaviourTest`).

### Optional inputs

- **An optional input is declared with `@orisai-spaghetti-var-optional`.** `@orisai-spaghetti-var-optional Type $name`
  in the header declares an input the include sites need not define: a site that does not define it is not reported (no
  `includedVariableUndefined` family); a site that defines it, certainly or possibly, passes a type checked as for a
  mandatory input (`includedVariableType`). Inside the file the variable is possibly defined with the declared type,
  whatever the sites pass: an unguarded read is PHPStan's own "Variable $x might not be defined." (`variable.undefined`,
  kept: not a requirement), a guarded read or a default (`$x = $x ?? false;`, `if (!isset($x)) { $x = …; }`) is clean
  and after it the variable is certainly defined. It may also be an output (`@orisai-spaghetti-var-out`); it counts as a
  declared input for the closed outputs, for `headerVariableAssignType` and for `headerVariableUnused`. A tag without a
  type and a variable is `headerOutputInvalid` ("PHPDoc tag @orisai-spaghetti-var-optional has invalid value ($nothing):
  it needs a type and a variable.", tip "Declare an optional input of the included file as
  @orisai-spaghetti-var-optional Type $name."), an unknown class or an unresolvable type
  `class.notFound`/`varTag.unresolvableType`, as for `@orisai-spaghetti-var-out`. Not supported for a file outside the
  analysed paths (its header's `@orisai-spaghetti-var-optional` is ignored there).
  - Why this syntax: a header doc of each candidate on a file read in an `echo` and a `??`, analysed by PHPStan alone at
    level max (PHPStan 2.3.6 and 2.3.7, the same results on both; (c) in its current spelling on 2.4.0):

    | Candidate | PHPStan's own findings | How PHPStan types the variable | Package can read it | Mistaken for nullable |
    |---|---|---|---|---|
    | (a) `@var bool ?$name` | `varTag.noVariable` "PHPDoc tag @var does not specify variable name." (the parser reads `bool` with no variable and `?$name` as the description) | not declared: "might not be defined", `mixed` | only by its own text parsing, against PHPStan's reading | yes: `?` before a name reads as `?Type` |
    | (b) `@var bool $name?` | none | a plain `@var bool $name`: certainly defined, `bool` (`nullCoalesce.variable` "always exists and is not nullable" on `$name ?? …`); the `?` is silently a description | yes, but PHPStan without the package (and any other tool) reads the opposite: a mandatory, certainly defined variable; the package would have to undo PHPStan's own `@var` | less (array-shape `key?:`), but silent |
    | (c) `@orisai-spaghetti-var-optional bool $name` | none (an unknown generic tag) | not declared ("might not be defined", `mixed`) | yes, exactly as `@orisai-spaghetti-var-out`: PHPStan's PHPDoc parser gives a generic tag whose value is parsed again as `@var <value>` | no |

    (c), mirroring `@orisai-spaghetti-var-out`, is the only one that parses cleanly on the whole range, that PHPStan
    alone reads as "not declared" (the conservative meaning) and that cannot be read as a nullable type.
  - `SourceFacts::tagged()` reads both tag families (`optionals` in the per-file facts), `HeaderTypes::outputs()`
    resolves them, the walk and the summary add them to the header map (`FileSummary::$optional` names them, the raw
    tags are `$optionalTags`, both in `header:<file>`), `SeedEffects::entryVariables()` enters them possibly defined
    with the declared type (also in the walks, through the temporary summary), the requirement collection skips them,
    `IncludeHeaderRule` skips their undefined checks, `HeaderOutputTagRule` checks their tags. Pinned by
    `Rule\OptionalInputRuleTest`, `Rule\OptionalInputInsideTest`, `Rule\HeaderOutputTagRuleTest` (`Fixtures/Optional`).
- **A defaulted optional input has its declared type joined with the default's.** After the file's default of an
  optional input at its top level the variable is certainly defined with the declared type without `null` (`??` and
  `isset()` replace `null` too) joined with the type of the default, and the includers continue with that:
  `@orisai-spaghetti-var-optional int<1, 5> $limit` and `if (!isset($limit)) { $limit = 10; }` give `10|int<1, 5>` in
  the file and after the include, `@orisai-spaghetti-var-optional string|null $title` and `$title ??= 'none';` give
  `string`. The default statement is checked as an assignment of that type (`headerVariableAssignType`): `$x = $x ?? D;`,
  `$x = $x ?: D;` and the `isset()`/`empty()` ternaries assign the declared type without `null` (without the falsy
  values for `?:` and `empty()`) joined with `D`'s, the type of the right side in a guarded read (below; pinned by
  `Rule\HeaderVariableAssignTypeImplicitMixedRuleTest`), so a default the declared type does not accept is reported and
  one it accepts is not, as for `$x ??= D;` and `if (!isset($x)) { $x = D; }`. A plain `@var` input is certainly
  defined: `$x = $x ?? D;` is PHPStan's own `nullCoalesce.variable`. At the file's entry the variable stays possibly
  defined and, read there, `mixed`: PHPStan's `MutatingScope::getVariableType()` returns `mixed` for any variable whose
  certainty is maybe while `canAnyVariableExist()` holds (the top level of a file, or after `extract()`), whatever type
  the scope holds for it
  ([phpstan-upstream.md](phpstan-upstream.md#a-maybe-defined-variable-at-the-top-level-reads-as-mixed)).
- **A guarded read has the declared type.** Every rule sees it, as the type of the expression in the scope
  (`Typing\OptionalReadTypeExtension`, pinned by `Integration\GuardedReadTest`): a variable a guard left certainly
  defined (`isset($x)`, `!empty($x)`) has the declared type narrowed as the guard narrowed it, and the forms of
  `OptionalDefaults::defaultIn()` (`$x ?? D`, `$x ?: D`, the `isset()`/`empty()` ternaries) have the declared type
  without `null` (without the falsy values for `?:` and `empty()`) joined with `D`'s. It holds while the input keeps the
  value it entered the file with: at the entry a marker `Seed::entered($x)` is tracked with the declared type, and
  PHPStan drops it at any write of the variable (also on one path only: the merged marker is then not certain). An
  unguarded read stays `mixed` and possibly undefined.
- **Every common shape of a default counts.** Derived from PHPStan's scope where it can: after each top-level statement
  naming an optional input, a marker asks PHPStan's scope whether the statement left the input certainly defined for
  the first time (a pending flag, `Seed::optional('<name>')`, is `false` once it was) and still reads it as `mixed`;
  then the input gets the declared type the statement kept, without `null`, or without the falsy values
  (`TypeCombinator::removeFalsey()`) where the statement tests the input with `empty()`, `!` or `?:`, joined with the
  values the statement assigns it (the right side of a `??`, the other branch of a ternary with the input in one, else
  the whole assigned expression, typed in the scope after the statement).
  - So every shape PHPStan's scope understands counts: `$x = $x ?? D;`, `$x ??= D;`, `if (!isset($x)) { $x = D; }` with
    or without braces, `if (isset($x) === false)`, a default in the `else` of an `isset()` test, `$x = isset($x) ? $x :
    D;`, `isset($x) || exit;` (no default: the declared type without `null`), `if (empty($x)) { $x = D; }` and `$x = $x
    ?: D;` (the declared type without its falsy values, joined with `D`'s: `@orisai-spaghetti-var-optional int` and
    `'d'` give `'d'|int<min, -1>|int<1, max>`), several inputs in one `if (!isset($a, $b)) { $a = …; $b = …; }`. That
    last one is sound only for the inputs the body assigns: it runs when any of them is not set, so an input it does not
    assign may still be undefined afterwards, which PHPStan's scope says (it stays possibly undefined and `mixed`), and
    an input that was set keeps its value, non-null.
  - The syntax decides only where the scope cannot: `isset($x) || $x = D;`, `isset($x) or $x = D;` and `!isset($x) &&
    $x = D;` (an expression statement's `||` merges the scope after its left operand, not its truthy one, so PHPStan
    keeps the variable possibly defined) are recognised as such and make it certainly defined.
  - Not a default, as PHPStan's scope says: `if (!array_key_exists('x', get_defined_vars())) { $x = D; }` (PHPStan does
    not narrow by it: possibly undefined, `mixed`) and `extract($defaults + get_defined_vars())`. A statement with an
    include, `extract()`, `parse_str()` or `$$name` is never read as a default: what it gives a variable is not its
    syntax. A statement that writes the input in another way (by reference, an operator, a destructuring, `foreach`,
    `catch`, `global`, `static`, `unset()`) leaves PHPStan's type.
  - Accepted approximation: the kept part is the declared type without `null` even where the statement narrowed it
    further (`if (!isset($x) || $x > 10) { $x = 10; }` keeps `int`); the type after a default may be wider than exact.
  - `Typing\OptionalDefaults` (the markers and their attribute: per name the assigned values, the falsy test, the
    guarded assignment shape), `SeedEffects::defaulted()`. Pinned by `Typing\OptionalTypeInferenceTest`
    (`Fixtures/OptionalShapes`, every shape above, in the file and after the include).

### What an included file gives its includers

- **Without a header the includer's variables are computed**: after the include each is the union of what it was and
  of everything the file may have written, possibly undefined where the file may unset it or creates it on some paths
  only; the same for an analysed file and one outside the analysed paths that is followed. An include gives exactly what
  PHPStan gives for the file's code in place of the include, so what PHPStan does not see there is not seen here either:
  `extract()` or `$$name` with a name that is not known, `$GLOBALS['x'] = …`, a called function's `global $x`
  ([phpstan-upstream.md](phpstan-upstream.md)). Pinned by `Integration\IncludeInPlaceTest`.
- **Both an automatic check and declared outputs.** The full analysis works out of the box; a declaration is a
  deliberate interface tightening what is allowed. Out of the box, every variable an included file writes is an output
  and only the surprising ones are reported, in the weaker tier (`variableDefinedByInclude`): a variable not defined in
  the includer before the include, which the includer reads afterwards, at an include that is not a bootstrap include,
  and which no header declares.
  Deliberately, a header may declare outputs after PHPStan's `@param-out` (`@orisai-spaghetti-var-out Type $name`): the
  file must leave the variable with that type on every path back to the includer, the includer sees the declared type,
  and once a file declares any output its outputs are closed (below). A file without `@orisai-spaghetti-var-out` keeps
  the automatic check for the variables it creates; with any header it may not overwrite one of the includer's without
  declaring it (below).
- **Which includes are bootstrap includes.** The automatic criterion is the default: the site is the includer's first
  include and before it the includer assigns only variables the target reads. A parameter listing bootstrap files
  replaces it when set.
  - "First" and "before" follow the tracing core's flow of the including body (`IncludedValueReads::assignsOnly()`):
    no other include may run before the site (an include on the other branch of an `if` does not, one earlier in a
    loop does), and an assignment counts where it may reach the site (an assignment, destructuring, `foreach`,
    `catch`, reference, `static` or `global`; one on a path that returns does not, one later in a loop does). A write
    of names the body does not name (`extract()`, `$$name`, `eval`, `parse_str()`) that may run before the site makes
    it no bootstrap include. Pinned by `Rule\IncludeDefinedVariableRuleTest` (`Rule\Fixtures\BootstrapFlow`).
- **Read afterwards means the included value may reach the read.** The tracing core's reaching writes of the body
  holding the include decide (`Seam\Effects\IncludedValueReads`), with the include assumed to write the variable: a
  read, a guarded read, an update, a write through it or a capture (an arrow function, a closure's `use`) that the
  include's write may reach on some path counts. A branch, a `catch`, a `foreach` that may run no time and an early
  `return` leave a path that keeps the included value; a read before the include in a loop sees it from the next
  iteration, and so does an include there whose file reads the variable before surely writing it: another one (two files
  on the branches of an `if` in a loop) or the same one on its next pass, but for a file a `_once` include ran already.
  Pinned by `Rule\IncludeDefinedVariableRuleTest` (`Rule\Fixtures\OverwritesLoop`). A whole-variable argument counts as a read when the callee's declaration takes it by value or the tracing
  core does not know the callee (a method of an object of unknown class), as a value is passed. Taken by reference
  (`Dispatch\ArgumentPassing`), the callee's body decides (`Summary\MethodSummaries::bodyOf()`,
  `Seam\Effects\ReferenceArguments`): the argument counts as a read when the value the parameter enters with may reach
  a read of the body (a `foreach` over it, `$x[] = …` and `$x .= …` read it), passing it on by reference counting as
  that callee's body says. The call surely replaces the variable when the entered value reaches no end of the body,
  else it may keep it. Where the body cannot prove a read, the argument keeps the out-parameter reading, no read and a
  sure write, as open is not reported: a body more than `ReferenceArguments::Depth` bodies deep, a parameter met again
  on the way, a body with a `goto`, a variable variable, a scope read by name or another reference to the parameter,
  and a method call that may run an override (a method neither private nor final, called on `$this` or through
  `static::` in a class that is not final), whose own body is not claimed. An answer depends only on the body, the
  parameter and the depth it is asked at, never on which call of the file asked first. A callee without a body to read
  (an internal function, an abstract method) takes the out-parameter reading too, except an internal one whose PHPStan
  signature says it reads the argument (`sort()`, `array_push()`, `end()`, `settype()`): a read that may keep the
  value. PHPStan marks every by-reference parameter of code as creating the variable, so only internal signatures
  tell; `preg_match($p, $s, $x)` creates it. At a file's top level, whose locals are taken as the globals, a call
  whose callee's body is known reaches the variable as a global by the same rules (`ReferenceArguments::global()`):
  the call counts as a read when the value the global has at the call may reach a read through `global $x`, or the
  body reads it through `$GLOBALS['x']` or in a call it makes and writes it nowhere; a body writing it through
  `$GLOBALS['x']` or in a call it makes reads nothing. A write through `$GLOBALS['x']` surely replaces it, one through
  `global $x` as the entered value reaches the body's end, and the calls the body makes replace it as they answer. A `$GLOBALS` read by a dynamic key, an `unset()`, `static` or `=&` of the bound variable and a variable variable
  surely replace it and read nothing; a callee not known, without a body or overridable leaves it as it is, like a
  call the tracing core does not follow. The declaring files and the bodies'
  files are result-cache dependencies. A path is kept only without an effect
  the package cannot know: an `extract()`, `parse_str()`, `eval`, a call that may take the variable by reference and
  surely replaces it, a call of a callee the core does not know or an include of a file whose writes it does not know
  replaces the value as far as the check goes, a reference to the variable or a `goto` makes the answer open, and open is not
  reported. A later include of a file the package knows keeps the value unless the file surely writes it. Pinned by
  `Rule\IncludeDefinedVariableRuleTest` (`Rule\Fixtures\ValueReads`, `Rule\Fixtures\ArgumentReads`,
  `Rule\Fixtures\ReferenceReads`, `Rule\Fixtures\GlobalReads`) and `Integration\ArgumentPassingInvalidationTest`.
- **A later include reading a variable counts as a read.** For `variableDefinedByInclude`, a variable an include
  defines is read after it also when a later include of the same body has a target that may read it before writing it
  (transitively over that target's top-level includes).
- **A later include reads first where the value it enters with may reach a read.** Whether a target "may read it before
  writing it" is the tracing core's reaching writes of the target's top level (`ReadVariables::$readFirst`): a read, a
  guarded read, an update, a closure's `use`, an arrow function's capture or `compact()` that the value on entry may
  reach on some path counts, so a write in a branch, a `foreach` or `catch` that may not run, or a loop leaves the read
  a first read, and PHP's order of evaluation holds (the right side of an assignment before its target): an included
  file doing `$count = $count + 1;` reads `$count` first, so `variableDefinedByInclude` is reported at the earlier
  include that defined `$count` (`Rule\Fixtures\FirstMention`: `define.php` defines it, `count.php` continues it;
  `Rule\Fixtures\ReadFirst`). A read after the file's own `unset()` reads nothing of the includer, a read by name
  (`$$name`, `get_defined_vars()`) counts nowhere, and over the target's top-level includes a name the target assigned
  on every path before the include is not read first by what that include reads. This also reports a loop counter (`$i =
  0; … $i++;`) that a later included part continues with `$i++`, until a header declares it (next rule).
- **A variable a header declares is a contract, not a hidden output.** `variableDefinedByInclude` reports only a
  variable neither side declares; what a header declares is checked by the header rules (`includedVariableType` and
  `includedVariableUndefined` at the reader's site, `headerOutput*` where the definer goes back).
  - The defining side: every file that writes the variable declares it with `@orisai-spaghetti-var-out`, itself or
    through a file including it. A file declaring outputs is closed, so this decides for an include that reaches it
    through a file without outputs (`FileSummary::$declaredWrites`).
  - The reading side: a later include's read counts only when no header on the way to it, the reading file's own or one
    of a file including it, declares the variable with `@var` or `@orisai-spaghetti-var-optional`
    (`IncludeReach::readsFirstUndeclared()`, part of the `header:<file>` value). One read without a declaration is
    enough to report, the including file's own read after the include always is one.
  - An undeclared counter continued by a later include (`$i++` with no write before it) stays reported whatever its
    pattern: a counter starting at what an unrelated loop left is what the rule exists for.
  - Pinned by `Rule\IncludeDefinedVariableRuleTest` (`Rule\Fixtures\DeclaredReads`, `Rule\Fixtures\DeclaredWrites`)
    and `Integration\HeaderInvalidationTest`.
- **What one included file defines reaches a later include through an includer that never names it.** The exit filter
  keeps what the includer's other include targets may read (the demand set, closed over their top-level includes and
  the includer's own includers), so `$x` that `a.php` defines reaches `b.php` with its type and certainty, also through
  a further hop (`b.php` including `c.php` which reads it), after a conditional include of `a.php` (possibly defined),
  after `_once`, and when `b.php` overwrites it for a later `c.php`; `b.php`'s header is checked against it at
  `b.php`'s include site (`includedVariableType`, or `includedVariableUndefined` when nothing defines it). Such pairs
  are common (a bootstrap's services read by the header, menu and footer parts) and the typing carries all of them.
  Pinned by `Typing\LaterIncludeTypeInferenceTest`, `Rule\IncludeHeaderRuleTest` and `Behaviour\IncludeBehaviourTest`
  (PHP: `$x` is `1` in `b.php`).

### Closed outputs

- **A file declaring any output has closed outputs.** At an include of such a file, a variable the include defines
  that the includer did not define before, that the header declares neither as output nor as input and that the
  includer reads afterwards is reported (`undeclaredIncludeOutput`, certain wording), bootstrap include or not;
  `variableDefinedByInclude` is not reported for such a file. A tag on a file nobody includes does nothing.
- **A file with a header does not overwrite silently.** Whatever its header declares, inputs only too, a variable the
  includer had (defined or possibly defined) that the file writes, is not declared (neither output nor input: an input
  keeps `headerVariableAssignType`; without declared outputs also not one every file writing it declares as its output) and
  that the includer reads afterwards is reported at the include site, bootstrap include or not: "Variable $i read after the include is overwritten by included file
  loop.php, which does not declare it as an output." (for example the included file's `foreach ($rows as $i => …)`
  clobbering the includer's `$i`). A write is what the file itself, or a file it includes at its top level, writes
  syntactically at the top level: an assignment (also an operator assignment or a write through an offset or a property
  of the variable), a destructuring, `foreach` key and value, `catch`, `static`, `global`, a reference, `++`/`--`, a
  by-reference argument (below), and `unset()` ("… is unset by …", the same surprise: the includer's variable is gone).
  A file that writes by name (`extract()`, `$$name`) is not checked for overwrites. Two tiers: certain ("is
  overwritten", "is unset", `undeclaredIncludeOutput`) when the write is on every path back to the includer, otherwise
  possible ("may be overwritten", "may be unset", `possiblyUndeclaredIncludeOutput`): inside a branch or a loop (a
  `foreach` that may not iterate), after a possible `return`.
- **An overwritten variable of a file outside the analysed paths is `mixed`.** Such a file with a header is not walked,
  so of a variable the header does not name its code tells only that it is written: after the include it is `mixed`,
  possibly undefined where the file may unset it or creates it on some paths only (`Foreign`'s `overwrites`,
  `SeedEffects::overwritten()`), and it is reported like one of an analysed file, a new one too (`undeclaredIncludeOutput`
  where the header declares outputs, else `variableDefinedByInclude`). A header naming the variable is believed. Not
  known: what the file writes by name, by a by-reference argument or through what it includes itself, which the
  `includedFileNotAnalysed` of the site stands for. An analysed file between passes it on: what the outside file
  overwrites is read by the files including it, so that they get the variable and leave it `mixed`. Pinned by
  `Integration\NotAnalysedFilesTest`.
- **A header of a file outside the analysed paths may name the variables the file uses for itself**:
  `@orisai-spaghetti-var-clobbered $i`, no type. After the include the variable is `mixed` and possibly undefined, whatever
  the code leaves, and a read of it before the next write is reported as `undeclaredIncludeOutput`, saying that the header
  declares it as clobbered. So the file can say what a look at its code does not show: a write by name, through its own
  includes.
  - It is no permission: a read afterwards is reported with and without the tag, only the wording and the certainty
    differ.
  - An input may be clobbered too. An output may not: its type counts.
  - **Where every includer is known, an analysed file needs no such tag**: in a closed project (`projectType`, read by
    `Seam\Packages`) and in a file marked `@internal`. The walk of the file tells what it writes, so removing the tag
    changes no other finding. It makes no header there, so neither its doc comment's `@throws` counts nor is a header
    after it hidden (in an open project it does where another doc comment holds the `@internal`). Wherever it stands, it
    is reported (`clobberedTagNotNeeded`). What such a file writes by name is not checked for overwrites (above), with the
    tag neither.
  - The facts of a file are the same whether it is analysed or not, so they hold both headers: `SourceFacts::of()` reads
    the one of an analysed file, `ofOutside()` the one of a file outside. `Foreign`'s `clobbered` are among its
    `overwrites`. Pinned by `Integration\ClobberedVariableTest`.
- **In an open project the header of a file that is not `@internal` is its contract** with includers outside the analysis,
  which take such a file for its header alone (`Rule\SharedFileHeaderRule`, `Integration\ClobberedVariableTest`).
  - Every variable the top level, or what it includes there, may write has to be named, as an input, an output or
    clobbered (`headerWriteUndeclared`, once per variable, at the header): assigned, a loop variable, a temporary, one of
    a `catch`, unset or passed by reference; also one an includer could derive from the code, as the header is what its
    author promises and what a reader sees. Not `$this` and superglobals. An output an included file's own header declares
    counts too: the includer does not follow through the header. Of a file writing by name only what it names itself is
    required.
  - A file without a header needs none: an includer outside follows its code.
  - A tag for a variable nothing writes is reported (`headerClobberedUnused`) only when that is certain: not where the
    file, or what it includes, writes by name, has an include that cannot be resolved or calls a function that may define
    the variable through `global`.
  - The tag makes a header there, as in a file outside the analysed paths. Of an analysed file the walk still tells the
    types and the certainty; the tag decides only for one writing by name (`SummaryStore::overwritesOf()`).
  - Such a file is summarised also when nothing includes it. Its outputs, `@throws` and `@return` are checked only where
    an include of it is analysed.
- **`@internal` marks a file** by a doc comment up to its first statement: the header, or one of its own, also before
  `declare` or an import. The doc comment of a function, class or constant describes that (`SeedVisitor::isInternal()`).
  As in PHPStan only the plain tag counts, not `@psalm-internal`. The package is the scope: an include from a file of
  another installed package is reported (`includedFileInternal`), in a closed project too; a file no installed package
  holds is the project's own. PHPStan's scope of a symbol, its root namespace, does not exist for a file. Of a file
  that is excluded, broken or too large the tag is not read; its include is reported as such. Pinned by
  `Integration\InternalFileTest`.
- **An include forgets the properties of the objects the file may change**, as a call does of an object it is given. The
  walk of a file collects the variables whose objects its top level hands to a call or calls a method of (PHPStan's
  `InvalidateExprNode`, which the marker after an include passes on), `$this` included; they are part of the context's
  result (`touched`). Of a file described by its header it is every object the header names and `$this`. An object reached through
  another one (`change($o->child)`) forgets the outer one's properties too, only the name crosses the include. Static
  properties stay, as after a call. Pinned by `Integration\IncludeInPlaceTest`.
- **Certainty carries through unconditional includes.** A write of a file the closed file includes by an include
  statement at its top level before any possible `return` is certain when the included file writes it on every path
  itself: for every target of the site (all of them write it), the path naming no missing file, and a `_once` include
  only where the target has no other include site (a file with a single include site runs there); otherwise possible.
  A fixpoint over the graph, so cycles end.
- **A by-reference argument is a write.** A variable passed to a by-reference parameter of a callee PHPStan resolves (a
  function, a method, a static method, a constructor, a closure or callable whose signature PHPStan knows; internal and
  user-land alike) is a write of the closed-outputs check: every param-out is a write. It comes from PHPStan itself:
  after a call it writes each by-reference argument back with the parameter's out type (its `ArgumentsHandler`: a
  parameter-out extension's type, else `@param-out`, else the declared type of a user-land parameter, else `mixed`)
  through `AssignHandler::processVirtualAssign()`, which reports the write to the node callback as a
  `VariableAssignNode`. The summary build collects those nodes at the top level of each walk (`typedWrites`, unioned
  over the file's contexts and closed over its top-level includes), so it costs no reflection lookup of the package's
  own. A call PHPStan cannot resolve (a dynamic name, `$fn($x)` with `$fn` unknown) writes nothing, as in PHPStan's
  scope. The same node makes the write visible to `headerVariableAssignType` and the output checks (a declared
  variable passed by reference is checked against the out type PHPStan resolved for that call); the exit,
  `variableDefinedByInclude` and the include resolver follow it too (the exit is PHPStan's scope; the syntactic write
  set counts every call argument).
  - **The `@param-out` type is resolved per call**: `ResolvedFunctionVariantWithOriginal::getParameters()` resolves an
    out type's conditional types for parameters (`($flag is true ? string : int)`) with the call's arguments and its
    template types with the call's inferred template map, and the write-back uses that resolved acceptor (pinned by
    `Typing\ParamOutTypeInferenceTest` and `Rule\HeaderVariableAssignTypeRuleTest`: `string` and `int` by the flag,
    `'x'` and `5` by the template, the mismatches reported at those calls only).
- **A by-reference argument is a certain write only where the callee promises it.** `function maybeFill(array &$into)
  { if (rand()) { $into[] = 1; } }` called as a top-level statement on the includer's `$rows` "may be overwritten"
  (`possiblyUndeclaredIncludeOutput`). The position rule: a variable passed directly to a call that is a top-level
  statement (or the value one assigns) before any possible `return` may be certain; anywhere else it is possible. In
  that position the write is certain only when the callee promises it: the parameter has an out type (a user-land
  `@param-out`, resolved per call, or an internal function's from PHPStan's stubs and signature maps), a parameter-out
  extension claims the parameter, or the write is PHPStan's own model of the function. Everything else passed by
  reference is possible: a user-land parameter without `@param-out` (PHPStan writes back its declared type), an
  internal one without an out type (PHPStan writes back `mixed`). There is no hand-kept list of internal functions
  that always write.
  - The decision is the tracing core's scope tier, `Seam\Effects\FileFlow::promises()`: the walk hands the call and the
    virtual assignment to the core's feed, whose `ArgumentScope::isWrittenBack()` says PHPStan wrote the argument
    back; a promise is "written back, and an out type or a `readsArgument` parameter". PHPStan's virtual assignment
    node does not say where the type came from
    ([phpstan-upstream.md](phpstan-upstream.md#a-by-reference-write-back-does-not-say-whether-the-callee-promised-it)).
  - What PHPStan 2.3 exposes (pinned by `Unit\PhpstanApi\ParameterOutTypeTest`): `ExtendedParameterReflection::getOutType()`
    is not `null` for a `@param-out` and for an internal parameter PHPStan's stubs give one (`preg_match()`'s
    `$matches`, a type conditional on the flags; `parse_str()`'s `$result`; `exec()`'s `$output`), and `null` for a
    plain by-reference internal parameter (`getimagesize()`'s `$image_info`; 71 of the 106 `createsNewVariable`
    parameters of the internal functions of a PHP 8.4 build, `openssl_sign()`, `dns_get_mx()`, `mb_ereg()` among them)
    and for a user-land one without `@param-out`; the signature map's `&w_` prefix is only how the parameter is passed
    (`PassedByReference::createsNewVariable()`). `preg_match()` and `parse_str()` are also claimed by PHPStan's
    parameter-out extensions; the package asks the extensions of the call's kind (`isFunctionSupported()`,
    `isMethodSupported()`, `isStaticMethodSupported()`) and does not ask them for the type, so an extension that claims
    a parameter promises the write even where it gives no type for the call.
  - `sort()`'s `$array` has no out type and is passed as `&rw_` (`readsArgument`), which PHPStan never writes back from
    the signature; PHPStan writes it, and the other functions below, by its own model of the function after the call;
    such a write is certain. Pinned on PHPStan 2.3 and 2.4 by `Unit\Seam\WriteBackTest`: written back and certain for
    `sort()`, `rsort()`, `usort()`, `uasort()`, `uksort()`, `asort()`, `arsort()`, `ksort()`, `krsort()`, `natsort()`,
    `natcasesort()`, `array_push()`/`array_unshift()` with a value to add, `array_pop()`, `array_shift()`, `shuffle()`,
    `array_splice()`, `array_walk()` with a closure taking its first parameter by reference; not written back and
    possible for `array_push()` with no value, `array_walk()` with a callback taking the value by value, `end()`,
    `reset()`, `settype()` (PHPStan 2.4's `SideEffects` names their argument `writes-args`, a may-write);
    `preg_match()`'s `$matches` (an out type) certain, `getimagesize()`'s `$image_info` and a user-land parameter
    without `@param-out` written back and possible. Pinned by `Rule\IncludeDefinedVariableRuleTest` on
    `Fixtures/Overwrites`.
  - Cost: nothing for an argument outside that position and nothing for an argument PHPStan does not write back; for
    each by-reference write of an argument in that position, one callee resolution (a function look-up,
    `Scope::getMethodReflection()` of the receiver's type, or a class and its constructor), a variant selection only for
    a callee with several variants, and one `is*Supported()` call per registered parameter-out extension of the call's
    kind when the parameter has no out type.
- **A by-reference argument without an out type defines the variable.** After `getimagesize('x.png', $info);` no
  undefined value reaches (`Seam\WriteBackTest`: `$fresh` reaches the call only, a call in a branch `0, 60`).
  Definedness at a stopping point stays PHPStan's scope (`headerOutputUndefined`/`headerOutputPossiblyUndefined`),
  which defines the variable after such a call too, so wording and tiers agree (`CreatedByReference/created.php`:
  `$info` defined, no finding, PHPStan's write-back is an implicit `mixed`; `$maybe` in a branch "might not be
  defined"; with and without `checkExplicitMixed`). The summaries' certain writes and the closed-outputs check do not
  read it (`getimagesize()` stays a possible write, "may be overwritten").
- **A closure's by-reference binding is a possible write.** `$f = function () use (&$total) { $total++; };` in a closed
  file writes the includer's `$total` only if `$f` is called: "may be overwritten" (`possiblyUndeclaredIncludeOutput`),
  whether or not anything calls it; a `static function` alike, a closure passed to a call (`array_map(function ($v) use
  (&$total) { … }, $rows)`) alike; an arrow function cannot bind by reference. An immediately invoked closure,
  `(function () use (&$total) { $total = 2; })();`, is possible too: PHPStan's scope treats it as run (after it `$total`
  is `2`, with a conditional write in the body `1|2`, and after a closure that is only bound also `1|2`, the body may
  have run), but whether the body writes the variable on every path is not in that scope (a body writing the old value
  again leaves the same type); knowing it needs the package's own analysis of the body, not built. The binding is in
  the file's write set (`Seam\Effects\Selection::writtenAsPerFileFacts()`, a closure's `use (&$x)`), never in the
  certain region, and PHPStan's virtual assignments of by-reference arguments are certain only for a variable passed
  directly to a call. A variable the includer did not have keeps the certain wording ("is defined by"), as every new
  variable does: PHP creates it, `null`, when the closure is created, called or not. Pinned by
  `Rule\IncludeDefinedVariableRuleTest` on `Fixtures/Overwrites` (a bound, a `static`, an immediately invoked closure
  and one passed to `array_map()`).

### Declared outputs

- **Tag.** `@orisai-spaghetti-var-out Type $name` in the header doc block.
- **The includer sees exactly the declared type**, certain, not the narrower inferred one (as a caller sees a
  `@param-out` type): the contract is stable when the file's body changes, at the cost of precision the declaration
  does not state.
- **An input that is also an output** (`@var int $count` and `@orisai-spaghetti-var-out string $count`) has the in-type
  on entry and the out type at the exit, as a by-reference parameter with `@param-out`; an input that is not an output
  keeps `headerVariableAssignType` (an assignment checked against the declared type, also
  [one by an include](#declared-inputs-written-by-an-include)).
- **A declared output is checked where the file goes back to its includer, with PHPStan's type**, as a method's return
  type is checked at its `return` statements. The package does not invent another way of narrowing nor duplicate
  PHPStan's checks of inline `@var` and `assert()`.
  - The stopping points are the end of the file, each top-level `return`, and each `throw` at the top level (below)
    that no top-level `try` catches (an includer may catch it and continue in the same scope). Not stopping points:
    `exit`/`die`, a call that never returns (`never`: PHPStan ends the path, like `exit`), an exception a call throws.
  - At each stopping point the output's type in PHPStan's scope there, with all of PHPStan's narrowing (`assert()`, an
    inline `@var`, conditions, by-reference out types), is compared with the declared type,
    `RuleLevelHelper::findTypeToCheck()` as PHPStan's `ParameterOutTypeCheck` does: `mixed` is reported only with
    `checkExplicitMixed`/`checkImplicitMixed`, enabling mixed checks is up to the user (pinned at the stopping point
    with both settings by `Rule\HeaderOutputStopsRuleTest` and `HeaderOutputStopsExplicitMixedRuleTest`, `$id =
    $_GET['id'];`).
  - An assignment of an output is not checked by itself: `$result = 'one'; $result = 1;` with `@orisai-spaghetti-var-out
    int $result` is clean, and `$row = DateTime::createFromFormat(…); assert($row !== false);` with
    `@orisai-spaghetti-var-out DateTime $row` is clean.
  - `headerOutputUndefined`, `headerOutputPossiblyUndefined` (weaker) and `headerOutputType` are reported in the
    included file. Undefined and possibly undefined outputs are reported at the stopping point, also at a `throw` ("…
    is not defined when the file throws.").
  - **An output a called function may define as a global is possibly undefined.** `global $x` or `$GLOBALS['x'] = …` in
    a function the file calls defines the file's `$x` in the global scope, and PHPStan's scope has nothing of it. The
    finding then has the weaker tier, as after a write by name or an include that cannot be followed: the package says
    "is not defined" only where it sees everything that could define the variable. What the function does with the
    variable is not followed, so it has no type and stays reported: the contract asks the file for a value it can be
    seen to give. Counted are the calls that may run before the stopping point, in the file, in the files it includes
    at their top level and in those including it before it starts, and what the called bodies call (`CalledGlobals::Depth` bodies deep); the callee of a method
    call is the method of the object's class as PHPStan types it at the file's top level, in a called body only of
    `$this` and `new`; a callback given in the call is taken to run, as for the header variables read. A callee not known claims nothing without
    `orisai.spaghetti.unseenCallsMayRead`. A file that only runs in functions has no globals: there the finding stays
    certain. Pinned by `Integration\DeclaredVariablesTest`.
  - `HeaderOutputEndCollector` (end marker, top-level `Return_`, each `Expr\Throw_`) records each stopping point's
    findings with its position and PHPStan's type; `HeaderOutputAssignCollector` records every top-level write of an
    output (line, position, assigned type) through `HeaderAssignmentCheck::outputWrite()`;
    `HeaderOutputCaughtCollector` (on `FileNode`) the throws a top-level `try` may catch; `HeaderOutputEndRule`
    attributes. The typed writes are PHPStan's `VariableAssignNode`s, no notion of a write of the package's own.
- **A `throw` is caught only by a `catch` that accepts its class.** A top-level `throw` inside a top-level `try` is not
  a stopping point only when a `catch` of an enclosing `try` accepts the thrown class, as PHPStan decides a catch: the
  thrown expression's type in PHPStan's scope against the catch's classes (a class that accepts the whole type catches
  it, one that accepts a part catches that part, the rest goes on); what the innermost `try` does not catch goes on to
  the next enclosing one, and what none catches is a stopping point. A `finally` does not catch; a `throw` in a `catch`
  or `finally` block is outside its own `try`. `try { throw new LogicException(); } catch (RuntimeException $e) {}` is a
  stopping point, `throw new UnexpectedValueException()` there is not, `throw new Exception()` under `catch
  (RuntimeException | LogicException $e)` is (an `Exception` may be neither). `HeaderOutputCaughtCollector` records each
  such `throw` with the catch classes of its enclosing tries, innermost first (the names PHPStan's name resolution
  gives), `HeaderOutputEndCollector` the thrown type at the `throw`, and `HeaderOutputEndRule` matches them
  (`ObjectType::isSuperTypeOf()`, `TypeCombinator::remove()`). Pinned by `Rule\HeaderOutputCaughtRuleTest`
  (`Fixtures/Caught`).
- **A `throw` expression is a stopping point.** A `throw` expression inside a statement at the file's top level, or
  inside a top-level statement's condition (`$x = $input ?? throw new E();`, `$a ?: throw …`, `if ($ok || throw …)`, a
  `match` arm) is a stopping point like a `throw` statement, with the same rule for a `catch` of an enclosing top-level
  `try` and the outputs' types in PHPStan's scope at the expression (the right side of `??` sees the left side null). A
  `throw` in a closure or an arrow function (`fn () => throw …`) is not: its body is not the file's top level. PHP 8.0
  syntax; the package's sources stay PHP 7.4 (they only name PHP-Parser's `Expr\Throw_`, which PHP-Parser 5 gives for a
  throw statement too), PHPStan's parser reads the fixture on PHP 7.4 as well (the fixture scans of
  `Typing\MarkerTortureTest` and `Typing\ContextTypeInferenceTest` pass there), and the rule test is skipped below PHP
  8.0. `HeaderOutputEndRule` takes the stopping points in the order of the file (a write is reported with the first one
  it reaches); `HeaderOutputCaughtCollector` finds the throws of each top-level statement outside its nested
  statements, functions and classes. Pinned by `Rule\HeaderOutputCaughtRuleTest::testAThrowExpressionAtTheTopLevelIsAStoppingPoint`
  (`Fixtures/ThrowExpression`: after `??`, `?:` and `||`, uncaught by a non-matching `catch`; not in an arrow function,
  not under a matching `catch`).
- **A stopping point the facts prove unreachable reports nothing.** PHPStan's walk visits a `throw` in a dead arm
  (`$input ?? throw …` after an earlier `$input ?? throw …` made `$input` non-null; `if (!is_string($s)) { throw …; }`
  of a header's string), where the core's reaching set is empty. Where `ControlFlow::runs()` is NEVER at the tier the
  project's `treatPhpDocTypesAsCertain` selects (`FileFlow::neverRuns()`), no finding of a declared output is reported
  there: a wrong type at a throw that can never run would be a false finding. A stop dead only by PHPDoc types under
  `treatPhpDocTypesAsCertain: false` stays reported. Pinned by `HeaderOutputCaughtRuleTest` and
  `HeaderOutputCaughtNativeTypesRuleTest` (`Fixtures/DeadStops`: nothing under PHPDoc-certain types, the finding at line
  6 without).

### Declared inputs written by an include

- **An include that breaks an input's declared type is reported at the include.** `/** @var int $x */ include 'b.php';`
  where `b.php` does `$x = 'text';`: after that line the header is not true. The finding is the one of the file's own
  assignment (`headerVariableAssignType`, "Variable $x declared by the file header expects int, string assigned by
  included file b.php."), once at the include, naming the file that writes the value and the files whose includes run it.
  A variable set right again further down is reported too, as after an own assignment.
  - **The tier is the one the included code would have in the declaring file.** An own `$x = 'text';` in an `if` is
    certain, so an include in a branch, in a loop or after an earlier `return` is too, and so is a write only some paths
    or some targets of the include make, or a by-reference argument.
  - **The weaker tier** (`headerVariablePossiblyAssignType`, "possibly assigned") is for a write that is not seen: an
    include the package cannot follow, an included file that may write the variable by name or by such an include and
    does not write it on every path, a function called there (below).
  - A type is compared as for an own assignment: `mixed` only with `checkExplicitMixed`/`checkImplicitMixed`. An include
    the package cannot follow may assign anything, a `mixed`: it is a finding, in the weaker tier, only with these.
  - What the variable held before a write that is not certain is not blamed on the include.
- **A variable that is also an output has the output's contract.** Its type is judged where the file goes back to its
  includer ([Declared outputs](#declared-outputs)), not at the include, as for an own assignment. An optional input
  is judged as a mandatory one.
- **An included file outside the analysed paths** writes what is known of it: with a header its declared outputs
  and, as `mixed`, what its code writes besides, without one what its code writes.
- **A write through a function the included file calls** (`global $x`, `$GLOBALS['x'] = …`) is in the weaker tier, where the
  files run in the global scope. A binding alone is no wrong type (`global $x; echo $x;`), so what counts is a value the
  body, or one it calls, may leave the variable with: an expression of the same type everywhere (a literal, a constant,
  `new Foo()`, a call of a function without variables). Any other value (`$x = $argument;`) is a `mixed`. A call whose
  write the included file certainly replaces before it ends is not counted. Such a call in the declaring file itself is
  not judged.
- Pinned by `Integration\HeaderVariableIncludeTypeTest`.

### Which writes are blamed for a declared output

- **A wrong type is reported at the writes that give it.** For a stopping point whose type the declaration does not
  accept, the part not accepted (`TypeCombinator::remove()` of the declared type) is attributed to the top-level writes
  of the output (`VariableAssignNode`s: assignments, operator assignments, offset writes, destructuring, `foreach`,
  `catch`, by-reference arguments PHPStan writes back) that reach the stopping point and whose assigned type is not
  accepted and still carries some of that part (`TypeCombinator::intersect()` not `never`, so a part a later narrowing
  removed does not count): one `headerOutputType` per write line and output, the first stopping point naming it:
  "Variable $label declared as output by the file header expects string, string|false given when the file throws,
  written here." When no write explains it (the incoming value never written, a join), it is reported at the stopping
  point ("… expects string, int given at the end of the file.").
- **The writes that reach a stopping point are the tracing core's control flow.** A write reaches a stopping point
  when some path from it gets there without another write of the variable: a write whose every path ends in
  `exit`/`die` or a call that never returns, or that is overwritten on every path before the stopping point, does not
  reach it (`if ($c) { $row = null; exit; } $row = fetch();` with `@orisai-spaghetti-var-out Row $row` and `fetch():
  ?Row` reports only the line of `$row = fetch();`); a write after the stopping point in the source that reaches it on a
  later iteration of a loop does (a `return` in a `foreach` body reached with the previous iteration's write).
  - The reaching writes are `ControlFlow::reachingWrites($stop, $name, $assumptions, throughs: true)` of the file's top
    level at the scope tier, fed by the analysis' own walk (`ScopeFeed` in `HeaderOutputEndCollector`). PHPStan decides
    whether a stopping point is reached, the output's definedness and type there, and the assigned types of the writes.
    The package states through `Assumptions`: per include site and output, CERTAIN where every target writes it on
    every path, POSSIBLE where one may or the package cannot follow the include, NEVER otherwise (below); per
    by-reference argument, CERTAIN where PHPStan's own model writes it back without an out type (`sort()`,
    `array_push()`: the scope tier says may-write POSSIBLE with a CERTAIN read, i.e. a `readsArgument` parameter); an
    out type, `@param-out` or a parameter-out extension is CERTAIN at the scope tier already; a by-reference parameter
    without one (`getimagesize()`'s `$image_info`, a user function without `@param-out`) stays POSSIBLE.
  - `unset()` ends the write before it (`$gone = 1.5; unset($gone); similar_text('a', 'b', $gone);` blames only the
    last line). `??=` is a possible write. A by-value argument is no write. A property write on an undefined variable
    reaches. A `match`'s first arm condition always runs. A call that never returns ends its path.
  - A binding (`$alias = &$bound`, `static $s`, `global $g`) is the reaching write of what it binds, named at its line
    as "…, bound here." (it has no assigned type of its own). Blaming the real write through the alias needs the
    tracing core to track which variables are bound to each other.
  - **Appends**: `$seen = []; $seen[] = $x;` both reach with `$throughs` (the append is a write through the defined
    array); the append is blamed when its assigned type carries the offending part, the base write only when its own
    does (the type-carrying filter decides, as for any write).
  - Pinned by `Rule\HeaderOutputReachRuleTest` (`Fixtures/Reach`: writes ending in `exit` and in a `never` call, a write
    overwritten in both branches, a variable passed to `strlen()`, a loop write after a `return`), `Seam\OutputFlowsTest`
    (`sort`, `preg_match`, `getimagesize`, a user function with and without `@param-out`, a `never` call) and
    `Integration\HeaderInvalidationTest::testEditingWhatAnIncludedFileWritesChangesTheIncludersAttribution`.
- **Dead branches and loops that run.** The collector hands the core every node of the top level, so a condition
  PHPStan decides removes the dead way and a loop PHPStan knows runs loses its zero-iteration way (`$total = 0; foreach
  ([1, 2] as $v) { $total += $v; }` reaches the loop's write only). A decision only PHPDoc types make (`is_string($s)`
  of a header's `@var string $s`, PHPStan's "Because the type is coming from a PHPDoc" tip) removes its dead way only
  when the project sets `treatPhpDocTypesAsCertain` (PHPStan's default `true`): the attribution agrees with what
  PHPStan reports of the same file (the core's `ScopeFeed` takes the parameter and `ScopeFacts::flow()` follows it).
  Pinned by `Seam\OutputFlowsTest` and `Seam\OutputFlowsNativeTypesTest` (`Fixtures/Flow/decided.php` under both
  settings).
  - The type PHPStan's scope gives at a stopping point is reported even where PHPStan calls a condition always false:
    in `ThrowWrites/writes.php`, an earlier `strpos()` made `$input` a non-falsy string (PHPDoc types; PHPStan reports
    "Strict comparison … will always evaluate to false"), so in `$input === '' || $c = 1` the right side always runs
    and the earlier `$c = 'early'` does not reach the end; PHPStan's scope still gives `int|string` (its `||` keeps the
    dead side's scope), so the finding stays, at the end, with no write named
    ([phpstan-upstream.md](phpstan-upstream.md#a-condition-reported-as-always-false-still-gives-its-scope-after-)).
- **A write in the statement of a `throw` expression, before it, reaches it.** PHPStan's node callback delivers the
  `Expr\Throw_` node with the scope of that point: the left operand of `||` already assigned and narrowed (in `($row =
  DateTimeImmutable::createFromFormat('Y', $input)) || throw …` the type of `$row` at the throw is `false`). The write
  in the same statement is the one blamed, in PHP's order of evaluation: a write made on every path to the throw
  replaces the earlier ones (the left operand of `||`, `&&`, `and`, `or`, `??`; a ternary's condition and the branch the
  throw is in; a `match`'s subject and the conditions of the arms before the throw's arm), one that may not be made adds
  to them (the right operand of `$a = f() and $b = g() or throw …`: `$b`'s earlier write still reaches). A statement's
  conditional write adds its position after the statement instead of replacing (`$input === '' || $c = 1;` keeps an
  earlier write of `$c` reaching). A write in a condition counts inside the bodies it leads to: an `if` condition's in
  the `elseif` and `else` bodies too, an `elseif` condition's in its own body and the later ones, a `switch` subject's
  before the statement (it is evaluated before any case). Pinned by
  `Rule\HeaderOutputReachRuleTest::testAWriteBeforeAThrowExpressionInItsStatementReachesTheThrow` (`Fixtures/ThrowWrites`:
  `||`, `and`/`or`, a `match` arm, a nested ternary, a conditional statement write).
- **An include that writes an output is the last write.** `$row = null; include 'fill.php';` where `fill.php` assigns
  `$row`: a wrong type at a stopping point is attributed to the include, not to `$row = null`. The include site is a
  write of every output its targets (may) write: certainly written by every target on every path back to the includer
  (the target's `certainWrites` or a declared `@orisai-spaghetti-var-out` of it, a target that certainly runs there,
  every target of the site, no path string naming a missing file) it replaces the writes before; possibly written (some
  target may write it: in its write set, or it writes by name) it is added to them, so both the earlier write and the
  include reach. The type attributed to the site is the join of the targets' exits for the variable.
  `SeedEffects::includeWrites()` gives the site's writes (with the scope before the include's effects, so a `_once` flag
  still says whether the target runs there); `Rule\HeaderOutputIncludeCollector` records them (line, position, the
  exits' type, the targets) for `HeaderOutputEndRule`. Pinned by
  `Rule\HeaderOutputReachRuleTest::testAnIncludeIsTheLastWriteOfWhatItsTargetsWrite` (`Fixtures/IncludeReach`).
- **An include the package knows never returns ends its path.** Where the package types an include as an explicit
  `never` (`IncludeTypeExtension`: every target's top level certainly ends in `exit`, a `never` call or a throw on every
  path, its summary's `includeType` `never`; a `require` of no file), PHPStan's walk ends the path there (the statements
  after it are unreachable, so no requirement, no stopping point and no write after it is judged), and the collector
  states it to the core (`FileFlow::assumeTerminating()`, `Assumptions::withCall($include,
  CallEffect::unknown()->terminating())`), so a write before it does not reach a later stopping point through it. Its
  implicit throw edge into an enclosing `catch` stays (`try { $caught = 'caught'; require 'throws.php'; } catch
  (RuntimeException $e) {}` blames `$caught`: PHPStan's scope takes the catch too). Pinned by
  `HeaderOutputReachRuleTest::testAnIncludeThatNeverReturnsEndsThePath` (`Fixtures/TerminatingInclude/writes.php`: a
  write followed by `require 'die.php'` in a branch is not blamed), `…::testNothingAfterAnIncludeThatNeverReturnsIsJudged`
  and `IncludeRequirementRuleTest::testNoReadAfterAnIncludeThatNeverReturnsIsARequirement` (`ends.php`: `$after` read
  after `require 'die.php'` is no requirement, `$before` is).
- **A file that always throws carries the thrown classes.** The summary of a file whose top level never returns
  (`includeType` `never`) records how every path ends, per context and for the file (`FileSummary::$ends`,
  `Result['ends']`, `Typing\IncludeEnds`): `''` for an `exit`, a call PHPStan types as an explicit `never` or a `require`
  of no file; otherwise each class a `throw` leaves the file with, as PHPStan types the thrown expression (a rethrown
  caught variable keeps the catch's class; a union gives each class; a type with no class, `Throwable` included, gives
  `Throwable`, i.e. any), less what an enclosing top-level catch of the file accepts (`Includes\TopLevelTries`,
  PHPStan's catch decision as for the stopping points); through an include that never returns, its targets' ends
  (several targets: it never returns only when none does, the ends are the union), less the file's own catches around
  it. Over-approximation: PHPStan walks an `if` whose condition is always false, so a throw there adds its class: a
  class too many, never one too few. The collector states it to the core: `terminating($class)` where every path throws
  one class, else `terminating(null)` (an exit, or several classes: the core takes one class). Pinned by
  `Summary\IncludeEndsTest`.
  - It changes no finding: a `catch` around an include that always throws is reached whatever its class
    (`HeaderOutputReachRuleTest::testACatchAroundAnIncludeThatAlwaysThrowsIsReachedWhateverItsClass`,
    `IncludeRequirementRuleTest::…WhateverItsClass`, `IncludeDefinedVariableRuleTest::…WhateverItsClass`,
    `Fixtures/ThrowingInclude`: a matching catch, a catch of a supertype, a non-matching one, `Throwable`, an exit-only
    file, two targets of different classes, a transitive throw with a `finally`). Two things decide it and neither can
    be told the class: PHPStan's `IncludeHandler` gives every include an implicit throw point, which reaches every catch
    (also after an include that only exits), so a read in the catch is a requirement, a write there a closed output, and
    the output's type at the end carries the catch path; and the core keeps the include's throw edge into every catch
    whatever the class (`ControlFlow`: a termination replaces the block's successors, never its throw edge), using the
    class only for the stopping point's `getCaught()` by name (exactly the class or `Throwable`: CERTAIN, any other
    catch POSSIBLE, no hierarchy, so `catch (Exception)` around a `RuntimeException` is POSSIBLE). What each would need:
    [follow-ups.md](follow-ups.md#blocked-on-upstream).
- **An include the package cannot follow is a possible write of every declared output.** An include whose path is not
  discoverable (`includeNotDiscoverable`) or names no file (`includedFileNotFound`) may define anything, so in a file
  declaring outputs it is a write of each of them that may happen: it is added to the writes reaching the stopping
  points after it (never replacing them), with the type `mixed`. It applies exactly where the downgrade's flag is set
  ([Include model](#include-model)): an include of a file that is not followed and declares no outputs does
  nothing, a `require` of a missing file ends the path, and a site of which only some path strings name no file is not
  such an include. The undefined outputs after it stay as the downgrade makes them (`headerOutputPossiblyUndefined` at
  the stopping point). `SeedEffects::includeWrites()` gives such a site every output name, possible, `mixed`, without
  targets (null), and `HeaderOutputIncludeCollector` records it.
- **One finding for a write and an include the package cannot follow.** In `$row = null; include $path;` with
  `@orisai-spaghetti-var-out int $row` only the write giving the type is reported, and the include is named in the
  finding's tip: "Variable $row declared as output by the file header expects int, null given at the end of the file,
  written here." with the tips "The include sites continue with the declared type." and "An include the package cannot
  follow may also have written it.", one for several such includes. When no write of the file explains the type and only such includes do, one finding stays, at the first of them
  ("… possibly written by an include the package cannot follow.", the header's tip, the others in its tip).
  `HeaderOutputEndRule` sets the includes the package cannot follow apart from the offending writes of a stopping point.
  Pinned by `Rule\HeaderOutputReachRuleTest::testAnIncludeThePackageCannotFollowPossiblyWritesEveryOutput`
  (`Fixtures/UnresolvedReach`: a path not discoverable twice, a missing file, a followed file outside the analysed paths;
  `only.php`, an output given its type only on entry and two includes of `$path`: one finding, the second include in its
  tip).

### Naming the writes of an included file

- **The include-site finding names the file that writes the output.** "Variable $row declared as output by the file
  header expects int, int|null given at the end of the file, written by included file fill.php." Several files are
  named each once, at most three, then "and N more" ("… written by included files fill.php, either.php."). The tip is
  the header's alone.
  - Which writes count: the top-level writes of the variable that may be the last one on a path back to the includer, in
    the order of the statements. A statement that assigns, unsets or declares global the variable directly, before any
    statement that may return, replaces the writes before (as an include statement there whose every target certainly
    writes it, not `_once`); any other write (in a branch, a loop, a condition, after a possible return) is added.
  - The writes are kept per file only for what is needed: the names an includer declares as outputs
    (`@orisai-spaghetti-var-out`), and transitively the names a file passing them on through a top-level include needs,
    for the files that may write them.
  - The per-file facts keep the write events of the top level (`writeLines`: line, name or an include, whether it
    replaces; the write set's selection records the lines of its targets and the include lines);
    `SummaryBuilder::lastWrites()` reduces them after the build into `FileSummary::$lastWrites` (name: list of the files
    an include there runs and the type written, without lines, in `header:<file>`, so an includer re-analyses when a
    write changes, not when it moves), and `HeaderOutputIncludeCollector` names them. A change of the summary format
    invalidates the store by itself: the facts cache (`facts-<salt>`), the walks and the summaries file
    (`summaries-<salt>`) are keyed by salts that hash every file of `src/` (`SummarySalt::parse()`, `'code'`).
  - Pinned by `Rule\HeaderOutputReachRuleTest::testAnIncludeIsTheLastWriteOfWhatItsTargetsWrite`
    (`Fixtures/IncludeReach`, with `deep.php`: `outer.php` including `inner.php`, and `many.php` writing in four
    branches) and `testAtMostThreeOfTheFilesWritingAnOutputAreNamed` (`Fixtures/IncludeReachMany`).
- **A write through an include is named at the file that makes it.** "… written by included file inner.php, through
  outer.php." The includes are followed from the site's target at most three deep, the nearest include last ("hop4.php …
  and deeper, through hop3.php, through hop2.php, through hop1.php." for a write a fourth include further down); an
  include back into a file already followed ends the descent the same way, so a cycle terminates. A write marked as
  going deeper has no decided type, so (below) it is named only when no decided one explains the type.
  `HeaderOutputIncludeCollector` descends through the targets' `FileSummary::$lastWrites` (tracking each file's header
  value, so an edit of a file further down re-analyses the includer), `HeaderOutputEndRule` renders. Pinned on
  `Fixtures/IncludeReach`: `hops.php` (`hop1.php` … `hop5.php`, cut after three includes) and `looped.php` (`loop1.php`
  and `loop2.php` including each other with `include_once`: the include back is not named, `loop2.php` is).
- **Only the files with a write that carries the offending type are named.** A write is taken when the type it assigns
  is not accepted by the declaration and shares a part with what is given (the given type without the declared one, as
  for the file's own writes); a write whose type is not decided (`mixed`, no typed write there: `unset()`, `global`,
  `static`, a target that keeps no write such as a by-reference argument or a write by name) only when no decided one
  is, and every write when neither is.
  - The walks record, for the names an includer declares as outputs (directly or through top-level includes,
    `SummaryBuilder::lineNames()`, part of the walk key), the union of the types PHPStan assigns on each line
    (`VariableAssignNode`, the variable's line), in the walk's `lineTypes` as guarded descriptions;
    `FileSummary::$lastWrites` carries per write the union over the file's contexts (null for an include and a write
    without a type); `HeaderOutputIncludeCollector` passes them on and `HeaderOutputEndRule` filters and names their
    files.

### Tags and their checks

- **Each tag of the package has one spelling, prefixed `orisai-spaghetti-`** like its configuration keys, so it cannot
  collide with PHPStan's own tags, with a future standard PHPDoc tag or with another package's. PHPStan reports every
  `@phpstan-` tag it does not know (`phpDoc.phpstanTag`) and no other unknown tag (`Integration\OutputTagTest`).
- **`@orisai-spaghetti-var-out` and `@orisai-spaghetti-var-optional` are header-only.** Either tag in any doc block but
  the header (an inline doc on a later statement, inside a function, method or class) is reported on its line and
  ignored: `orisai.spaghetti.outputTagNotInHeader` / `orisai.spaghetti.optionalTagNotInHeader`, "PHPDoc tag
  @orisai-spaghetti-var-out is only read in the file's header doc block; here it is ignored."
  (`Rule\HeaderTagPlacementRule`, on `FileNode`, every file, included or not; a tag is a line of the doc starting with
  it). PHPStan reports nothing of its own on the tags, so a misplaced tag has one finding, the package's, also on a
  header kept on a first `foreach`/`static`/`global` statement (`Integration\OutputTagTest`).
- **An `@orisai-spaghetti-var-out` type is checked as PHPStan checks a `@var` type.** A header's `@var` tags are checked
  by PHPStan's own `InvalidPhpDocVarTagTypeRule`, with its messages and identifiers; PHPStan does not read
  `@orisai-spaghetti-var-out`, so `HeaderOutputTagRule` mirrors two of those checks with the same messages and
  identifiers: "PHPDoc tag @orisai-spaghetti-var-out for variable $x contains unknown class Foo." (`class.notFound`,
  with PHPStan's tip) and "… contains unresolvable type." (`varTag.unresolvableType`: an error type or an implicit
  `never` inside). Not mirrored: generics, missing iterable value types, a trait as a type and class-name case,
  PHPStan's own helpers for them being outside its promise.

### Messages

- **No message or tip holds a line number.** A line moves with every edit above it and says nothing about the problem;
  in a message it would also invalidate baselines. PHPStan's tips name no line either. What tells two findings of one
  line apart is the variable, the file or the construct (`compact()`, `$$name`) the message names. Pinned by
  `Architecture\MessagesTest`.
- **A byte that is not valid UTF-8 is shown as `\xE8`**, as PHP writes it in a string: "Variable $m\xECsto …". PHPStan
  drops such a byte from a message of a worker, so `$m\xECsto` and `$msto` would read the same, and prints it raw from
  the main process, so a baseline would depend on the number of processes. Every message goes through
  `Rule\Findings::message()`, a tip naming code through `Seam\SentText::readable()`; pinned by
  `Architecture\SentTextTest`.

### PHPStan's limits

- **`unset()` in an included file is modelled exactly.** After the include the variable is undefined, or possibly
  undefined when the unset is conditional or the file maybe runs. The public `IssetExpr` route removes the variable,
  and where removing it does not work it is `never` (a read is an error), never `mixed` and defined.
- **A possibly undefined forwarded variable may stay `mixed`.** PHPStan types every possibly undefined variable at the
  top level of a file as `mixed` (and so does narrowing it); no workaround keeps narrowing working, so this is a
  documented limitation of PHPStan.
- **PHPStan's scope keeps a global's type across a call.** What a called function does with `global $x` or `$GLOBALS['x']`
  changes nothing in the caller's scope, so the type findings and the values passed on are those before the call. With
  `ret()` doing `global $x; $x = 'text';` and `uns()` unsetting `$GLOBALS['x']`:
  - `$x = 1; ret(); include 'a.php';` where the header of `a.php` has `@var string $x`: a false `includedVariableType`
    ("expects string, int given"); a false `headerOutputType` where a file with an output calls `ret()` itself;
  - the same with `@var int $x`: nothing is reported, and `a.php` and the page go on with `1`;
  - `$x = 1; uns(); include 'a.php';`: nothing is reported for an input or an output, and `isset($x)` is always true.

  PHPStan alone says the same of the caller's own reads. The package corrects only a variable the scope certainly does
  not define ([Requirements](#requirements-unguarded-reads), [Declared outputs](#declared-outputs)).
- **What crosses an include with or without a header, and what does not**:
  - *Values a `catch` around the include sees* are those from before it: `$a = 1; try { include 'w.php'; } catch …` with
    `w.php` doing `$a = 'text'; throw …;` has `1` there, right would be `1|'text'`. The walk knows each throw's scope,
    but an extension cannot give it to PHPStan
    ([the request](phpstan-upstream.md#an-extension-cannot-give-an-include-a-throw-type)).
  - *A reference the file leaves bound* (`$x = &$y;`) gives both variables their types, a later write of one does not
    change the other. In one file PHPStan links them.
  - *Static properties and `$GLOBALS`* written by the file keep their types, as PHPStan keeps them after a call.
  - *The class around the include*: PHP runs a file included from a method inside the class, PHPStan analyses it
    outside of any. `self::`, `static::` and private or protected members in it are reported by PHPStan
    (`outOfClass.self`, `outOfClass.static`, `property.private`, …); the README names the identifiers to ignore.
- **A header of a file outside the analysed paths is believed**, also where the code contradicts it: the header is the
  boundary, and nothing is reported in such a file.
- **An unnamed `@var` in a header is PHPStan's.** Of a doc comment with a `@var int` that names no variable PHPStan
  returns only the unnamed tag (`PhpDocNodeResolver::resolveVarTags()`), so the doc comment is no header; PHPStan reports
  it (`varTag.noVariable`, level 2).
- **PHPStan's limitations are written up to be raised upstream.** [phpstan-upstream.md](phpstan-upstream.md) holds
  each as a self-contained report: a reproduction with PHPStan alone, what it infers and what one would want, why it
  matters, the smallest change, what the package does meanwhile. The internal symbols the package uses and the public
  API that would replace them are in [phpstan-internals.md](phpstan-internals.md). The README's known limitations point
  there.
- **Descriptions stay stable for recursive types.** PHPStan's recursive types (phpstan-src#7257, released in 2.4.0)
  are not adopted into the model; the package only keeps its type descriptions stable for them (the study is
  `orisai/phpstan-trace`'s `docs/internals/recursive-types-study.md`).
  - A recursive alias describes as its body, so the description read back would describe one level deeper on each
    include hop: `TypeDescriptions::describe()` keeps the precise description unless its reading describes longer (or
    it does not read back), and then takes the type's printed PHPDoc node (`__recursive<…>`) when that reads back as a
    supertype and prints the same again (behind the existing guard: never another type). Where the PHPDoc form is
    taken, the description of what it reads back as is used when that reads back as a supertype and does not grow (the
    form an anonymous recursive type describes itself in): a named alias `Json` reads back as
    `__recursive<(array<__recursion> | bool | float | int | string | null)>`, an anonymous recursive type, whose own
    description is `__recursive<array<__recursion>|bool|float|int|string|null>`, which is used. `__recursive<…>` parses
    outside stubs (a `@var` of a user file, checked with PHPStan 2.4.0 alone), and the package reads it back through
    `TypeStringResolver`, which takes it too. The exit's comparison of a variable with its entry
    (`SummaryBuilder::exit`) asks `equals()` first. The PHPDoc path also fires for `mixed~null` and `mixed~int`, giving
    `mixed`; `(float|int)` reads back shorter and stays.
  - An anonymous recursive type (`*RECURSION*` in its description) or a class-local alias in an included file's types
    degrades to `mixed` at the include boundary unless its PHPDoc form reads back as a supertype (with nested binders or
    mutual aliases it may read back wider, or not at all: `mixed`). Sound and documented.
  - The package has no hand-written descent over value or offset types (`getIterableValueType()`,
    `getOffsetValueType()`, `getValueTypes()`, `getConstantArrays()` and the like appear nowhere in `src/`); its type
    walks are `TypeTraverser::map()` in `TypeDescriptions::describe()` and `HeaderTypes::isUnresolvable()`,
    which stop at a recursive reference, and `IncludePathResolver` asks `getConstantStrings()` once. Keep it so.
  - Pinned by `Summary\RecursiveAliasTest` (`Fixtures/Recursive`: a global `typeAliases` `Json` through a page's `@var`,
    a header `@var` and `@orisai-spaghetti-var-out` of `a.php`, `b.php` forwarding, `c.php`'s header: the build
    finishes, the description reads back as itself, is the same in the three files and each has one context) and
    `TypeDescriptionsTest`'s zoo (a local recursive alias, `@phpstan-type` above a function, and a union holding one).

## Traced facts across includes

Rules for the design of [forms-bridge.md](forms-bridge.md) and any later trace that crosses includes.

- **The header constrains the type, traced facts flow regardless.** A header `@var Form $form` does not cut the form's
  shape off: the class is the contract, what the form holds still flows in from the includers. A contract cannot
  define everything: form values, query builders and others carry facts that cannot be in it. A header constrains the
  variable's PHPStan type (checked at every include site); facts a trace knows about the value (a form's fields, later
  a query builder's calls) cross the include whatever the header declares, as a method parameter declared `Form $form`
  takes its callers' shapes in the sibling.
- **A form mismatch of one includer is reported at the include site**, consistent with the variable contract. A file
  that guards its read (`if (!isset($form['email'])) { $form->addText('email'); }`) requires nothing, so nothing is
  reported anywhere; only what an included file reads unguarded, on a path where the name is required to exist, is its
  requirement. An include site passing a form that certainly or possibly lacks a required name gets the finding ("Form
  component 'email' read by included file shared/fields.php does not exist." / "… may not exist."). The included file
  itself is never reported for what an includer passes.
- **Certain findings in an included file are downgraded under unresolved includes.** While the project has an include
  this package cannot resolve (reported as not discoverable) that could reach an included file, a certain finding there
  is reported as possible: an unseen includer might pass what the known ones do not. Consistent with the closed-scope
  assumption and the report of what breaks it.
- **The include resolver's answers are trusted for certain findings.** What `Seam\IncludeResolver` tells the sibling's
  trace (an include of a file that does not touch a local leaves it as it was) is a fact of the model, as a body model
  is: a finding the trace derives through such an answer keeps its certain wording. Only an include the package cannot
  resolve weakens findings (above).
- **A file outside the analysed paths is followed; `excludePaths` is the line.** A file in `vendor/`, `scanDirectories` or
  elsewhere outside `paths` is sound code the project does not want reported, so what it does to the includer's variables
  counts. An excluded file may be left out because it cannot be analysed at all, so it is not touched. The tracing core
  draws the same line around vendor code: its bodies are read, never reported.
  - A followed file is walked as an include-only file is: with the variables of its sites in, its exit, value and end of
    the script out, its unguarded reads required of its includers. Its own includes at the top level are followed by the
    same rules, transitively. Nothing is reported in it, as PHPStan does not analyse it; what it does wrong to an
    analysed file is reported at the include site there (`includedVariableUndefined`, `variableDefinedByInclude`).
  - The functions and classes it declares are not walked, and the includes in them are not followed: they do nothing to
    the includer's variables unless called, and the tracing core reads called bodies itself.
  - **A header wins over the code.** A file with a header (any of its tags) is not walked: its `@var` tags
    are checked at the include site, its `@orisai-spaghetti-var-optional` tags where the site defines the variable,
    its `@orisai-spaghetti-var-out` tags are what the includer sees after the include (certain, with the declared types), its value is PHPStan's own. A variable the header does not name but the code writes is
    `mixed` afterwards and reported ([Closed outputs](#closed-outputs)). A header saying something else than the code does is not reported, as nothing in the file is; in an
    analysed file the same difference is reported in the file.
  - **What is not followed is reported at the include site**, once per site and target:

    | The file | The finding |
    |---|---|
    | is left out by `excludePaths` (`FileUniverse::isExcluded()`) | `includedFileExcluded`, "Included file src/x.php is excluded from the analysis: what it does is not followed." |
    | has a header | `includedFileNotAnalysed`, "Included file vendor/lib/x.php is outside the analysed paths: what it does is not followed." |
    | does not parse | `includedFileNotAnalysed`, "… is outside the analysed paths and cannot be parsed: …" |
    | has over 512 KiB | `includedFileNotAnalysed`, "… is outside the analysed paths and too large: …" |
    | is followed, but it or a file it includes has an include that cannot be resolved | `includedFileNotAnalysed`, "… is outside the analysed paths: an include in vendor/lib/y.php cannot be resolved to a file, what it does is not followed." |
    | is followed, but includes an excluded, broken or too large file | `includedFileNotAnalysed`, "… is outside the analysed paths: vendor/lib/y.php, which it includes, cannot be parsed, what it does is not followed." |
    | is followed with everything it includes, or includes one with a header | none |

    The include inside the outside file cannot carry the finding, as nothing there is reported.
  - **The header of an excluded file is ignored**, every tag of it: what the analysis does not see it reports as not seen
    and otherwise treats as if it were not there. Nothing of the header is checked or reported, it gives the includer
    nothing, declares no read of a header variable and keeps no `--fix` from removing a tag. An edit of it neither
    walks nor analyses an includer again.
  - The sibling's include resolver answers for a followed file as for an analysed one; one that is not followed reaches no
    local, unless it has a header, then the variables that names (an input, optional or not, or an output) and those its code
    writes.
  - Only a target that contains PHP code is reported. A file of inline HTML only (a static `.html` or `.txt`) does
    nothing when included, by construction. "Contains PHP code" is decided by PHP's own lexer, `token_get_all()` of the
    file's content: a file whose every token is `T_INLINE_HTML` has none, any other token (`<?php`, `<?=`, and `<?`
    where `short_open_tag` is on, as the lexer of the running PHP takes it; the setting is in the parse salt) is code.
    It is cheap (one lexer pass, cached with the per-file facts under the content's hash) and deterministic, and the
    file's content is part of what the include depends on (its hash among the summaries' dependencies, its record in the
    includer's walk key and in the `header:<file>` value), so adding PHP to a static file reports its include sites on
    the next run, warm cache or not (`Integration\NotAnalysedFilesTest`).
  - **"Analysed paths"** is the package's universe: the files PHPStan's analyse file finder gives for `paths` and the
    command line's paths (`excludePaths` and `fileExtensions` applied). So a file under `paths` but excluded by
    `excludePaths`, a file of `scanDirectories` or `scanFiles`, a file in `vendor/` not under `paths`, and a file under
    `paths` with an extension PHPStan does not analyse (`legacy.inc`) are outside; each is pinned by
    `NotAnalysedFilesTest`. An include by the real path of a file configured through a symlink is of the analysed file
    (`Includes\ConfiguredPaths`).
- **Composer's autoloader is never reported.** An include of `<vendor-dir>/autoload.php` gets no
  `includedFileNotAnalysed`; like a file that is not followed it changes no variable. The vendor directories
  (`Summary\ComposerVendorDirectories`) are the union of what the running process knows, the class loaders Composer
  registered (`ClassLoader::getRegisteredLoaders()`, keyed by their vendor directory), and, under each project root
  (PHPStan's `composerAutoloaderProjectPaths`, the roots whose Composer autoloader its binary loaded, and the working
  directory), the directory the project's `composer.json` configures (`config.vendor-dir`, read from the file
  `COMPOSER` names as Composer and PHPStan do, `vendor` without one) and `COMPOSER_VENDOR_DIR`. A union, because each
  source alone misses a case (a PHPStan installed outside the project registers only its own loader; a project never
  installed has no loader) and a wrong extra candidate only spares a file named `autoload.php` there. Only
  `autoload.php` itself: the `vendor/composer/autoload_*.php` files are included by it, not by application code, and
  `vendor/bin` holds executables. The list is in the summaries' salt and the decision in the outside file's record (the
  `header:<file>` value), so editing `composer.json` re-analyses the includers (`Integration\NotAnalysedFilesTest`: the
  default `vendor/`, a configured `vendor-dir`, `COMPOSER_VENDOR_DIR`, an `autoload.php` outside a vendor directory and
  another file of the vendor directory stay reported).
- **No PHPDoc syntax for a form's shape.** A header declares the form's class only.
- **Forms passed across includes in legacy code are often custom classes**, not nette/forms: the bridge's value there
  depends on tracing or models of those classes, not on nette/forms ([forms-bridge.md](forms-bridge.md)).

## Cross-file analysis

- **Entry types up front.** The entry types of each file are computed up front, in PHPStan's main process, and cached.
  They follow include chains of realistic depth (a bootstrap, a header, a menu, a page, a part it includes, a footer).
- **Cycles.** Through `include_once` and `require_once` a back edge is "already included", a no-op at runtime. Only a
  cycle through plain `include` or `require` is reported, by a rule, and files on such a cycle are skipped by the
  tracing.
- **`_once` is path-dependent.** Whether a `_once` file runs at a site depends on the path: it "maybe runs here" unless
  the trace proves a first or a repeated include. When it is the only include site of that file, it is assumed to run.
  Both are documented assumptions.
- **Exits are per include site; each page is inferred once.** A page's walk stops at each include, takes the included
  file's exit for the variables it passes there (the file walked once per such context, restricted to what it may
  read) and continues. The exit at a site is exactly what PHP does with that site's variables; the entry PHPStan
  analyses an include-only file with is the union over its sites.
- **The walk cache shares no mutable file between builds.** Separate analyses share one tmpDir: the test suite's
  paratest workers (every `PHPStanTestCase` container uses `sys_get_temp_dir()/phpstan-tests`, so all of them build
  into one walk cache, each over its own files), two configurations of one project, or PHPStan's own analysis workers
  building as a fallback when they find no valid summaries file. An entry is a function of its key, so the entries of
  different writers never conflict; only a shared read-modify-write file would race. So nothing is shared: each walked
  file's directory names its file and each generation names the time its last build started (each created whole,
  renamed into place with that file), the directory listing is the index, the cleanup is idempotent deletions with no
  lock (another process's temporary is left alone for an hour), and nothing is locked on the hot path but the per-key
  walk lock. Why it is safe, what two concurrent builds can and cannot do to each other and the one residual cost (a
  key may be walked twice) are in [architecture.md](architecture.md#overview) ("Why the
  lock-free cleanup is safe").
  - The cleanup's cost per build, with D walked-file directories in the kept generations, W walk files and G kept
    generations: (G − 1) + D reads (the small name files), 1 + W + D stats, 2 + G + 2D globs, 1 write and 1 rename at
    the build's start, no lock; on the 5-file fixture of `Integration\StoreReuseTest` (one generation) 5 reads, 11
    stats, 13 globs. The first walk of a file in a generation writes its name file once (a write and a rename).
  - Pinned by `Unit\Summary\WalkCacheTest` (builds interleaved in a fixed order, the walks of a deleted file whose only
    writer was killed before its cleanup are deleted by another build; six forked builds of two generations behind a
    barrier lose no walk and keep no stale one, twice).
- **Not followed, documented**: an include reached through a called function is not followed from the caller; a
  wrapper that takes a path and `extract()`s variables (a `render($phpFile, $vars)` helper) is not followed and is
  reported as not discoverable.
- **A hook in PHPStan is the way forward, not a precondition.** The package does not wait for one; what such a hook
  would be is in [phpstan-upstream.md](phpstan-upstream.md#a-hook-in-phpstan-for-includes), a design note, nothing
  submitted.

## Acceptance

- **Tests pin PHP's real behaviour.** Tests execute real includes and pin what PHP does, as the ground truth the model
  follows: the header PHPDoc; passing variables into an included file; how the included file changes the including
  site's variables (plain assignment, new variables, `unset()`, objects, references); return values (`return` in the
  included file; `1` by default; `true` for a repeated `_once`; `false` and a warning for a failed `include`, a fatal
  error for a failed `require`); terminating calls (`exit()` and never-returning calls in the included file end the
  including path too); includes inside conditions, loops and functions.

## Dependencies

- **The tracing core is a dependency of its own, phpstan-nette a dev one.** The seam uses only the core
  (`OriPhpstan\Trace\Support\{BootstrapFilesLoader, PhpstanRuntimeStubs}`, the include resolver contract), so the
  package requires `orisai/phpstan-trace` and requires `orisai/phpstan-nette` only for the combined tests
  (`Integration\CombinedExtensionsTest`) and the pin of the sibling's summaries (`Typing\SiblingTracingTest`, through
  the core). Every use of another orisai package stays behind a thin seam, one namespace of this package.
- **A walk may have several consumers.** Later domains (SQL query builders: the tracing feeding a query resolver, not
  replacing one) are expected to overlap with the walks done here, so a new seam must not assume a walk has a single
  consumer ([architecture.md](architecture.md#the-seam-to-orisaiphpstan-nette)).
- **Own keys under `orisai.spaghetti`, the core's under `orisai.trace`.** Every option, service and rule identifier this
  package defines is `orisai.spaghetti.*`; what it registers for the tracing core uses the core's names, the include
  resolver the tag `orisai.trace.includeResolver`.
