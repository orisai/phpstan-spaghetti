Maintainer documentation; the user-facing guide is ../../README.md.

# Development

How the tests, the gates and the coverage check of this repository work.

## Testing

### Temporary files

- A test creates temporary paths only through `Toolkit\TempDirectory`: `path()` under the system temp directory,
  `inProject()` under the project root. Both are removed when the process that asked for them ends, not by a forked
  child of it.
- `make tests` (`tools/tests/run.php`) points the temp directory of every process of the run (`TMPDIR`) into the
  directory of the run, removed when the run ends, and fails when anything but PHPStan's own directories is left there.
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

## Gates

`make gates` runs every check CI would run on the committed state of the code and records the results; `make gates-check`
says whether a commit has a complete green record. A reviewer checks the record instead of running everything again.

### Gates and CI

CI (`.github/workflows/ci.yaml`) runs the same checks on every push, pull request and on Mondays, without the
record: coding standard, lint on PHP 7.4 and 8.6, ShellCheck and the tooling's tests, PHPStan on the newest set on
PHP 8.4, the tests with the newest set on PHP 8.4, 8.5 and 8.6 (above 8.4 without the dev tools' PHP requirement), and
each profile on its PHP (`php74` and `php74-lowest` on 7.4, `lowest` on 8.4). Each job installs its dependencies
fresh, orisai/phpstan-nette at the commit Packagist serves for `1.x-dev` then. The required test jobs leave out the
group `sibling-output` (the sibling's exact findings on the form fixtures of `Integration\CombinedExtensionsTest`); the
job `Sibling output` runs it against that newest sibling and no status check requires it, so a change of the sibling's
output shows there without failing this package's checks. `Status check - CI` aggregates the required jobs. The gates
add what CI cannot: the record of a tree, the tests on PHP 8.4 with the profiles of this machine, the sibling group in
every test gate.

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

Every uncovered line of `src/` is either tested, deleted, or classified in `tools/coverage/gaps.json` with the reason
no test can execute it.
CI fails on uncovered code that is new and not justified there.

### Running it

- `make coverage [PROFILE=<name>]` runs the whole suite with pcov and writes `var/coverage/executed-<id>.json`.
- `make coverage-check` runs `make coverage` and then the check; `COVERAGE_RUN=0` checks the last run without running
  the tests again.
- `make coverage-gaps [COVERAGE_RUNS="<executed.json> ..."] [BASE=<rev>]` runs the check alone.
- `make coverage-report [DEPENDENTS=<executed.json>,...]` prints the coverage per namespace and writes
  `var/coverage/gaps.json` (every gap with its class), `clover.xml` and `html/`.
- With `DEPENDENTS`, the report also names the gaps the dependent packages' suites execute.
- `make coverage-baseline` rewrites the data file to the gaps of the run: classifications kept, new gaps
  `unclassified`, stale entries dropped.
- `make tests-coverage-tool` runs the tests of the tool.
- `make coverage COVERAGE_TURBOCOV=<path to turbocov.so>` records with turbocov instead of pcov.

### What a failure means

- `Uncovered new code at <file>:<lines> (<key>)`: write a test that executes it, or delete it when nothing can reach it.
- Only code no test can execute may be classified instead: add
  `{"key": "<key>", "class": "defensive|unreachable-in-tests|version-gated-uncovered", "reason": "<why>"}`.
- `missing-test` and `dead` are never accepted for new code.
- `... no longer an uncovered gap`: remove the entry.
- When a change only moved a gap, give its classification to the new key the same run reports.
- `... which only the baseline of the existing gaps may hold`: the entry is new in a baseline class; test or delete the
  code instead.
- `... covered on <profiles>`: add the `covered-on` entry the message gives, so the check of the primary profile alone
  accepts the gap.

### Classes

| class | accepted | meaning |
| --- | --- | --- |
| `defensive` | with a reason | a guard against external input: IO failure, malformed data, PHPStan internals |
| `unreachable-in-tests` | with a reason | real code no test can execute for a structural reason |
| `version-gated-uncovered` | with a reason | code that runs only on a version no profile installs |
| `covered-on` | while true | uncovered on the primary profile, covered on the listed profiles |
| `missing-test` | baseline only | testable code a test is owed for |
| `dead` | baseline only | unreachable code to delete |
| `unclassified` | baseline only | an existing gap not classified yet |

- An entry may carry `effort` (S, M, L) and `priority` (1 certainty and soundness, 2 behaviour, 3 diagnostics).
- `at` is the gap's position, informative only.
- An entry with `"nondeterministic": "<why>"` is exempt from the stale check: a gap some runs cover and others not.

### The check

- A gap is a maximal run of uncovered executable lines of one method (closures belong to their method).
- A gap's key is `<Class>::<method>#<hash>`, the hash of the method's name and the code of the gap's lines.
- Comments, whitespace and lines elsewhere in the file do not change a key; an edit of the gap's code does.
- A second identical gap of one method gets `~2`.
- The check fails on an uncovered gap without an entry.
- The check fails on a `missing-test`, `dead` or `unclassified` entry that the base revision's data file does not hold in
  one of those classes: the baseline only shrinks.
- The base is the pull request's base, the previous head on a push to `v1.x`, otherwise the merge base with
  `origin/v1.x`.
- The check fails on an entry no gap matches, on an unknown class and on a justified entry without a reason.
- Whether code is new is decided from the coverage of the same run; no coverage is stored between runs.

### Profiles

- Version-gated code runs only on its profile, so CI merges the coverage of every profile listed in
  `tools/coverage/config.json` before calling anything uncovered.
- The listed profiles are the fewest whose merge executes every line all profiles execute; the other test jobs run
  `make tests`.
- A profile goes back on the list when it alone executes a line, which a merge of every profile shows.
- Each coverage job uploads its `executed-<id>.json`; the job `Coverage gaps` checks their merge.
- Locally only the primary profile runs, and `covered-on` entries stand for the other profiles.
- With the primary profile alone, the check reports stale entries only of methods with no uncovered line left.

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
