Maintainer documentation; the user-facing guide is ../../README.md.

# Performance

What the library costs and why is in [architecture.md](architecture.md#cost). This is how it is measured and which
rules keep it fast. The general method (profiling, wall-clock pitfalls) is in orisai/phpstan-nette's
[performance.md](https://github.com/orisai/phpstan-nette/blob/v1.x/docs/internals/performance.md).

## Benchmarks

`tests/Benchmark/` holds [Tally](https://github.com/phpstan/tally) benchmarks, which count instructions under a CPU
simulation: the counts do not move with the load of the machine, so they are comparable between commits. Tally needs
PHP 8.2 or newer, so it is a Composer project of its own in `tools/tally` (`make update-tally`).

`AnalysisBench::benchAnalyse` counts what `phpstan analyse` does in one process over a generated application: the
result cache restored with the build of the summaries, the files it leaves analysed, the rules on collected data and
the result cache saved. The container is booted before, and a small application analysed in the same process has loaded
the code.

| Case | State before |
|---|---|
| `cold` | nothing persisted but the compiled container |
| `warm` | a finished analysis, no file changed |
| `edited-page` | a finished analysis, then an assignment added to a page nothing includes |
| `edited-template` | a finished analysis, then an assignment added to a template every page includes |
| `long-script` | as `cold`, over the long script |

`LegacyApplication` generates the application, the same files for the same sizes: pages over a bootstrap with a deep
chain of includes, `_once` libraries, templates with and without a header included by every page and by methods, a
template included in loops, includes of a few known paths and of an unknown one, files outside the analysed paths.
`LongScript` generates one script of thousands of lines at the top level, with includes in branches and loops defining
hundreds of variables it reads, reassigned variables and calls of functions using globals.
`BenchmarkCorpusTest` pins the files: a change of a generator moves the counts of its cases.

```
make bench                                         # all cases, results in var/tally/current
make bench ARGS="--filter=cold"                    # a subset; ARGS goes to tally run
make bench BENCH_OUT=var/tally/before              # on the base commit
make bench BENCH_OUT=var/tally/after               # on the change
make bench-compare BASE=var/tally/before HEAD=var/tally/after
```

The counts depend on the PHP build and the system libraries: compare only runs of one machine.

### Expected counts and CI

The `Benchmarks` workflow runs the cases and fails on one slower than its expectation by more than Tally's tolerance
(±2 % instructions, ±5 % cycles and memory). It also compares the run with the last successful one of `v1.x` and warns
of every case differing by more than ±0.3 % instructions: explain the step in the change that brings it, or remove it.

Expectations are the `#[ExpectedFor]` attributes, written from CI only:

1. Push the branch and let the workflow finish.
2. `gh run download <run id> -n tally-results -D var/tally/ci`
3. `make bench-accept RESULTS=var/tally/ci`, which writes every case, also one within the tolerance.
4. Review the diff and commit it.

Accept again when the runner, PHP or a dependency moves the counts. `make tests-tally` tests the comparison and the
accepting.
