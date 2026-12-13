Maintainer documentation; the user-facing guide is ../../README.md.

# Architecture

How the types of an include site reach PHPStan's analysis of the included file, and back. The decisions it follows
are in [design-rulings.md](design-rulings.md); what is not built yet is in [follow-ups.md](follow-ups.md). Every
`spl_object_id()` of the extension is classified in [object-identity.md](object-identity.md), under the core's
[object identity guide](https://github.com/orisai/phpstan-trace/blob/v1.x/docs/internals/object-identity.md).

## Overview

1. **Include graph** (`Includes\IncludeGraphBuilder`, `IncludeGraph`). For every file of the universe (`%paths%` and
   `%analysedPaths%` through PHPStan's analyse file finder, `Summary\FileUniverse`) the per-file facts
   (`Includes\SourceFacts`, below) give its include sites with their path expressions, and each site is resolved by
   `Includes\IncludePathResolver`: literal strings,
   `__DIR__`, `__FILE__`, `dirname()`, constants of the `ConstantTable` (every `define()` and `const` outside functions
   and classes and every class constant in the universe, as `lowercased\class::NAME`, `self::`/`static::` of the
   declaring class, folded in the defining file, a few rounds for constants built from constants; only those an
   include path names, directly or through other constants, since the table is part of every walk's key), then the
   scope's constant strings (at most 32: `IncludePathResolver::MaxCandidates`, which also bounds a concatenation's
   product and a union of branches; above it, or with a member that is not a constant string, `'a.php'|null`, the
   site is unresolved); the branches of a ternary, a short ternary and a `match` (its `throw` arms left out) when the
   scope does not type the whole as constant strings (`__DIR__ . '/a.php'` is not one: path constants are not constant
   strings for PHPStan) or without a scope, as the union of what each branch folds to, a short ternary's condition
   only through its truthy strings, and with a scope only the branch a condition of a known truth value takes (the
   per-file facts encode the branches, so such a site is an edge of the first graph round); a relative path in PHP's order (`./`, `../` from the working directory; any other one
   from the include path, the including file's directory, the working directory — `Behaviour\IncludeBehaviourTest`
   pins it). A file with an include
   site is include-only, any other one is an entry point. A site the graph cannot resolve without a scope may still be
   resolved by the walks (a variable holding a few literal strings, a constant defined at runtime): the targets each
   walk resolves it to are collected, and when the walks end with new ones the graph is built again with them as the
   site's targets and the walks run again, mostly from the walk cache (at most four graph rounds, `graphRounds` in the
   statistics), so such an edge orders the files, makes its targets include-only and gives them entries as a literal
   one does (`Typing\ScopeEdgeTypeInferenceTest`). A variable a branch, a `switch`, `?:` or `??` gave a few literal
   strings is such a site: one round more than the literal branches, which the first round knows
   (`Typing\ConditionalTypeInferenceTest` counts both). A path of which only some strings name a file reports the others
   (`IncludedFileNotFoundRule`, `includedFilePossiblyNotFound`); `include` then also gives `false` and its effects
   are possibly applied (an empty exit is one of the targets), `require` ends the script on that path. `getOrder()` sorts includers before the files they include.
   Files on a cycle of plain includes (a strongly connected component of the plain edges) are left out and reported
   (`IncludeCycleRule`); a back edge through `_once` met by a depth-first walk from the ordered files is a no-op site
   (`getNoOpSites()`): its value is `true`, it has no effects and gives the target no entry. The store keeps both for
   the analysis, under the `graph` value dependency.
2. **Summaries, up front** (`Summary\SummaryBuilder`, `SummaryStore`). A file is walked by PHPStan's own
   `NodeScopeResolver::processNodes()` with a fresh scope, *with this extension active*, once per **context**: the
   variables an include site passes it, restricted to what the file may read (below), described as strings
   (`Summary\TypeDescriptions`) and keyed by their digest. A file is parsed with the rich parser (`Includes\SourceFiles`)
   at most once per process of a build. A walk records the scope at every top-level `return` and at the end of the
   file and gives the context's result:
   - its exit: the variables it writes (assigned or unset syntactically at the top level, or whose type or certainty
     differs between what the file sees after its header and entry markers and its end), with their type at the end
     and whether they are certain there, `null` for one it unsets, a "may be unset" flag for one defined on entry and
     possibly undefined at the end (or unset syntactically); written superglobals with their type at the end; `null`
     when no path reaches the end or a `return`. Only a variable the file may write or that was defined on entry is
     in it (since 2026-11-28): PHPStan's scope at the end also holds what the file only tests (`isset($flag) &&
     $flag`, `empty()`, `??`), which PHP leaves undefined. "May write" is `Seam\Effects\Selection::writtenAsPerFileFacts()`'s set
     closed over the top-level includes: the targets of assignments (offsets and properties of a variable included),
     destructuring, `foreach`, `catch`, `static`, `global`, `unset()`, references (both sides, a closure's `use (&$x)`,
     `[&$x]`), increments, every argument of a call (any may be by reference), all of them for `extract()`,
     `parse_str()` of one argument, `$$name`, `$GLOBALS` by another key than a literal, `eval` and an unresolved
     include (pinned per construct by `Unit\Seam\Effects\WrittenVariablesSelectionTest`, what PHP does by
     `Behaviour\IncludeBehaviourTest::testAFileOnlyTestingAVariableCreatesNothing`, the exits by
     `Typing\WriteSetTypeInferenceTest`). A variable defined on entry that the file may not write keeps its entry
     certainty, and its type unless the end's type is narrower (paths that end the script narrow it); only an
     argument (not a write of its own) does not force a variable into the exit, so passing `$name` to a function
     keeps its native type;
   - its include type: the union of its `return` values, `1` when the end is reachable, `never` when nothing returns;
   - for `never`, its ends (`Typing\IncludeEnds`): `''` for an `exit`, an explicit `never` call or a `require` of no
     file, else each class a `throw` (or an include that never returns) leaves the file with past its own top-level
     catches (`Includes\TopLevelTries`), `Throwable` for a throw of no class.

   A file that only declares (no executable statement, so no `end` marker) returns `1` and writes nothing.

   **Segment-wise walks.** The walk is a PHPStan inference pass, so at every include it holds the real scope. When
   `IncludeTypeExtension` types the include expression, `Typing\IncludeContexts` derives the context the site passes
   (`Summary\ScopeVariables`, the readable variables, `_once` flags and `$this`), and the store hands it to the builder,
   which returns the included file's result for that context: from its memo, from the walk cache, or by walking the
   included file then and there, a `processNodes()` started inside the running one (PHPStan suspends the running walk's
   gatherers for it; `ApiFreshnessTest::testProcessNodesIsReentrant`). The leave markers after the statement take the
   same context (`IncludeContexts` keeps it per site, so the effects of `leave` do not change the context `leaveMaybe`
   and `leaveFlags` see) and apply its exit; the walk continues. So within a page, a later include gets the exit of an
   earlier one for the page's own variables, and each page is walked once.

   **The schedule.** (1) Every entry point (a file with include sites and no include site of its own) is walked once
   with no variables; every context it reaches is walked on the way, depth first. Include-only files no walk reached
   (their sites are dead code) follow, in include order, as entry points. These are the **real** contexts, what PHP
   can run. (2) An include-only file's **entry**, what PHPStan analyses it with, is the union of its real contexts (sorted
   by digest; a variable some context lacks is possibly undefined), as the rulings require. (3) Each include-only
   file is walked with that entry, unless it is one of its contexts already (common: a part with one includer); its
   includes reach further contexts, the ones PHPStan's analysis of the file will ask for, which do not count as real.
   (4) A summary (`FileSummary`) holds the entry, whether the file is include-only and reached, the header, the read
   set, every context's result, and as a fallback the result of the entry's own context. Nothing iterates: a context is
   a function of its entry and of the contexts it reaches, an acyclic recursion (plain cycles are excluded, `_once` back
   edges are no-ops, and the plain back edge of a cycle with a `_once` edge is not followed, `getUnfollowedSites()`:
   value `mixed`, no effects). A file the walk is already in (a cycle only a path the scope resolves closes, before the
   graph round that knows it) gives no context. Nothing can fail to settle, so there is no `summaryNotSettled` rule any more.

   **Context-sensitive.** Each site gets the exit of the variables it passed, exactly what PHP does: a part writing
   `$copy = $value;` gives `'a'` to the page passing `'a'` and `2` to the page passing `2`, where the union exit gave
   both `'a'|2` (`Typing\ContextTypeInferenceTest`). No fixture expectation changed; the per-site exit is never wider
   than the union one.

   **PHPStan's analysis** derives the context at each include from its own scope the same way and looks the result up
   in the target's summary (`exit:<file>@<context>` value dependency). The scope of the analysis is the scope of the
   build's walk (the same inference with the same summaries), so the lookup finds it; on a miss it falls back to the
   result of the target's entry (counted by `IncludeContexts::getMisses()`, zero on every unit fixture:
   `ContextTypeInferenceTest::testTheAnalysisFindsTheContextOfEveryIncludeSite`).

   **What flows.** A site forwards only the variables its target may read (`Selection::readAsPerFileFacts()`: every name the
   target's top level mentions, its `@var` tags included, and transitively what the files it includes at the top level
   may read; all of them when the target reads by name: `extract()`, `compact()` of anything but literal names,
   `get_defined_vars()`, `eval`, `parse_str()` or `mb_parse_str()` without a result, `assert()` of a string,
   `call_user_func()` or `call_user_func_array()` of a literal name of one of these, `$$name`, `$GLOBALS`, or an include
   whose path is not resolved). A call of a dynamic name (`$callback()`) reads only the variable holding it: PHP refuses
   to call a function reading the caller's scope dynamically, except through `call_user_func()` of a literal name,
   which it compiles as a direct call (`Behaviour\DynamicCallBehaviourTest`, PHP 7.4 and 8.4; the model also counts
   the spellings PHP does not compile that way, `'\\extract'` or an unqualified `call_user_func` in a namespace). An exit keeps only what an includer needs afterwards (the demand set: what the includer mentions, what
   the other files it includes may read, what the includer's own includers need from it; all of it for a site in a
   function). The read set is what keeps the number of contexts down: a shared file gets a new context only when a
   site passes another type for a name it mentions. `compact()` of literal names (strings, arrays of them) mentions
   those names; of anything else it reads by name.

   **What the file reads.** The same selection gives the narrower value-read set: the mentioned names except where
   the variable is only a target (an assignment, a destructuring, `foreach`, `catch`, `unset()`, `static`, `global` at
   the top level), an arrow function's own parameters and the names of PHPDoc tags, plus what a function, method or
   closure declared in the file reads of the top level (`global $x`, `$GLOBALS['x']`; `$GLOBALS` by another key reads
   all). A read after the file's own assignment counts too (no definite-assignment pass). It is closed over the
   top-level include edges like the read set, and gives each header variable its read flag (`Header` of
   `FileSummary`: description, the tag's line, read), which `HeaderVariableUnusedRule` reports.
   Both sets are pinned per construct by `Seam\Effects\ReadVariablesSelectionTest`, the forwarding by
   `Typing\ReadSetTypeInferenceTest`.

   **Workers.** `Seam\BuildWorkers` forks (`pcntl_fork`, through the tracing core's `Support\ForkedRunner`, which
   replaced the package's own copy of it, `WalkRunner`, on 2026-12-13) up to `orisai.spaghetti.workers` processes (by
   default as many as PHPStan's parallel analysis may use: `parallel.maximumNumberOfProcesses`, which is `auto` by
   default, CPU cores up to 20 as PHPStan's scheduler caps it; before 2026-11-25 `auto` resolved to one process on PHP
   7.4, so the build ran serially in the main process there) for the facts of the changed files, step (1) and again for
   step (3); each takes the next file from a lock-protected queue, the largest first. Each file is a job of
   `Seam\BuildJob` (the facts of a file, or the builder's job of a page or of an included file). Where PHP cannot fork,
   spawned subprocesses run them ([below](#spawned-workers-where-php-cannot-fork)). The main process walks nothing while they run, it waits for them (until
   2026-11-25 it took files from the queue too, one worker fewer). A worker first switches OPcache off for itself
   (`ini_set('opcache.enable', '0')`, the one OPcache switch that works at run time, as PHPStan's own forked workers
   do): PHPStan's restart enables OPcache on CLI, and on PHP 7.4 processes forked from one parent that populate its
   shared memory at once corrupt their heaps (a PHP bug, [below](#forked-workers-and-opcache-on-php-74)); what the main
   process cached before the fork stays in use, what a worker compiles stays its own. The main process stays out of
   the walks: walking, it would store into the shared memory while the workers read it, a combination not measured.
   Pinned by the core's `ForkedRunnerTest::testWorkersLeaveTheSharedOpcacheAlone`.
   Before forking, the main process runs each file's job as a lookup only (`SummaryBuilder::runJobs()`): a job the walk
   cache answers whole (the file's walk and every context it consumed are cached and still valid) is done there, and a
   job that would have to walk stops (`WalkNotCached`) and goes to the workers, no more of them than such jobs; the
   lookup is the one a worker would do, so the result is the same, and the contexts it found stay in the memo the
   workers inherit. A job that stopped returns none of the contexts it found, so a context met in the memo brings
   along every context it reached (each memo entry keeps the contexts it consumed, recursively): before 2026-11-29 a
   walk meeting such a context counted only it, the files it reached were left unreached and walked as entry points
   with nothing, and their includers' variables became undefined after an edit of a file included after a cached
   chain, or after a build killed midway (`Integration\StoreReuseTest`). Pinned by `Integration\ParallelBuildTest::testARebuildForksOnlyForTheWalksTheCacheDoesNotHold` (an
   edited page is walked in the main process, without a fork). Scopes cannot leave a process, so
   a worker walks the contexts its pages reach itself, and shares them through the walk cache: each context's key is
   locked (`flock`) while it is looked up and walked, so a context reached by several workers is walked once, and a
   worker waiting for another's lock then reads its result. Locks are taken along include edges only (an includer's
   context before its target's), an acyclic order, so no two workers wait for each other. Each worker returns every
   context it reached (walked, or found in the cache and checked); the main process merges them, and since a context's
   result does not depend on who computed it, the persisted summaries are byte-identical for any number of workers
   (`Integration\ParallelBuildTest`, which compares the contexts too). Persistent workers were not needed: within a
   process a page walk computes what it needs, and the cache carries the rest between processes.
   **A failed worker** (one that throws, is killed by a signal, exits, or leaves a missing or truncated result) does
   not fail the build: every file no worker returned a result for is walked again in the main process, serially, after
   all workers are reaped, and the summaries are those of a one-process build (a context's result does not depend on
   who computed it; the walks the dead worker finished are found in the walk cache). Only a failure the main process
   repeats surfaces, with its own exception. The failure is written once per run (per runner) to stderr, a line
   naming each failed worker and how it ended (`orisai/phpstan-spaghetti: a forked worker failed (…)`), the way PHPStan
   writes its own notes there (an extension has no other non-failing channel at that point, and the output format on
   stdout stays intact); `BuildWorkers::getWorkerFailures()` and `getRedone()` count them. A worker's result file and its temporary are deleted whatever the worker left, the
   temporary walk files of a worker that died writing one are deleted by the next `WalkCache::finish()`, a lock a
   dead worker held is released by the kernel, and every child is reaped (`pcntl_waitpid` again on `EINTR`). There is
   no timeout: a worker that hangs would hang the one-process build too, and no limit tells a slow walk under load
   from a stuck one. Pinned by the core's `ForkedRunnerTest` (SIGSEGV, SIGKILL, a non-zero exit, an exception, a
   truncated result, every worker dying, a failure repeated by the main process) and
   `Integration\ParallelBuildTest::testTheMainProcessRedoesTheWalksOfAFailedWorker` (the whole build with a fault
   injected through `BuildWorkers::injectWorkerFault()`, compared with a one-process build). `workers: 1` walks in the
   main process; a PHP without `pcntl_fork`, `pcntl_waitpid` and `posix_kill` spawns its workers instead, or walks in
   the main process where that is not worth it.
   **Per-file facts** (`Includes\SourceFacts`). What the rich parse of a file gives the build besides the walk: the
   constants it defines and the include sites with their path expressions (as plain arrays, `Includes\PathExpressions`,
   folded again each build, since a target depends on the constant table of the whole universe and on which files
   exist), whether it has an executable statement, the names it may read and write (`Seam\Effects\FileVariables`:
   selections over the tracing core's variable effects of the top level, below) and the names of functions, classes
   and constants it mentions (for the salt). They are kept in
   `%tmpDir%/orisai-spaghetti/facts-<parse salt>.ser` under each file's content hash (the parse salt:
   [Caches and what invalidates them](#caches-and-what-invalidates-them)). A
   build extracts the facts of the changed files only, several at once in forked processes like the walks (largest
   first), so a warm build parses nothing and an edit parses the edited file and the files it walks, each in the process
   walking it. `Integration\FactsCacheTest` compares the persisted summaries built from parsed and from cached facts
   (and after an edit with a cold build) on all fixtures and a generated tree; the digests of the 100-page synthetic
   tree and the reference application are those of the build before the cache.

   **Read and write sets from the core's variable effects** (step 2 of the core's general-semantics migration,
   2026-11-30). The per-file read set, value-read set, write set, unset set, first mentions and each top-level
   statement's written variables and includes (`writeLines`) are named selections over orisai/phpstan-trace's
   `Facts\VariableEffects` of the file's top level (`Seam\Effects\Selection::writtenAsPerFileFacts()`,
   `readAsPerFileFacts()`; the header's placement `assignedAsHeaderPlacement()`), computed by
   `Seam\Effects\FileVariables` for the analysed PHP version from the core's effects alone: the top level's pass, its
   doc tags (`annotations()`), call sites (`calls()`: the scope functions judged by name) and declarations
   (`declarations()`: the arrow functions read as the top level, the other bodies' `global`/`$GLOBALS` through the
   effects' places, property hooks included); no code of the package walks syntax for them. They reproduced the visitors
   they replaced answer for answer until step 3b (2026-12-04), which corrected them to what PHP does and deleted the
   visitors and their differential test. The certain region, the stopping points and the output writers' markers are steps 3 and 4. What each
   selection answers, what the core does not locate, the step-3 plan for the output writers and the step-3b worklist
   are in [variable-effects-inventory.md](variable-effects-inventory.md).

   **Cache.** `%tmpDir%/orisai-spaghetti/summaries-<salt>.ser` holds the summaries; a run whose salt, universe digest
   and recorded dependencies match builds nothing. Otherwise every context is looked up in `walks/<walk salt>/`
   (`Summary\WalkCache`: a file per walked file and key, written whole by rename, up to four variants per key); a
   variant is reused when every context it consumed gives the same result now, checked recursively (the same lookup),
   and nothing it reflected changed, so an edit walks the edited file's contexts, the contexts whose consumed results
   changed and those that reflected a changed declaration, and undoing an edit finds the earlier walks. What each key
   holds and what changes it is in [Caches and what invalidates them](#caches-and-what-invalidates-them).
   After a build the main process deletes the locks, the walks of files that no longer exist and all but the 64
   newest walks of a file no build used lately. Of the summaries and of the facts it keeps the current file and the
   three last written others (another configuration or version of this package switched back to finds its own), and
   deletes the temporaries of processes killed writing one. The walks alike, per generation: a walk key holds the walk
   salt, so a walk of another salt can never be reused, and the walks of each salt are a directory of their own; a
   build keeps its own and the three generations built last before it and deletes every other generation whole (since
   2026-11-29; before, every salt's walks stayed, up to 64 unused keys per file and salt, so each change of this
   package's code or of a type-affecting configuration added a full set). Every kept summaries file's walks are among
   them: a salt built after the oldest kept summaries file was written wrote one of the kept files. No file of the walk
   cache is shared between builds (since 2026-11-30): a walked file's directory names its file (`<sha1>/file`), and a
   generation holds the time its last build started (`<generation>/built`, rewritten by rename when a build starts);
   each such directory is created whole, as a temporary directory holding the file renamed into place, so no build
   ever sees one without it. The directories are the index, and pruning is a set of idempotent deletions that builds
   sharing the directory may run at once, with no lock. A temporary (a name with a `.`: a walk, a name file or a
   directory being written) is another process's write in progress until it is an hour old, deleted after (a process
   killed writing it); a lock file is deleted whatever its age (a build waiting on a deleted lock's inode may walk a
   key another one walks too, and the rename keeps one whole result). Before, a shared
   `index` (every walked file's hash and path, over all generations) and a shared `generations` list were read and
   rewritten by each build's cleanup, under a lock since 2026-11-29; the lock kept concurrent cleanups from dropping
   each other's index entries, but a build of a new generation could still lose its whole generation to another
   build's cleanup while it was walking (not yet in the list), and the walks of a file a killed build had walked and
   that was then deleted stayed forever (never in the index); and a cleanup deleted every walk temporary, also another
   build's write in progress, whose rename then failed. Six forked builds of two generations in one directory
   (`Unit\Summary\WalkCacheTest::testParallelBuildsInOneDirectoryLoseNoWalkAndKeepNoStaleOne`) lost 9 of their 18
   walked files in one run against the locked class; the first lock-free version, which still deleted temporaries
   and name-less directories by the build's start time, failed 199 of 300 repetitions on PHP 7.4, the final one 0 of
   300 on PHP 7.4 and on 8.4. Five configurations built at once may still delete each other's generation in the
   middle of a build: that build's walks are then not cached, its summaries are unchanged. Every store file is written to a temporary and renamed,
   a temporary that could not be written whole is deleted, and a file that does not unserialize (a truncated one)
   reads as empty (`Integration\StoreReuseTest`).

   **Why the lock-free cleanup is safe** (2026-11-30; the owner: "I'd prefer locking, but if you consider it safe,
   then leave it"). The claim: no build can read a walk that is not a whole result of its own key, and no race costs
   more than a key walked again. What a build reads is only a walk file (`<generation>/<sha1 of file>/<key>.ser`); its
   key holds every input of the walk and the generation the walk salt, so whatever is at that path, if it is whole, is
   right for every build that asks. Every write is a temporary written whole and renamed onto its name (a walk, a
   `file` or `built` name file), and every directory that must carry its name file (a walked file's, a generation) is
   created as a temporary directory holding the file and renamed into place: `rename()` within one directory (the
   temporary is a sibling) is atomic on a local POSIX file system, replacing a file or, for a directory, failing when
   the target exists and is not empty. So a reader sees the old whole file, the new whole file or none, never a part,
   and a reader that opened a file keeps reading it whole when another process replaces or unlinks the name (the
   inode stays until it closes). What two concurrent builds can do to each other, each case ending in a miss:
   - a reader finds the walk deleted between `is_file()` and `file_get_contents()` (a cleanup pruning unused walks,
     or deleting a generation or a deleted file's directory): `false`, an empty list, the context is walked and put
     again;
   - a cleanup unlinks a lock file another build holds: a third process opening the name creates a new inode and
     locks that, so both walk the key; both writes are whole and the last rename wins (a variant the other put may be
     dropped from the key's list: walked again when asked);
   - a cleanup deletes a whole generation another build is still using (only one not among the four built last, so
     at least four other configurations built since that build started) or a directory whose name file it finds
     missing: the build's `mkdir`, temporary writes and lock opens fail (`@`, checked), so it walks without the cache;
     a `rename()` of a new walked-file directory into the generation while it is being deleted either lands before
     the `rmdir()`, which then fails on the non-empty directory (the generation stays, without its `built` file; the
     next build of its salt rewrites it, a build of another salt deletes it as unnamed), or fails itself;
   - a cleanup deletes another process's temporary: only one over an hour old (a write takes milliseconds; a process
     stopped that long loses that one write: its rename fails and it deletes nothing else);
   - a file a reader has already unserialized is in memory; a truncated or foreign file does not unserialize
     (`serialize()` records every length) and reads as empty.
   The forked test (`WalkCacheTest::testParallelBuildsInOneDirectoryLoseNoWalkAndKeepNoStaleOne`: six builds of two
   generations, started together behind a barrier, each locking, putting and cleaning up, then again after their
   files were deleted; asserts that every walked file's directory of every build is there and no deleted file's is
   left) passed 300 of 300 repetitions on PHP 7.4 and on 8.4; it covers the concurrent creation of directories and
   name files, the concurrent cleanups and the deleted files, not a generation deleted mid-build (it keeps two
   generations) nor a stopped process. The residual cost: a key may be walked twice (a deleted lock, a walk pruned
   while it was being read, a generation deleted mid-build), never a wrong or partial result. Outside the assumption
   (a network file system whose `rename()` or `flock()` is not atomic or not honoured across clients, NFS without
   lock support among them) the same holds for the results (a torn read does not unserialize), the locks may not
   exclude, so keys are walked more than once; `tmpDir` is expected on a local disk, as PHPStan's own result cache
   is. Nothing found unsafe while writing this down; no operation was switched to a lock.
3. **Seeding PHPStan's analysis** (`Typing\`). `SeedVisitor`, a rich-parser node visitor, inserts marker statements:

   ```php
   use App\Foo;                                        // the file's leading imports stay before the markers
   «enter»                                              // before the first other statement
   «enterMaybe»
   include __DIR__ . '/header.php';
   «leave»                                              // after every include statement
   «leaveMaybe»
   «leaveFlags»
   «end»                                                // after the last statement
   ```

   where «…» is a `Typing\SeedStatement`. It extends PHP-Parser's `Stmt\TraitUseAdaptation\Alias`, a statement
   class every PHP-Parser printer knows (it prints as `_ as;`) for which PHPStan has no statement handler outside a
   trait use, so `SeedStatementHandler` gets it, and which PHPStan's PHPDoc name scope does not count as a file's
   first statement. A class of its own was unprintable: PHPStan prints an immediately called closure for its
   expression key (`ScopeOps::nodeKey()`), and a marker in its body crashed the run
   (`Printer::pOriPhpstan_Spaghetti_SeedStatement()`); `Stmt\Nop` prints as nothing, but PHPStan's `NopHandler` is
   asked before any extension's handler.

   The markers are the same for every file of a source, so PHPStan's AST cache (keyed by the source) may share them;
   everything file-specific is read at analysis time. `SeedStatementHandler` (an internal `phpstan.stmtHandler`)
   handles them with `SeedEffects`: `enter` assigns the certain entry variables of `$scope->getFile()` and
   `enterMaybe` the possibly undefined ones; the handler merges the scope with what the marker gives
   (`MutatingScope::mergeWith()`, as an `if` without an `else` would), which makes them possibly undefined.
   `leave`/`leaveMaybe` do the same with the exit of the include before them (the node carries it in an attribute),
   and `leaveFlags` sets the `_once` flags afterwards, so both see the flags from before the include. The effects are
   computed as overwriting `SpecifiedTypes` and applied with `MutatingScope::applySpecifiedTypes()`; then every
   forwarded variable is assigned again with `MutatingScope::assignVariable()` keeping its type and certainty but
   with the native type `mixed`, as a `@var` tag does (`VarAnnotationProcessor`): PHP guarantees nothing about a
   variable an include site passed in or an included file assigned, so PHPStan's own `varTag.nativeType` and
   `varTag.type` checks of an inline `@var` stay quiet, strict-rules' useless-cast fix is not offered on it, and
   `treatPhpDocTypesAsCertain: false` softens checks of forwarded variables as of any `@var` one (pinned by
   `NativeTypeInferenceTest`). `SpecifiedTypes` always set the native type too, so this is the one place internal
   API is needed; the markers contain no expression for rules to see. An unset variable is removed: the specified types give it `never` and
   then a sure-not type of `new IssetExpr($variable)`, which `MutatingScope::applySpecifiedTypes()` answers with
   `unsetExpression()` (how PHPStan's own conditional `isset()` holders remove a variable). Should that stop working,
   the variable stays `never` and a read is an error (pinned by `UnsetTypeInferenceTest` and `CliAnalysisTest`,
   which fail with `*NEVER*`). A possibly unset one is assigned in `leave` and removed in `leaveMaybe`.
   `IncludeTypeExtension` (an expression type resolver)
   types the include expression with the include type; `never` ends the statement, because PHPStan ends a statement
   whose expression is an explicit `never`; an include of a file that does not exist is `false`, or `never` for
   `require`. An include assigned to a variable (`$x = include …;`) gets the leave markers too, and the assigned
   variable keeps the include's value. `SyntheticNodeIgnoreExtension` drops any error reported on a marker.

   **Inserted statements are seen by more than the analysis** (see [below](#what-sees-the-inserted-statements)).
   Every marker node (and the header statement) carries an empty token range, `startTokenPos` = the token it
   stands before, `endTokenPos` one less: before the first statement's comments for the enter markers, after the
   moved doc comments for the header and the enter markers following it, after the include statement for the leave
   markers, after the last statement for `end`. No file positions (`startFilePos`), so a fix can never match one.

   **`_once`.** Whether a file was included on the path is the type of the expression `Seed::included('<file>')`
   (`OnceFlags`), for every file with more than one include site of which one is `_once`: `false` at the start of an
   entry point, `true` after any include of the file (plain or `_once`), passed into included files and back like a
   variable (under a name no PHP variable can have). `IncludeRuns` decides at a `_once` site: `true` is a no-op (value
   `true`, no effects), `false` runs, `bool` maybe runs (value `<include type>|true`, every exit variable applied in the
   `leaveMaybe` branch, so possibly assigned). A file with a single include site runs there. A site of several
   targets joins their results (`SeedEffects::mergeTargets()`); a target's flag is `true` after it only where every
   target sets it, otherwise its type before the site joined with `true` (before 2026-11-29 such a flag was left
   `false`, so after `include_once $c ? 'a.php' : 'b.php';` a later `include_once 'a.php'` certainly ran).
4. **Result cache.** The extensions declare value dependencies (`Summary\SummaryValueExtension`): an included file
   depends on `entry:<file>` (its entry), an includer on `exit:<target>@<context>` (the result of the context each
   include site passes) and, through the include-site rule,
   on `header:<target>` (the header with its read flags; a file with a header also depends on its own, for
   `HeaderVariableUnusedRule`). The values are digests of the summaries, so editing an includer re-analyses the files it
   includes, and editing an included file (its header included, `Integration\HeaderInvalidationTest`) re-analyses its
   includers; the first read of a header variable, in the file or in a file it includes, re-analyses the file. `SummaryResultCacheMeta` (the deprecated meta extension, the only hook run once in the main process
   before the files go to the workers) builds the summaries and writes them to `%tmpDir%/orisai-spaghetti/` (above); a
   worker reads them from there (a forked worker inherits them) and rebuilds only when the digest differs.
5. **Rules.** `IncludeNotDiscoverableRule` reports an include the resolver cannot resolve;
   `IncludedFileNotFoundRule` one whose paths name no file; `IncludeCycleRule` a site on a cycle of plain includes;
   `IncludeHeaderRule` an include statement passing a variable the included file's header declares with a type the
   header does not accept, or not defining it (with the scope PHPStan analyses the including file with), whether the
   file reads it or not; `HeaderVariableUnusedRule` (on `FileNode`) a header tag of a variable nothing reads, on the tag's line;
   `HeaderVariableAssignTypeRule` (on PHPStan's `VariableAssignNode`, internal, the node its `parameterByRef.type`
   rule checks) an assignment at the top level of an included file giving a header variable a type the header does
   not accept, the outward half of the contract.

**Declared outputs** (2026-11-28, `@var-out`, [design-rulings.md](design-rulings.md#typing-included-files)). The per-file
facts hold the header doc (`SeedVisitor::header()`: the first doc comment before any statement but `declare`, inline
HTML and imports; before 2026-11-28 an import ended the search, so a header after `use` statements was not the
contract) and its `@var-out`/`@phpstan-var-out` tags: PHPStan's PHPDoc parser (the `Lexer` and `PhpDocParser`
services) gives them as generic tags, each value is parsed again as `@var <value>` for its type and variable, and
the type's text is kept with the tag's line (`outputs`); a value that does not parse to one named `@var` is kept as
invalid (`invalidOutputs`, reported by `HeaderOutputTagRule` on the tag's line). `Summary\HeaderTypes` resolves the
types in the file's name scope (`FileTypeMapper::getResolvedPhpDoc()` of a one-tag doc, as the header's `@var` tags
are resolved). A walk replaces each output's entry in the exit with the declared type, certain, before the demand
filter, so every includer, the build's later walks and PHPStan's analysis alike, continues with it; the outputs and
the invalid tags are part of the summary (`FileSummary::$outputs`, in `headerDigest()`, so the `header:<file>`
value and with it the includers change with them; `Integration\HeaderInvalidationTest`). The include resolver adds
the outputs to what a target writes. In the included file (since 2026-11-29, the stopping points,
[design-rulings.md](design-rulings.md#typing-included-files)), `HeaderOutputEndCollector` (on every statement, acting
on the `end` marker, whose scope is the end of the file, a top-level `Return_` and a top-level `throw` statement)
collects what is wrong with an output at each stopping point, with its position: undefined, possibly undefined, or a
type the declaration does not accept (`RuleLevelHelper::findTypeToCheck()`, as PHPStan's `ParameterOutTypeCheck`),
with the part beyond the declared type; `HeaderOutputAssignCollector` collects every top-level write of an output
(line, position, assigned type, through `HeaderAssignmentCheck::outputWrite()`; an output's assignment is no longer
checked by itself, `HeaderVariableAssignTypeRule` checks inputs that are not outputs); `HeaderOutputCaughtCollector`
(on `FileNode`) the `throw` statements inside a top-level `try` with the catch classes of the enclosing tries, which
`HeaderOutputEndRule` matches against the thrown type the end collector records (a caught one is not a stopping
point);
`HeaderOutputEndRule`, on PHPStan's `CollectedDataNode`, attributes a wrong type to the writes that reach the
stopping point and give it (one finding per write line and output) and reports the rest at the stopping point. Which
writes reach is the tracing core's control flow of the file's top level (`Seam\Effects\FileFlow`, migration step 3,
2026-11-30): `SeedVisitor` attaches one to the enter marker of every script (the top-level statements as seeded,
the analysed PHP version; the core's effects are computed on first use), `HeaderOutputEndCollector` (on every node)
registers it for the file being analysed (`Seam\Effects\OutputFlows`) where the header declares outputs, feeds the
core's scope tier with each top-level call and its scope (`ScopeFeed`, the core's autowired `orisai.trace.scopeFeed`
injected; the tests' containers load the core's `extension.neon` beside the package's, `Tests\…\Extension::configs()`, as
PHPStan's extension installer does in an analysis: the callee, each argument by value, by
reference or promised by an out type, a call that never returns ending its path), and at each include's leave marker
states what the include writes of each output (`SeedEffects::includeWrites()`: written by every target on every path
→ CERTAIN, it replaces what reached; possibly, or an include the package cannot follow → POSSIBLE, it adds; not written
→ NEVER), and at an include it types as an explicit `never` (every target certainly ends the script or throws, a
`require` of no file) that the include never returns (`Assumptions::withCall($include,
CallEffect::unknown()->terminating())`, the core's terminating operations; with the class when every path of its
targets throws one, from the summaries' `ends`, `Typing\IncludeEnds`): it ends the path there, as PHPStan's walk ends
it. Dead branches follow the project's `treatPhpDocTypesAsCertain`, which the core's `ScopeFeed` takes. Two phases (the core's order limit: an answer is a function of what was fed when it is asked): at a
stopping point the collector takes PHPStan's types and keeps the findings; where the walk of the top level ends (the
end marker, or PHPStan's `UnreachableStatementNode` whose statements hold it when the end is not reached; PHPStan has
no node after a file's top-level walk, see [phpstan-upstream.md](phpstan-upstream.md)) it completes the top level
through the core (`ScopeFeed::completeFile()`, which completes the closures it declares too), asks the reaching writes of every kept stopping point and returns the
file's findings at once (a file without a flow, a tree copied without it, gets them at the stopping point, with the
writes before it in the source). At a stopping point (the end marker, a top-level `return`, a `throw` statement or expression) the reaching
writes are `reachingWrites($stop, $name, $assumptions, throughs: true)` of the scope tier's flow (at the end
marker, which is not a statement of the core's body, `reachingWritesAtStop()` of the flow's `END` stopping point): the writes before a
`throw` inside its statement in PHP's order, an `unset()` ending a write, `??=` a possible write, a binding (`=&`,
`static`, `global`) a write of its own, a write through an offset besides the write it modifies, and a by-reference
argument PHPStan's model writes back without an out type (`sort()`) stated as certain (the package's ruling, below).
Whether the point is reached, the output's definedness and its type there stay PHPStan's; the rule blames the reaching
writes whose assigned type carries the offending part (`VariableAssignNode`s, an include's exit type), and a reaching
binding as a write of no type of its own ("bound here"). An include's finding names the lines of the writes in
its targets from `FileSummary::$writeLines` (the last top-level writes of each name an includer declares as output,
reduced by `SummaryBuilder::writeLines()` from the facts' `writeLines` events). Collectors, so the decision sees the
whole file and the result cache keeps all parts per file. `HeaderTagPlacementRule` (on `FileNode`, every file)
reports a `@var-out` or `@var-optional` tag outside the header doc (`outputTagNotInHeader`, `optionalTagNotInHeader`);
`SyntheticNodeIgnoreExtension` drops PHPStan's `phpDoc.phpstanTag` for the `@phpstan-` spellings everywhere; `IncludeDefinedVariableRule` reports the undeclared ones of a
file with outputs (`undeclaredIncludeOutput`), new to the includer or overwritten: the summary keeps the file's own
writes closed over its top-level includes (`FileSummary::$writes`: the write set without call arguments, plus its
unsets, plus the by-reference arguments PHPStan wrote back in the file's walks, the `VariableAssignNode`s of their
virtual assignments) and the certain ones (`$certainWrites`: from the per-file facts' certain region, the
top-level assignments, destructurings, `unset()` and `global`, and direct arguments of statement-level calls written
by reference where the callee promises the write, before the first statement that may return, closed over the include
statements of that region `SummaryBuilder::writtenByFiles()`). Whether a callee promises it is the core's scope tier,
fed by the walk with the call (`OutputFlows::promised()` on a fresh `FileFlow` per walk, so one context's answers are
not joined with another's): an out type, a parameter-out extension claiming the parameter (a certain write), or
PHPStan's own model of a by-reference parameter that reads the variable (`readsArgument`, `sort()`;
`FileFlow::promises()`), only for an argument PHPStan wrote back (the core's `ArgumentScope::isWrittenBack()`, fed the
virtual assignment, so `end()` is not), asked once the walk is done. A closure's by-reference binding is in the write set only, never certain, also where the closure is
invoked at once. A doc comment of `@var-out` tags only is moved to the header statement
like one with `@var` tags (`Integration\OutputTagTest`: no PHPDoc error on a header, the package's
`outputTagNotInHeader` on another statement, every profile).

**Optional inputs** (2026-11-29, `@var-optional`). `SourceFacts::tagged()` reads the `@var-optional` and
`@phpstan-var-optional` tags as it reads `@var-out` (`optionals` in the per-file facts), `HeaderTypes::outputs()`
resolves them, and the summary adds them to the header map (`FileSummary::$optional`, the raw tags `$optionalTags`,
both in `header:<file>`). `SeedEffects::entryVariables()` enters them possibly defined with the declared type;
`IncludeHeaderRule` checks only their type at a site that defines them; the requirement collection skips them.
`Typing\OptionalDefaults` inserts a `Seed::Defaulted` marker after each top-level statement naming one (since
2026-11-30; before, after three shapes of a default only), carrying per name the values the statement assigns, whether
it tests the input for a falsy value and whether it is a guarded assignment expression (`isset($x) || $x = D;`). Its
effect (`SeedEffects::defaulted()`), where PHPStan's scope (or that shape) says the statement left the input certainly
defined for the first time (`Seed::optional('<name>')` not yet `false`) and PHPStan reads it as `mixed`, gives it the
declared type without `null` (or without its falsy values) joined with the assigned values' types
([design-rulings.md](design-rulings.md#typing-included-files), "Every common shape of a default counts").

**Requirements** (2026-11-29, [design-rulings.md](design-rulings.md#typing-included-files)). The walk of every
included context records, at each top-level `Variable` node PHPStan's node callback gives, the unguarded reads
(PHPStan's own guards: `Scope::isInExpressionAssign()`, `isUndefinedExpressionAllowed()`) of variables the context
does not certainly define and the scope does not define (`SummaryBuilder::requireRead()`), and at each top-level
include site the requirements of the target's context the context does not certainly define (`passOnRequirements()`).
They are the context result's `requires` (name: certain, file, line of the first read), part of the
`exit:<file>@<context>` value; the summary keeps the requirements of its entry's walk (`FileSummary::$requirements`,
part of the `entry:<file>` value). `IncludeHeaderRule` reports them at each site from the site's context
(`IncludeContexts::after()`), not at a site inside an include-only, reached file at its top level whose entry does not
certainly define the variable (the gap is reported at that file's includers). `RequirementIgnoreExtension` drops
PHPStan's `variable.undefined` of such a read inside the included file (by variable name, per file).

**After an unresolved include** (2026-11-29). When the include graph has a site without a static target, the walks
and PHPStan's analysis carry the flag `Seed::included("\0unresolved")` (`OnceFlags`), `true` after such a site,
passed into included files and back with the contexts like a `_once` flag; `IncludeHeaderRule` and
`HeaderOutputEndCollector` report a certain "undefined" finding in its weaker tier where the flag is not `false`.

**Entry scripts** (2026-11-29, `orisai.spaghetti.entryScripts`). `SummaryBuilder::isIncludeOnly()` is the graph's
include-only set minus the configured files (each pattern made absolute against the working directory of the
analysis, resolved by `realpath()` when it names a file, matched against the file's path with `fnmatch()` and
`FNM_PATHNAME`): such a file is walked as a page and still followed at each include site, and its summary's
`included` is false, so PHPStan analyses it with the entry context. The graph itself (ordering, the `_once`
single-site rule) is unchanged.

**Files outside the analysed paths** (2026-11-28, the owner's ruling). Every target of the graph's sites that is not
in the universe gets its per-file facts like any file (`SourceFacts::of()`: whether it has PHP code, `token_get_all()`
finding a token other than `T_INLINE_HTML`, its header doc and its raw `@var-out` tags), and in `prepare()` a
"foreign" record: its content hash, the PHP flag, its `@var` and `@var-out` types (`Summary\HeaderTypes`, in the
file's name scope). The records are kept with the summaries (`SummaryStore::getForeign()`); their hashes join the
summaries' dependencies (an edit of such a file rebuilds), each includer's walk key holds its targets' records, and
the `header:<file>` and `exit:<file>@…` values of such a file are the record's digest, so its includers are analysed
again when it changes. Such a file is never walked: `SummaryStore::foreignResult()` is the include's result, the
declared outputs (certain, the declared types, value `mixed`) or none. `IncludedFileNotAnalysedRule` reports an include
of one with PHP code, but not of Composer's `autoload.php` (the record's `autoload` flag,
`Summary\ComposerVendorDirectories`); `IncludeHeaderRule` checks its `@var` tags at the site. On the reference application (the standalone build):
11 such targets; 1 site reported (a `.phtml` page part), `vendor/autoload.php`
at 6 sites exempt, the 9 static `.html` files at 9 sites not reported.

**What an include defines** (`Rule\IncludeDefinedVariableRule`, 2026-11-28, the owner's "both mechanisms", the
automatic one). At an include, for each target the site's exit (`IncludeContexts::after()`, the context the type
extension derived) is compared with the scope before the include: a variable the exit defines that the scope neither
defines nor maybe defines is new. It is reported when the including body (the file's top level or the function, by
a syntax index of the including file, the last file kept) reads it after the include before assigning it again
(assignments, destructuring, `foreach`, `catch`, `static`, `global` count as assignments), or when a later include in
that body, before such an assignment, has a target that may read it first (`IncludeReach::readsFirst()`: the first
top-level mention of the name in source order is not a write target, First of `writtenAsPerFileFacts()`, closed over the target's
top-level includes). A bootstrap include is skipped: with `bootstrapFiles` null, the first include of the body whose
body assigned before it only names the target may read (`readsOf()`); with a list, exactly the listed files.
Counted on the reference application (the standalone build and a syntax pass approximating the rule, the union of a
target's contexts in place of the site's own): 7 findings at 4 sites (a list page after the update script it includes
4, a page's file name, a 4,000-line page's loop counter continued by a part it includes, a page's array read by its
next include), 3,101 rows at bootstrap includes not reported.

## Caches and what invalidates them

Everything is under `%tmpDir%/orisai-spaghetti/`. A summary's content is a function of: the universe's files (their
facts and the include graph), the walked files, the declarations PHPStan reflects while walking them, the inference
PHPStan runs (its version, the analysed PHP version, the parameters it reads, the extensions that hook into it) and the
running PHP where PHPStan reflects from it. Each ingredient below is kept because it can change that content (the
"changes" column); everything else is left out (last table). `Integration\SummaryInvalidationTest` pins both
directions: a baseline entry, ignored errors, reporting parameters or an unrelated package build nothing (no build, no
new file in the cache directory), and a class a script uses, an inference parameter, an extension's class, its
configuration and its package's version rebuild, a warm build then giving what a cold build gives.

| Cache, key part | Ingredient | Changes |
|---|---|---|
| `facts-<parse salt>.ser`, the parse salt | PHPStan's version | the parser and PHPStan's own node visitors (php-parser and the stubs are inside its phar) |
| | the analysed PHP version (`phpVersion`) | the parser's emulation of the analysed version |
| | this package's code: the path and hash of every file of `src/` and `extension.neon` (56 files, about 0.4 ms once per process; the `codeRoots` argument of `orisai.spaghetti.summarySalt`, for the tests) | every fact |
| | the tracing core's `Facts/` code (path and hash of each file, `Seam\Effects\FileVariables::effectsCode()`, since 2026-11-30) | the read and write sets, selected from the core's variable effects |
| | the classes of the `phpstan.parser.richParserNodeVisitor` services (file, parents, the version of the package they belong to) | the AST the facts are read from (the sibling registers such visitors) |
| | `PhpParser\Parser` when it is loaded from outside PHPStan's phar (file, package version) | the AST |
| facts, per file | the file's content hash | its facts |
| `summaries-<salt>.ser` and every walk key, the walk salt (`SummarySalt::walks()`) | the parse salt | as above, and the walks run this package's code |
| | the running PHP's major and minor version | the reflection of internal symbols: PHP 7.4 and 8.4 give different summaries of the reference application with the same `phpVersion` |
| | the universe's roots (`paths`, `analysedPaths`) | which files form the graph; a run over other roots keeps its own summaries file |
| | the container's parameters, without those naming one run (`tmpDir`, the working directory, the command line's paths, …), PHPStan's and the project's `parametersNotInvalidatingCache` at any depth (`ignoreErrors`, `errorFormat`, `editorUrl`, `parallel`, `orisai.spaghetti.workers`, …) and `SummarySalt::ReportingParameters`, the `check*`/`report*` options PHPStan reads only in rules, the stub validation and the output (`Unit\PhpstanApi\ReportingParametersTest` checks PHPStan's sources for every other reader) | the inference: `phpVersion`, `treatPhpDocTypesAsCertain`, `polluteScope*`, `earlyTerminating*Calls`, `universalObjectCratesClasses`, `dynamicConstantNames`, `featureToggles`, `exceptions`, `checkMaybeUndefinedVariables` (read by `compact()`'s return type extension), `scanDirectories`, `excludePaths`, and every extension's own parameters, which may configure its type extensions |
| | the contents of `bootstrapFiles`, `stubFiles`, `scanFiles` | declarations, stub types, constants defined at runtime |
| | every configuration file, without its `includes` (each included file is a row of its own), `parameters` and `parametersSchema` sections (dropped when nothing else is left, so a baseline adds nothing) | the services and their arguments; the level, whose configuration files register services |
| | the classes of the services under the type-affecting tags (dynamic return and throw types, type-specifying, expression type resolvers, class reflection, closure and out types, PHPDoc type nodes, stub files, statement and expression handlers): file, parents, and the version and reference of the package they belong to | what those extensions infer; a package's version stands for the code the class runs besides its file (the sibling, orisai/phpstan-nette, registers expression type resolvers, so its update rebuilds) |
| `summaries-<salt>.ser`, the salt besides the walk salt | the internal functions, classes and constants the running PHP defines among the names the universe's files mention | a symbol PHPStan's stubs lack is reflected from the running PHP (`Integration\SummarySaltTest`) |
| summaries, validity | the digest of the universe's contents | facts, graph, walked files |
| | the dependencies of the walks (the union of the next row) | declarations outside the universe (scanned directories, packages) |
| `walks/<walk salt>/<file>/<key>.ser`, the key | the walk salt; the internal symbols among the names the walked files (the include graph's files) mention; the graph's digest (no-op, unfollowed and cycle sites, `_once` targets, the constant table); the file, its content, its read and demand sets and the read sets of the files it includes; the context and whether the file is included | the walk |
| walks, a variant's validity | the contexts it consumed give the same results | the exits it applied |
| | its dependencies: the files declaring what PHPStan reflected while walking it, with their hashes, and the installed packages those belong to, with their versions (PHPStan's own `NodeScopeResolver::processFileNodes()` dependencies resolved by its `DependencyResolver`, as its result cache tracks an analysed file; a package installed from a path repository is tracked by its files) | the types of a class, function or constant the file uses; before 2026-11-25 an edit of such a class outside the walked file reused the stale walk |

Left out, each because it changes no summary: the baseline and `ignoreErrors` anywhere (a configuration file holding
only parameters adds nothing), the reporting parameters above and the error format, the number of workers and of
PHPStan's processes, the temporary and working directories, the PHP extensions loaded but not named by a script
(a profiler), and the versions of installed packages that register no type-affecting service and declare nothing a walk
reflected: an unrelated package's update rebuilds nothing.

Limits, documented: a declaration found only by name (from a string or a PHPDoc) is tracked as PHPStan's walk records
it (PHPStan's own result cache follows such found symbols further); the code an extension runs besides its class file is
tracked by its package's version only, so an uncommitted edit of a path package's helper class rebuilds nothing; an
internal symbol a script reaches only through a type (never by name) is not in a key.

## What sees the inserted statements

PHPStan hands the analysed AST, markers included, to more than the scope resolver. Checked on 2.3.6/2.3.7 (php-parser
5.9):

| Consumer | Hazard | State |
|---|---|---|
| Fixes (`RuleErrorTransformer::fix()`, `--fix`, `fixable` in the output, PHPStan Pro, editor mode) | A rule error with a `fixNode()`/`removeNode()` fix (core: useless casts of strict-rules, overriding attributes, backticks, `FunctionCallParametersCheck`, …) is diffed by php-parser's format-preserving printer over the *analysed* statements against the file's tokens. A node without a token range was fatal on PHP 7.4 (`getIndentationBefore(-1)`, an internal error that also leaves the result cache unsaved) and printed garbage on PHP 8 (the whole file appended again, so `--fix` corrupted it). | Fixed: with an empty range a marker is a kept original node that prints as nothing, so the diff is the one PHPStan computes without this extension. Pinned by `Typing\MarkerFixTest` (fixes next to every marker kind, compared with plain PHPStan's output), `Typing\MarkerPositionsTest` (every fixture prints back byte-identical, every statement list keeps its token order) and `Integration\CliFixTest` (`--fix` on a copy, worker and main process, PHP 7.4 and 8.4). Should the printer fall back to pretty-printing a node whose statements hold markers (it does for some removals and insertions without the extension too), each marker is still a cloned original node and prints through its empty range, so at most an empty line, never code (by construction of `PrettyPrinterAbstract::p()`, not pinned: no core fix was found to take that path). |
| Template-argument inference (`StatementsHandler`, `TemplateArgumentResolver::locateStatement()`) | Binary search over the statements' start token positions; `-1` of a marker broke the order. | Fixed by the same ranges, pinned by `MarkerPositionsTest`. |
| `deadCode.unreachable` | After an include of a file that always ends the script, the first unreachable statement is a leave marker, so PHPStan's error was dropped with it. | `Typing\UnreachableAfterMarkerRule` reports the first real statement after the markers with PHPStan's message and identifier, only where PHPStan's rule is registered (level 4+); the ignore extension keeps it (metadata). Pinned by `UnreachableAfterMarkerRuleTest`, `CliFixTest`. |
| PHPDoc name scope (`FileTypeMapper`) | The file's PHPDocs resolve names with the imports seen before its first statement that is not an import, a declare, inline HTML or an include statement. A marker before the imports (an enter marker, or the leave markers of a leading `require`) froze the scope without them: every `@var Foo` of a script with `use App\Foo` became the global `Foo` (`class.notFound`, and `varTag.nativeType` against the real class), and such types travelled on to the included files. | Fixed: the enter markers go after the leading imports, and imports that follow a leading include are repeated before its markers, inside an empty synthetic `declare` block (PHP-Parser's name resolution would reject a repeated import, and PHPStan's `use.nameInUse` check does not look into the block). Pinned by `Typing\ImportsTypeInferenceTest` and the trial fixture of `Integration\TrialTest`. |
| Type descriptions (`Summary\TypeDescriptions`) | Types travel between files as PHPStan's precise description, read back in the global namespace. | Class names are fully qualified there; `static`/`$this` become their class, a template type its bound, a late-resolvable type (conditional, `key-of`, `value-of`) what it resolves to, an error or implicit `never` `mixed`; a description that does not read back as the type or a wider one is generalized, then `mixed`. A description whose reading describes longer (a recursive type, which describes as its body, one level deeper on each round trip) or that does not read back is replaced by the type's printed PHPDoc node (`__recursive<…>`) when that reads back as a supertype and prints the same again, so descriptions, context keys and walk keys stay the same over include hops; the exit's comparison of a variable with its entry asks `equals()` before the descriptions. Pinned over a type zoo with a declaring and a receiving namespace by `Summary\TypeDescriptionsTest`; a recursive alias through a header `@var`, a `@var-out` and three includes by `Summary\RecursiveAliasTest` (skipped without `PHPStan\Type\RecursiveType`). |
| Rules on the markers | Any rule may report on a node of a marker: bleeding edge's `staticMethod.internalClass` reported every `Seed::header()` call (the header statement keeps its errors, so its call was not covered). | Every node a marker consists of carries the synthetic attribute (the header's call, name and identifier too; the statement keeps its doc comment's errors), the ignore extension drops any error on such a node whatever the rule, and the `SeedStatement`s have no inner expressions for rules to see. Pinned by `Integration\MarkerLeakTest`: all fixtures at level max with strict and deprecation rules, bleeding edge, shipmonk/dead-code-detector (collectors over whole classes) and tomasvotruba/cognitive-complexity (thresholds 0, so it walks and reports every body), workers and `--debug`, on every profile (on PHP 7.4 without the two PHP 8 fixtures, whose parse errors would leave the result incomplete and skip the collector rules); no message names a marker. |
| Printers (`ExprPrinter` keys, PHPStan's `Printer`, PHP-Parser's `Standard`, `NodeDumper`, `json_encode()`, `serialize()`, `CloningVisitor`) | PHPStan prints expressions for their keys, closures and anonymous classes with their bodies; printers dispatch on `getType()`. | Markers are a PHP-Parser class (`_ as;`), the header an empty statement and the repeated imports a `declare` block, so nothing prints marker text; the keys are a function of the marked source, the same in every walk and analysis. Pinned by `Typing\MarkerTortureTest` (every fixture file: both printers on every statement and expression, the file, the dumper, JSON, serialization, cloning) and `Integration\MarkerLeakTest` over `Fixtures/Positions` (includes at the top level, in every block, function, method, static method, generator, constructor closure, immediately called and nested closures, closures in arrays and arguments, an anonymous class, `match` (PHP 8), ternary, `&&`, `??`, an interpolated path), which crashed with the class of its own. |
| PHPStan's AST cache | `CachedParser` keeps parsed files in memory only; the file cache (`FileCacheStorage`) never stores the rich parse. | Nothing persisted holds a marker. |
| orisai/phpstan-nette's tracing | Its `Tracing\Parse\SharedRichParser` reads PHPStan's rich parse, so its `Tracing\Summary\SummaryBuilder` gets the markers: each becomes a `Leaf` (a statement it does not know, lowered through `expressionsOf()`, none for a marker). | Harmless: `Typing\SiblingTracingTest` builds the sibling's summary of every body of the combined and the positions fixtures with and without the markers, the same leaves (besides the markers, which have no assignments and create no callables), calls, closures and flags. `Integration\CombinedExtensionsTest` runs both extensions on presenters, controls, Latte templates and legacy scripts, in workers and `--debug`, on every profile: no internal error, no marker text, and outside the legacy scripts the same findings with and without this package. |
| `FileNode` | Copies the first statement's attributes, a marker's. | The ignore extension never drops an error on it. |
| `@phpstan-ignore`, error lines, baselines, editor URLs | Lines only; markers have the lines of the statements they follow or precede and never move a real node's line. Errors on markers are dropped before ignore matching sees them as unmatched. | Checked: same output as without the extension for ignores on an include's line and the next one. |
| `ReplacingNodeVisitor` | Finds fixed nodes by class and file positions. | Markers have none, so no fix can target one. |
| Result cache (exported nodes, dependencies) | Exported nodes are declarations; the `Seed::…` calls reference a class in `vendor/`, outside the analysed files. | Nothing to do. |
| Collectors | See the `Seed::…` static calls (a dead-code detector counts them as uses of `Seed`). | Harmless. |
| Printing in messages and expression keys (`ExprPrinter`) | Prints expressions; a marker is a statement, and only a closure containing an include carries markers in an expression (its key string changes consistently; no core message prints a closure body). | Nothing to do. |

## The spike: how site types reach PHPStan

Verified on PHPStan 2.3.6 and 2.3.7 (the newest installed), with the turbo extension active in the CLI runs
(`CliAnalysisTest`, PHP 8.4) and without it in the in-process tests and on PHP 7.4.

| Mechanism | Result | Evidence |
|---|---|---|
| File-level `@var` (PHPStan's own) | Works for one and several variables, separate doc blocks, generics and shapes, before or after `declare`, after inline HTML, before `use`, inside a namespace, on the first statement. A declared variable is certainly defined; an undeclared one is `mixed` and "might not be defined" (`variable.undefined`). Inside a function a `@var` does not define the variable (`*ERROR*`, `variable.undefined`, `varTag.variableNotFound`). A header overrides an earlier type of the variable. | `Spike\NativeHeaderTypeTest`, `NativeHeaderRulesTest`, `NativeHeaderVarTagRuleTest` |
| Marker statements + type-specifying extension (chosen first) | Entry variables certain and possibly undefined, exit assignments, include value, `never` ends the including path, includes in functions use the local scope, chains of any depth; cold, warm, worker and main-process runs agree; editing an includer re-analyses exactly the included files. `unset()` through a sure-not `IssetExpr`, with `never` as the fallback. | `Typing\ChainTypeInferenceTest`, `UnsetTypeInferenceTest`, `Integration\CliAnalysisTest` |
| Marker statement + own `StmtHandler` (internal `phpstan.stmtHandler`) | Works too, and can `unset()` (`MutatingScope::invalidateExpression()`), but through internal API (`StmtHandler`, `MutatingScope::assignVariable()`, `InternalStatementResult`) and a custom `Stmt` class every rule and printer must tolerate. The result after `unset()` is the same as through `IssetExpr` (removed: maybe and `mixed` at the top level and after an include). **Chosen since 2026-11-24**: only `assignVariable()` gives a variable a PHPDoc type with a separate native type; the extension made forwarded types native, which a large application's trial showed as hundreds of false `varTag.nativeType`/`varTag.type` findings on correct inline `@var` tags. | `Spike\StmtHandler\StmtHandlerSeedingTest` |
| Expression type resolver for `Variable` + ignore extension | Rejected. A read gets the type, but narrowing does not: since 2.3.6 `isset()`, `??` and comparisons narrow from the scope state, which skips the resolvers (`$user !== null` gives `mixed~null`), and the variable stays possibly undefined. | `Spike\VariableResolver\VariableResolverSeedingTest` |
| Custom parser prepending a generated header | Works by construction (it is the first row), but needs file-specific content at parse time: replacing `defaultAnalysisParser` (internal service), defeating the source-keyed AST cache, and a parse that cannot declare dependencies (the sibling's "Parsers get no DependencyTracker"). Not prototyped; the chosen design makes it unnecessary. | — |
| Own `ExprHandler` for `Include_` (internal `phpstan.exprHandler`) | Not usable: handlers are matched by node class in registration order, and PHPStan's `IncludeHandler` is asked first; a handler registered in the configuration was never called. | one-off prototype on 2.3.7, not kept |

PHPStan behaviour the design has to live with:

- **A possibly undefined variable at the top level of a script is `mixed`** (`MutatingScope::getVariableType()`
  returns `mixed` for a maybe holder when `canAnyVariableExist()`, i.e. the scope has no function or followed an
  `extract()`/include). Forwarded maybe-variables are therefore `mixed`, whatever the sites' types, and narrowing reads
  the same answer: plain PHPStan gives `if (rand()) { $a = 1; } if (isset($a)) { … }` the type `mixed~null` at the
  top level and `1` in a function. The flag is derived from the scope's function, not stored per variable, so neither
  specified types nor an own `StmtHandler` can change it; a type resolver loses the type on every narrowing (row 4);
  making the variable certain would silence "might not be defined" and make `isset()` always true. Accepted as a
  limitation (ruling of 2026-11-24).
- **After any include, any variable may exist** (`IncludeHandler` calls `afterExtractCall()`), inside functions too:
  an unknown name is maybe, and a possibly undefined variable is `mixed` from there on. Undoing it needs private scope
  state.
- **PHPStan does not invalidate known variables at an include**; without this extension, `$a = 1; include 'x.php';`
  keeps `$a` as `1` whatever the file does.
- **`__DIR__` and `__FILE__` are not constant strings** unless `usePathConstantsAsConstantString` is on, so
  `$scope->getType()` cannot resolve the usual paths; `IncludePathResolver` folds them itself, as PHPStan's
  `RequireFileExistsRule` does, and asks the scope only for the other parts.
- **Overwriting sure types also sets the native type**, which is why the markers have their own statement handler
  (above).
- **`FileNode` copies the attributes of the first statement**, a marker, so the ignore extension checks the node kind.

## Typing design and what the developer sees

Forwarding works, so no header is required:

- An included file is analysed with the variables of its include sites. Nothing to write.
- A header is optional. `SeedVisitor` moves its doc comments from the first statement to an empty statement (`Stmt\Nop`)
  statement of their own before the `enter` markers (not from a first statement a `@var` may describe by itself:
  `foreach`, `static`, `global`, an assignment whose doc names an assigned variable or has a `@var` without a name),
  so PHPStan applies the declared types first. `enter()` leaves a declared variable alone: the header is the
  file's contract, as a method's parameter types are. Errors on the header statement are kept (it is not a synthetic
  node), except `varTag.nativeType` there and on a first statement keeping the header, which
  `SyntheticNodeIgnoreExtension` drops (`orisai.spaghetti.header` attribute). `IncludeHeaderRule` reports at the
  include statement, as PHPStan reports `argument.type` at a call: a type the header does not accept
  (`includedVariableType`), a declared variable the site does not define (`includedVariableUndefined`) or may not
  define (`includedVariablePossiblyUndefined`, without the type check when the site's type is the top level's
  `mixed`); definedness comes from the variables the scope lists, since after an include PHPStan lets any name exist.
  The header does not leak: the exit compares against what the file sees
  after the header, so a declared variable the file does not write keeps the including site's own type.
- What the file writes into a declared variable is checked in the file, as PHPStan's `ParameterOutAssignedTypeRule`
  checks a by-reference parameter without `@param-out` against its own type (`parameterByRef.type`, level 3):
  `HeaderVariableAssignTypeRule` reports, on the variable of the assignment, a type the header does not accept
  (`headerVariableAssignType`). It follows that rule: `RuleLevelHelper::findTypeToCheck()` skips `mixed` unless
  `checkExplicitMixed`/`checkImplicitMixed` asks for it, `never` and unknown classes, then the PHPDoc type of the
  assigned value is compared (`treatPhpDocTypesAsCertain` does not soften it there either). Only the top level of an
  include-only file (`included` of its summary): a function, method or closure the file declares is another scope,
  a closure's `use (&$x)` write is not seen (as PHPStan's rule skips anonymous functions), and nor is a write by a file
  the included file includes (PHPStan checks a by-reference parameter passed on only at the end with `@param-out`).
  The rule depends on `header:<file>` and `entry:<file>`. The exit is unchanged: the includers continue with what
  the file assigned, so the finding is where the contract is broken, and the site's own reads see the real type.
- A variable missing at some site is possibly undefined: PHPStan reports reading it ("might not be defined") and
  types it `mixed`.
- An include whose path cannot be resolved is reported (`orisai.spaghetti.includeNotDiscoverable`); its target gets
  nothing from it.
- After an include, the variables the file assigned have its types, `$x = include …` has its return type, and an
  include of a file that always exits ends the including code (dead code after it is reported by PHPStan).

The fallback of the rulings (required header, verification, ordered fixer) is not needed. A fixer that writes the
forwarded types into headers could still be offered as documentation of the contract; it would run in include order
from the same summaries.

## PHPStan API used

- `@api`: `StaticMethodTypeSpecifyingExtension`, `SpecifiedTypes`, `IssetExpr` (its removal behaviour as a sure-not
  type is PHPStan's own mechanism for conditional `isset()`, not documented; pinned by the unset tests),
  `ExpressionTypeResolverExtension`,
  `IgnoreErrorExtension`, `ResultCacheValueExtension`, `DependencyTracker`, `ScopeFactory`, `ScopeContext::create()`,
  `NodeScopeResolver::processNodes()`, `TypeStringResolver`, `FileTypeMapper`, `Container`.
- Not covered by the backward compatibility promise (accepted as in the sibling's ruling of 2026-11-18): every such
  symbol, why it is used and its fallback are listed in [phpstan-internals.md](phpstan-internals.md), and checked by
  `Unit\PhpstanApi\ApiFreshnessTest` on the floor and the newest PHPStan.

## Assumptions

- **Closed scope.** Every include of a file is visible. An unresolvable path breaks it and is reported; a file included
  from outside the universe (another project, a dynamic path) gets nothing from there.
- **Include-only files are not accessed directly.** A file with an include site starts only with its sites' variables.
- **`_once` follows the path inside a file and through include chains**, not through function calls: an include in a
  called function does not change the caller's flags. A file with a single include site runs there.
- **Context-sensitive exits, one entry.** Each include site gets the exit of the variables it passes. PHPStan analyses
  an include-only file once, with the union of what its sites pass.
- **Includes reached through a called function are not followed from the caller.** An include inside a function or
  method is followed with that function's local scope (`$this` included); but in `function load() { include
  'config.php'; } load();` the call does not pass the caller's variables, `_once` flags or `global` state into the file,
  nor take its effects back. A wrapper with a dynamic path and `extract()` (`function render($file, $vars) {
  extract($vars); include $file; }`) is reported as not discoverable.
- **Working directory and include path are fixed** (`orisai.spaghetti.workingDirectory`, default the including file's
  directory; `orisai.spaghetti.includePath`, default `.`); `chdir()` and `set_include_path()` are not followed.
- **Statement includes.** An include statement and an include assigned to a variable apply the file's exit; an include
  elsewhere in an expression gets its value only.
- **Files outside the analysed paths** (not in the universe: `excludePaths`, `scanDirectories`, `vendor/`, an
  extension PHPStan does not analyse) are not followed: they are not walked, their value is PHPStan's own (`mixed`),
  and they change nothing but what their header declares: its `@var` tags are checked at the include sites, its
  `@var-out` tags are the include's exit. An include of such a file with PHP code is reported
  (`IncludedFileNotAnalysedRule`); a file of inline HTML only is not ([design-rulings.md](design-rulings.md#traced-facts-across-includes)).
- **Function scope.** An include in a function or method gets its local variables, `$this` included (as the class's
  object type; its members are `*ERROR*` in the included file, which is not analysed in the class), and its writes
  stay local. `global` in the included file gives `mixed`; a `static` there restarts at every include (pinned).
- **References** the included file creates give both variables their types but do not link them afterwards.

## The seam to orisai/phpstan-nette

Only `OriPhpstan\Spaghetti\Seam\` names `OriPhpstan\Nette\` or the tracing core `OriPhpstan\Trace\` (`Architecture\SeamTest`). It holds `IncludeResolver`
(below) and `AnalysisRuntime`, which the summary build calls first: in the main process the
build runs from the result-cache
hook, before PHPStan loads its runtime stubs for PHP < 8 (`ReflectionAttribute` & co., which BetterReflection's
adapters extend) and before it runs `bootstrapFiles`. `AnalysisRuntime` loads both through phpstan-nette's
`Support\PhpstanRuntimeStubs` and `Support\BootstrapFilesLoader`, as the sibling's own pre-analysis build does. A
crash of exactly this kind on PHP 7.4 is pinned by `CliAnalysisTest` under `make tests PROFILE=php74` and `PROFILE=php74-lowest`.

**Direction** (owner, 2026-11-28). Once both libraries are done, the tracing core is extracted into a shared
`phpstan-trace` repository both depend on, and this seam then names that package instead of the sibling. Later domains
are expected to overlap with the walks done here: the owner named SQL query builders, "our tracing feeding a query
resolver", not replacing one, and the facts such a domain traces flow across includes as a form's fields do, whatever a
header declares ([design-rulings.md](design-rulings.md#traced-facts-across-includes)). So a new seam or hook (the
include hook of [forms-bridge.md](forms-bridge.md) first) must not assume one consumer of a walk: what this package
resolves for an include (its targets, read sets, roots) is answered for any domain, and a domain's facts ride on the
trace, not on this package's summaries.

**The include resolver** (2026-11-28, built against the sibling's `5725c957`, unchanged up to `b9cd62ce`).
`Seam\IncludeResolver` implements the sibling's `Tracing\Includes\IncludeResolver`, registered in `extension.neon`
under its tag `orisai.trace.includeResolver` (the package requires the sibling, so its interface always
exists; without the sibling's extension loaded nothing asks it). The sibling identifies a site by its file and the byte
offset of the include expression (`getStartFilePos()`); the per-file facts record that offset with each site
(`IncludeSite::$position`). The answer is `Includes\IncludeReach`, built from each round's graph in
`SummaryBuilder::prepare()` and persisted with the summaries (new in the summaries file: the sites' targets and
constant-defining files, and per file its reach), so a worker answers from the summaries it loads:
- targets: the graph's (static and scope-found paths, several targets as one list, `_once` the same as plain); a site
  the graph does not resolve, or one not in the graph, gets no answer (null: the sibling's unknown, today's exposure);
- variables: the union over the targets of what each may read (the value-read set) or write (the write set above),
  closed over the targets' top-level includes, not over includes in their functions; `this` where a target's top level
  mentions `$this`, holds a non-static closure or arrow function or calls `self::`/`static::`/`parent::`; null where a
  target or a file it includes at the top level reads or writes by name or has an unresolved top-level include; the
  outputs a target's header declares (`@var-out`) are added to what its body writes. A target outside the analysed
  paths reaches what its header names (its `@var` and `@var-out` variables), nothing without a header (the owner's
  ruling of 2026-11-28: only the header of such a file counts);
- dependencies: the including file, the targets and every file they include at the top level, transitively, and the
  files defining the constants the path names (directly or through other constants), so a stored answer of the
  sibling is re-validated when any of them changes; a target outside the analysed paths is named too (its header is
  part of the answer);
- fingerprint: the parse salt (this package's code, PHPStan's version, the analysed PHP version) and the
  `workingDirectory` and `includePath` options, constant for a run.
Not covered: a path the scope resolves depends on what flows into the includer; the answer's dependencies name the
includer, not the files that gave the variable its strings. Pinned by `Unit\Seam\IncludeResolverTest` (per site of
a fixture, by the sibling's own `IncludeSite`) and by `Integration\CombinedExtensionsTest` (the `unrelated/` scenario).

The summaries themselves come from PHPStan's own walk, not from the sibling's tracing. What the next steps need:

| phpstan-nette class | Needed for | Nette/Latte-specific (blocks extraction) |
|---|---|---|
| `Tracing\Parse\SharedRichParser`, `RetainingParser` | sharing the build's rich parse with PHPStan's own AST cache; not used: the main process does not analyse files (workers do), so `Includes\SourceFiles` parses once per build instead | no |
| `Tracing\Compose\Composer` (`invokeScript()`), `TraceHooks`, `Values`, `PathState`, `ConvergingState`, `Flow`, `Frame` | context-sensitive summaries (an exit per site instead of the union), includes reached through a called function (the caller's variables, `global`, `_once` flags changed by the call), `chdir()`/`set_include_path()` followed along the path. `_once` inside a file and along include chains does not need it: PHPStan's own scope carries the flags. | no |
| `Tracing\Includes\IncludeResolver` (used), then `Frame`, `Forms\Tracing\TracedFormShapes` | Nette forms across includes: the exposure narrowed to what an include may reach (built), then the trace following an include in the including scope and an included file's form the join of the traces running it ([forms-bridge.md](forms-bridge.md)) | no (the hook is neutral; the forms domain consumes it) |
| `Tracing\Summary\MethodSummaries`, `SummaryBuilder`, `MethodSummary` | functions and methods containing includes, called from scripts | no |
| `Support\BootstrapFilesLoader`, `PhpstanRuntimeStubs` (used) | runtime stubs and bootstrap files before the main-process build | no (generic, under the sibling's `Support`) |
| `Support\PhpstanConfigSalt`, `FileHashes`, `SourceTreeDigest` | not used: `Summary\SummarySalt` salts the summaries with what they depend on (see [Cache](#overview); the sibling's salt follows the same principles since) | no (generic, under the sibling's `Support`) |
| `Latte\Bridge\Tracing\ScopeValueTyper` | a scope pass per body with its dependencies and a per-body cache, instead of the builder's own walk | **yes**: lives in `Latte\Bridge`, uses `LatteAnalysisCache`, `ValueDependencyLog`, `PhpDocTypeQualifier` |
| `Latte\Bridge\PhpFactsCache` | caching walks per file across runs | **yes**: Latte discovery types |

## Cost

### What is slow, in plain terms

The owner asked: "I am quite surprised it now takes so much time when phpstan already tracks all the necessary
variables and we don't have to trace require/include calls in function calls (unless we support wrappers that collect
and extract variables into the call site?). Do we support includes in scope of a function? What is the slow part?"

- **Includes in function scope.** Supported: an include statement inside a function or method is followed with that
  function's local scope, `$this` included, and its writes stay local. Not followed: an include reached through a
  *called* function (the caller's variables, `_once` flags and `global` state do not flow into the file the function
  includes, nor its effects back), and wrappers that take a path and `extract()` variables (`render($phpFile, $vars)`),
  whose dynamic include is reported as not discoverable. Neither costs anything today.
- **The slow part is PHPStan's own type inference**, more than 98 % of the build; this package's code is under 2 %.
  PHPStan does track every variable, but only *while it analyses one file*: it analyses each file on its own, in
  parallel workers, in an order it chooses, and has no hook that stops at an `include`, types the included file with
  the scope it holds there and resumes with the result. So the package infers the legacy files itself before PHPStan
  starts, and PHPStan then analyses every file once more with the results.
- **How many times.** Before 2026-11-25 a page's walk both *needed* the exits of the files it includes and *produced*
  their entries, and a later include's entry depended on an earlier include's exit, so the build swept the graph until
  nothing changed: every page was inferred twice, the shared templates up to four times (257 walks of 126 files).
  Since then a page is inferred **once**: its walk stops at each include, gets the included file's exit for the
  variables it passes there (inferring that file then, once per distinct set of variables, a *context*) and goes on.
  A shared template is inferred once per context, and once more with the union of its contexts for PHPStan's own
  analysis of it (unless that union is one of them). On the reference application: 93 pages once each, `header.php`
  41 contexts, `menu.php` 38, `footer.php` 33, two shared parts 51 each, a third 39: 395 walks, but the template walks
  are cheap (0.02–0.25 s), the pages are not (up to 5.5 s for the largest page's 4,000 lines). The pages are about 80 % of the 75 s of inference a cold build does in one
  process.
- **Why the variables cannot simply be collected during PHPStan's analysis.** The markers already see the real scope
  at every include site during PHPStan's own worker analysis, so collecting the variables there is easy. What is
  missing is *order and delivery*: PHPStan analyses each file once, in whatever worker and order it chooses; collected
  data (collectors) is only available at the end of the run, to rules over the whole project; and nothing can make
  the analysis of an included file wait for its includers, or run again after them. Two things therefore have to exist
  before PHPStan's analysis starts, and both force the up-front build: the **entry** of an include-only file (its
  analysis reports errors inside it, so it needs the union of every includer's state at its sites, which needs every
  includer inferred up to its site, for a footer the whole page); and the **exit at an include site** (the includer's
  analysis continues after the include, so it needs the included file inferred with that site's entry).
- **The return direction alone could run inside PHPStan's analysis**: the statement handler at an include could infer
  the included file's statements with the current scope (a nested `processNodes()`, exactly what the build's walks do
  now) memoised per (file, context) in a cache shared by the workers. It would not shorten the build, though: the
  entries need every page inferred up to every site anyway, and that walk computes the same contexts on the way, so
  the analysis would only find them cached. Options for the entries, on the reference application's numbers:
  (i) the up-front pass that infers each page once (built: 75 s of inference in one process, 7.3–11.4 s with 8
  workers); (ii) two runs, run N using entries collected by run N−1 through collectors with a value dependency
  forcing re-analysis: a first (cold) run would report every include-only file with unknown entries, so cold ≠ warm
  and its findings would be wrong; not acceptable; (iii) on demand, a worker analysing an include-only file infers
  each includer up to the site, through a shared cache: for `footer.php` that is the 90 pages entirely, computed in
  the worker that happens to start the footer while other workers analyse the same pages, so at best the cost of (i)
  moved into PHPStan's workers and serialised behind the first include-only file, at worst every page inferred twice;
  and the result cache would need the footer's result to depend on every page. Recommended: (i), as built. What would
  remove the pass is a hook in PHPStan ([phpstan-hook-proposal.md](phpstan-hook-proposal.md)), or headers declaring
  every variable an include-only file reads (the entry is then the header, and only the return direction is needed,
  which could then run lazily in the workers).

### Default workers and cache keys (2026-11-25)

On the reference application a new baseline entry made the next warm PHPStan run restore its result cache in 47.9 s
instead of a few: the summaries were rebuilt, all 229 walks, serially in the main process. Two causes, both fixed:

- **The salt held the baseline.** The baseline file is included from the project's configuration, so it is not among
  `additionalConfigFiles` (only the `-c` file is), and its content was digested with the extensions' configuration
  files; every walk key contains the salt. Any edit of the baseline, any change of the installed packages (all of them
  were salted) or of a reporting option rebuilt every walk. The salt now holds only what can change a summary
  ([Caches and what invalidates them](#caches-and-what-invalidates-them)).
- **One worker on PHP 7.4.** PHPStan's `parallel.maximumNumberOfProcesses` is `auto` by default, a string, and
  `min($cores, 'auto')` is `0` on PHP 7.4 (`'auto'` compares as `0`), so the default resolved to one process: every
  build, cold or from the result-cache hook, walked serially in the main process. On PHP 8 the same expression gave
  every core, without PHPStan's cap. The 8.7 s of the measurements below were taken with 8 workers configured; a facts
  cache was not involved (it saves only the parse). `auto` now resolves as PHPStan's scheduler does: the CPU
  cores, at most 20. Pinned by the core's `ForkedRunnerTest` and `Integration\ParallelBuildTest::testTheDefaultBuildForks`
  (the build through `SummaryResultCacheMeta::getHash()`, the restore path, without `workers`).

Measured on the standalone build through the result-cache hook (`content/`, `template/`, `index.php`, `maintenance.php`
of the reference application, `scanDirectories` `app/` and `libs/`, `phpVersion: 70400`, level 8; 126 files, 123
summaries, 208 walks), PHP 7.4, PHPStan 2.3.7, `workers` not configured, before (`0808109`) and after interleaved
A, B, A, B on a 32-core machine; the 1-minute load is given.

| Run | Before | After | Load |
|---|---|---|---|
| cold (empty cache) | 42.99 s, 43.66 s (no fork) | 8.31 s, 8.30 s | 2.7–5.8 |
| cold, PHP 8.4 with `pcov.enabled=0` | | 7.46 s | 4.5–5.8 |
| warm | 0.01 s | 0.02 s | 2.7–5.8 |
| a new baseline entry | 38.69 s, 39.33 s: 208 walks, a new summaries file and 208 walk files | 0.02 s: no build, no new file | 2.7–7.2 |
| one page's walks gone (the largest page, as after an edit that changes no exit) | 3.67 s, 1 walk | 3.92 s, 1 walk | 2.9–5.2 |
| `template/header.php`'s walks gone (10 contexts) | 0.31 s, 10 walks | 0.51 s, 10 walks | 2.9–5.0 |
| floor (summaries gone, every walk a hit) | 0.14 s | 0.18 s | 2.9–5.0 |

The summaries are identical before and after (the summaries file now also records the walks' dependencies). A small rebuild paid the forks of 20 workers (0.1–0.2 s); since the build looks the cached walks up in the main process
first ([Overview](#overview), "Workers"), it forks no more workers than there are walks left (one: none). A cold
build is now bound by its largest page walk (of 8.2 s: the facts 0.2 s, the pages 7.7 s, the unions 0.3 s; load
4–5): one page with the contexts it walks on the way takes 5–8 s
in one worker, the largest page 4–7 s, another 4–6 s; no number of workers shortens it. Where the time of a
full build goes (one process, SPX, PHP 7.4, 64 s profiled): the walks 61.4 s, of which PHPStan's loops 52 s
(`ForeachHandler` 39.3 s, `ForHandler` 13.1 s, inclusive), `echo` 7.1 s; `TypeCombinator::union()` 12.6 s and
`intersect()` 6.4 s inclusive, `ScopeOps::invalidateExpressionEntries()` 4.0 s; the included files' contexts walked
from inside the pages 10.2 s (`SummaryBuilder::resolve()`); the facts 2.7 s; this package's own code (the dependency
resolution, the read and demand sets, the unions, the persisting) under 0.5 s.

### Segment-wise walks (2026-11-25)

Measured 2026-11-25, PHPStan 2.3.7, the standalone build (`SummaryStore::ensureBuilt()`) over the reference
application's `content/`, `template/`, `index.php`, `maintenance.php` and `libs/` (178 files, 126 summaries), 8
workers, on a 32-core machine shared with another agent (the 1-minute load is given; counts do not depend on it). The
"before" row was measured in the same session at the same load, not interleaved run by run.

| Build | PHP | Cold | Walks | Walks of a file | Warm | Floor (every walk a cache hit) | Load |
|---|---|---|---|---|---|---|---|
| before (sweeps, `fede7cd`) | 8.4 | 21.5 s | 257, 5 sweeps | pages 2, templates 2–4 | 0.01 s | 0.48 s | 3.5 |
| segment-wise | 8.4 | 11.0, 10.8, 11.3, 12.4 s | 395, 1 graph round | pages 1; contexts: 51, 51, 41, 39, 38, 33, 9, 4, 3 × 4 | 0.02 s | 0.21 s | 3–5 |
| segment-wise, `pcov.enabled=0` | 8.4 | 7.34, 7.35 s | 395 | as above | | | 3–5 |
| segment-wise | 7.4 | 8.74 s | 395 | as above | | | 4.7 |
| segment-wise, one process | 8.4 | 75.1 s | 395 | | | | 4–5 |

The 8.4 binary of the machine loads `pcov` (enabled by default), which alone costs ~50 % of the inference; with it
disabled the target of under 10 s is met on both PHP versions. A cold build is now throughput-bound (78.5 s of CPU over
8 workers, 11.9 s wall); 16 workers are slower (13.5 s, 96 s of CPU) on the shared machine. Of the cold 8.4 build,
the pages' step takes 10.1 s, the unions 0.4 s, the facts, constants and graph 0.8 s. Deriving the contexts at the
613 include sites the build visits costs 0.33 s. Each page and each context is walked once (the walk counts are the
same with 1 and 8 workers; 110 of the 517 lookups in a cold 8-worker build find a context another worker walked).

The earlier measurements follow, for the history of the schedule.

Measured 2026-11-24, PHP 8.4, PHPStan 2.3.7, one process, the summary build alone (`SummaryStore::ensureBuilt()`), on
a 32-core machine shared with another agent (the 1-minute load is given; counts do not depend on it).

**Synthetic tree** of the reference application's shape, regenerated by a script: 100 pages, each including
`template/init.php` (`require_once`, with a nested `maintenance.php` that exits and `require_once` of three function
libraries), `header.php` (with a nested `user_status.php` and a conditional top-level `return`), `menu.php`,
`footer.php`, four of seven shared parts (each with a nested part), and 0–3 of 30 content parts
(5–9 on every tenth page), several of which include one of 3 sub-parts; a part reads what the previous part wrote.
144 files, 670 include sites, 24,600 lines of assignments, array shapes, branches, loops and library calls; every page
includes 4–13 files.

| Tree | Step | Cold build | Walks (passes) | Peak | Entry variables of `footer.php` | Load |
|---|---|---|---|---|---|---|
| 10 pages | before | 82–97 s | 8 rounds × 44 (not settled) | 222 MB | 3,043 | 1–7 |
| 10 pages | 1. read-set forwarding | 28.7 s | 6 rounds × 44 = 264 | 146 MB | 15 | 3 |
| 10 pages | 2. worklist | 23.8 s | 156 (5 sweeps) | 148 MB | 15 | 4 |
| 10 pages | 3. exits limited to what includers need | 16.1 s | 146 (5 sweeps) | 130 MB | 15 | 8 |
| 100 pages | before | not attempted (the previous measurement of a lighter tree did not finish in 4.5 min) | — | — | — | — |
| 100 pages | 1. | 131.8 s | 6 rounds × 144 = 864 | 278 MB | 15 | 4 |
| 100 pages | 2. | 105.5 s | 564 | 264 MB | 15 | 5 |
| 100 pages | 3. | 51.7–58.3 s | 464 (5 sweeps, at most 4 walks of a file) | 252 MB | 15 | 2–10 |

On the 100-page tree after step 3: a warm run (nothing changed) takes 0.00 s; editing a literal in a part, the header
or a page walks 1, 2 or 4 files in 3.3–4.2 s, of which the rest is parsing the 144 files for the constants and the
graph; summed over all files, entries hold 609 variables (header 27, footer 15).

**The reference application** (the build run standalone over `content/`, `template/`, `index.php`,
`maintenance.php` and `libs/`, with the application's autoloader; 178 files, 126 summaries): 202.7 s cold with
step 1 (4 rounds; one pass walks the 126 files in 44.5 s, the five largest pages, 1,100–4,100 lines, take 19 s of it);
98.6 s cold after step 3 (263 walks in 4 sweeps, at most 3 walks of a file, 741 MB peak, load 3–5); 0.01 s warm; 3.4 s
for a rebuild in which every walk is a cache hit (the floor of an edit); `header.php` gets 150 entry variables,
`footer.php` 57, the most 349 (a page that reads by name).

What the profile shows: the walks are PHPStan's own inference (`AssignHandler`, `ForeachHandler`,
`ScopeOps::invalidateExpressionEntries`); this package's code is under 2 % of a cold build. A cold build therefore
costs about as many passes of PHPStan's inference over the include graph's files as the chains of includes need to
settle (a part reading what the previous part wrote adds a sweep).

**Parallel walks** (measured 2026-11-24, PHPStan 2.3.7, the standalone build, a 32-core machine shared with another
agent whose load could not be kept below 4: the 1-minute load is given, counts do not depend on it; `pcov` loaded on
8.4, which alone costs ~12 %):

| Tree | PHP | Workers | Cold build | Load | Main / worker peak |
|---|---|---|---|---|---|
| synthetic, 100 pages: 464 walks, 5 sweeps, ≤ 4 walks of a file | 8.4 | 1 | 55.0 s, 67.2 s | 11–17, 20–37 | 252 MB |
| | 8.4 | 4 | 25.4 s, 32.5 s | 11–17, 37–40 | 244 / 244 MB |
| | 8.4 | 8 | 11.6 s, 11.7 s, 12.5 s; 25.7–25.8 s | 9, 9, 15; 17–40 | 234 / 236 MB |
| | 8.4 | 16 | 20.9 s, 21.0 s | 27–38 | 228 / 234 MB |
| | 7.4 | 1 | 38.8 s | 9–14 | 265 MB |
| | 7.4 | 8 | 8.1 s, 8.1 s, 8.4 s | 9–14 | 241 / 244 MB |
| reference application: 263 walks (264 on 7.4), 4 sweeps (5), ≤ 3 walks of a file (4) | 8.4 | 1 | 128.4 s | 13 | 881 MB |
| | 8.4 | 8 | 22.3 s, 31.1 s; 46.3 s, 54.3 s | 14–17; 18–33 | 300–317 / 502–562 MB |
| | 8.4 | 16 | 32.0 s | 17–19 | 298 / 504 MB |
| | 7.4 | 1 | 74.0 s | 6–14 | 935 MB |
| | 7.4 | 8 | 16.5 s | 17–19 | 365 / 578 MB |

Warm runs take 0.00–0.01 s with any number of workers; on the synthetic tree an edit of a part, the header or a page
walks 1, 2 or 4 files in 3.3–3.9 s with 1 or 8 workers alike: the parse of the universe (next paragraph) is the
floor of an edit.

**The floor of a cold build.** On the reference application (8 workers, PHP 8.4, load 18–30): 6.4–7.4 s before the
first sweep (the parse of the 178 files, the constant table, the graph and the read and demand sets, in the main
process), then per sweep the levels one after another: the leaves (22 files, 2.1–2.8 s), the templates (11 files,
1.2–4.6 s) and the pages (93 files, 11.5–15.6 s, walked in sweeps 1 and 2 only). The largest walk is the floor of a
level: the largest page (4,000 lines) takes 6.0–6.9 s a walk under that load, the next two 5.6–6.0 s and
5.1–5.4 s, so the pages' level cannot drop below one such walk per sweep however many workers there
are; 16 workers do not beat 8. The sweeps cannot drop by reordering: a page's walk needs the exits of the files it
includes and gives them their entries, and a later include's entry depends on an earlier include's exit within the
same page (`menu.php` after `header.php`), so the first walk of a page in a cold build only produces provisional
entries whatever the order (a top-down first pass walks the page with no exits at all, which gives the later sites
the same provisional entries a bottom-up pass gives); levels walked top-down then bottom-up walk the pages as often.
What would remove the page's second walk is walking it in segments, the included files between them (a page stops
at an include, its entry is final once every site of it stopped there), see [follow-ups.md](follow-ups.md#cost-and-cache-keys). Within
those bounds the target of a cold build under 20 s with 8 workers on PHP 8.4 is met only at low load (11.6 s on the
synthetic tree at load 9; 22.3 s on the reference application at load 14–17, 16.5 s on PHP 7.4).

**Per-file facts** (measured 2026-11-24, PHPStan 2.3.7, the standalone build with 8 workers, the build before the
facts cache (`61a4f55`) and after it run interleaved, old then new, on a 32-core machine shared with another agent whose
load never dropped below 7: the 1-minute load is given, counts do not depend on it). "Floor" is a rebuild after the
summaries were deleted with the walk cache (and the facts) kept: every walk is a cache hit, the lower bound of an edit;
the reference application is read-only, so its edits are not measured.

| Tree | PHP | Run | Before: time, main peak, main parses | After: time, main peak, main parses (facts extracted) | Walks | Load |
|---|---|---|---|---|---|---|
| synthetic, 100 pages, 144 files | 8.4 | cold | 12.2 s, 12.0 s; 236 MB; 144 | 10.5 s, 10.4 s; 184–186 MB; 58–60 (144) | 464, 5 sweeps | 11–16 |
| | 8.4 | warm | 0.01 s | 0.01 s; 0 (0) | 0 | 11 |
| | 8.4 | edit a part / the header / a page | 3.47 / 3.42 / 3.76 s; 144 | 1.05 / 1.01 / 1.52 s; 1 / 2 / 3 (1 / 2 / 2) | 1 / 1 / 3 | 9–11 |
| | 8.4 | floor | 3.46 s; 144 | 1.09 s; 1 (1) | 0 (464 hits) | 9 |
| | 7.4 | cold | 8.4 s, 8.3 s; 247–249 MB; 144 | 7.4 s, 7.5 s; 191 MB; 54–59 (144) | 464, 5 sweeps | 9–11 |
| | 7.4 | edit a part / the header / a page | 2.22 / 2.19 / 2.44 s | 0.68 / 0.70 / 1.05 s; 1 / 2 / 3 | 1 / 1 / 3 | 9–11 |
| | 7.4 | floor | 2.19 s | 0.73 s | 0 | 9 |
| reference application, 178 files, 126 summaries | 8.4 | cold | 23.9 s, 30.5 s; 307–363 MB; 178 | 21.1 s, 21.3 s; 211–245 MB; 40–46 (178) | 257, 5 sweeps | 8–13 |
| | 8.4 | warm | 0.01 s | 0.02 s | 0 | 12 |
| | 8.4 | floor | 3.76 s, 3.65 s; 178 | 0.48 s, 0.48 s; 0 (0) | 0 (257 hits) | 11–12 |
| | 7.4 | cold | 16.6 s, 15.5 s; 355–367 MB | 16.1 s, 14.9 s; 261–289 MB; 44–50 (178) | 260, 5 sweeps | 8–9 |
| | 7.4 | floor | 3.14 s, 3.51 s | 0.50 s, 0.49 s | 0 (260 hits) | 8–9 |

The summaries are byte-identical before and after on the synthetic tree; on the reference application they are
identical and the constant table drops two constants no include path names. The same build gives different summaries
of the reference application on PHP 7.4 and 8.4 (260 and 257 walks, other entries of a shared part and
some parts of one page, the same `phpVersion: 70400`), which is why the salt keeps the runtime's minor version. What is
left of an edit is the hashing of the universe, the salt and the container; a cold build still extracts every file's
facts, now in the workers, then walks as before.

## Spawned workers where PHP cannot fork

Without `pcntl_fork` (stock PHP Docker images, Windows, a `disable_functions` list) the build ran serially in the main
process. `Seam\BuildWorkers` hands the same jobs to the tracing core's `Support\SpawnedRunner` there (since
2026-12-13): subprocesses running PHPStan's `diagnose` command, which boots the project's container, each running its
share (every n-th job, the largest files first) with the container's `orisai.spaghetti.buildJob` (`Seam\BuildJob`).
Jobs and results travel through files named by a digest; the class hierarchy's snapshot is named in their environment
(the runner prepares it before spawning; PHPStan's main process builds it anyway), so no walk subprocess rebuilds it.

- **The facts** of a file are its own: a subprocess extracts them as a forked worker does.
- **A walk** needs the build as the main process has it. Before spawning, the main process writes the facts store
  (`SourceFacts::save()`) and a state file (`SummaryBuilder::state()`: the universe, the round's scope targets, the walk
  salt, the memo and the reached contexts, the entries of the included files' jobs); a subprocess resumes from it
  (`SummaryStore::resume()`: the constant table, the include graph and `prepare()` again, from the facts store, about
  0.18 s) and runs its jobs as a forked worker would. A context's result does not depend on who computed it, and the
  walks share the walk cache, so the summaries are those of one process.
- **The same container** as the main process's: a subprocess boots it whether the configuration or the command line
  names the analysed paths, with a baseline generated and in editor mode, and refuses another, whose jobs the main
  process runs (the core's [architecture.md](https://github.com/orisai/phpstan-trace/blob/v1.x/docs/internals/architecture.md#spawned-workers),
  since 2026-12-13); the file universe (`paths` and the analysed paths), the excludes and the class hierarchy's
  snapshot are the main process's.
- **Nothing is spawned** on a warm run (no facts missing, every job answered by the walk cache), where a step has
  fewer files than two workers are worth, outside PHPStan's CLI (`SpawnedRunner::create()`), and with `workers: 1`.
- **A failed subprocess's** jobs are run again in the main process, with a note on stderr
  (`orisai/phpstan-spaghetti: a spawned worker failed (…)`).
- **Thresholds** from measured costs, turbo extension on (re-measured 2026-12-13): a subprocess costs 0.52 s of CPU
  until its first job (0.46–0.58 s), the facts of a file 2.0 ms in the main process and 2.3 ms in a subprocess, a page's
  job 47 ms and 76 ms (the subprocess warms its own reflection and phpstan-nette's traces). Its boot is worth 260 files'
  facts and 11 pages computed in the main process, 300 and 29 counting what they cost more in it. A subprocess is
  spawned for at least 512 files whose facts are missing and 32 pages to walk (`BuildWorkers` arguments
  `factsPerSpawnedWorker`, `walksPerSpawnedWorker`): 256 and 16 (with phpstan-nette's 64 walked units) won no wall time
  on the benchmark and cost 9–23 s of user CPU more (see below). The costs measured before were a boot of about 1 s,
  which included a container compiled in each subprocess (its environment named its share), facts 1.5 ms and a page
  45 ms (80 ms in a subprocess).

Pinned by `Integration\BuildSpawnTest` in both modes (each file's facts and each page's job run once, in a worker
forked or spawned, never in the main process; the findings and the summaries those of `workers: 1`; a warm run runs
no job; a project below the thresholds spawns nothing; paths on the command line, the configured directory relative
to the working directory and a single file, spawn as the configured paths do, each job once in a subprocess, the
findings and summaries those of `workers: 1` and of the configured paths; the jobs of a failed spawned
worker run again in the main process) and `Unit\Seam\BuildWorkersTest`.

Counted on phpstan-nette-benchmark (a scratch copy; phpstan-trace 14e7933, phpstan-nette 70b45774), first run,
8 processes, PHP 8.4: the main process's parses come from `SourceFiles::parse()` (the facts, whose parse the walks
share) and PHPStan's reflection under the walks.

| | forked, before and after | pcntl disabled, before | pcntl disabled, after |
|---|---|---|---|
| facts extracted | 3,664 in 8 forks (457–463 each), 1 in main | 3,665 in main | 3,664 in 7 subprocesses (523–524 each), 1 in main |
| page jobs walked | 180 in 8 forks, 3 included files' jobs in 3 forks | 184 in main | 180 in 5 subprocesses, 4 in main |
| walks | 456 in the forks, 2 in main | 458 in main | 453 in the subprocesses, 5 in main |
| parses of the build | 4,728 in the forks, 5 in main (4,729 in all after) | 4,227 in main | 4,458 in the subprocesses, 13 in main |

Nothing in it was repeated within a process: each file is parsed once per build process, each context walked once (the
455 walk-cache hits in the main process are the second graph round's lookups, which find the first round's walks).
The figure of 25,941 parses for this build that phpstan-nette's `performance.md` gives was not reproduced with these
versions.

Measured on the same copy, first run, A (`8ad28dc`) and B interleaved, two runs each, findings identical in every run
of both modes (666), load 2.2–6.1 (32 cores). The benchmark passes the turbo extension's path under an ini name
PHPStan 2.4.0 does not read (`phpstan_turbo.extension_path`, not `phpstan.turboExtensionPath`), so PHPStan's spawned
workers and these subprocesses ran without the extension (A 80.4 s wall and 485 s user); the copy passes both names:

| pcntl | | A | B |
|---|---|---|---|
| disabled | wall | 48.1 / 47.2 s | 40.3 / 40.0 s |
| | user | 226.0 / 227.4 s | 239.6 / 239.9 s |
| | peak | 3,171 / 3,171 MB | 948 / 988 MB |
| forked | wall | 35.1 / 38.6 s | 39.2 / 34.9 s (35.2 / 36.0 s in a B, A, B, A run, A 35.8 / 36.1 s) |
| | user | 208.1 / 209.3 s | 210.2 / 206.9 s |

The build's own wall time without forks fell from 5.7 s (facts) and 8.8 s (walks) to 3.2 s (facts, the class hierarchy
included, which the main process builds anyway) and 4.3 s; the user CPU grows by the 12 boots and the subprocesses'
warming. Other thresholds, one run each (facts / walks per worker: wall, user): 512 / 16 40.2 s, 249.1 s; 512 / 32
40.4 s, 241.5 s; 1024 / 32 41.2 s, 237.0 s; 512 / 64 43.3 s, 234.3 s. The peak falls because the main process no
longer holds every file's syntax tree (the facts' parses, kept for the walks until the build ends). On a synthetic
tree (`SyntheticTree`, 100 pages and 20 parts, 128 files, so only the walks spawn), `vendor/bin/phpstan`, pcntl
disabled: 10.7 / 10.6 s wall and 11.9 / 11.8 s user before, 6.2 / 6.2 s and 10.4 / 10.4 s after; forked 3.0 / 3.0 s
before and after.

Re-measured on 2026-12-13 on the same copy, first and cold run, A (phpstan-spaghetti `8ad28dc`, phpstan-nette
`b3923b94`, phpstan-trace `c4d3373`), B0 (`cbe4031`, `5ea92daa`, `14e7933`) and B1 (B0 with the subprocesses booting
the main process's container, also for paths on the command line) interleaved, two runs each, findings identical in
every run (666), load 3.3–11.1 (32 cores; most of it the previous run's processes):

| pcntl | run | | A | B0 | B1 |
|---|---|---|---|---|---|
| disabled | first | wall | 56.8 / 56.9 s | 44.0 / 41.8 s | 39.9 / 40.0 s |
| | | user | 219.1 / 218.1 s | 252.5 / 249.7 s | 235.4 / 236.5 s |
| | | peak | 3,390 / 3,389 MB | 938 / 942 MB | 935 / 943 MB |
| | cold | wall | 22.0 / 23.0 s | 22.9 / 22.6 s | 22.4 / 22.1 s |
| | | user | 146.9 / 153.5 s | 150.0 / 151.5 s | 145.3 / 144.3 s |
| | | peak | 726 / 729 MB | 732 / 729 MB | 724 / 719 MB |
| forked | first | wall | 39.2 / 37.1 s | 36.4 / 36.2 s | 37.3 / 35.6 s |
| | | user | 227.6 / 223.3 s | 212.8 / 215.9 s | 218.6 / 212.2 s |
| | cold | wall | 18.9 / 18.7 s | 18.2 / 18.0 s | 18.3 / 18.2 s |
| | | user | 126.7 / 125.9 s | 121.7 / 120.5 s | 122.6 / 122.1 s |

This A includes phpstan-nette's serial Latte build, so its first run is slower than the A above. B1's first run spends
13–17 s of user CPU less than B0's, the container each of B0's 28 subprocesses compiled (0.43 s of CPU each). The
thresholds checked, B1 (512 facts, 32 pages) and C (256, 16, with phpstan-nette's 64 walked units instead of 32)
interleaved, pcntl disabled, first run, two runs each, load 4.7–6.6: 39.9 / 40.2 s wall and 234.6 / 236.2 s user for
B1, 40.0 / 42.6 s and 243.8 / 259.5 s for C.

## Forked workers and OPcache on PHP 7.4

Forked summary workers crashed on PHP 7.4 (found 2026-11-25, resolved 2026-11-26: a worker switches OPcache off, see
[Overview](#overview), "Workers"; the redo of a failed worker's files stays as the safety net). The evidence:

- The cause is PHP 7.4's OPcache, enabled by PHPStan itself: PHPStan 2.3.6 and 2.3.7 restart the main process with
  `opcache.enable_cli=1` and its own buffers (`Process\Restart\OpcacheSettings`, unless `PHPSTAN_RESTART` is set),
  so the earlier ruling "opcache is off on CLI" read the php.ini, not the analysing process. Workers forked from it
  share its OPcache memory (a `MAP_SHARED` mapping, `/dev/zero (deleted)` in the cores) and fill it at once.
- Two forms, the same corruption: SIGSEGV in `_emalloc` → `zend_mm_alloc_small` popping a bin whose free-list head
  is a pointer shifted by one byte (`heap->free_slot[15] = 0x1400007fb9d464d8`, the block was `0x7fb9d464d800`);
  the PHP stack of every SIGSEGV core was PHPStan's `LazySourceLocator::lazyInitialize()` →
  `DirectoryWalker::readDirectory()` → `implode()`, i.e. the first `hasClass()` of a worker (for
  `OriPhpstan\Spaghetti\Typing\Seed`, from `SeedEffects::specify()`) building the Composer source locators and
  compiling the classes the main process never loaded; and `Anonymous class wasn't preloaded` at
  BetterReflection's `FindReflectionsInTree.php:41` (the anonymous class's key is missing from the class table).
  Only the second and later workers ever failed (86 failures with 3 workers, none in worker 1): the first compiles
  a class first, the later ones race it.
- Bisect (stress: 4 analyses at once × 3 workers, load 5–20; a failure is a lost worker): the host's php.ini
  19 of 324, 9 of 176; `php -n` with the six extensions PHPStan needs 0 of 388; those plus `opcache.so` 7 of 196;
  every extension but `opcache.so` 0 of 264; the host's php.ini with `PHPSTAN_RESTART=manual` (no restart, OPcache
  stays off) 0 of 268; the same with the restart's OPcache entries passed by hand 21 of 244.
- It is PHP's bug, reproduced without PHPStan: a 40-line script forking 4 children that each autoload the same
  3000 generated classes, every one with an anonymous class, lost a child in 59 % of the runs on PHP 7.4.33 with
  `opcache.enable_cli=1` (the same SIGSEGV in `_emalloc`, under `zend_compile_class_decl()` of the anonymous class),
  0 of 30 without OPcache, 0 of 30 with one child, 0 of 40 on PHP 8.4 and 8.5. It needs all of: siblings filling the
  shared memory at once, anonymous classes (0 of 60 without), the shared interned strings
  (`opcache.interned_strings_buffer=0`: 0 of 40), and siblings with the same compiler state: a child that first
  declares as many throwaway anonymous classes as its number, so the siblings' `CG(rtd_key_counter)` differ,
  never failed (0 of 60). PHP 7.4 names an anonymous class `class@anonymous\0<file>:<line>$<counter>` and interns
  the name into the shared memory; siblings forked from one parent produce byte-identical names for the same class,
  which one process can never do. `ini_set('opcache.enable', '0')` in each child: 0 of 80 (41 of 80 without).
- After the fix (the real analyses, as above): 0 of 172 and 0 of 96 (2 at once × 6 workers) with `vendor-php74`,
  0 of 164 with `vendor-php74-lowest` (6 of 176 just before without the fix). Ruled out on the way, besides
  the earlier list (a shared file descriptor, PCRE's JIT, the cycle collector, the facts phase, signal handlers,
  destructors): the other extensions of the host (mysqlnd, FFI, intl, …: 0 without `opcache.so`), PHPStan's turbo
  extension (built for PHP 8.2+ only, not loaded on 7.4). PHPStan's forked analysis workers switch OPcache off the
  same way (`Parallel\ForkedProcess`, for a map_ptr race it found on PHP 8). A one-process build
  (`orisai.spaghetti.workers: 1`) or spawned workers are not needed for it.
- Captured backtraces and the reproduction script: not kept in the repository. Symbols for gdb without root: `apt-get download php7.4-cli-dbgsym php7.4-opcache-dbgsym` (Sury),
  `dpkg-deb -x` each, `set debug-file-directory <dir>/usr/lib/debug` (debuginfod.debian.net does not serve Sury
  builds).
