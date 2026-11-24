Maintainer documentation; the user-facing guide is ../../README.md.

# Follow-ups

What is not built, in the order it should be built. Each item names what exists to build on.

1. **Cold build time.** Read-set forwarding, the worklist, the per-file facts cache, the walk cache and parallel walks
   per level are built (see [architecture.md](architecture.md#cost)); a cold build of the reference application takes
   16.5 s (PHP 7.4) to 22–31 s (PHP 8.4) with 8 workers, bounded by the largest page walked in two sweeps and by the
   parse in the main process. In the order of their value:
   - walk a page in segments: stop every walk of a level at its next top-level include, give the included files the
     sites gathered so far, walk them, and resume the pages from the scope at the stop (`processNodes()` accepts it),
     so each page is walked once in a cold build. The scopes cannot leave a forked process, so this needs persistent
     workers that own their files across levels and sweeps (the main process sends them the changed summaries, which
     are plain arrays) instead of a fork per level; the same would resume a later sweep after the last unchanged
     top-level include.
2. **Inline `@var` on a forwarded variable** (owner's decision). PHPStan's `varTag.type` compares an inline `@var`
   with the variable's PHPDoc type, so `/** @var list<int> $ids */` on an array an include site filled with literals
   (`array{1758, 3072}`) is reported, as it is for a variable a `@var` header types (pinned by
   `Integration\TrialTest`). Forwarding a generalized type (`list<int>`) would silence it at the cost of precision.
3. **Include resolution, remaining.** An edge found only through the scope (a variable holding a few literal strings)
   is followed by the walk and the rules but does not order the files: add such edges to the graph after the first
   round and re-sort. Constants defined in bootstrap files or outside the analysed paths; class constants; partially
   missing targets of a finite string set (only "no file at all" is `false`/reported).
4. **Path-following through calls** (needs the sibling's `Composer::invokeScript()`, wired through
   `OriPhpstan\Spaghetti\Seam\`): an include in a function called from a script — the caller's `_once` flags,
   `global` variables of the caller's global scope, writes through `global`; `chdir()` and `set_include_path()`
   followed along the path; members of `$this` in a file included in a method (needs the file analysed in the class,
   like a trait; internal API).
5. **Context sensitivity.** One entry per file (the union over the sites, as the rulings say) and one exit for all
   sites: a variable reassigned to a type that differs between sites keeps the site's own type only when the file
   never writes it syntactically; the `_once` flags of a maybe-included file lose the correlation between the branches
   (an `include_once` after a conditional one leaves its variables possibly assigned).
6. **Header kept on an assignment.** A first statement assigning a variable its doc names keeps the whole doc, so the
   other variables it declares are applied after the include sites' types (as with `headerPrecedence: header` in
   both modes). Splitting such a doc into the assignment's tags and the header's would apply the configured mode.
7. **Cycles, remaining.** A plain back edge of a cycle that also has a `_once` edge only stops ordering the target,
   which then misses that site in its entry.
8. **Return direction, remaining.** References created by the included file are not linked at the include site; an
   include inside a larger expression (`if ((include 'x.php') === false)`) applies its value only.
9. **Fixer and ordering.** Not required by the chosen design. If wanted as documentation of the contract: generate or
   update the header from the summaries, in include order, as a PHPStan fixable error on the header.
10. **Entry-point declaration.** A way to declare a file as both included and directly accessed (a PHPDoc tag or a
   configured list).
11. **Extraction of the tracing core.** When the sibling's `src/Tracing` and the generic parts of `src/Support` move to
    their own package, replace the `orisai/phpstan-nette` requirement with it; only `OriPhpstan\Spaghetti\Seam\`
    changes (`AnalysisRuntime` today). `ScopeValueTyper` and `PhpFactsCache` would have to move out of `Latte\Bridge`
    first if this package is to use them.
12. **CI.** A GitHub workflow running `make tests` with each profile (`php74`, `lowest`, `php74-lowest`), and a guard
    failing on a PHPStan release newer than the newest one checked, as the sibling has.
13. **For the sibling, orisai/phpstan-nette** (not changed here; this package no longer uses its salt).
    `Support\PhpstanConfigSalt` salts with every loaded PHP extension except a short list, so loading a profiler
    (`spx`, `excimer`, `memprof`, …) or switching an unrelated extension rebuilds everything; and it honours only
    two-level `parametersNotInvalidatingCache` paths, so a nested option such as `orisai.spaghetti.workers` still
    invalidates. What it should do, as `Summary\SummarySalt` here does: drop `get_loaded_extensions()` and salt
    instead with the internal functions, classes and constants the running PHP defines among the names the analysed
    code mentions (PHPStan reflects a symbol its stubs lack from the running PHP: `spx_profiler_stop()` is `*ERROR*`
    without spx and `mixed` with it, pinned by `Integration\SummarySaltTest`; a symbol the stubs know does not depend
    on the extension being loaded); remove `parametersNotInvalidatingCache` paths of any depth; leave the project's own
    configuration files out of the file digests (their parameters are salted already, so a change of a cache-neutral
    option does not invalidate through the file's content).
