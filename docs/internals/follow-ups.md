Maintainer documentation; the user-facing guide is ../../README.md.

# Follow-ups

What is not built, in the order it should be built. Each item names what exists to build on.

1. **Cold build time.** Read-set forwarding, the worklist, the shared parse and the walk cache are built (see
   [architecture.md](architecture.md#cost)); a cold build of the reference application still takes ~100 s, of the
   synthetic 100-page tree ~55 s, because each walk is a full PHPStan inference pass and the chains of includes need
   3–5 sweeps. In the order of their value:
   - walk the files of one level of the include graph in parallel (forked processes, `pcntl` where available, up to
     `parallel.maximumNumberOfProcesses`): within a sweep, files at the same distance from the leaves neither include
     each other nor consume each other's results, so the result equals the sequential one; the pages, the most
     expensive files, are one level;
   - resume a walk after its last unchanged top-level include instead of walking the whole file again, from the scope
     the node callback saw there (`processNodes()` accepts it), so a later sweep costs only the changed suffix;
   - cache what the parse gives per file (constants, include sites, read and written names) under the file's hash,
     so a rebuild after an edit does not parse the whole universe (3.4 s on the reference application);
   - keep more than one walk per file in `walks/` (the last one is kept; switching between two configurations, a
     profiler extension for instance, rebuilds everything), and prune the entries of deleted files.
2. **Include resolution, remaining.** An edge found only through the scope (a variable holding a few literal strings)
   is followed by the walk and the rules but does not order the files: add such edges to the graph after the first
   round and re-sort. Constants defined in bootstrap files or outside the analysed paths; class constants; partially
   missing targets of a finite string set (only "no file at all" is `false`/reported).
3. **Path-following through calls** (needs the sibling's `Composer::invokeScript()`, wired through
   `OriPhpstan\Spaghetti\Seam\`): an include in a function called from a script — the caller's `_once` flags,
   `global` variables of the caller's global scope, writes through `global`; `chdir()` and `set_include_path()`
   followed along the path; members of `$this` in a file included in a method (needs the file analysed in the class,
   like a trait; internal API).
4. **Context sensitivity.** One entry per file (the union over the sites, as the rulings say) and one exit for all
   sites: a variable reassigned to a type that differs between sites keeps the site's own type only when the file
   never writes it syntactically; the `_once` flags of a maybe-included file lose the correlation between the branches
   (an `include_once` after a conditional one leaves its variables possibly assigned).
5. **Header kept on an assignment.** A first statement assigning a variable its doc names keeps the whole doc, so the
   other variables it declares are applied after the include sites' types (as with `headerPrecedence: header` in
   both modes). Splitting such a doc into the assignment's tags and the header's would apply the configured mode.
6. **Cycles, remaining.** A plain back edge of a cycle that also has a `_once` edge only stops ordering the target,
   which then misses that site in its entry.
7. **Return direction, remaining.** References created by the included file are not linked at the include site; an
   include inside a larger expression (`if ((include 'x.php') === false)`) applies its value only.
8. **Fixer and ordering.** Not required by the chosen design. If wanted as documentation of the contract: generate or
   update the header from the summaries, in include order, as a PHPStan fixable error on the header.
9. **Entry-point declaration.** A way to declare a file as both included and directly accessed (a PHPDoc tag or a
   configured list).
10. **Extraction of the tracing core.** When the sibling's `src/Tracing` and the generic parts of `src/Support` move to
    their own package, replace the `orisai/phpstan-nette` requirement with it; only `OriPhpstan\Spaghetti\Seam\`
    changes (`AnalysisRuntime` today). `ScopeValueTyper` and `PhpFactsCache` would have to move out of `Latte\Bridge`
    first if this package is to use them.
11. **CI.** A GitHub workflow running `make tests` and `make tests-php74`, the lowest dependency set, and a guard
    failing on a PHPStan release newer than the newest one checked, as the sibling has.
