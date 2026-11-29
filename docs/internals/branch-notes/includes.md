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
