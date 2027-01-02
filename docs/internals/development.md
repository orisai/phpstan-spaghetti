Maintainer documentation; the user-facing guide is ../../README.md.

# Development

How the tests, the gates, the coverage check and the text rules of this repository work.

## Testing

### Temporary files

- A test creates temporary paths only through `Toolkit\TempDirectory`: `path()` under the system temp directory,
  `inProject()` under the project root. Both are removed when the process that asked for them ends, not by a forked
  child of it.
- `make tests` (`tools/tests/run.php`) points the temp directory of every process of the run (`TMPDIR`) into the
  directory of the run, removed when the run ends, and fails when anything but PHPStan's own directories is left there.
- A failed run keeps its complete output as plain text in `var/tests/failed/<UTC time>-<pid>.log`, named by its last
  line; read the failure there instead of running the tests again. The ten newest logs are kept, a passing run leaves
  none.
- PHPStan keys a test container by its `tmpDir` and the whole environment. The run therefore passes
  `--no-test-tokens` to paratest (its tokens differ per worker and run), and one run per checkout at a time gets the
  fixed directory `var/tests/run`, whose compiled containers are kept in `var/tests/containers` (emptied past 1000
  files); a concurrent run of the same checkout gets a random `var/tests/run-*` and compiles its own.
- A configuration file a test container includes has a fixed path (`var/tests/<name>.neon`), or every run compiles
  the container again.
- A run first removes this repository's leftovers older than six hours: `var/tests/run-*` and the `TempDirectory`
  roots of direct PHPUnit runs.
- The run passes every process an ini through `PHP_INI_SCAN_DIR`: where PHPStan ships one for the running PHP, its
  turbo extension and `phpstan.restarted=1`, so a spawned PHPStan does not restart.
- `make coverage` runs through the same script and adds its own ini ([Coverage gaps](#coverage-gaps)).

### Test classes

- No file of the tests names a test class of another file: a test naming another test class declares it through the
  autoloader, PHPUnit then refuses to load that class's own file ("Class … could not be found"), and the suite passes or
  fails by the order in which paratest's workers get the files. Shared constants and helpers live in classes that are
  not tests (`Unit\Architecture\TestIsolationTest`).
- No test or tool names `./vendor` or `../phpstan-nette`: CI installs only the vendor directory of the profile under
  test (`COMPOSER_VENDOR_DIR`) and has no checkout of orisai/phpstan-nette beside this one, so such a path passes
  locally only (`Unit\Architecture\ProfileVendorPathsTest`).

### Windows

CI runs the tests of the group `windows` on Windows: the include paths with the paths of both systems as data
(`PathCandidatesTest`) and a small project analysed in the main process, in workers and warm (`PortabilityTest`), whose
findings are the same on every system and with CRLF line endings. Paths are compared and named through `Seam\FilePaths`,
the core's. A backslash separates directories on Windows only, as in PHP; a file included there by a name in
another case is the file PHPStan analyses.

## Gates

`make gates` runs every check CI would run on the committed state of the code and records the results; `make gates-check`
says whether a commit has a complete green record. A reviewer checks the record instead of running everything again.

### Gates and CI

CI (`.github/workflows/ci.yaml`) runs the same checks on every push, pull request and on Mondays, without the record:
coding standard, lint on PHP 7.4 and 8.6, ShellCheck and the tooling's tests, the [text rules](#text-rules), PHPStan on
the newest set on PHP 8.4, the tests with the newest set on PHP 8.4, 8.5 and 8.6 (above 8.4 without the dev tools' PHP
requirement), and each profile on its PHP (`php74` and `php74-lowest` on 7.4, `lowest` on 8.4). The floors of the
development tools in `require-dev` follow their newest version that installs on every profile's PHP; the libraries the
extension supports keep their real floors, which the `lowest` profiles test, and allow the checked minors only
([phpstan-internals.md](phpstan-internals.md#supported-versions)). Each job installs its dependencies fresh,
orisai/phpstan-nette at the commit Packagist serves for `1.x-dev` then. The required test jobs leave out the group
`sibling-output` (the sibling's exact findings on the form fixtures of `Integration\CombinedExtensionsTest`); the job
`Sibling output` runs it against that newest sibling and no status check requires it, so a change of the sibling's
output shows there without failing this package's checks. The job `Newest releases` (`make tests-releases`, the
directory `tests/Releases`, left out of `make tests` and the gates) fails on a PHPStan or php-parser release newer than
the newest one checked, and no status check requires it either. `Status check - CI` aggregates the required jobs.
The gates add what CI cannot: the record of a tree, the tests on PHP 8.4 with the profiles of this machine, the sibling
group in every test gate.

### Use

```sh
make gates          # run the gates on HEAD and record them (refuses a dirty working tree)
make gates-check    # is the record of HEAD complete and green? exit 0 only then
make gates-check REV=<rev>
make gates-missing  # run only the gates the record of HEAD lacks, failed or that are stale
```

`make gates` prints one line per gate, `name exit=N duration`, with `(recorded)` for a result the record of the tree
already has and `(reused from <tree>)` for a result taken from another tree (below). It runs every gate even after one
fails and exits non-zero if any failed. `make gates-check` prints per gate `ok`, `FAILED (exit N, <log>)`, `MISSING`,
`STALE (inputs changed: <what>)`, `STALE (sibling dirty at run, not reproducible)` or `DIRTY`, and exits 0 only if
every gate is `ok` and, for HEAD, the working tree is clean.

The gates, in order (`tools/gates/config.sh`): `tooling` (`make tests-tooling`, the tests of this tooling), `shellcheck`, `cs`,
`lint`, `phpstan`, `tests` and `tests-<profile>` for each dependency profile. The set `local` (`make gates SET=local`) holds all but `tests-php74` and `tests-lowest`. A full run takes about 2 minutes on
32 cores under load (the test profiles 25–35 s each, the rest seconds).

A reviewer: `make gates-check`. Exit 0 – nothing to run. Otherwise `make gates-missing` runs what the check named
and records it next to the rest; `make gates-check` again. To distrust a record and run everything: `make gates REUSE=0`.

### The record

`var/gates/<tree>/` (ignored with `/var`; the gates clear `var/tests` and `var/tools`, never `var/gates`), keyed by
`git rev-parse HEAD^{tree}`: a record is valid for exactly that content, whatever commit carries it.

- `summary`: the tree, each commit `make gates` ran on with that tree (`commit=`), and a line per run: start time,
  commit, mode (`full`, `resume`, `missing`, `dirty`), the dirty flag, the load average and the CPUs.
- `<gate>.rec`: `key=value` lines – `gate`, `command`, `exit`, `start`/`end` (ISO 8601, UTC), `duration`, `log`,
  `commit`, `dirty`, `sibling_dirty`, `inputs` (the hash) and the `in=` lines it is computed from: the command, the
  hash of the tracked inputs, each untracked input's blob hash, each tool's version line (`php -v`, PHPStan's
  `--version` of the profile's vendor directory) and the state of each sibling. A reused result adds `reused_from`
  (the tree the gate ran on) and `reused_at`.
- `<gate>.log`: the full output of the gate (copied with a reused result).

`make gates` keeps the records of the last 20 trees (`keep`) and deletes older ones.

### Inputs and reuse

Each gate declares what its result depends on: tracked paths (`inputs`), files Git does not track (`untracked`: the
composer locks and the profiles' composer files), tool versions (`tool`) and whether the siblings matter (`sibling`).
The hash is content-addressed – `git ls-tree -r <rev> -- <paths>` for the tracked paths, `git hash-object` for the
others – so it does not depend on mtimes. Docs, the README and the changelog are inputs of no gate.

On a tree without a result for a gate, `make gates` reuses a green, clean result of the same gate with the same inputs
hash from any kept record, so a docs-only commit costs seconds. `REUSE=0` turns reuse off.

`make gates-check` recomputes the hash: for a tree the tracked inputs cannot differ, so `STALE` means an untracked
input, a tool version or a sibling changed since the run. The untracked inputs and the tools are read from this
machine now, also for `REV=`.

### The installed sibling

orisai/phpstan-nette comes from Packagist (`1.x-dev`) into each vendor directory as an installed copy; `make
update-sibling` updates it to the newest pushed commit in `vendor` and in every installed profile. The commit each
vendor directory holds (`tools/installed.php <vendor-dir> orisai/phpstan-nette`) is a `tool` input of `phpstan` and of
the test gates, so updating the sibling makes them stale. The generic sibling mechanism of `gates.sh` (a checkout's
`HEAD^{tree}` and dirty state, `sibling`, `siblings`, `GATES_SIBLINGS`) stays for projects linking a live checkout; this
package lists none (`siblings=()`).

### Dirty trees and resuming

`make gates` refuses a working tree with changes or untracked files that are not ignored. With `ALLOW_DIRTY=1` it runs
everything without reuse and marks the results dirty; they are never reused or accepted.

Before each gate it runs, it deletes `var/tests` and `var/tools` (the tests' directories, the PHPStan, PHPUnit and
PHP_CodeSniffer caches) and runs the gate with `TMPDIR` set to the emptied `var/tmp/gates`, so PHPStan's test
containers (`sys_get_temp_dir()/phpstan-tests`) start cold. The shared `/tmp/phpstan-tests` is neither used nor
cleared: other checkouts' tests may be using it.

A run stops starting gates when the next one, by its last recorded duration, would end past 540 s (`GATES_BUDGET`) and
exits 2; the same command continues. When the record of the tree is partial, `make gates` continues with the gates not
recorded yet (`resume`); `make gates-missing` (`ONLY_MISSING=1`) also runs the failed and stale ones. A gate killed
mid-run leaves no result and runs again.

### Porting

`tools/gates/gates.sh` is generic; `tools/gates/config.sh` lists the gates (`gate <name> '<command>'` followed by
`inputs`, `untracked`, `tool`, `sibling`), the paths to clear (`clean`), the private `tmpdir`, `siblings` and `keep`.
The Makefile targets `gates`, `gates-missing`, `gates-check` and `tests-tooling` call it.

## Coverage gaps

Every uncovered line of `src/` is tested, deleted, marked untestable at the code, or in the backlog
`tools/coverage/gaps.json`, which only shrinks.

### Running it

- `make coverage [PROFILE=<name>]` runs the whole suite with pcov and writes `var/coverage/executed-<id>.json`.
- `make coverage-check` runs `make coverage` on every profile of `tools/coverage/config.json` and then the check;
  `COVERAGE_RUN=0` checks the last runs without running the tests again. Each profile needs `make profile` and pcov
  for its PHP.
- `make coverage-gaps [COVERAGE_RUNS="<executed.json> ..."] [BASE=<rev>] [COVERAGE_SUMMARY=<file>]` runs the check
  alone; the summary appends the result as Markdown.
- `make coverage-shrink [BASE=<rev>]` checks in seconds, without coverage data, that the backlog adds no entry and
  weakens no class against the base revision; the `Coverage backlog` job of CI runs it on every push and pull request.
- `make coverage-report [DEPENDENTS=<executed.json>,...]` prints the coverage per namespace and writes
  `var/coverage/gaps.json` (every gap with its class), `clover.xml` and `html/`.
- With `DEPENDENTS`, the report also names the gaps the dependent packages' suites execute.
- `make coverage-baseline` rewrites the backlog to the gaps of the runs: classifications kept, new gaps
  `unclassified`, stale entries dropped.
- `make tests-coverage-tool` runs the tests of the tool.
- `make coverage COVERAGE_TURBOCOV=<path to turbocov.so>` records with turbocov instead of pcov.

### Untestable code

Code no test can execute (a guard of an IO failure, of a race, of malformed external data, of a dependency's
internals; a target only PHPStan reads) is marked where it is, with the reason in a few words on the same comment:

- `return null; // @codeCoverageIgnore <reason>` ignores the line the comment ends.
- `// @codeCoverageIgnoreStart <reason>` … `// @codeCoverageIgnoreEnd` ignores the lines from the one to the other.
- `@codeCoverageIgnore <reason>` in the doc comment of a function, method or class ignores all of it.
- A mark without a reason fails the check.
- The gap tool, the clover report and Coveralls count the same lines: the executable lines without the marked ones.
  php-code-coverage itself reads only the doc comment form and the line forms without a reason, so the tool reads the
  line forms itself and writes the reports from its own lines.

### The backlog

- An entry is `{"key": "<key>", "class": "missing-test|unclassified", "reason": "<the test it is owed>"}`.
- An entry's class changes only to one that says as much of its gap: `unclassified` to `missing-test`. Code no test can
  reach is not listed: delete it, or mark it untestable at the code.
- `at` is the gap's position, informative only; an entry may carry `effort` (S, M, L) and `priority` (1 certainty and
  soundness, 2 behaviour, 3 diagnostics).
- A gap's key is `<Class>::<method>#<hash>`, the hash of the method's name and the code of the gap's lines; comments,
  whitespace and lines elsewhere in the file do not change it, an edit of the gap's code does. A second identical gap
  of one method gets `~2`.
- A gap is a maximal run of uncovered executable lines of one method (closures belong to their method).

### The check

- It merges the coverage of every profile of `tools/coverage/config.json`: version-gated code runs only on its profile.
  The listed profiles are the fewest whose merge executes every line all profiles execute.
- It fails on an uncovered gap the backlog does not hold, on an entry no gap matches, on an entry the base revision's
  backlog does not hold, on an unknown class and on a mark without a reason.
- The base is `BASE`, by default the merge base with `origin/v1.x`.

### The weekly run

`.github/workflows/coverage.yaml` runs on Thursdays on `v1.x` and on demand (`workflow_dispatch`, also on another
branch): it records the coverage of each profile, checks their merge against the backlog, uploads the clover report to
Coveralls and lists the result in the run's summary. The backlog is held to the commit of the last green run on
`v1.x`. Pushes and pull requests run no coverage.

When it is red:

- **A recording job failed**: a new release of a dependency broke a profile. The job names the profile; it installs
  the newest versions its PHP allows, so compare the versions its `Composer` step lists with the last green run's, and
  reproduce with `make profile PROFILE=<name>` and `make tests PROFILE=<name>`. Code that differs per version checks
  the version where it differs (`PHP_VERSION_ID`, the dependency's own API); add the support there with a test, and a
  profile in `tools/profiles` (listed in `tools/coverage/config.json` when it alone executes a line) when no profile
  installs that version.
- **The check failed**: the summary lists the uncovered code by file and method. Write the test that executes it;
  delete the code when nothing can reach it, with the proof (no caller, no registration, no extension interface, no
  reflection; for a guard, why the excluded input cannot arrive); or mark it untestable with the reason. A stale entry
  is removed.

### How it records

- `tools/coverage/ini.php` writes an ini that enables pcov for `src/` and the orisai PHPStan packages in vendor
  directories and prepends `tools/coverage/prepend.php`.
- `make coverage` runs the tests through `tools/tests/run.php` as `make tests` does, with `COVERAGE_INI_DIR` naming
  that ini's directory: the run adds it to `PHP_INI_SCAN_DIR`, which every child process inherits.
- A coverage run stops PHPStan's restart even without the turbo extension, as the restarted process would not record.
- A coverage run shares no OPcache file cache: OPcache's optimizer drops and moves the lines pcov records.
- The PHPStan test containers of coverage runs are kept like those of `make tests`, under keys of their own, as the
  environment differs.
- `prepend.php` records in every process where `COVERAGE_PARTS_DIR` names a directory: PHPUnit's workers, spawned
  PHPStan processes, their workers, the core's `SpawnedRunner` subprocesses and fixture scripts.
- Each process writes one part, `<pid>-<random>.part`, from a shutdown function registered before any other code runs.
- A process that ends without running shutdown functions records nothing: `SIGKILL` (the core's `ForkedRunner`
  workers), a process started with `-n` or with a cleared environment.
- `tools/coverage/collect.php` unites the parts of a run and fails on an unreadable part or when no PHPStan process
  recorded a line.
- PHPUnit's own coverage driver is not used, as it clears pcov's data between tests.
- The executable lines are php-code-coverage's.
- A line is covered when its statement ran: a line of the statement outside its nested statements executed.
- A function, `case`, `catch`, `finally` and `else` is covered when any of its lines executed.
- A function with an empty body has no executable line.
- With these rules pcov and turbocov give the same answer.
- turbocov refuses an OPcache with the optimizer on, which PHPStan's workers and `SpawnedRunner` subprocesses enable, so
  those processes fail under it.

### The tool

- `tools/coverage/` is the same in orisai/phpstan-trace, orisai/phpstan-nette and orisai/phpstan-spaghetti, except
  `config.json` and `gaps.json`; a change goes to all three.
- It needs PHP, pcov or turbocov, php-code-coverage and php-parser.

## Text rules

`make text` checks comments and docs against the rules below and fails on a violation the baseline
`tools/text/baseline.json` does not hold. The `Text` job of CI runs it on every push and pull request.

### Running it

- `make text [BASE=<rev>]` runs the check; the baseline is held to its version on `BASE`, by default the merge base
  with `origin/v1.x`.
- `TEXT_PRIVATE_WORDS=<file>` names a list of private names, one per line, `#` starting a comment line. Without it the
  `private-name` rule is skipped with a notice. The list is kept outside the repository.
- `make text-baseline` rewrites the baseline to the current violations.
- `make tests-tooling` runs the tests of the tool.

### The rules

- `comment-above-declaration`: a `//`, `#` or `/* */` comment directly above a class, function, method, property,
  constant or enum case. A directive (`phpcs:`, `@phpstan-`, `@codeCoverageIgnore`) passes.
- `summary-length`: more than two lines of docblock text before the first tag.
- `nullable-tag`: `?Type` in a PHPDoc tag.
- `date`, `commit-hash`, `task-number`, `history-word`, `empty-todo`: in PHP comments, Markdown, the Makefile and
  YAML, NEON, XML, INI and shell files.
- `absolute-path`, `scratch-path`, `private-name`: in every file, code included.
- `broken-link`: a relative link or anchor of a Markdown file that does not resolve.
- `unreachable-doc`: a doc of `docs/` that no chain of links from `README.md` reaches.

Each failure names the rule and how to fix it. Rules that need judgement (whether a summary says what, whether a
comment is needed) are left to review. A coverage mark without a reason fails the coverage check
([Untestable code](#untestable-code)), not this one.

### The baseline

- An entry is `{"key": "<file>:<rule>#<hash>", "rule": "<rule>", "file": "<file>", "at": <line>}`. The hash is of the
  offending text with its whitespace collapsed: a moved line keeps its key, an edited one gets a new one. A repeated
  text of one file gets `~2`. `at` is informative only.
- The check fails on a violation the baseline lacks, on an entry no violation matches (remove it) and on an entry the
  base revision's baseline lacks: a violation is fixed, the baseline only shrinks.
- A `private-name` violation is never baselined.

### Configuration

`tools/text/config.json`: `paths` to scan, `exclude` (globs, `**` across directories), per-rule `exclude` under
`rules`, and `index` (the `roots` the links are followed from, the `docs` that must be reached). In a git work tree
only the files git tracks or would add are read. Test fixtures are excluded from the form rules and dates, as they are
input whose comments and line numbers the tests pin.

### The tool

`tools/text/` is the same in orisai/phpstan-trace, orisai/phpstan-nette and orisai/phpstan-spaghetti, except
`config.json` and `baseline.json`; a change goes to all three. It needs no dependency and runs on PHP 7.4.
