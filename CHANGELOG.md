# Changelog

All notable changes to this project will be documented in this file.

The format is based on [Keep a Changelog](http://keepachangelog.com/en/1.0.0/)
and this project adheres to [Semantic Versioning](http://semver.org/spec/v2.0.0.html).

## [Unreleased](https://github.com/orisai/phpstan-spaghetti/compare/...v1.x)

### Added

- Support for PHP 7.4 – 8.6 and PHPStan 2.4.0+
- Built on the tracing core orisai/phpstan-trace (required); orisai/phpstan-nette is optional
- Include paths of literal strings, `__DIR__`, `__FILE__`, `dirname()`, `define()`/`const` and class constants resolved to
  files in PHP's order (include path, including file's directory, working directory; options `workingDirectory` and
  `includePath`); unresolvable paths reported (`orisai.spaghetti.includeNotDiscoverable`)
- Variables of the include sites passed into the included file, unioned over the sites, possibly undefined when a
  site lacks them; forwarded types are PHPDoc types, as from a `@var` tag (native `mixed`)
- Variables the included file assigns or unsets, its `return` value and whether it always ends the script applied to
  the include statement; for a file that always ends, how (an exit or the classes it throws)
- File header `@var` tags as the included file's contract: inside the file the declared type, every include site
  checked against it at the include statement (`orisai.spaghetti.includedVariableType`, `includedVariableUndefined`,
  `includedVariablePossiblyUndefined`), and the file's own assignments of a declared variable checked against it at
  the assignment, as PHPStan checks a by-reference parameter (`orisai.spaghetti.headerVariableAssignType`); a header
  variable the file and what it includes never read reported on its tag (`orisai.spaghetti.headerVariableUnused`)
- Includes of missing files reported (`orisai.spaghetti.includedFileNotFound`), `false` for `include`, the end of
  the script for `require`; paths of which only some name a file reported
  (`orisai.spaghetti.includedFilePossiblyNotFound`)
- Paths the scope resolves to a few strings order the include graph and give their files entries as literal paths do
- Conditional include targets (a ternary, `?:` or `match` of literal branches in the path, a variable a branch,
  `switch`, `?:` or `??` gave a few literal strings): every target included, the header of each checked at the site,
  the join of their results after it; after such a `_once` include none of its targets counts as certainly included
- `_once` includes run, maybe run or do nothing depending on whether the path included the file before
- Cycles of plain includes reported (`orisai.spaghetti.includeCycle`); back edges through `_once` are no-ops
- A variable an include defines and the including code reads afterwards reported at a non-bootstrap include
  (`orisai.spaghetti.variableDefinedByInclude`); option `bootstrapFiles`
- Unguarded reads of undeclared variables in an included file reported at the include sites that do not define them
  (`includedVariableUndefined`, `includedVariablePossiblyUndefined`), passed on through files that include further,
  PHPStan's own `variable.undefined` of such a read in the included file left out
- Optional inputs of an included file (`@phpstan-var-optional`/`@var-optional` in its header)
- Certain "not defined" findings after an include that cannot be followed reported in their weaker tier
- Option `entryScripts`: files analysed as entry points even where something includes them
- Declared outputs of an included file (`@phpstan-var-out`/`@var-out` in its header): checked where the file goes back
  to the includer, at each top-level `return`, uncaught `throw` and the end (not at a `throw` in a branch PHPStan knows
  never runs) (`orisai.spaghetti.headerOutputUndefined`, `headerOutputPossiblyUndefined`, `headerOutputType`, a wrong type reported
  at the writes that may be the last before that point and give it, a reference binding among them, not a write
  before an include of a file that never returns), header-only (`orisai.spaghetti.outputTagNotInHeader`, `optionalTagNotInHeader`), seen
  by the includer with the declared type, and closed: an undeclared variable the file defines,
  overwrites or unsets and the includer reads is reported (`orisai.spaghetti.undeclaredIncludeOutput`,
  `possiblyUndeclaredIncludeOutput` for a conditional write, a by-reference argument the callee does not promise to
  write or a closure's by-reference binding); invalid tags reported (`orisai.spaghetti.headerOutputInvalid`; unknown classes and unresolvable types as for `@var`)
- Includes of files with PHP code outside the analysed paths reported (`orisai.spaghetti.includedFileNotAnalysed`);
  Composer's `autoload.php` exempt; such a file is not followed, only its header counts (its `@var` tags checked at the include site, its `@var-out`
  tags what the includer sees after it)
- orisai/phpstan-nette's trace told which locals each include may read or write (its include resolver), so an include
  of a file that never touches a form keeps the form's fields
- Only the variables an included file may read are passed into it and only what its includers need comes back; the
  types are built incrementally and cached per file under the configuration, for the last four configurations
- Fixes of other rules (`--fix`) work in scripts with includes; dead code after an include of a file that ends the
  script is reported
- The types are computed in parallel processes (`workers`, by default as many as PHPStan's parallel analysis may
  use): forked, or where PHP cannot fork spawned subprocesses booting the main process's container, the paths of its
  command line included, when there is enough to compute for them; each page is inferred once, and each include site gets the exit of the variables it passes; the files of
  a process that fails are inferred again in the main process, with a note on stderr
- What the parse of a file gives the type build is cached per file, so a run after an edit parses only the edited file
  and the files walked; the cached types depend only on what changes them: an edit of a class, function or constant a
  script uses rebuilds what used it, while a baseline entry, `ignoreErrors`, reporting options, a PHP extension loaded
  for profiling, the number of workers or an update of a package neither the scripts nor a type extension use rebuild
  nothing

### Internal

- Tests: `make tests` runs every process with its temporary files in the directory of the run, removed at its end,
  with the turbo extension, where PHPStan ships it, loaded by ini instead of PHPStan's restart, and keeps the PHPStan
  test containers from run to run (`tools/tests/run.php`); tests create their temporary paths through
  `Toolkit\TempDirectory`, removed when the process ends
- Code coverage (`make coverage`, `tools/coverage/`) records every PHP process of the tests with pcov (or turbocov),
  spawned PHPStan processes, their workers and the core's `diagnose` subprocesses included, merged over the CI
  profiles; `make coverage-gaps` (CI's job `Coverage gaps`) fails on uncovered code of `src/` that
  `tools/coverage/gaps.json` does not justify, the baseline of the existing gaps only shrinking
  ([coverage-gaps.md](docs/internals/coverage-gaps.md)); `make coverage-report` writes the clover CI uploads to Coveralls
  and an HTML report
- The per-file read and write sets are selections over orisai/phpstan-trace's variable effects (steps 2 and 3 of its
  general semantics migration), for the analysed PHP version, with no syntax walk of the package's own; they answer as
  the package's own syntax visitors did, except where PHP does otherwise (a qualified `Foo\extract()` is a user
  function; `parse_str()` of one argument and `assert()` of code reach no variable from PHP 8.0); the writes that reach
  a declared output's stopping points are the core's control flow of the top level, fed by the analysis with its calls,
  conditions and loops and asked once the whole top level is fed (no marker statements; dead branches as the project's
  `treatPhpDocTypesAsCertain` decides; an include that never returns stated to it as a terminating operation)
- The summary build's workers are the tracing core's runners, `ForkedRunner` (replacing the package's own copy of it)
  and `SpawnedRunner`
