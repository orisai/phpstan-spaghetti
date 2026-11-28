Maintainer documentation; the user-facing guide is ../../README.md.

# Gates

`make gates` runs every check CI would run on the committed state of the code and records the results; `make gates-check`
says whether a commit has a complete green record. A reviewer checks the record instead of running everything again.

## Gates and CI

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

## Use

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

## The record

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

## Inputs and reuse

Each gate declares what its result depends on: tracked paths (`inputs`), files Git does not track (`untracked`: the
composer locks and the profiles' composer files), tool versions (`tool`) and whether the siblings matter (`sibling`).
The hash is content-addressed – `git ls-tree -r <rev> -- <paths>` for the tracked paths, `git hash-object` for the
others – so it does not depend on mtimes. Docs, the README and the changelog are inputs of no gate.

On a tree without a result for a gate, `make gates` reuses a green, clean result of the same gate with the same inputs
hash from any kept record, so a docs-only commit costs seconds. `REUSE=0` turns reuse off.

`make gates-check` recomputes the hash: for a tree the tracked inputs cannot differ, so `STALE` means an untracked
input, a tool version or a sibling changed since the run. The untracked inputs and the tools are read from this
machine now, also for `REV=`.

## The installed sibling

orisai/phpstan-nette comes from Packagist (`1.x-dev`) into each vendor directory as an installed copy; `make
update-sibling` updates it to the newest pushed commit in `vendor` and in every installed profile. The commit each
vendor directory holds (`tools/installed.php <vendor-dir> orisai/phpstan-nette`) is a `tool` input of `phpstan` and of
the test gates, so updating the sibling makes them stale. The generic sibling mechanism of `gates.sh` (a checkout's
`HEAD^{tree}` and dirty state, `sibling`, `siblings`, `GATES_SIBLINGS`) stays for projects linking a live checkout; this
package lists none (`siblings=()`).

## Dirty trees and resuming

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

## Porting

`tools/gates/gates.sh` is generic; `tools/gates/config.sh` lists the gates (`gate <name> '<command>'` followed by
`inputs`, `untracked`, `tool`, `sibling`), the paths to clear (`clean`), the private `tmpdir`, `siblings` and `keep`.
The Makefile targets `gates`, `gates-missing`, `gates-check` and `tests-tooling` call it.
