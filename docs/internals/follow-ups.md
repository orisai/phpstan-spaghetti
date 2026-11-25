Maintainer documentation; the user-facing guide is ../../README.md.

# Follow-ups

What is not built, in the order it should be built. Each item names what exists to build on.

1. **Cold build time.** Each page is walked once and each included file once per context
   ([architecture.md](architecture.md#default-workers-and-cache-keys-2026-11-25)): 8.3 s on PHP 7.4 with the default
   20 workers on the reference application, bound by its largest page walk (`content/overview.php` with the contexts it
   reaches, 5–8 s in one worker); PHPStan's loop inference is 85 % of a walk. What remains, with the expected gain:
   - fewer contexts of the shared templates (`user_status_holder.php` 51, `header.php` 41, `menu.php` 38): a context is
     the read set's variables, and a read set is every name a file mentions; names a file always assigns before reading
     them do not matter to its walk (a definite-assignment pass over the top level would drop them). The contexts walked
     from inside the pages are 10 of the 61 s of a one-process build, so up to that much CPU, and less of the largest
     page's walk (its templates' contexts are part of it);
   - a largest page split: its walk cannot be shared between processes (scopes do not leave one), so only a faster
     inference of PHPStan's loops (`ForeachHandler`, `ForHandler`, 52 of the 61 s) shortens the critical path;
   - without an up-front pass: a hook in PHPStan ([phpstan-hook-proposal.md](phpstan-hook-proposal.md)), or headers
     declaring every variable an include-only file reads (the entry is the header; the exits could then be computed
     lazily in PHPStan's workers through the same contexts).
2. **Cache keys, remaining precision** ([architecture.md](architecture.md#caches-and-what-invalidates-them)).
   - The internal symbols in the walk keys are those the running PHP defines among the names the walked files mention,
     so the first mention of an internal function no walked file named before (`array_key_last()`) changes every walk
     key: a cold build's walks. Only symbols PHPStan's stubs lack are reflected from the running PHP; restricting the
     set to them (PHPStan's `PhpStormStubsMap`, scoped in its phar) would make such an edit walk only the edited file.
   - A walk's dependencies are what `processFileNodes()` records; PHPStan's own `FileAnalyser` also follows the
     symbols the reflection layer found by name while building the declarations
     (`ValueDependencyCollector::getFoundSymbols()`), more internal API.
   - Every type-affecting service's package is in the salt. A method or static method extension applies only to its
     `getClass()`; leaving out those whose class no walk reflects would keep an update of such a package from
     rebuilding. orisai/phpstan-nette registers expression type resolvers, which apply to any expression, so its update
     would still rebuild.
   - The level's configuration files register rule services and conditional tags; leaving out rule and collector
     services would make a change of the level build nothing.
3. **Inline `@var` on a forwarded variable** (settled 2026-11-25: kept as it is). PHPStan's `varTag.type` compares an inline `@var`
   with the variable's PHPDoc type. Since the header is the contract (2026-11-25), a variable the header declares has
   the declared type inside the file, so an inline `@var` there is compared with the header type (case a, quiet).
   Still reported (case b): `/** @var list<int> $ids */` on a variable no header declares, forwarded with the exact
   array an include site built (`array{1758, 3072}`), and the same in the includer after the include for a variable
   the included file wrote (pinned by `Integration\TrialTest`: one finding of each). Forwarding a generalized type
   (`list<int>`) would silence them at the cost of precision; a header declaring the variable silences them per file.
4. **What a file reads, remaining** (2026-11-25). The value-read set behind `headerVariableUnused`
   ([architecture.md](architecture.md#overview), "What the file reads") counts a read after the file's own assignment
   (`$x = 1; echo $x;` reads `$x`), so such a header tag is not reported; the definite-assignment pass of item 1 would
   drop it, from the read set and the contexts alike. `assert($string)` of a variable holding code (PHP 7 evaluates
   it) is not read by name.
5. **Include resolution, remaining.** Constants defined in bootstrap files or outside the analysed paths, and class
   constants inherited from a parent or an interface (`parent::`, `static::` of a subclass), resolve only through the
   scope: they work as edges the walks find (one more graph round), not in the constant table.
6. **Path-following through calls** (needs the sibling's `Composer::invokeScript()`, wired through
   `OriPhpstan\Spaghetti\Seam\`): an include in a function called from a script — the caller's `_once` flags,
   `global` variables of the caller's global scope, writes through `global`; `chdir()` and `set_include_path()`
   followed along the path; members of `$this` in a file included in a method (needs the file analysed in the class,
   like a trait; internal API).
7. **Context sensitivity, remaining.** Exits are per site (2026-11-25); the `_once` flags of a maybe-included file
   still lose the correlation between the branches (an `include_once` after a conditional one leaves its variables
   possibly assigned), and an include-only file is analysed once, with the union of its contexts.
8. **Header kept on an assignment.** A first statement assigning a variable its doc names keeps the whole doc, so the
   other variables it declares are applied after the include sites' types, by that statement, and the exit sees them
   as written by the file. Splitting such a doc into the assignment's tags and the header's would keep the header out
   of the exit.
9. **Cycles, remaining.** A plain back edge of a cycle that also has a `_once` edge is not followed: its value is
   `mixed`, it changes nothing and gives its target no context.
10. **Return direction, remaining.** References created by the included file are not linked at the include site; an
   include inside a larger expression (`if ((include 'x.php') === false)`) applies its value only.
11. **Fixer and ordering.** Not required by the chosen design. If wanted as documentation of the contract: generate or
   update the header from the summaries, in include order, as a PHPStan fixable error on the header.
12. **Narrowing to the types really passed** (owner, 2026-11-25: "some other day"). The site mode removed on
   2026-11-25 was meant to narrow accepted types to the ones the code really works with and to remove dead code for
   types that never arrive. That needs rules of its own (a header type wider than every site's type, a branch for a
   type no site passes), and the same logic applies to Latte templates, functions and methods; the summaries' entries
   (the union of the sites' types) are what such rules would compare against.
13. **Entry-point declaration.** A way to declare a file as both included and directly accessed (a PHPDoc tag or a
   configured list).
14. **Extraction of the tracing core.** When the sibling's `src/Tracing` and the generic parts of `src/Support` move to
    their own package, replace the `orisai/phpstan-nette` requirement with it; only `OriPhpstan\Spaghetti\Seam\`
    changes (`AnalysisRuntime` today). `ScopeValueTyper` and `PhpFactsCache` would have to move out of `Latte\Bridge`
    first if this package is to use them.
15. **CI.** A GitHub workflow running `make tests` with each profile (`php74`, `lowest`, `php74-lowest`), and a guard
    failing on a PHPStan release newer than the newest one checked, as the sibling has.
    Every vendor directory links the live checkout of the sibling (a path repository with `symlink: true`), so the
    tests here run against whatever the sibling's working tree holds: on 2026-11-25 `CombinedExtensionsTest` failed on
    the lowest profile while the sibling was mid-edit (an internal type error in its `ComponentAddExtractor`). Proposal:
    install the sibling as a copy (`symlink: false`, refreshed by `make update`/`make profile`) or pin a commit, so a
    run depends only on an installed version.
16. **Forked summary workers crash on PHP 7.4** (2026-11-25; non-fatal since then: the main process redoes a failed
    worker's files, [architecture.md](architecture.md#overview), "A failed worker"). What is known:
    - Two forms, both in a forked process on PHP 7.4.33 only: SIGSEGV, a general protection fault in ZendMM's
      small-bin allocation (`_emalloc` / `_zend_mm_alloc` popping the free list of the 256-byte bin, whose next pointer
      is a valid pointer shifted by one byte, as if a freed block had been moved left in place), and
      `PHP Fatal error: Anonymous class wasn't preloaded` at `FindReflectionsInTree.php:41` (BetterReflection, every
      time), which without opcache can only mean the class table lost the anonymous class's key (that key, a string of
      about 210 bytes, is allocated from the same 256-byte bin). Both point to the same heap corruption, inside the PHP
      engine or an extension; this package's code is PHP only. With `USE_ZEND_ALLOC=0` the same fatal error is followed
      by glibc's abort (SIGABRT) in the worker's shutdown.
    - Rate (full CLI analyses of all fixtures at level max with `--debug`, 24 at once, load 30–105): with
      shipmonk/dead-code-detector installed, 23 of 4512 forked runs lost a worker (PHPStan 2.3.6 and 2.3.7 alike) and 2
      lost the main process while its workers ran (a SIGSEGV, the fatal error above; the analysis aborted); with
      bleedingEdge only, 0 of 480; the standalone build (`tests/Integration/build-summaries.php`), 0 of 3000 forked
      runs at load up to 178, `USE_ZEND_ALLOC=0` included. Not seen: 2016 one-process runs of the same analysis (cold,
      cold with the files in random order, cold with padded environments, warm with the walks cached), 480 forked runs
      on PHP 8.4. Since the main process no longer walks while the workers run: 11 of 1440 forked runs lost a worker,
      none the main process (too few runs to prove the main process safe, at the earlier rate 0.6 losses were
      expected); every output was identical to the one-process build's.
    - Ruled out: opcache, its file cache and preloading (`opcache.enable_cli` is off on both PHPs, no preload); a file
      descriptor shared with the workers (no phar handle is open when the build forks, checked in every worker at each
      class load; the queue counter and the walk-cache locks are opened per use); PCRE's JIT (`pcre.jit=0` crashes as
      often, no shared executable mapping); the cycle collector (`zend.enable_gc=0` crashes too); the facts phase
      (extracting the facts in the main process, the workers still crash); signal handlers (Symfony Console turns
      async signals on, but no handler is registered); destructors and shutdown functions of the main process's
      objects (a worker ends by SIGKILL after writing its result); a sibling file read half-written (a parse error or a
      fatal error, never heap corruption, and the rate does not follow the sibling's edits).
    - Not done, needs tools missing on this machine: a C backtrace (gdb), valgrind or an ASan build of PHP 7.4 (the
      shifted pointer names no culprit by itself). Forking stays the default on PHP 7.4 (owner's decision pending); a
      one-process build (`orisai.spaghetti.workers: 1`) is the way out if a crashing main process is seen in practice,
      at the cost of a cold build of 43 s instead of 8 s on the reference application.
17. **For the sibling, orisai/phpstan-nette** (not changed here; this package no longer uses its salt).
    `Support\PhpstanConfigSalt` salts with every loaded PHP extension except a short list, so loading a profiler
    (`spx`, `excimer`, `memprof`, …) or switching an unrelated extension rebuilds everything; and it honours only
    two-level `parametersNotInvalidatingCache` paths, so a nested option such as `orisai.spaghetti.workers` still
    invalidates. What it should do, as `Summary\SummarySalt` here does: drop `get_loaded_extensions()` and salt
    instead with the internal functions, classes and constants the running PHP defines among the names the analysed
    code mentions (PHPStan reflects a symbol its stubs lack from the running PHP: `spx_profiler_stop()` is `*ERROR*`
    without spx and `mixed` with it, pinned by `Integration\SummarySaltTest`; a symbol the stubs know does not depend
    on the extension being loaded); remove `parametersNotInvalidatingCache` paths of any depth; leave the project's own
    configuration files out of the file digests (their parameters are salted already, so a change of a cache-neutral
    option does not invalidate through the file's content). A baseline the project's configuration includes is not
    among `additionalConfigFiles` (only the `-c` file is), so leaving those out is not enough: this package digested
    the baseline until 2026-11-25, and every new baseline entry rebuilt every walk. Digesting each configuration file
    without its `includes`, `parameters` and `parametersSchema`, as `Summary\SummarySalt` does now, covers both.
