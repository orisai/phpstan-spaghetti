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
