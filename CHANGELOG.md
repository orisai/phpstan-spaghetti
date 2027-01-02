# Changelog

All notable changes to this project will be documented in this file.

The format is based on [Keep a Changelog](http://keepachangelog.com/en/1.0.0/)
and this project adheres to [Semantic Versioning](http://semver.org/spec/v2.0.0.html).

## [Unreleased](https://github.com/orisai/phpstan-spaghetti/compare/...v1.x)

### Added

- Support for PHP 7.4 – 8.6 and PHPStan 2.4.0+, built on orisai/phpstan-trace; works alongside orisai/phpstan-nette
- Include paths of literal strings, `__DIR__`, `__FILE__`, `dirname()`, constants and a few literal strings a variable
  holds, resolved in PHP's order; conditional includes; `_once` includes; options `workingDirectory` and `includePath`
- Variables of the include sites passed into the included file, and what it assigns, unsets, returns or how it ends
  applied after the include
- File header contract: `@var` inputs checked at the include sites and at the file's own assignments,
  `@orisai-spaghetti-var-optional` inputs with defaults, `@orisai-spaghetti-var-out` outputs checked where the file goes
  back to its includer; the header is the first doc comment declaring a variable, also after a licence
- A variable of the includer that a file with a header overwrites or unsets without declaring it, reported when read
  afterwards; `mixed` there after a file outside the analysed paths
- `@orisai-spaghetti-var-clobbered` naming a variable a file uses for itself; with `projectType: open` a header has to name
  every variable the file may write, unless the file is `@internal`
- `@internal` of a file: an include of it from another package is reported
- What is known of the properties of an object forgotten after an include of a file that may change it
- `@throws` and `@return` (also `never`) of a header applied at the include and checked in the file as those of a function,
  with PHPStan's `exceptions` settings
- Variables an included file reads without defining or declaring them, reported at the include sites that do not pass
  them; one it defines itself on some paths only is reported in the file by PHPStan; after a write by name
  (`extract($row)`, `$$name = …`, `eval`) in the weaker tier, unless it is known to write other names; `$argc` and `$argv`
  are defined in the global scope
- Header variables nothing reads reported on their tag, an included file outside the analysed paths judged by its header
  or its code; not judged (`headerVariableReadsOpaque`) beside an include that cannot be resolved, one of a file
  that is not followed and may read it, or a read by name that may read any variable, a name PHPStan knows
  (`$name = 'title'; echo $$name;`) being a read of that variable only; `phpstan analyse --fix` removes the tags of the
  unused ones
- Findings: `includeNotDiscoverable`, `includedFileNotFound`, `includedFilePossiblyNotFound`, `includedFileExcluded`,
  `includedFileNotAnalysed`, `includeCycle`, `includedVariableType`, `includedVariableUndefined`, `includedVariablePossiblyUndefined`,
  `headerVariableAssignType`, `headerVariablePossiblyAssignType`, `headerVariableUnused`, `headerVariableReadsOpaque`, `headerOutputUndefined`,
  `headerOutputPossiblyUndefined`, `headerOutputType`, `headerOutputInvalid`, `outputTagNotInHeader`,
  `optionalTagNotInHeader`, `clobberedTagNotInHeader`, `clobberedTagNotNeeded`, `headerWriteUndeclared`, `headerClobberedUnused`,
  `includedFileInternal`, `unknownTag`, `undeclaredIncludeOutput`, `possiblyUndeclaredIncludeOutput`, `variableDefinedByInclude`
- An included file outside the analysed paths (`vendor/`, `scanDirectories`) is followed for what it does to the
  includer's variables, with what it includes, and nothing is reported in it; one with a header is described by the
  header alone
- The header of a file `excludePaths` leaves out is ignored, only the include is reported, and the file may be broken,
  huge or unreadable
- Options `bootstrapFiles`, `entryScripts` and `unseenCallsMayRead`
- orisai/phpstan-nette told which locals each include may reach, so an include that never touches a form keeps its
  fields
- The types are computed before the analysis in parallel processes, following PHPStan's
  `parallel.maximumNumberOfProcesses`, `parallel.loadLimit` and `parallel.processTimeout`, and cached per file and
  configuration
- Names, strings and paths that are not valid UTF-8 (sources of an older encoding) give the same findings with any
  number of processes and on a warm run; a message shows such a byte as `\xE8`
- An unknown option under `orisai.spaghetti` is an error
- Windows, and files with CRLF line endings
- PHPStan's editor mode (`--tmp-file`, `--instead-of`): an unsaved file is analysed with the files including it and the
  ones it includes, and changes no cache a later run reads

### Internal

- A class, function, constant or included file that appears where a script or a declaration it uses named it walks the
  script again; a deleted file included by a path only its scope knows no longer ends the run
- An edited comment or function body no longer walks again every script using the file
- The class hierarchy is built before the workers of the pre-analysis are forked, not in each of them
- The pre-analysis walks a page nothing includes only up to its last include
- The digest of the configuration is computed once for the forked workers of the pre-analysis, not in each of them
- What reaches the includes of a long script is read off each answer of the core once, not once for each variable
- The header of an included file is parsed once, not once for each variable it declares
- A walked file is parsed once in a process, phpstan-nette's questions about it included
- `make tests` runs every process with its temporary files in the directory of the run and keeps the PHPStan test
  containers between runs (`tools/tests/run.php`); tests create temporary paths through `Toolkit\TempDirectory`; a
  failed run keeps its complete output in `var/tests/failed`
- `make coverage` records every PHP process of the tests; the weekly `Coverage` workflow and `make coverage-check` fail
  on uncovered code of `src/` that is neither marked untestable nor in the backlog `tools/coverage/gaps.json`
  ([development.md](docs/internals/development.md#coverage-gaps)); CI fails on a backlog that grows
  (`make coverage-shrink`)
- `make bench` counts the instructions of analyses of a generated application, cold, warm and after an edit, and of a
  long script; the `Benchmarks` workflow compares them with the committed expectations and with the last run of `v1.x`
  ([performance.md](docs/internals/performance.md))
- `make gates` records the checks of a tree ([development.md](docs/internals/development.md#gates))
- `make text` checks comments and docs against mechanical text rules, with a baseline that only shrinks; CI runs it on
  every push ([development.md](docs/internals/development.md#text-rules))
