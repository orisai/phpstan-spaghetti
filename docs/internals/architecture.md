Maintainer documentation; the user-facing guide is ../../README.md.

# Architecture

How the types of an include site reach PHPStan's analysis of the included file, and back. The design rules it follows
are in [design.md](design.md); what is not built yet is in [follow-ups.md](follow-ups.md). Every `spl_object_id()` of
the extension is classified in [object-identity.md](object-identity.md), under the core's
[object identity guide](https://github.com/orisai/phpstan-trace/blob/v1.x/docs/internals/object-identity.md).

## Overview

1. **Include graph** (`Includes\IncludeGraphBuilder`, `IncludeGraph`). For every file of the universe (`%paths%` and
   `%analysedPaths%` through PHPStan's analyse file finder, `Summary\FileUniverse`) the per-file facts
   (`Includes\SourceFacts`, below) give its include sites with their path expressions, and each site is resolved by
   `Includes\IncludePathResolver`:
   - literal strings, `__DIR__`, `__FILE__`, `dirname()`;
   - constants of the `ConstantTable`: every `define()` and `const` outside functions and classes and every class
     constant in the universe, as `lowercased\class::NAME`, `self::`/`static::` of the class they stand in, an inherited
     one (`class::parent::NAME` of `parent::`) as that of the trait, interface or parent class declaring it
     (`Includes\ConstantDefinitions`), folded in the defining file, in rounds for constants built from constants; only
     those an include path names, directly or through other constants, since the table is part of every walk's key.
     Those of a followed file outside the analysed paths count where no analysed file defines the constant; as they may
     name more such files, the table and the graph are built again until no file is new (`SummaryBuilder::graph()`);
   - then the scope's constant strings, at most 32 (`IncludePathResolver::MaxCandidates`, which also bounds a
     concatenation's product and a union of branches); above it, or with a member that is not a constant string
     (`'a.php'|null`), the site is unresolved;
   - the branches of a ternary, a short ternary and a `match` (its `throw` arms left out) when the scope does not type
     the whole as constant strings (`__DIR__ . '/a.php'` is not one: path constants are not constant strings for
     PHPStan) or without a scope, as the union of what each branch folds to; a short ternary's condition only through
     its truthy strings; with a scope only the branch a condition of a known truth value takes. The per-file facts
     encode the branches, so such a site is an edge of the first graph round;
   - a relative path in PHP's order: `./`, `../` from the working directory; any other one from the include path, the
     including file's directory, the working directory (`Behaviour\IncludeBehaviourTest`).

   A file with an include site is include-only, any other one is an entry point. A site the graph cannot resolve
   without a scope may still be resolved by the walks (a variable holding a few literal strings, a constant defined at
   runtime): the targets each walk resolves it to are collected, and when the walks end with new ones the graph is
   built again with them as the site's targets and the walks run again, mostly from the walk cache (at most four graph
   rounds, `graphRounds` in the statistics). Such an edge orders the files, makes its targets include-only and gives
   them entries as a literal one does (`Typing\ScopeEdgeTypeInferenceTest`). A variable a branch, a `switch`, `?:` or
   `??` gave a few literal strings is such a site: one round more than the literal branches, which the first round
   knows (`Typing\ConditionalTypeInferenceTest` counts both). A path of which only some strings name a file reports the
   others (`IncludedFileNotFoundRule`, `includedFilePossiblyNotFound`); `include` then also gives `false` and its
   effects are possibly applied (an empty exit is one of the targets), `require` ends the script on that path.
   `getOrder()` sorts includers before the files they include. Files on a cycle of plain includes (a strongly
   connected component of the plain edges) are left out and reported (`IncludeCycleRule`); a back edge through
   `_once` met by a depth-first walk from the ordered files is a no-op site (`getNoOpSites()`): its value is `true`, it
   has no effects and gives the target no entry. The store keeps both for the analysis, under the `graph` value
   dependency.
2. **Summaries, up front** (`Summary\SummaryBuilder`, `SummaryStore`). A file is walked by PHPStan's own
   `NodeScopeResolver::processNodes()` with a fresh scope, *with this extension active*, once per **context**: the
   variables an include site passes it, restricted to what the file may read (below), described as strings
   (`Summary\TypeDescriptions`) and keyed by their digest. A file is parsed with the rich parser
   (`Includes\SourceFiles`) at most once per process of a build. The tree is the
   one everybody reading the file meanwhile gets (the core's living trees), so phpstan-nette's questions about a
   walked file parse nothing. A walk records the scope at every top-level `return` and at the end of the
   file and gives the context's result:
   - its exit: the variables it writes (assigned or unset syntactically at the top level, or whose type or certainty
     differs between what the file sees after its header and entry markers and its end), with their type at the end
     and whether they are certain there, `null` for one it unsets, a "may be unset" flag for one defined on entry and
     possibly undefined at the end (or unset syntactically); written superglobals with their type at the end; `null`
     when no path reaches the end or a `return`. Only a variable the file may write or that was defined on entry is
     in it: PHPStan's scope at the end also holds what the file only tests (`isset($flag) && $flag`, `empty()`, `??`),
     which PHP leaves undefined. "May write" is the write set ([Variable reads and writes](#variable-reads-and-writes))
     closed over the top-level includes (pinned per construct by `Unit\Seam\Effects\WrittenVariablesSelectionTest`,
     what PHP does by `Behaviour\IncludeBehaviourTest::testAFileOnlyTestingAVariableCreatesNothing`, the exits by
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
   (`Summary\ScopeVariables`: the variables, `_once` flags and `$this` the target may use, derived once per scope), and the store hands it to the builder,
   which returns the included file's result for that context: from its memo, from the walk cache, or by walking the
   included file then and there, a `processNodes()` started inside the running one (PHPStan suspends the running walk's
   gatherers for it; `ApiFreshnessTest::testProcessNodesIsReentrant`). The leave markers after the statement take the
   same context (`IncludeContexts` keeps it per site, so the effects of `leave` do not change the context `leaveMaybe`
   and `leaveFlags` see) and apply its exit; the walk continues. So within a page, a later include gets the exit of an
   earlier one for the page's own variables, and each page is walked once.

   **The schedule.** (1) Every entry point (a file with include sites and no include site of its own) is walked once
   with no variables; every context it reaches is walked on the way, depth first. Include-only files no walk reached
   (their sites are dead code) follow, in include order, as entry points. These are the **real** contexts, what PHP
   can run. Of a page only what its includes get is needed, so its walk leaves out the statements after the last one
   holding an include and the functions and classes before it that hold none (`Summary\PageStatements`,
   `SummaryBuilder::pageSites()`): PHPStan infers them once, in its own analysis. An include counts where it may be of a
   file with a summary; a class using a trait stays, the trait's methods may include. Whole are walked the files an
   include may run, as their end is what the includer gets, and the pages with a header, whose variables' reads and
   writes are judged. (2) An include-only file's **entry**, what PHPStan analyses it with, is the union of its real contexts
   (sorted by digest; a variable some context lacks is possibly undefined), as
   [design.md](design.md#typing-included-files) requires; the types of a variable are united at once
   ([Unions of an entry](#unions-of-an-entry)). (3) Each include-only file is walked with that entry, unless it is one of its contexts already (common: a
   part with one includer); its includes reach further contexts, the ones PHPStan's analysis of the file will ask for,
   which do not count as real. (4) A summary (`FileSummary`) holds the entry, whether the file is include-only and
   reached, the header, the read set, every context's result, and as a fallback the result of the entry's own
   context. Nothing iterates: a context is a function of its entry and of the contexts it reaches, an acyclic recursion
   (plain cycles are excluded, `_once` back edges are no-ops, and the plain back edge of a cycle with a `_once` edge is
   not followed, `getUnfollowedSites()`: value `mixed`, no effects). A file the walk is already in (a cycle only a path
   the scope resolves closes, before the graph round that knows it) gives no context. Nothing can fail to settle.

   **Context-sensitive.** Each site gets the exit of the variables it passed, exactly what PHP does: a part writing
   `$copy = $value;` gives `'a'` to the page passing `'a'` and `2` to the page passing `2`, where a union exit would
   give both `'a'|2` (`Typing\ContextTypeInferenceTest`). The per-site exit is never wider than the union one.

   **PHPStan's analysis** derives the context at each include from its own scope the same way and looks the result up
   in the target's summary (`exit:<file>@<context>` value dependency). The scope of the analysis is the scope of the
   build's walk (the same inference with the same summaries), so the lookup finds it; on a miss it falls back to the
   result of the target's entry (counted by `IncludeContexts::getMisses()`, zero on every unit fixture:
   `ContextTypeInferenceTest::testTheAnalysisFindsTheContextOfEveryIncludeSite`).

   **What flows.** A site forwards only the variables its target may read (the read set: every name the target's top
   level mentions, its `@var` tags included, but those it assigns on every path before any read of them and before its
   end and each `return` ([below](#assigned-before-any-read)), and transitively what the files it includes at the top
   level may read, but the names the file assigned on every path before that include;
   all of them when the target reads by name: `extract()`, `compact()` of anything but literal names,
   `get_defined_vars()`, `eval`, `$$name`, `$GLOBALS`, `parse_str()` or `mb_parse_str()` without a result and
   `assert()` of a string below PHP 8.0, `call_user_func()` or `call_user_func_array()` of a literal name of one of
   these where PHP runs it in the caller's scope, or an include whose path is not resolved). A call of a dynamic name
   (`$callback()`) reads only the variable holding it: PHP refuses to call a function reading the caller's scope
   dynamically, except through `call_user_func()` of a literal name where PHP compiles it as a direct call
   (`Behaviour\DynamicCallBehaviourTest`, PHP 7.4 and 8.4). An exit keeps only what an includer needs afterwards (the
   demand set: what the includer mentions, what the other files it includes may read, what the includer's own
   includers need from it; all of it for a site in a function). The read set is what keeps the number of contexts
   down: a shared file gets a new context only when a site passes another type for a name it mentions. The same holds
   for what is no variable of the target: a site passes the `_once` flags only of the files the target or what it
   includes may include, and `$this` only to a target that may use it (`SummaryBuilder::reachesThis()`). `compact()` of
   literal names (strings, arrays of them) mentions those names; of anything else it reads by name.

   **What the file reads.** The value-read set is narrower: the mentioned names except where the variable is only a
   target (an assignment, a destructuring, `foreach`, `catch`, `unset()`, `static`, `global` at the top level), an
   arrow function's own parameters and the names of PHPDoc tags, plus what a function, method or closure declared in
   the file reads of the top level (`global $x`, `$GLOBALS['x']`; `$GLOBALS` by another key may read any), and without
   a read that only sees the file's own writes ([below](#assigned-before-any-read)). The reads by name are kept beside
   it with their positions (`ReadVariables::$dynamicReads`, `$dynamicGlobals`) and the expressions giving their names
   (`$nameExpressions`), which the walks type (`Typing\ReadNames`, `names` of a walk's result; the scope's type holds
   where the variable is `$settled` or no write by name may have changed it, `OnceFlags::mayBeDefinedByName()`). The
   names are no value of their own: they decide the read flags of the `header:` value. `SummaryBuilder::headerRead()`
   follows the include edges per header variable and gives it its read flag (`Header` of `FileSummary`: description, the
   tag's line, read) or the first place that may read it (`$opaqueReads`), which `HeaderVariableUnusedRule` reports. Both
   sets are pinned per construct by `Seam\Effects\ReadVariablesSelectionTest`, the forwarding by
   `Typing\ReadSetTypeInferenceTest`.

   **Workers.** `Seam\BuildWorkers` forks (`pcntl_fork`, through the tracing core's `Support\ForkedRunner`) as
   many processes as PHPStan's parallel analysis may use for the facts of the changed files, step (1) and again for
   step (3); each takes the next file from a lock-protected queue, the largest first (a page
   counts with the files it includes that no larger page does, as the first page to reach them walks them). The number is
   `parallel.maximumNumberOfProcesses`, `auto` by default, resolved as PHPStan's scheduler does
   ([The number of workers and cache keys](#the-number-of-workers-and-cache-keys)). Each file is a job of
   `Seam\BuildJob` (the facts of a file, or the builder's job of a page or of an included file). Where PHP cannot fork,
   spawned subprocesses run them ([below](#spawned-workers-where-php-cannot-fork)).
   - The main process walks nothing while the workers run, it waits for them: walking, it would store into OPcache's
     shared memory while the workers read it, a combination not measured.
   - A worker first switches OPcache off for itself (`ini_set('opcache.enable', '0')`, the one OPcache switch that
     works at run time, as PHPStan's own forked workers do): PHPStan's restart enables OPcache on CLI, and on PHP 7.4
     processes forked from one parent that populate its shared memory at once corrupt their heaps
     ([below](#forked-workers-and-opcache-on-php-74)); what the main process cached before the fork stays in use, what
     a worker compiles stays its own. Pinned by the core's `ForkedRunnerTest::testWorkersLeaveTheSharedOpcacheAlone`.
   - Before forking, the main process runs each file's job as a lookup only (`SummaryBuilder::runJobs()`): a job the
     walk cache answers whole (the file's walk and every context it consumed are cached and still valid) is done
     there, and a job that would have to walk stops (`WalkNotCached`) and goes to the workers, no more of them than
     such jobs; the lookup is the one a worker would do, so the result is the same, and the contexts it found stay in
     the memo the workers inherit. A job that stopped returns none of the contexts it found, so a context met in the
     memo brings along every context it reached (each memo entry keeps the contexts it consumed, recursively);
     otherwise the files it reached would be left unreached and walked as entry points with nothing, and their
     includers' variables would become undefined after an edit of a file included after a cached chain, or after a
     build killed midway (`Integration\StoreReuseTest`). Pinned by
     `Integration\ParallelBuildTest::testARebuildForksOnlyForTheWalksTheCacheDoesNotHold` (an edited page is walked in
     the main process, without a fork).
   - Scopes cannot leave a process, so a worker walks the contexts its pages reach itself, and shares them through the
     walk cache: a context the cache holds is read without a lock, one it does not is locked by its key (`flock`),
     looked up again and walked, so a context reached by several workers is walked once, and a worker waiting for
     another's lock then reads its result. Locks are taken
     along include edges only (an includer's context before its target's), an acyclic order, so no two workers wait
     for each other. A walk asks phpstan-nette, whose values several processes compute once (the core's
     `Support\ComputedOnce`), so it waits for none of them while it holds a key (`Seam\LockedWalks`). Each worker returns
     every context it reached (walked, or found in the cache and checked), once however many of its jobs reached it; the
     main process merges them, and since a context's result does not depend on who computed it, the persisted
     summaries are byte-identical for any number of workers (`Integration\ParallelBuildTest`, which compares the
     contexts too). Persistent workers are not needed: within a process a page walk computes what it needs, and the
     cache carries the rest between processes.
   - **A failed worker** (one that throws, is killed by a signal, exits, or leaves a missing or truncated result) does
     not fail the build: every file no worker returned a result for is walked again in the main process, serially,
     after all workers are reaped, and the summaries are those of a one-process build (the walks the dead worker
     finished are found in the walk cache). Only a failure the main process repeats surfaces, with its own exception.
     The failure is written once per run (per runner) to stderr, a line naming each failed worker and how it ended
     (`orisai/phpstan-spaghetti: a forked worker failed (…)`), the way PHPStan writes its own notes there (an
     extension has no other non-failing channel at that point, and the output format on stdout stays intact);
     `BuildWorkers::getWorkerFailures()` and `getRedone()` count them. A worker's result file and its temporary are
     deleted whatever the worker left, the temporary walk files of a worker that died writing one are deleted by the
     next `WalkCache::finish()`, a lock a dead worker held is released by the kernel, and every child is reaped
     (`pcntl_waitpid` again on `EINTR`). A worker that takes longer over one job than PHPStan's
     `parallel.processTimeout` ends the build with an error, its jobs not run again (the core's `Support\ProcessTimeout`,
     autowired into both runners); a build in the main process alone has no timeout. Pinned by the core's `ForkedRunnerTest`
     (SIGSEGV, SIGKILL, a non-zero exit, an exception, a truncated result, every worker dying, a failure repeated by
     the main process) and `Integration\ParallelBuildTest::testTheMainProcessRedoesTheWalksOfAFailedWorker` (the whole
     build with a fault injected through `BuildWorkers::injectWorkerFault()`, compared with a one-process build).
   - `maximumNumberOfProcesses: 1` walks in the main process; a PHP without `pcntl_fork`, `pcntl_waitpid` and `posix_kill` spawns its
     workers instead, or walks in the main process where that is not worth it.

   **Per-file facts** (`Includes\SourceFacts`). What the rich parse of a file gives the build besides the walk: the
   constants it defines and the include sites with their path expressions (as plain arrays, `Includes\PathExpressions`,
   folded again each build, since a target depends on the constant table of the whole universe and on which files
   exist), whether it has an executable statement, the names it may read and write (`Seam\Effects\FileVariables`,
   [Variable reads and writes](#variable-reads-and-writes)) and the names of functions, classes and constants it
   mentions (for the salt). They are kept in `%tmpDir%/orisai-spaghetti/facts-<parse salt>.ser` under each file's
   content hash ([Caches and what invalidates them](#caches-and-what-invalidates-them)). A build extracts the facts of
   the changed files only, several at once in forked processes like the walks (largest first), so a warm build parses
   nothing and an edit parses the edited file and the files it walks, each in the process walking it.
   `Integration\FactsCacheTest` compares the persisted summaries built from parsed and from cached facts (and after an
   edit with a cold build) on all fixtures and a generated tree.

   **Cache.** `%tmpDir%/orisai-spaghetti/summaries-<salt>.ser` holds the summaries; a run whose salt, universe digest
   and recorded dependencies match builds nothing. Otherwise every context is looked up in `walks/<walk salt>/`
   (`Summary\WalkCache`: a file per walked file and key, written whole by rename, up to four variants per key); a
   variant is reused when every context it consumed gives the same result now, checked recursively (the same lookup),
   and nothing it reflected changed, so an edit walks the edited file's contexts, the contexts whose consumed results
   changed and those that reflected a changed declaration, and undoing an edit finds the earlier walks. What each key
   holds and what changes it is in [Caches and what invalidates them](#caches-and-what-invalidates-them).
   - After a build the main process deletes the locks, the walks of files that no longer exist and all but the 64
     newest walks of a file no build used lately. Of the summaries and of the facts it keeps the current file and the
     three last written others (another configuration or version of this package switched back to finds its own), and
     deletes the temporaries of processes killed writing one.
   - The walks alike, per generation: a walk key holds the walk salt, so a walk of another salt can never be reused,
     and the walks of each salt are a directory of their own; a build keeps its own, the three generations built
     last before it and those built within the last hour, eight generations at most, and deletes every other
     generation whole, so a change of this package's code or of a type-affecting configuration does not add a full set
     for good, and a build running beside builds of other configurations on one `tmpDir` (an editor and a command
     line, the test classes of other configurations) does not lose its generation mid-build. A generation is about
     18 KB per walked file (3.8 MB for the benchmark's 207 walked scripts), so eight bound the cache at about 150 MB
     for a project of 1,000 walked scripts. Every kept summaries file's walks are among them:
     a salt built after the oldest kept summaries file was written wrote one of the kept files.
   - No file of the walk cache is shared between builds: a walked file's directory names its file (`<sha1>/file`), and
     a generation holds the time its last build started (`<generation>/built`, rewritten by rename when a build
     starts); each such directory is created whole, as a temporary directory holding the file renamed into place, so
     no build ever sees one without it. The directories are the index, and pruning is a set of idempotent deletions
     that builds sharing the directory may run at once, with no lock. A temporary (a name with a `.`: a walk, a name
     file or a directory being written) is another process's write in progress until it is an hour old, deleted after
     (a process killed writing it); a lock file is deleted whatever its age (a build waiting on a deleted lock's inode
     may walk a key another one walks too, and the rename keeps one whole result). Five configurations built at once
     may still delete each other's generation in the middle of a build: that build's walks are then not cached, its
     summaries are unchanged.
   - Every store file is written to a temporary and renamed, a temporary that could not be written whole is deleted,
     and a file that does not unserialize (a truncated one) reads as empty (`Integration\StoreReuseTest`).

   **Why the lock-free cleanup is safe.** No build can read a walk that is not a whole result of its own key, and no
   race costs more than a key walked again. What a build reads is only a walk file
   (`<generation>/<sha1 of file>/<key>.ser`); its key holds every input of the walk and the generation the walk salt,
   so whatever is at that path, if it is whole, is right for every build that asks. Every write is a temporary written
   whole and renamed onto its name (a walk, a `file` or `built` name file), and every directory that must carry its
   name file (a walked file's, a generation) is created as a temporary directory holding the file and renamed into
   place: `rename()` within one directory (the temporary is a sibling) is atomic on a local POSIX file system,
   replacing a file or, for a directory, failing when the target exists and is not empty. So a reader sees the old
   whole file, the new whole file or none, never a part, and a reader that opened a file keeps reading it whole when
   another process replaces or unlinks the name (the inode stays until it closes). What two concurrent builds can do
   to each other, each case ending in a miss:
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

   `WalkCacheTest::testParallelBuildsInOneDirectoryLoseNoWalkAndKeepNoStaleOne` forks six builds of two generations,
   started together behind a barrier, each locking, putting and cleaning up, then again after their files were
   deleted, and asserts that every walked file's directory of every build is there and no deleted file's is left; it
   passes 300 of 300 repetitions on PHP 7.4 and on 8.4. It covers the concurrent creation of directories and name
   files, the concurrent cleanups and the deleted files, not a generation deleted mid-build (it keeps two generations)
   nor a stopped process. Outside the assumption (a network file system whose `rename()` or `flock()` is not atomic
   or not honoured across clients, NFS without lock support among them) the results still hold (a torn read does not
   unserialize), but the locks may not exclude, so keys are walked more than once; `tmpDir` is expected on a local
   disk, as PHPStan's own result cache is.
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
   first statement. A class of its own is unprintable: PHPStan prints an immediately called closure for its
   expression key (`ScopeOps::nodeKey()`), and a marker in its body crashes the run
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
   API is needed; the markers contain no expression for rules to see. An unset variable is removed: the specified
   types give it `never` and then a sure-not type of `new IssetExpr($variable)`, which
   `MutatingScope::applySpecifiedTypes()` answers with `unsetExpression()` (how PHPStan's own conditional `isset()`
   holders remove a variable). Should that stop working, the variable stays `never` and a read is an error (pinned by
   `UnsetTypeInferenceTest` and `CliAnalysisTest`, which fail with `*NEVER*`). A possibly unset one is assigned in
   `leave` and removed in `leaveMaybe`. `IncludeTypeExtension` (an expression type resolver) types the include
   expression with the include type; `never` ends the statement, because PHPStan ends a statement whose expression is
   an explicit `never`; an include of a file that does not exist is `false`, or `never` for `require`. An include
   assigned to a variable (`$x = include …;`) gets the leave markers too, and the assigned variable keeps the
   include's value. `SyntheticNodeIgnoreExtension` drops any error reported on a marker.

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
   target sets it, otherwise its type before the site joined with `true`, so after `include_once $c ? 'a.php' :
   'b.php';` a later `include_once 'a.php'` maybe runs.
4. **Result cache.** The extensions declare value dependencies (`Summary\SummaryValueExtension`): an included file
   depends on `entry:<file>` (its entry), an includer on `exit:<target>@<context>` (the result of the context each
   include site passes) and, through the include-site rule, on `header:<target>` (the header with its read flags; a
   file with a header also depends on its own, for `HeaderVariableUnusedRule`, whose `$removableTags` are part of its
   `entry:<file>`: no includer needs them). The values are digests of the
   summaries, so editing an includer re-analyses the files it includes, and editing an included file (its header
   included, `Integration\HeaderInvalidationTest`) re-analyses its includers; the first read of a header variable, in
   the file or in a file it includes, re-analyses the file. `SummaryResultCacheMeta` (the deprecated meta extension,
   the only hook run once in the main process before the files go to the workers) builds the summaries and writes
   them to `%tmpDir%/orisai-spaghetti/` (above); a worker reads them from there (a forked worker inherits them,
   [Stores in a worker](#stores-in-a-worker)).
5. **Rules.** `IncludeNotDiscoverableRule` reports an include the resolver cannot resolve;
   `IncludedFileNotFoundRule` one whose paths name no file; `IncludeCycleRule` a site on a cycle of plain includes;
   `IncludeHeaderRule` an include statement passing a variable the included file's header declares with a type the
   header does not accept, or not defining it (with the scope PHPStan analyses the including file with), whether the
   file reads it or not; `HeaderVariableUnusedRule` (on `FileNode`) a header tag of a variable nothing reads, nor a
   function called uses as a global (`Rule\CalledReads`), on the tag's line, with a fix made in the text (`Rule\HeaderTagRemoval`, `Rule\TextFix`); `HeaderVariableAssignTypeRule` (on PHPStan's `VariableAssignNode`, internal, the node its
   `parameterByRef.type` rule checks) an assignment at the top level of an included file giving a header variable a
   type the header does not accept, the outward half of the contract.

### Declared outputs

`@orisai-spaghetti-var-out`, [design.md](design.md#typing-included-files). The per-file facts hold the header doc
(`SeedVisitor::header()`: the first doc comment up to the first statement but `declare`, inline HTML and imports that declares a variable) and its
`@orisai-spaghetti-var-out` tags: PHPStan's PHPDoc parser (the `Lexer` and `PhpDocParser` services) gives them as
generic tags, each value is parsed again as `@var <value>` for its type and variable, and the type's text is kept with
the tag's line (`outputs`); a value that does not parse to one named `@var` is kept as invalid (`invalidOutputs`,
reported by `HeaderOutputTagRule` on the tag's line). `Summary\HeaderTypes` resolves the types in the file's name scope
(`FileTypeMapper::getResolvedPhpDoc()` of a one-tag doc, as the header's `@var` tags are resolved).

- **The exit.** A walk replaces each output's entry in the exit with the declared type, certain, before the demand
  filter, so every includer, the build's later walks and PHPStan's analysis alike, continues with it; the outputs and
  the invalid tags are part of the summary (`FileSummary::$outputs`, in `headerDigest()`, so the `header:<file>` value
  and with it the includers change with them; `Integration\HeaderInvalidationTest`). The include resolver adds the
  outputs to what a target writes.
- **What only the header names.** PHPStan does not know the package's tags, so a variable they alone name is no mention
  of the file. A header's judgement needs it all the same, and every selection of names between files counts it: an
  output is in the demand set of the file declaring it and, where the value on entry may reach a stopping point (the
  file does not name it, or a `throw` comes before its writes, `ReadVariables::$thrown`), in its read set; an optional
  input is in the read set (`SourceFacts::judged()`); an output is a write of the file. The header of a file outside the
  analysed paths that is not followed counts as its reads (`SummaryBuilder::readSets()`) and writes
  (`foreignOutputs()`). Pinned by `Integration\DeclaredVariablesTest`, where nothing but a header names the variable.
- **The stopping points** ([design.md](design.md#typing-included-files)). `HeaderOutputEndCollector` (on every
  statement, acting on the `end` marker, whose scope is the end of the file, a top-level `Return_` and a top-level
  `throw` statement) collects what is wrong with an output at each stopping point, with its position: undefined,
  possibly undefined, or a type the declaration does not accept (`RuleLevelHelper::findTypeToCheck()`, as PHPStan's
  `ParameterOutTypeCheck`), with the part beyond the declared type. `HeaderOutputAssignCollector` collects every
  top-level write of an output (line, position, assigned type, through `HeaderAssignmentCheck::outputWrite()`); an
  output's assignment is not checked by itself, `HeaderVariableAssignTypeRule` checks inputs that are not outputs.
  `HeaderOutputCaughtCollector` (on `FileNode`) collects the `throw` statements inside a top-level `try` with the catch
  classes of the enclosing tries, which `HeaderOutputEndRule` matches against the thrown type the end collector
  records (a caught one is not a stopping point).
  An undefined output is asked about once more when the walk is complete: whether a call or an include
  `FileFlow::ranBefore()` gives, or one before the file starts, may define it as a global (`Typing\DefinedGlobals`,
  [Requirements](#requirements)).
- **The rule.** `HeaderOutputEndRule`, on PHPStan's `CollectedDataNode`, attributes a wrong type to the writes that
  reach the stopping point and give it (one finding per write line and output) and reports the rest at the stopping
  point. Which writes reach is the tracing core's control flow of the file's top level
  ([Reaching writes of an output](#reaching-writes-of-an-output)). It blames the reaching writes whose assigned type
  carries the offending part (`VariableAssignNode`s, an include's exit type), and a reaching binding as a write of no
  type of its own ("bound here"). An include's finding names the files of the writes in its targets from
  `FileSummary::$lastWrites` (the last top-level writes of each name an includer declares as output, reduced by
  `SummaryBuilder::lastWrites()` from the facts' `writeLines` events). Collectors, so the decision sees the whole file
  and the result cache keeps all parts per file.
- **Placement.** `HeaderTagPlacementRule` (on `FileNode`, every file) reports an `@orisai-spaghetti-var-out` or
  `@orisai-spaghetti-var-optional` tag outside the header doc (`outputTagNotInHeader`, `optionalTagNotInHeader`) and an
  `@orisai-spaghetti-*` tag of an unknown name anywhere (`unknownTag`). A doc
  comment of `@orisai-spaghetti-var-out` tags only is moved to the header statement like one with `@var` tags
  (`Integration\OutputTagTest`: no PHPDoc error on a header, the package's `outputTagNotInHeader` on another statement,
  every profile).
- **Undeclared outputs.** `IncludeDefinedVariableRule` reports the undeclared ones of a file with outputs
  (`undeclaredIncludeOutput`), new to the includer or overwritten: the summary keeps the file's own writes closed over
  its top-level includes (`FileSummary::$writes`: the write set without call arguments, plus its unsets, plus the
  by-reference arguments PHPStan wrote back in the file's walks, the `VariableAssignNode`s of their virtual
  assignments) and the certain ones (`$certainWrites`: from the per-file facts' certain region, the top-level
  assignments, destructurings, `unset()` and `global`, and direct arguments of statement-level calls written by
  reference where the callee promises the write, before the first statement that may return, closed over the include
  statements of that region, `SummaryBuilder::writtenByFiles()`). Whether a callee promises it is the core's scope
  tier, fed by the walk with the call (`OutputFlows::promised()` on a fresh `FileFlow` per walk, so one context's
  answers are not joined with another's): an out type, a parameter-out extension claiming the parameter (a certain
  write), or PHPStan's own model of a by-reference parameter that reads the variable (`readsArgument`, `sort()`;
  `FileFlow::promises()`), only for an argument PHPStan wrote back (the core's `ArgumentScope::isWrittenBack()`, fed
  the virtual assignment, so `end()` is not), asked once the walk is done. A closure's by-reference binding is in the
  write set only, never certain, also where the closure is invoked at once.

### Optional inputs

`@orisai-spaghetti-var-optional`. `SourceFacts::tagged()` reads the `@orisai-spaghetti-var-optional` tags as it reads
`@orisai-spaghetti-var-out` (`optionals` in the per-file facts), `HeaderTypes::outputs()` resolves them, and the summary
adds them to the header map (`FileSummary::$optional`, the raw tags `$optionalTags`, both in `header:<file>`).
`SeedEffects::entryVariables()` enters them possibly defined with the declared type; `IncludeHeaderRule` checks only
their type at a site that defines them; the requirement collection skips them. `Typing\OptionalDefaults` inserts a
`Seed::Defaulted` marker after each top-level statement naming one, carrying per name the values the statement
assigns, whether it tests the input for a falsy value and whether it is a guarded assignment expression
(`isset($x) || $x = D;`). Its effect (`SeedEffects::defaulted()`), where PHPStan's scope (or that shape) says the
statement left the input certainly defined for the first time (`Seed::optional('<name>')` not yet `false`) and PHPStan
reads it as `mixed`, gives it the declared type without `null` (or without its falsy values) joined with the assigned
values' types ([design.md](design.md#typing-included-files): every common shape of a default counts).

### Requirements

[design.md](design.md#requirements-unguarded-reads). The walk of every included context collects, at each top-level
`Variable` node PHPStan's node callback gives, the unguarded reads (PHPStan's own guards:
`Scope::isInExpressionAssign()`, `isUndefinedExpressionAllowed()`) of variables the context does not certainly define
and the scope does not certainly define (`RequirementRead`), and at each top-level include site the requirements of the
target's context the context does not certainly define (`SummaryBuilder::readByIncluded()`). Once the walk is done, so
that a write further down a loop is known, `SummaryBuilder::requires()` drops those the file itself is to answer for:

- the per-file facts hold the origins of the variable at each read and, per name, at each include (`readOrigins`,
  `includeOrigins`; the name `''` stands for the names the file does not mention): the writes that may be the last there;
- `OwnDefinitions` adds what only the walk knows: the arguments PHPStan wrote back, by position, the known names a
  write by name has there (`WrittenNames`), and what each included file's context defines (`defines`). Whether a write
  may have defined any variable is the scope's flag's to say, in the certainty of the read.

The rest are the context result's `requires` (name: certain, file of the first read), part of the
`exit:<file>@<context>` value; `defines` is part of the digest an includer's cached walk checks.
`IncludeHeaderRule` reports them at each site from the site's context (`IncludeContexts::after()`), not at a site inside
an include-only, reached file at its top level which itself requires the variable (the gap is reported at that file's
includers; the names it requires are part of its `entry:<file>` value). PHPStan reports the read inside the included
file by itself; `requires()` keeps a requirement PHPStan would not report there, so `checkMaybeUndefinedVariables` and
`cliArgumentsVariablesRegistered` are inputs of the summaries and part of their salt.

`Typing\DefinedGlobals` is asked about a variable the site certainly does not define, a declared or a required one:
whether a function called before may define it as a global. `Seam\Effects\ScriptGlobals` gives what the top level of a
file ran before an include or a read (the core's control flow of the source) and `Seam\Effects\CalledGlobals` the names
the called bodies define, any where a call does not show it and the option asks for it (`Seam\Effects\UnseenCalls`);
`IncludeReach` leads to the includers (`includersOf()`) and to the files read. Only such a
finding costs it. The dependencies of the answer: the content of the files read and, for each file whose includers were
asked for, the value `includers:<file>` (whether it runs on its own, the files including it at their top level). The answers of the
walks through called bodies carry their dependencies as strings (`Seam\Effects\Dependencies`): a file, or a value such as
the subclasses of a class.

### After an unresolved include or a write by name

When the include graph has a site without a static target, or a file of it writes by name, the walks and PHPStan's
analysis carry the flag `Seed::included("\0unresolved")` (`OnceFlags`), passed into included files and back with the
contexts like a `_once` flag: `true` after a site or a write that may define anything, joined with the constant strings
of the names a write of known names defined unseen by the scope. `RequirementRead`, `IncludeHeaderRule` and
`HeaderOutputEndCollector` report a certain "undefined" finding in its weaker tier where the flag may be `true` or the
variable's name (`OnceFlags::mayBeDefinedByName()`).

- `SeedVisitor` finds the writes (`ByNameWrites`, by syntax) and puts a `named` marker after the statement they are in,
  at the start of each block its condition leads to (the body of an `if`, a loop, a `case`; for a target of `foreach`
  the body only), and before the statement when an include follows the write in the same expression. The marker carries
  the write nodes; `SeedEffects::named()` types their names in the scope there (`WrittenNames`).
- A `reset` marker sets flags to `false`: at the start of a function, method or closure that includes a file or uses
  variables by name, and after `unset($argc)` or `unset($argv)`.
- `SummaryBuilder::scopeFlags()` lists the flags in use (part of the `graph` value and of every walk's key);
  `OnceFlags::certaintyOf()` answers whether the scope has a variable, PHP's `$argc` and `$argv` included.

### Entry scripts

`orisai.spaghetti.entryScripts`. `SummaryBuilder::isIncludeOnly()` is the graph's include-only set minus the configured
files (each pattern made absolute against the working directory of the analysis, resolved by `realpath()` when it
names a file, matched against the file's path with `fnmatch()` and `FNM_PATHNAME`): such a file is walked as a page and
still followed at each include site, and its summary's `included` is false, so PHPStan analyses it with the entry
context. The graph itself (ordering, the `_once` single-site rule) is unchanged.

### Files outside the analysed paths

`Includes\OutsideFiles::notFollowed()` tells why a target of the graph's sites that is not in the universe is not
followed: nothing to follow (no PHP code, Composer's `autoload.php`, `Summary\ComposerVendorDirectories`), excluded, too
large, not parseable, or described by its header. Any other is followed: `IncludeGraphBuilder::build()` adds it to the
graph with its top-level sites (under their index in the per-file facts), and what those reach, so the walks, contexts,
summaries and the include resolver treat it as an include-only file. `SummaryBuilder` walks it without the functions and
classes it declares (`PageStatements::withoutDeclarations()`). PHPStan does not analyse it, so no rule runs in it.

In `prepare()` every such target gets a "foreign" record: why it is not followed (null for a followed one), its `@var`,
`@orisai-spaghetti-var-optional` and `@orisai-spaghetti-var-out` types where its header describes it
(`Summary\HeaderTypes`, in the file's name scope), and the first thing not known behind a followed one (`through`: an unresolved include, or a file not followed). An excluded or
too large file gets no facts, only what `Includes\ExcludedCode` tells of its bytes. `SummaryBuilder::outsideRead()` answers
from them whether a file that is not followed reads a header variable of its includer
([design.md](design.md#unused-header-variables-and-reads-by-name)). The records are kept with the summaries
(`SummaryStore::getForeign()`); the files' hashes join the summaries' dependencies (an edit of such a file rebuilds, the
walks it does not concern kept). Each includer's walk key holds the records of its targets that are not followed, and the
`header:<file>` and `exit:<file>@…` values of such a file are the record's digest, so its includers are analysed again
when it changes, not for an edit that leaves the record as it was; those values of a followed file are the ones of an
analysed file, with the record in `header:<file>`. A walk including an excluded file by a path only its scope knows
depends on that file being there, not on its content (`SummaryBuilder::areFiles()`). `SummaryStore::foreignResult()` is
the result of including a file that is not followed: the declared outputs (certain, the declared types, value `mixed`) or
none. Of analysed files the store holds what their headers say they clobber (`clobberedBy()`, open project only), of all
included ones which are marked `@internal` (`isInternal()`); both are part of `header:<file>`. `IncludedFileNotAnalysedRule` words the record, `IncludeHeaderRule` checks the inputs at the site, an
optional one's type only where the site defines it.

### What an include defines

`Rule\IncludeDefinedVariableRule`, the automatic check
([design.md](design.md#what-an-included-file-gives-its-includers)). At
an include, for each target the site's exit (`IncludeContexts::after()`, the context the type extension derived) is
compared with the scope before the include: a variable the exit defines that the scope neither defines nor maybe
defines is new. It is reported when the included value may reach a read of the including body (the file's top level
or the function holding the include, the bodies of the last file kept; the tracing core's reaching writes,
`Seam\Effects\IncludedValueReads::reachRead()`), or the include of a later include whose target may read it first
(`IncludeReach::readsFirstUndeclared()`: First, closed over the target's top-level includes,
[Variable reads and writes](#variable-reads-and-writes)). A bootstrap include is skipped: with `bootstrapFiles` null,
an include no other include of the body may run before, where the assignments that may reach it only name variables
the target may read (`IncludedValueReads::assignsOnly()`, `readsOf()`); with a list, exactly the listed files.

## Variable reads and writes

What "reads" and "writes" a variable means differs per use; each notion is defined at the top level of a file (a
function, method or class body is skipped unless stated). The syntactic ones are named selections over the tracing
core's `Facts\VariableEffects` (`Seam\Effects\Selection`, in `Seam\`, the only namespace naming the core,
`Architecture\SeamTest`); no code of the package walks syntax for them.

| Id | Notion | Used by | Computed by |
|---|---|---|---|
| W-syn | the write set (`names`, `unset`, `arguments`; may write = names + arguments, `null` = anything) and the outputs the header declares, closed over top-level includes (`SummaryBuilder::closeOverIncludes()`) | the exit filter, the include resolver, the closed-outputs check (without call arguments: `FileSummary::$writes`) | `Selection::writtenAsPerFileFacts()` |
| W-lines | the writes per top-level statement in order, each `[line, name, whether it replaces]`, an include `[line, null, …]` (`SourceFacts::writeLines()`) | "written by included file …" of an output finding | which variables and includes a statement writes: `writtenAsPerFileFacts()` of one statement (`FileVariables::writtenIn()`); whether it replaces: the certain region |
| W-typed | PHPStan's `VariableAssignNode`s seen by the walk (`SummaryBuilder::walk()`, `typedWrites`) and by `HeaderAssignmentCheck` | `headerVariableAssignType`, an output's writes | PHPStan |
| W-certain | the certain region, `SourceFacts::certainRegion()` (top-level statements before the first that may return), plus the callee's promise for by-reference arguments, closed over the region's includes (`SummaryBuilder::writtenByFiles()`) | the certain tier of the closed-outputs check | the region: the package; the promise: the core's scope tier (`OutputFlows::promised()`, `FileFlow::promises()`) |
| W-reach | which top-level writes of a declared output reach a stopping point | `HeaderOutputEndRule` | the core's reaching writes (`FileFlow::reaching()`, `ControlFlow::reachingWrites()` at the scope tier, [below](#reaching-writes-of-an-output)) |
| IDX | the reads an include's value may reach and the assignments that may reach an include, every function-like its own body | `Rule\IncludeDefinedVariableRule` | the core's reaching writes and flow (`IncludedValueReads`) |
| R-names | the read set: the names a file mentions but those assigned before any read and before the end (what flows into it; `null` = everything), with what only the header names ([Declared outputs](#declared-outputs)); the mentions themselves, with the declared outputs, give the demand sets | the contexts, the bootstrap include of `variableDefinedByInclude` | `Selection::readAsPerFileFacts()`, the order by the core's reaching writes |
| R-values | the value-read set, without the reads that only see the file's own writes; beside it the reads by name (`$dynamicReads`) | `headerVariableUnused`, the include resolver | `readAsPerFileFacts()`, the order as R-names |
| R-globals | the globals a file run in a function reads (`global`, `$GLOBALS`, the functions it declares); beside it those by name (`$dynamicGlobals`) | `headerVariableUnused` | `Selection::globalReads()` of the top level as of a function's body |
| R-req | the requirements, `Summary\RequirementRead`: PHPStan's node callback on `Variable`, minus PHPStan's own guards (`Scope::isInExpressionAssign()`, `isUndefinedExpressionAllowed()`), at a read the file does not define the variable for itself (`Summary\OwnDefinitions`) | `IncludeHeaderRule` | PHPStan's scope, the core's reaching writes (`ReadVariables::$readOrigins`, `$includeOrigins`) |
| First | the names whose value on entry may reach a read (R-values without a read by name and without what declared bodies read) | `IncludeReach::readsFirstUndeclared()`, `variableDefinedByInclude`; closed over the target's includes but what the target assigned on every path before each, without the inputs each file's header declares | `readAsPerFileFacts()`, the core's reaching writes |
| Assigned | the names a statement assigns, binds or updates | the header's placement (`Typing\SeedVisitor`) | `Selection::assignedAsHeaderPlacement()` |

### How the selections are computed

`Seam\Effects\FileVariables::of($nodes, $phpVersionId)` asks `VariableEffects::of()` once for the file's top level (a
`{main}` function around the statements), with the analysed PHP version (PHPStan's `PhpVersion`, which `SourceFacts`
passes; not the running PHP), and sorts the core's doc tags, calls and declarations by the top-level statement they are
in (`FilePart`); `written()`, `writtenIn($stmt)` and `read()` are the selections. The order of the names in the sets and
the first mention are taken from the effects' variables and points by their positions, an enclosing node first. The
selections read the effects and the node an effect hands (an assignment's target, a call's arguments, a `foreach`'s key
and value) to tell the constructs apart. The parse salt hashes the core's `Facts/` directory
(`FileVariables::effectsCode()`), the flow included.

Besides the variables' effects, the selections use what the core locates without an effect on a variable:

- **Doc tags**: `VariableEffects::annotations()` of the top level and of its arrow functions, a tag on every node the
  body evaluates (a call argument, a match arm, an arrow function's parameter, an array item), each by the statement
  it is in.
- **Declared bodies**: `declarations()`, every body's effects (`Declaration::effects()`, computed for `read()` only),
  the nested declarations of each, property hooks included (PHP 8.4, `Declaration::PROPERTY_HOOK`, a promoted
  property's after its constructor). An effect on `$GLOBALS` reads the global its place's first step names with a
  literal string key (`VariableEffect::getPlace()`), unless it is the direct target of `=` (`$GLOBALS['x'] = …`), and
  every global otherwise (`$GLOBALS[$k]`, `$GLOBALS[1]`, `$GLOBALS->p`, `$GLOBALS` itself); `global $x` (`EXPOSED`,
  reason `global`) reads `x`, `global $$x` any global (`Selection::globalReads()`;
  `ReadVariablesSelectionTest::testPropertyHooksReadTheTopLevelByGlobalAndGlobals`, parsed for PHP 8.4 since the PHP
  7.4 host lexer does not take the syntax). An arrow function's capture of `$GLOBALS` is not counted (it is the body's
  own effect). The arrow functions at the top level come from `declarations()` too, the parameters of the arrow
  functions around passed down.
- **Calls**: `VariableEffects::calls()` (an arrow function's from its own body). A call of a scope function's name
  the core gives no effect, a qualified look-alike (`Foo\extract()`, `Foo\compact('a')`, `Foo\parse_str('a')`), is
  located there and judged by its whole resolved name (`Selection::isWritingCall()`, `callReads()`): a user function,
  no access to the variables. `extract`, `\extract` and an unqualified call in a namespace (PHP's runtime fallback)
  stay scope functions. `assert()` and `call_user_func()`/`call_user_func_array()` of a literal scope-function name are
  located by the effects the core gives them at every version (reasons `assert` and `callUserFunc`, at the tier the
  analysed version gives, `never` included); `parse_str()`/`mb_parse_str()` of one argument and `assert()` of code
  reach the variables by name only where the core's name-less effect at the call is not NEVER
  (`Selection::reachesTheScope()`).
- **Destructuring targets**: located by the effects with reason `list`, a rootless target (`[$o->m()->p] = $x`) by its
  `STORE`.

What reaches where (`readFirst`, `forwarded`, the origins, what is assigned before an include) is asked variable by
variable (`EntryReaches`) on one copy of the flow: the core keeps the states of the variables asked about, which are
dropped with the copy, not kept as long as the file. One question goes to the original before, whose tables of the
whole body the copy shares. A variable nothing changes by name is asked about as one the body does not name. The core
gives variables the same writes reach one answer, so the origins at an include are read off each answer once. The
origins of the variables at the includes are kept once each (`$distinctOrigins`), an include holding their indexes.

Cost: every node is in exactly one body's pass (the top level's, an arrow function's, or a declared body's); the
declared bodies' passes are computed only for the value-read set's `global` and `$GLOBALS`, and kept on the nodes for
whoever asks next.

### Assigned before any read

A file's top level may overwrite a variable before reading it (`$title = 'Home'; echo $title;`); what an includer passes
under that name never reaches a read, so it is no value read and, when the value on entry reaches no end either, it does
not flow in. The order is the core's control flow of the top level (`VariableEffects::flow()`, the syntax tier), asked
per name: a name's value on entry may matter where the entry (the undefined `ReachingWrite`) or an `unset()` is among
the reaching writes (`ReachingWrites::getUndefined()`), or the answer is partial (a reference bound to it anywhere: `=&`
either side, `global`, `static`, `use (&$x)`, `foreach` by reference), or the body is open (`goto`, nothing dropped).

- **Seeing the value on entry**: every top-level effect on the name but an overwrite (an assignment, a destructuring,
  `foreach`, `catch`, `unset()`): a read, a guarded read (`isset()`, `empty()`, `??`, `??=`), an update (`.=`, `++`),
  a write through (`$x[] = …`, `$x->p = …`), a by-reference argument, a binding, `compact()` of the name, a closure's
  `use` and an arrow function's capture where they are created; `$x = $x + 1` and `$x = f($x)` read before they write.
  A function, method or closure declared in the file reads through `global` and `$GLOBALS['x']` when it is called:
  always a value read.
- **R-values** keeps a name one such effect may see the value on entry at.
- **R-names** keeps it also where the value on entry may reach the end or a `return` (the exit's type of the name is
  then the entry's joined with the file's), and where it reaches a doc tag naming it (a header's tags among them, so a
  header variable always flows).
- **Includes**: per top-level include (by its position), the names the file mentions that the entry reaches there on
  no path; the closure over the include edges adds the target's sets without them (`SummaryBuilder::closeOverIncludes()`).
  An include before the assignment adds the target's reads.
- The syntax tier takes every branch and loop as possible and every position that may throw into its catches
  (orisai/phpstan-trace `semantics.md`, "Positions that may throw", what PHPStan gives a throw point), so a dropped name
  is overwritten on every path PHPStan's walk takes too.

Pinned per construct by `ReadVariablesSelectionTest::testANameAssignedOnEveryPathBeforeItIsReadIsNotRead` and
`testTheNamesAssignedBeforeEachIncludeAreTheOnesItsTargetsCannotReadFromTheIncluder`; the contexts by
`Typing\AssignedFirstTypeInferenceTest`, the findings by `HeaderVariableUnusedRuleTest` (`Fixtures/AssignedFirst`) and
`Integration\HeaderInvalidationTest::testAnAssignmentMovedBeforeEveryReadOfAHeaderVariableGivesTheUnusedFinding`.

### Per construct

| Construct | W-syn | W-typed | W-certain | R-names | R-values | R-req | First |
|---|---|---|---|---|---|---|---|
| `$a = …` | write | write (the assigned type) | certain (statement) | mention | not a read of `$a` | not a read (assign target) | not a read; the value on entry does not pass it |
| `$a .= …`, `$a += …` (operator assignment) | write (`AssignOp`) | write | certain (statement) | mention | read | read (PHPStan reads the left side) | read |
| `$count = $count + 1` | write | write | certain (statement) | mention | read | read | read: PHP evaluates the right side before the target |
| `$a ??= …` | write (`AssignOp`) | write | certain (statement) | mention | read | guarded (not a requirement) | read |
| `$a['k'] = …`, `$o->p = …` (through an offset or property) | write of `$a`/`$o` (the root variable) | write of the variable (PHPStan assigns the new array; a property write of an object is not a `VariableAssignNode`) | never: the region keeps only variables and destructuring targets | mention | read (the root is not marked a target) | not a read for `=`: PHPStan enters an expression assign | read |
| `[$a, $b] = …`, `list(…) = …` | write of each and of the root of an offset in it: `[$r[$i]] = …` writes `$r`, reads `$i`; a closure, arrow function or anonymous class in a target is read (or its own scope) | write of each | certain (statement) | mention | not a read; `$i` of `$r[$i]` a read | not a read | not a read (`$i`: read) |
| `foreach ($x as $k => $v)`, `as &$v` | write of `$k`, `$v` (by reference too) | write | possible (may not iterate) | mention | not a read | not a read | not a read; may run no time, so the value on entry passes it |
| `catch (E $e)` | write | write | possible | mention | not a read | not a read | not a read; may not run |
| `static $a` | write | — | possible | mention | not a read | not a read | not a read |
| `global $a` | write | — | certain (statement) | mention | not a read at the top level; in a function a read of the top level's `$a` | — | not a read |
| `$a = &$b` | write of `$a` and `$b` | write of `$a` | certain for `$a` (statement) | mention both | `$a` not a read, `$b` a read | `$b` not a read | `$a` not a read, `$b` read |
| `$a++`, `--$a` | write | write | not in the region (not an assignment statement) | mention | read | read | read |
| `unset($a)` | write (`unset`) | — | certain (statement) | mention | not a read | — | not a read |
| by-reference argument `f($a)`, `$o->m($a)`, `C::m($a)`, `new C($a)`, `$closure($a)` | every argument of every call (`arguments`, by reference or not); an array literal, `f([$a][0])`, is a temporary: no write | only where PHPStan writes back a resolved by-reference parameter (out type, declared type or `mixed`) | certain only passed directly in a statement-level call before any return and the callee promises it (out type, parameter-out extension, PHPStan's own model) | mention | read (passed) | read when PHPStan's rule reads it (a by-reference parameter that creates the variable is an assign target) | read |
| closure `use (&$x)` | write | — | never certain (possible) | mention | read | not a node at the top level the walk sees as a read | read |
| closure `use ($x)` | — | — | — | mention | read | a requirement: PHPStan walks `use` in the outer scope | read |
| arrow function body | — | — | — | mention (its parameters too) | read, not its parameters | not collected (inside an anonymous function) | read, not its parameters |
| `compact('a')` | — | — | — | mention `a` | read `a`; several names in source order (`compact('b', ['a', ['c']], 'd', 'b')` reads `b`, `a`, `c`, `d`) | — | read `a` |
| `compact($x)`, `extract()`, `$$name`, `get_defined_vars()`, `eval`, `$GLOBALS[$k]`; `parse_str($s)` and `assert('code')` below PHP 8.0 | `null` (anything) for `extract`, `parse_str` of one argument, `eval`, `$GLOBALS` by a non-literal key, `$$name` only as a target or an argument (`echo $$name` writes nothing) | — | — | all | all | `$$name` not collected (no string name) | — (a read by name counts nowhere) |
| `$GLOBALS['a']` at the top level | write of `a` where assigned | — | — | all | read `a`, not where only assigned | — | — |
| `parse_str($s)`, `assert('code')` analysed for PHP 8.0 or later; `parse_str()` of no argument, `parse_str(...)` at any version | the arguments only (`ArgumentCountError`; a string is a value; a first-class callable calls nothing) | — | — | the arguments | the arguments | — | the arguments |
| `call_user_func('extract', …)`, `call_user_func_array(…)` of a literal scope-function name | as the called function where PHP compiles it as a direct call (an unqualified call outside a namespace or a fully qualified one, a name without a leading `\`); otherwise a dynamic call, which reaches the variables only below PHP 7.1 | — | — | as the called function: `compact` its names, `assert` of no code nothing, `extract` everything | as R-names | — | as R-values, but a read by name |
| `Foo\extract()`, `Foo\compact('a')` (qualified look-alike) | the arguments only (a user function) | — | — | the arguments | the arguments | — | the arguments |
| `isset($a)`, `empty($a)`, `$a ?? …` | — | — | — | mention | read | guarded | read |
| `"…$a…"`, `"{$a}"` | — | — | — | mention | read | read | read |
| `@var int $a` in a doc comment at the top level | — | — | — | mention | — | — | — |
| include of a file that writes `$a` | write when the target writes it (closed over top-level includes); `null` for an unresolved include | the target's typed writes, closed over its top-level includes | certain when the include is in the region and every target certainly writes it (fixpoint) | the target's names (closed) | the target's values (closed) | the target's requirements, passed on | the target's First, but the names the file assigned on every path before the include |

R-names and R-values leave out a name the file assigns before any read ([Assigned before any read](#assigned-before-any-read)).

Assigned (the header's placement): an assignment assigns what its target writes, `$a[$i] = 1` assigns `a`, and
`$$a = 1`, `$a::$b = 1`, `$GLOBALS[$k] = 1`, `$o->m()->p = 1` assign nothing.

Pinned per construct and per analysed PHP version by `ReadVariablesSelectionTest` (among them
`testTheScopeFunctionsOfAnAnalysedPhpVersionReadAsPhpDoes`) and `WrittenVariablesSelectionTest` (among them
`testParseStrOfOneArgumentWritesEveryVariableOnlyBelowPhp8`); what each answer shows to the user by the rule fixtures:
`HeaderReads/qualified.php`, `HeaderReads/parsed.php` (the expectation by `PHP_VERSION_ID`, PHPStan's default
`phpVersion`), `HeaderReads/called.php`, `HeaderReads/dynamic.php` (`headerVariableUnused`), `HeaderReadsByName`
(`headerVariableReadsOpaque`), `TargetWrites/reads.php`
(`[$list[$i]]`, `[$list[(fn () => $key)()]]`, `count([$rows][0])`), `HeaderOnOffset` (a first statement
`/** @var int $b */ $a[$b] = 1;` keeps its doc as the header), `FirstMention/clean.php` (`unset()` first),
`FirstMention/count.php` (`$count = $count + 1`). `list($a, [$b])` and a variable in an arrow function's parameter
default are compile errors in PHP and not pinned.

Where the notions disagree:

- Call arguments: W-syn counts every argument of every call (any may be by reference), W-typed only the by-reference
  ones PHPStan resolves and writes back, W-certain only those whose callee promises the write.
- Offset and property writes: W-syn counts `$a['k'] = …` as a write of `$a`; W-certain never does; R-values counts it
  as a read of `$a`, R-req not (PHPStan's expression assign); a property write of an object variable is a W-syn write
  but not a W-typed one.
- `static`, `global`, `unset()`: W-syn writes, no W-typed node (PHPStan does not emit `VariableAssignNode` for them).
- Closure `use (&$x)`: a W-syn write and an R-values read; no W-typed write; never certain.
- Guarded reads: R-names and R-values count `isset($a)` as a read (the value must flow); R-req does not (PHPStan's
  guards), First counts it as a read-first mention.
- `$a++`: W-syn write, but outside the certain region (which knows statement assignments, `unset()`, `global` and
  statement-level calls only).

Answers that differ from the core's effect on purpose, or where the set means something else:

- `$o->p = 1` writes `$o` (W-syn): the core's `WRITE_THROUGH` of `$o` (below PHP 8.0 an empty `$o` even becomes an
  object).
- `f($a)` with a by-value parameter may write `$a` (W-syn): at the syntax tier the callee is not resolved; the core's
  effect is the same `MAY_WRITE` (POSSIBLE). The analysis' attribution (the scope tier) knows it is no write.
- `$a = &$b` and `function () use (&$b) {}` read `$b` (R-values, First): the core binds (`BIND`, `EXPOSED`), but what is
  read through the alias later is `$b`'s value; dropping the read would report a header variable read only through an
  alias as `headerVariableUnused`. This holds until the core's identity names the reads through an alias.
- `isset($a)`, `$a ?? 1` read `$a` (R-values, First): the core's `GUARDED_READ`; the value must still reach the file
  (the set is "what must flow in"), unlike the requirements, which skip guarded reads as PHPStan does.
- `@var int $a` mentions `$a` (R-names): the includer's type flows in so that PHPStan checks the tag; it is no value
  read (R-values).

### Reaching writes of an output

The writes that reach a stopping point are the core's; the package inserts no marker for them.

- **Facts.** `SeedVisitor` attaches a `Seam\Effects\FileFlow` to the enter marker of every script: the top-level
  statements as seeded without the end marker (the end is the core's `END` stopping point; the marker stays in the
  tree because PHPStan's scope there is the scope at the end), the declared outputs, the analysed PHP version; the
  core's `VariableEffects` of a `{main}` function around them are computed on first use.
- **Feeding.** `HeaderOutputEndCollector` (on every node) registers the flow of the file being analysed where the
  header declares outputs (`Seam\Effects\OutputFlows`, per container, the last file only) and feeds the scope tier
  with each top-level node and its scope (`ScopeFeed::feed()`, the core's autowired `orisai.trace.scopeFeed` injected
  into `OutputFlows`; once per call; the tests' containers load the core's `extension.neon` beside the package's,
  `Tests\…\Extension::configs()`, as PHPStan's extension installer does in an analysis): by-value arguments write
  nothing, a promised by-reference argument is a CERTAIN write, a call that never returns ends its path, conditions
  are fed at their expression nodes. Dead ways are removed at the scope tier by the project's
  `treatPhpDocTypesAsCertain`, which the core's `ScopeFeed` takes. Where the walk of the top level ends (the end
  marker, or PHPStan's `UnreachableStatementNode` whose statements hold it when the end is not reached; PHPStan has
  no node after a file's top-level walk,
  [phpstan-upstream.md](phpstan-upstream.md#no-node-after-a-files-top-level-walk)),
  `ScopeFeed::completeFile()` completes the top level and the closures it declares.
- **Two phases.** An answer of the core is a function of what was fed when it is asked: at a stopping point the
  collector takes PHPStan's types and keeps the findings; where the walk ends it asks the reaching writes of every
  kept stopping point and returns the file's findings at once. A file without a flow (a tree copied without it) gets
  them at the stopping point, with the writes before it in the source.
- **Assumptions.** At each include's leave marker, per output, `SeedEffects::includeWrites()`: written by every target
  on every path → CERTAIN (replaces what reached); possibly, or an include the package cannot follow → POSSIBLE
  (adds); not written → NEVER (the include is no write). At an include the package types as an explicit `never` (every
  target certainly ends the script or throws, a `require` of no file), `Assumptions::withCall($include,
  CallEffect::unknown()->terminating())`, with the class when every path of its targets throws one (from the summaries'
  `ends`, `Typing\IncludeEnds`): the include ends its path there, as PHPStan's walk ends it.
- **By-reference write-backs.** Per query, a by-reference argument the scope tier answers as may-write POSSIBLE that
  PHPStan wrote back through a `readsArgument` parameter (`ArgumentScope::isWrittenBack()`, `getPassing()`: PHPStan's
  own model, `sort()`; not `end()`, `reset()`, `settype()`) is stated CERTAIN. Pinned by `Unit\Seam\WriteBackTest`.
- **Query.** At a top-level `return`, a `throw` statement or expression: `reachingWrites($stop, $name, $assumptions,
  throughs: true)` (before the node, where PHPStan's scope the types are read from is); at the end marker
  `reachingWritesAtStop()` of the flow's `END` stopping point. Each write is mapped to the position the collectors
  record (a variable's start, an include's start, the argument variable of an assumed call; 0 for the undefined entry)
  and whether it binds (`BIND`, `EXPOSED`). The rule adds a reaching binding without a typed write as a write of type
  `mixed` ("…, bound here.").
- **What stays PHPStan's**: whether a stopping point is reached (the collector runs only where PHPStan's flow arrives),
  the output's definedness and type there, the assigned types (`VariableAssignNode`, an include's exit type), the
  catch filter.
- **Appends**: `$seen = []; $seen[] = $x;` both reach; each is blamed only when its own assigned type carries the
  offending part.

What the core's reaching writes answer, by fixture:

| Construct | Answer | Fixture |
|---|---|---|
| `unset()` after a write | ends the write: only the later write reaches | `ReachingWrites/unset.php` |
| `??=` | a possible write: named | `ReachingWrites/coalesce.php` |
| `$alias = &$bound`, `static $kept`, `global $shared` | the binding is the reaching write ("…, bound here.") | `ReachingWrites/bindings.php` |
| a property write on an undefined variable | the write through reaches, not the entry | `ReachingWrites/property.php` |
| a `match` | its first arm's condition always runs | `ThrowWrites/writes.php` |
| a by-value argument (`echo strlen($passed);`) | no write | `Reach/reach.php` |
| a loop PHPStan knows runs | the loop's write only | `Overwrites/loop.php` |

**Store keys.** No store of the package keeps a scope-tier or assumption answer: the attribution is collector data in
PHPStan's result cache, invalidated by the value dependencies `includeWrites()` tracks (`headerKey` of every target:
its `writes`, `certainWrites` and `lastWrites` are in `headerDigest()`, and the graph), which are exactly what the
assumptions are computed from; the walks' certain by-reference writes are answered by a fresh flow per walk from that
walk's own feeding, so they are a function of the walk's inputs (the parse salt hashes the core's `Facts/`, the scope
feed included). Pinned by
`Integration\HeaderInvalidationTest::testEditingWhatAnIncludedFileWritesChangesTheIncludersAttribution` (an included
file's write turned from possible to certain moves the includer's finding to the include and back, in workers and in
the main process).

**Package-specific**: the include assumptions (from the summaries), the by-reference write-backs above, the
type-carrying filter and the wording (`HeaderOutputEndRule`), the include places with their through-chains
(`HeaderOutputIncludeCollector`, `FileSummary::$lastWrites`), the unresolved-include tip, the catch filter.

## Options

The services read `parameters.orisai.spaghetti` through `SpaghettiConfiguration`, which rejects an unknown option:
PHPStan's schema takes anything under `orisai`, as the packages extending PHPStan there share the key and a schema
cannot be composed of several files. Pinned by `SpaghettiConfigurationTest`.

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
| | this package's code: the path and hash of every file of `src/` and `extension.neon` (about 0.4 ms once per process; the `codeRoots` argument of `orisai.spaghetti.summarySalt`, for the tests) | every fact |
| | the tracing core's `Facts/` code (path and hash of each file, `Seam\Effects\FileVariables::effectsCode()`) | the read and write sets, selected from the core's variable effects |
| | the classes of the `phpstan.parser.richParserNodeVisitor` services (file, parents, the version of the package they belong to) | the AST the facts are read from (the sibling registers such visitors) |
| | `PhpParser\Parser` when it is loaded from outside PHPStan's phar (file, package version) | the AST |
| facts, per file | the file's content hash | its facts |
| `summaries-<salt>.ser` and every walk key, the walk salt (`SummarySalt::walks()`) | the parse salt | as above, and the walks run this package's code |
| | the running PHP's major and minor version | the reflection of internal symbols: PHP 7.4 and 8.4 can give different summaries of the same tree with the same `phpVersion` |
| | the tracing core's `Support/` code (`Seam\WalkDependencies::digestsCode()`) | the digest a walk's dependencies are compared by |
| | the universe's roots: `paths`, and `analysedPaths` where they add a file or change a declaration ([Files given on the command line](#files-given-on-the-command-line)) | which files form the graph; a run over other roots keeps its own summaries file |
| | the container's parameters, without those naming one run (`tmpDir`, the working directory, the command line's paths, …), PHPStan's and the project's `parametersNotInvalidatingCache` at any depth (`ignoreErrors`, `errorFormat`, `editorUrl`, `parallel`, …) and `SummarySalt::ReportingParameters`, the `check*`/`report*` options PHPStan reads only in rules, the stub validation and the output (`Unit\PhpstanApi\ReportingParametersTest` checks PHPStan's sources for every other reader) | the inference: `phpVersion`, `treatPhpDocTypesAsCertain`, `polluteScope*`, `earlyTerminating*Calls`, `universalObjectCratesClasses`, `dynamicConstantNames`, `featureToggles`, `exceptions`, `checkMaybeUndefinedVariables` (read by `compact()`'s return type extension), `scanDirectories`, `excludePaths`, and every extension's own parameters, which may configure its type extensions |
| | the contents of `bootstrapFiles`, `stubFiles`, `scanFiles` | declarations, stub types, constants defined at runtime |
| | every configuration file, without its `includes` (each included file is a row of its own), `parameters` and `parametersSchema` sections (dropped when nothing else is left, so a baseline adds nothing) | the services and their arguments; the level, whose configuration files register services |
| | the classes of the services under the type-affecting tags (dynamic return and throw types, type-specifying, expression type resolvers, class reflection, closure and out types, PHPDoc type nodes, stub files, statement and expression handlers): file, parents, and the version and reference of the package they belong to | what those extensions infer; a package's version stands for the code the class runs besides its file (the sibling, orisai/phpstan-nette, registers expression type resolvers, so its update rebuilds) |
| `names-<parse salt>.ser` | the files and their content hashes | the names the files mention, read for the salt without the facts |
| `walks/<walk salt>/unions.ser`, per union | the descriptions united, none naming a declaration of code | the union (`Summary\EntryUnions`) |
| `summaries-<salt>.ser`, the salt besides the walk salt | the internal functions, classes and constants the running PHP defines among the names the universe's files mention | a symbol PHPStan's stubs lack is reflected from the running PHP (`Integration\SummarySaltTest`) |
| summaries, validity | the digest of the universe's contents | facts, graph, walked files |
| | the dependencies of the walks (the union of the next row) | declarations outside the universe (scanned directories, packages) |
| `walks/<walk salt>/<file>/<key>.ser`, the key | the walk salt; the internal symbols among the names the walked files (the include graph's files) mention; the graph's digest (no-op, unfollowed and cycle sites by their order in the file, so moved lines change nothing, `_once` targets, the constant table); the file, its content, its read and demand sets and the read sets of the files it includes; the context and whether the file is included | the walk |
| walks, a variant's validity | the contexts it consumed give the same results | the exits it applied |
| | its dependencies: the files declaring what PHPStan reflected while walking it, compared by what they declare where no body of them was read and by content otherwise (the tracing core's `Support\RecordedDependencies`, its internals on declaration dependencies), and the installed packages those belong to, with their versions (PHPStan's own `NodeScopeResolver::processFileNodes()` dependencies resolved by its `DependencyResolver`, as its result cache tracks an analysed file; a package installed from a path repository is tracked by its files) | the types of a class, function or constant the file uses, also when it is declared outside the walked file |
| | the classes, functions and constants the walk or a declaration it depends on named and did not find, and the include targets that do not exist, those tried before the one found included | what appears later under the name or the path: the core's rule on [what is outside the file](https://github.com/orisai/phpstan-trace/blob/v1.x/docs/internals/declaration-dependencies.md#what-is-outside-the-file) (`Integration\AbsentDependenciesTest`) |

Left out, each because it changes no summary: the baseline and `ignoreErrors` anywhere (a configuration file holding
only parameters adds nothing), the reporting parameters above and the error format, the number of workers and of
PHPStan's processes, the temporary and working directories, the PHP extensions loaded but not named by a script
(a profiler), and the versions of installed packages that register no type-affecting service and declare nothing a walk
reflected: an unrelated package's update rebuilds nothing.

An edited comment or body of a file changes the content of the universe or of a dependency, so the summaries are built
again, but only the walks of the file itself run: `Integration\DeclarationDependenciesTest` edits a corpus step by step,
compares each warm build with a cold one and counts the walks. A value of `SummaryValueExtension` is the one an extension
declares during a walk that the walk compares itself (the summaries it consumed), so it does not make the dependencies
whole.

Limits, documented: the code an extension runs besides its class file is tracked by its package's version only, so an
uncommitted edit of a path package's helper class rebuilds nothing; an internal symbol a script reaches only through a
type (never by name) is not in a key.

### Text that is not valid UTF-8

PHPStan sends what a worker found to the main process as JSON and leaves out the bytes that are not valid UTF-8, as in
the names and strings of a Windows-1250 source. A shortened name is another one: a wrong type is not found among the
writes, a thrown class is no longer caught, an edited file is not the one its value names. So every collector returns
its data through `Seam\SentText::encode()` and `HeaderOutputEndRule` reads them through `decode()`, and the keys of
`SummaryValueExtension` are encoded the same way (the core's `Support\SentText`: base64 of a string that needs it, any
other as it is). Pinned by `Architecture\SentTextTest`, which walks every collector, key and message of the package, and
`Integration\SentTextTest`, which compares workers, the main process and a warm run. The package's own stores and
workers use `serialize()`, which keeps every byte.

PHPStan's own keys and paths are left to it: an analysed file whose path is not valid UTF-8 is "does not exist" from a
worker, and a class of such a name that appears does not re-analyse the files naming it.

### Editor mode

PHPStan's editor mode analyses a temporary copy instead of a file
([rules](https://github.com/orisai/phpstan-trace/blob/v1.x/docs/internals/editor-mode.md)):

- `SiteFile::of()` is the only way from a scope to a path: it gives the project's file, so a site, a summary and a
  marker have the same key whether the file is analysed itself or as its copy.
- `SourceFiles` reads the content (`read()`, `hashOf()`, the parse) of the copy; `identityOf()` is what a kept walk is
  found by.
- The summaries of a run with an edited copy are kept in `orisai-spaghetti/editor`, so the next run of the saved files
  finds its own.

## What sees the inserted statements

PHPStan hands the analysed AST, markers included, to more than the scope resolver. Checked on 2.3.6/2.3.7 (php-parser
5.9):

| Consumer | Hazard | State |
|---|---|---|
| Fixes (`RuleErrorTransformer::fix()`, `--fix`, `fixable` in the output, PHPStan Pro, editor mode) | A rule error with a `fixNode()`/`removeNode()` fix (core: useless casts of strict-rules, overriding attributes, backticks, `FunctionCallParametersCheck`, …) is diffed by php-parser's format-preserving printer over the *analysed* statements against the file's tokens. A node without a token range is fatal on PHP 7.4 (`getIndentationBefore(-1)`, an internal error that also leaves the result cache unsaved) and prints garbage on PHP 8 (the whole file appended again, so `--fix` corrupts it). | With an empty range a marker is a kept original node that prints as nothing, so the diff is the one PHPStan computes without this extension. Pinned by `Typing\MarkerFixTest` (fixes next to every marker kind, compared with plain PHPStan's output), `Typing\MarkerPositionsTest` (every fixture prints back byte-identical, every statement list keeps its token order) and `Integration\CliFixTest` (`--fix` on a copy, worker and main process, PHP 7.4 and 8.4). Should the printer fall back to pretty-printing a node whose statements hold markers (it does for some removals and insertions without the extension too), each marker is still a cloned original node and prints through its empty range, so at most an empty line, never code (by construction of `PrettyPrinterAbstract::p()`, not pinned: no core fix is known to take that path). |
| Template-argument inference (`StatementsHandler`, `TemplateArgumentResolver::locateStatement()`) | Binary search over the statements' start token positions; a `-1` of a marker breaks the order. | The same ranges, pinned by `MarkerPositionsTest`. |
| `deadCode.unreachable` | After an include of a file that always ends the script, the first unreachable statement is a leave marker, so PHPStan's error is dropped with it. | `Typing\UnreachableAfterMarkerRule` reports the first real statement after the markers with PHPStan's message and identifier, only where PHPStan's rule is registered (level 4+); the ignore extension keeps it (metadata). Pinned by `UnreachableAfterMarkerRuleTest`, `CliFixTest`. |
| PHPDoc name scope (`FileTypeMapper`) | The file's PHPDocs resolve names with the imports seen before its first statement that is not an import, a declare, inline HTML or an include statement. A marker before the imports (an enter marker, or the leave markers of a leading `require`) would freeze the scope without them: every `@var Foo` of a script with `use App\Foo` would become the global `Foo` (`class.notFound`, and `varTag.nativeType` against the real class), and such types would travel on to the included files. | The enter markers go after the leading imports, and imports that follow a leading include are repeated before its markers, inside an empty synthetic `declare` block (PHP-Parser's name resolution would reject a repeated import, and PHPStan's `use.nameInUse` check does not look into the block). Pinned by `Typing\ImportsTypeInferenceTest` and the trial fixture of `Integration\TrialTest`. |
| Type descriptions (`Summary\TypeDescriptions`) | Types travel between files as PHPStan's precise description, read back in the global namespace. | Class names are fully qualified there; `static`/`$this` become their class, a template type its bound, a late-resolvable type (conditional, `key-of`, `value-of`) what it resolves to, an error or implicit `never` `mixed`; a description that does not read back as the type or a wider one is generalized, then `mixed`. A description whose reading describes longer (a recursive type, which describes as its body, one level deeper on each round trip) or that does not read back is replaced by the type's printed PHPDoc node (`__recursive<…>`) when that reads back as a supertype and prints the same again, so descriptions, context keys and walk keys stay the same over include hops; the exit's comparison of a variable with its entry asks `equals()` before the descriptions. Pinned over a type zoo with a declaring and a receiving namespace by `Summary\TypeDescriptionsTest`; a recursive alias through a header `@var`, an `@orisai-spaghetti-var-out` and three includes by `Summary\RecursiveAliasTest` (skipped without `PHPStan\Type\RecursiveType`). |
| Rules on the markers | Any rule may report on a node of a marker: bleeding edge's `staticMethod.internalClass` reports every `Seed::header()` call unless covered (the header statement keeps its errors). | Every node a marker consists of carries the synthetic attribute (the header's call, name and identifier too; the statement keeps its doc comment's errors), the ignore extension drops any error on such a node whatever the rule, and the `SeedStatement`s have no inner expressions for rules to see. Pinned by `Integration\MarkerLeakTest`: all fixtures at level max with strict and deprecation rules, bleeding edge, shipmonk/dead-code-detector (collectors over whole classes) and tomasvotruba/cognitive-complexity (thresholds 0, so it walks and reports every body), workers and `--debug`, on every profile (on PHP 7.4 without the two PHP 8 fixtures, whose parse errors would leave the result incomplete and skip the collector rules); no message names a marker. |
| Printers (`ExprPrinter` keys, PHPStan's `Printer`, PHP-Parser's `Standard`, `NodeDumper`, `json_encode()`, `serialize()`, `CloningVisitor`) | PHPStan prints expressions for their keys, closures and anonymous classes with their bodies; printers dispatch on `getType()`. | Markers are a PHP-Parser class (`_ as;`), the header an empty statement and the repeated imports a `declare` block, so nothing prints marker text; the keys are a function of the marked source, the same in every walk and analysis. Pinned by `Typing\MarkerTortureTest` (every fixture file: both printers on every statement and expression, the file, the dumper, JSON, serialization, cloning) and `Integration\MarkerLeakTest` over `Fixtures/Positions` (includes at the top level, in every block, function, method, static method, generator, constructor closure, immediately called and nested closures, closures in arrays and arguments, an anonymous class, `match` (PHP 8), ternary, `&&`, `??`, an interpolated path), on which a marker class of its own crashes. |
| PHPStan's AST cache | `CachedParser` keeps parsed files in memory only; the file cache (`FileCacheStorage`) never stores the rich parse. | Nothing persisted holds a marker. |
| The tracing core's summaries | Its `Parse\SharedRichParser` reads PHPStan's rich parse, so its `Summary\SummaryBuilder` gets the markers: each becomes a `Leaf` (a statement it does not know, lowered through `expressionsOf()`, none for a marker). | Harmless: `Typing\SiblingTracingTest` builds the core's summary of every body of the combined and the positions fixtures with and without the markers, the same leaves (besides the markers, which have no assignments and create no callables), calls, closures and flags. `Integration\CombinedExtensionsTest` runs this package with orisai/phpstan-nette on presenters, controls, Latte templates and legacy scripts, in workers and `--debug`, on every profile: no internal error, no marker text, and outside the legacy scripts the same findings with and without this package. |
| `FileNode` | Copies the first statement's attributes, a marker's. | The ignore extension never drops an error on it. |
| `@phpstan-ignore`, error lines, baselines, editor URLs | Lines only; markers have the lines of the statements they follow or precede and never move a real node's line. Errors on markers are dropped before ignore matching sees them as unmatched. | Checked: same output as without the extension for ignores on an include's line and the next one. |
| `ReplacingNodeVisitor` | Finds fixed nodes by class and file positions. | Markers have none, so no fix can target one. |
| Result cache (exported nodes, dependencies) | Exported nodes are declarations; the `Seed::…` calls reference a class in `vendor/`, outside the analysed files. | Nothing to do. |
| Collectors | See the `Seed::…` static calls (a dead-code detector counts them as uses of `Seed`). | Harmless. |
| Printing in messages and expression keys (`ExprPrinter`) | Prints expressions; a marker is a statement, and only a closure containing an include carries markers in an expression (its key string changes consistently; no core message prints a closure body). | Nothing to do. |

## The spike: how site types reach PHPStan

Verified on PHPStan 2.3.6 and 2.3.7, with the turbo extension active in the CLI runs (`CliAnalysisTest`, PHP 8.4) and
without it in the in-process tests and on PHP 7.4.

| Mechanism | Result | Evidence |
|---|---|---|
| File-level `@var` (PHPStan's own) | Works for one and several variables, separate doc blocks, generics and shapes, before or after `declare`, after inline HTML, before `use`, inside a namespace, on the first statement. A declared variable is certainly defined; an undeclared one is `mixed` and "might not be defined" (`variable.undefined`). Inside a function a `@var` does not define the variable (`*ERROR*`, `variable.undefined`, `varTag.variableNotFound`). A header overrides an earlier type of the variable. | `Spike\NativeHeaderTypeTest`, `NativeHeaderRulesTest`, `NativeHeaderVarTagRuleTest` |
| Marker statements + type-specifying extension | Entry variables certain and possibly undefined, exit assignments, include value, `never` ends the including path, includes in functions use the local scope, chains of any depth; cold, warm, worker and main-process runs agree; editing an includer re-analyses exactly the included files. `unset()` through a sure-not `IssetExpr`, with `never` as the fallback. Not used alone: specified types make forwarded types native, which gives false `varTag.nativeType`/`varTag.type` findings on correct inline `@var` tags. | `Typing\ChainTypeInferenceTest`, `UnsetTypeInferenceTest`, `Integration\CliAnalysisTest` |
| Marker statement + own `StmtHandler` (internal `phpstan.stmtHandler`) | **Used.** Can `unset()` too (`MutatingScope::invalidateExpression()`), through internal API (`StmtHandler`, `MutatingScope::assignVariable()`, `InternalStatementResult`); the result after `unset()` is the same as through `IssetExpr` (removed: maybe and `mixed` at the top level and after an include). Only `assignVariable()` gives a variable a PHPDoc type with a separate native type. | `Spike\StmtHandler\StmtHandlerSeedingTest` |
| Expression type resolver for `Variable` + ignore extension | Rejected. A read gets the type, but narrowing does not: from 2.3.6 `isset()`, `??` and comparisons narrow from the scope state, which skips the resolvers (`$user !== null` gives `mixed~null`), and the variable stays possibly undefined. | `Spike\VariableResolver\VariableResolverSeedingTest` |
| Custom parser prepending a generated header | Works by construction (it is the first row), but needs file-specific content at parse time: replacing `defaultAnalysisParser` (internal service), defeating the source-keyed AST cache, and a parse that cannot declare dependencies (parsers get no `DependencyTracker`). Not prototyped; the chosen design makes it unnecessary. | — |
| Own `ExprHandler` for `Include_` (internal `phpstan.exprHandler`) | Not usable: handlers are matched by node class in registration order, and PHPStan's `IncludeHandler` is asked first; a handler registered in the configuration is never called. | a prototype on 2.3.7, not kept |

PHPStan behaviour the design has to live with:

- **A possibly undefined variable at the top level of a script is `mixed`** (`MutatingScope::getVariableType()`
  returns `mixed` for a maybe holder when `canAnyVariableExist()`, i.e. the scope has no function or followed an
  `extract()`/include). Forwarded maybe-variables are therefore `mixed`, whatever the sites' types, and narrowing reads
  the same answer: plain PHPStan gives `if (rand()) { $a = 1; } if (isset($a)) { … }` the type `mixed~null` at the
  top level and `1` in a function. The flag is derived from the scope's function, not stored per variable, so neither
  specified types nor an own `StmtHandler` can change it; a type resolver loses the type on every narrowing (row 4);
  making the variable certain would silence "might not be defined" and make `isset()` always true. A limitation.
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
- A header is optional. `SeedVisitor` moves its doc comments from the first statement to an empty statement
  (`Stmt\Nop`) of their own before the `enter` markers (not from a first statement a `@var` may describe by itself:
  `foreach`, `static`, `global`), so PHPStan applies the declared types first. The docs on `namespace` and before it move
  into the namespace the same way, where PHPStan alone applies none of them. A doc on an assignment that names an
  assigned variable (or has a `@var` without a name) is split by lines (`SeedVisitor::split()`): the `@var` tags of
  the assigned variables stay on the assignment, the rest moves, each part keeping the doc's lines in place; a doc
  whose tags share its first or last line stays whole (`Rule\HeaderSplitVarTagRuleTest`). `enter()` leaves a declared variable alone: the header is the
  file's contract, as a method's parameter types are. Errors on the header statement are kept (it is not a synthetic
  node), except `varTag.nativeType` there and on a first statement keeping the header, which
  `SyntheticNodeIgnoreExtension` drops (`orisai.spaghetti.header` attribute). `IncludeHeaderRule` reports at the
  include statement, as PHPStan reports `argument.type` at a call: a type the header does not accept
  (`includedVariableType`), a declared variable the site does not define (`includedVariableUndefined`) or may not
  define (`includedVariablePossiblyUndefined`, without the type check when the site's type is the top level's
  `mixed`); definedness comes from the variables the scope lists, since after an include PHPStan lets any name exist.
  The header does not leak: the exit compares against what the file sees after the header, so a declared variable the
  file does not write keeps the including site's own type.
- What the file writes into a declared variable is checked in the file, as PHPStan's `ParameterOutAssignedTypeRule`
  checks a by-reference parameter without `@param-out` against its own type (`parameterByRef.type`, level 3):
  `HeaderVariableAssignTypeRule` reports, on the variable of the assignment, a type the header does not accept
  (`headerVariableAssignType`). It follows that rule: `RuleLevelHelper::findTypeToCheck()` skips `mixed` unless
  `checkExplicitMixed`/`checkImplicitMixed` asks for it, `never` and unknown classes, then the PHPDoc type of the
  assigned value is compared (`treatPhpDocTypesAsCertain` does not soften it there either). Only the top level of an
  include-only file (`included` of its summary): a function, method or closure the file declares is another scope,
  a closure's `use (&$x)` write is not seen (as PHPStan's rule skips anonymous functions).
  `HeaderVariableIncludeTypeRule` compares in the same way what an include of the file leaves the variable with
  (`SeedEffects::includeWrites()`, as for an output) and the values the calls there assign to the global
  (`DefinedGlobals::valuesLeftByInclude()`); `WritePlaces` names the files, for which the last writes and their types are
  kept for the declared inputs too ([design.md](design.md#declared-inputs-written-by-an-include)).
  The rule depends on `header:<file>` and `entry:<file>`. The exit is unchanged: the includers continue with what
  the file assigned, so the finding is where the contract is broken, and the site's own reads see the real type.
- A variable missing at some site is possibly undefined: PHPStan reports reading it ("might not be defined") and
  types it `mixed`.
- An include whose path cannot be resolved is reported (`orisai.spaghetti.includeNotDiscoverable`); its target gets
  nothing from it.
- After an include, the variables the file assigned have its types, `$x = include …` has its return type, and an
  include of a file that always exits ends the including code (dead code after it is reported by PHPStan).

The fallback of [design.md](design.md#typing-included-files) (required header, verification, ordered fixer) is not
needed. A fixer that writes the forwarded types into headers could still document the contract; it would run in
include order from the same summaries.

## PHPStan API used

- `@api`: `StaticMethodTypeSpecifyingExtension`, `SpecifiedTypes`, `IssetExpr` (its removal behaviour as a sure-not
  type is PHPStan's own mechanism for conditional `isset()`, not documented; pinned by the unset tests),
  `ExpressionTypeResolverExtension`, `IgnoreErrorExtension`, `ResultCacheValueExtension`, `DependencyTracker`,
  `ScopeFactory`, `ScopeContext::create()`, `NodeScopeResolver::processNodes()`, `TypeStringResolver`,
  `FileTypeMapper`, `Container`.
- Not covered by the backward compatibility promise: every such symbol, why it is used and its fallback are listed in
  [phpstan-internals.md](phpstan-internals.md), and checked by `Unit\PhpstanApi\ApiFreshnessTest` on the floor and the
  newest PHPStan.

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
- **Files outside the analysed paths** (not in the universe: `scanDirectories`, `vendor/`, an extension PHPStan does not
  analyse) are followed without being reported, except the includes in their functions. One with a header is not walked:
  its `@var` tags are checked at the include sites, its `@orisai-spaghetti-var-out` tags are the include's exit, its value
  is PHPStan's own (`mixed`). An excluded file, one that does not parse and one over the size limit change nothing. What
  is not followed is reported (`IncludedFileNotAnalysedRule`, an excluded file by its own identifier;
  [design.md](design.md#traced-facts-across-includes)).
- **Function scope.** An include in a function or method gets its local variables, `$this` included (as the class's
  object type; its members are `*ERROR*` in the included file, which is not analysed in the class), and its writes
  stay local. `global` in the included file gives `mixed`; a `static` there restarts at every include (pinned).
- **References** the included file creates give both variables their types but do not link them afterwards.

## The seam to orisai/phpstan-nette

Only `OriPhpstan\Spaghetti\Seam\` names the tracing core `OriPhpstan\Trace\` (orisai/phpstan-trace, which
orisai/phpstan-nette builds on too) or `OriPhpstan\Nette\` (`Architecture\SeamTest`). It holds the include resolver
(below), the selections over the core's variable effects ([Variable reads and writes](#variable-reads-and-writes)), the
build's workers and `AnalysisRuntime`, which the summary build calls first: in the main process the build runs from the
result-cache hook, before PHPStan loads its runtime stubs for PHP < 8 (`ReflectionAttribute` & co., which
BetterReflection's adapters extend) and before it runs `bootstrapFiles`. `AnalysisRuntime` loads both through the
core's `Support\PhpstanRuntimeStubs` and `Support\BootstrapFilesLoader`, as the core's own pre-analysis build does. A
crash of exactly this kind on PHP 7.4 is pinned by `CliAnalysisTest` under `make tests PROFILE=php74` and
`PROFILE=php74-lowest`.

**More than one consumer of a walk.** Later domains are expected to overlap with the walks done here (SQL query
builders: the tracing feeds a query resolver, it does not replace one), and the facts such a domain traces flow across
includes as a form's fields do, whatever a header declares ([design.md](design.md#traced-facts-across-includes)). So a
new seam or hook (the include hook of [forms-bridge.md](forms-bridge.md) first) must not assume one consumer of a walk:
what this package resolves for an include (its targets, read sets, roots) is answered for any domain, and a domain's
facts ride on the trace, not on this package's summaries.

**The include resolver.** `Seam\IncludeResolver` implements the core's `Includes\IncludeResolver`, registered in
`extension.neon` under its tag `orisai.trace.includeResolver` (the package requires the core, so its interface always
exists; without a consumer such as orisai/phpstan-nette loaded nothing asks it). The core identifies a site by its file
and the byte offset of the include expression (`getStartFilePos()`); the per-file facts record that offset with each
site (`IncludeSite::$position`). The answer is `Includes\IncludeReach`, built from each round's graph in
`SummaryBuilder::prepare()` and persisted with the summaries (the sites' targets and constant-defining files, and per
file its reach), so a worker answers from the summaries it loads:
- targets: the graph's (static and scope-found paths, several targets as one list, `_once` the same as plain); a site
  the graph does not resolve, or one not in the graph, gets no answer (null: the core's unknown);
- variables: the union over the targets of what each may read (the value-read set) or write (the write set), closed
  over the targets' top-level includes, not over includes in their functions; `this` where a target's top level
  mentions `$this`, holds a non-static closure or arrow function or calls `self::`/`static::`/`parent::`; null where a
  target or a file it includes at the top level reads or writes by name or has an unresolved top-level include; the
  outputs a target's header declares (`@orisai-spaghetti-var-out`) are added to what its body writes. A target that is
  not followed reaches what its header names (its `@var` and `@orisai-spaghetti-var-out` variables), nothing without a
  header, nor one `excludePaths` leaves out;
- dependencies: the including file, the targets and every file they include at the top level, transitively, and the
  files defining the constants the path names (directly, inherited or through other constants), so a stored answer of the
  consumer is re-validated when any of them changes; a target outside the analysed paths is named too (its header is
  part of the answer);
- fingerprint: the parse salt (this package's code, PHPStan's version, the analysed PHP version) and the
  `workingDirectory` and `includePath` options, constant for a run.

Not covered: a path the scope resolves depends on what flows into the includer; the answer's dependencies name the
includer, not the files that gave the variable its strings. Pinned by `Unit\Seam\IncludeResolverTest` (per site of a
fixture, by the core's own `IncludeSite`) and by `Integration\CombinedExtensionsTest` (the `unrelated/` scenario).

The summaries themselves come from PHPStan's own walk, not from the core's tracing. What further steps could use:

| Class | Needed for | Where |
|---|---|---|
| `Parse\SharedRichParser`, `RetainingParser` | keeping the build's parses in the core's own store; not used: the main process does not analyse files (workers do), so `Includes\SourceFiles` keeps the parses its walks read and frees them itself; the trees are shared while they live (`Parse\LivingTreeParser`) | the core |
| `Compose\Composer` (`invokeScript()`), `TraceHooks`, `PathState`, `ConvergingState`, `Flow`, `Frame` | includes reached through a called function (the caller's variables, `global`, `_once` flags changed by the call), `chdir()`/`set_include_path()` followed along the path. `_once` inside a file and along include chains does not need it: PHPStan's own scope carries the flags. | the core |
| `Includes\IncludeResolver` (used), then `Frame`, phpstan-nette's `Forms\Tracing\TracedFormShapes` | Nette forms across includes: the exposure narrowed to what an include may reach (built), then the trace following an include in the including scope and an included file's form the join of the traces running it ([forms-bridge.md](forms-bridge.md)) | the core; the forms domain in orisai/phpstan-nette |
| `Summary\MethodSummaries`, `SummaryBuilder`, `MethodSummary` | functions and methods containing includes, called from scripts | the core |
| `Support\BootstrapFilesLoader`, `PhpstanRuntimeStubs` (used) | runtime stubs and bootstrap files before the main-process build | the core |
| `Support\InferenceInputs`, `RecordedDependencies`, `InstalledPackages` (used, through `Seam\Configuration` and `Seam\WalkDependencies`) | the configuration `Summary\SummarySalt` salts with, and what each walk depended on ([Caches and what invalidates them](#caches-and-what-invalidates-them)) | the core |
| `Support\PhpstanConfigSalt`, `SourceTreeDigest` | not used: the core's salt takes every installed package and this package's only those registering what the inference asks, so an unrelated package's update rebuilds nothing | the core |
| `Latte\Bridge\Tracing\ScopeValueTyper` | a scope pass per body with its dependencies and a per-body cache, instead of the builder's own walk | orisai/phpstan-nette, Latte-specific: uses `LatteAnalysisCache`, `ValueDependencyLog`, `PhpDocTypeQualifier` |
| `Latte\Bridge\PhpFactsCache` | caching walks per file across runs | orisai/phpstan-nette, Latte-specific: Latte discovery types |

## Cost

### What is slow, in plain terms

- **The slow part is PHPStan's own type inference**, more than 98 % of the build; this package's code (the dependency
  resolution, the read and demand sets, the unions, the persisting) is under 2 %. Within the walks PHPStan's loop
  handlers (`ForeachHandler`, `ForHandler`) dominate, then `TypeCombinator::union()`/`intersect()` and
  `ScopeOps::invalidateExpressionEntries()`. A loaded and enabled `pcov` costs a large share of the inference:
  measure with `pcov.enabled=0`.
- **Why a build up front.** PHPStan does track every variable, but only *while it analyses one file*: it analyses each
  file on its own, in parallel workers, in an order it chooses, and has no hook that stops at an `include`, types the
  included file with the scope it holds there and resumes with the result. So the package infers the include graph's
  files itself before PHPStan starts, and PHPStan then analyses every file once more with the results.
- **How many walks.** A page is inferred once, up to its last include: its walk stops at each include, gets the included file's exit for the
  variables it passes there (inferring that file then, once per context) and goes on. A shared template is inferred
  once per context, and once more with the union of its contexts for PHPStan's own analysis of it (unless that union
  is one of them). Template walks are cheap; the walks of large pages are the cost.
- **Why the variables cannot simply be collected during PHPStan's analysis.** The markers see the real scope at every
  include site during PHPStan's own worker analysis, so collecting the variables there is easy. What is missing is
  *order and delivery*: PHPStan analyses each file once, in whatever worker and order it chooses; collected data
  (collectors) is only available at the end of the run, to rules over the whole project; and nothing can make the
  analysis of an included file wait for its includers, or run again after them. Two things therefore have to exist
  before PHPStan's analysis starts, and both force the up-front build: the **entry** of an include-only file (its
  analysis reports errors inside it, so it needs the union of every includer's state at its sites, which needs every
  includer inferred up to its site, for a footer the whole page); and the **exit at an include site** (the includer's
  analysis continues after the include, so it needs the included file inferred with that site's entry).
- **The return direction alone could run inside PHPStan's analysis**: the statement handler at an include could infer
  the included file's statements with the current scope (a nested `processNodes()`, what the build's walks do)
  memoised per (file, context) in a cache shared by the workers. It would not shorten the build: the entries need
  every page inferred up to every site anyway, and that walk computes the same contexts on the way. The options for
  the entries: (i) the up-front pass that infers each page once (built); (ii) two runs, run N using entries collected
  by run N−1 through collectors with a value dependency forcing re-analysis: a first (cold) run would report every
  include-only file with unknown entries, so cold ≠ warm and its findings would be wrong; not acceptable; (iii) on
  demand, a worker analysing an include-only file infers each includer up to the site, through a shared cache: for a
  footer that is every page entirely, computed in the worker that happens to start the footer while other workers
  analyse the same pages, so at best the cost of (i) moved into PHPStan's workers and serialised behind the first
  include-only file, at worst every page inferred twice; and the result cache would need the footer's result to
  depend on every page. What would remove the pass is a hook in PHPStan
  ([phpstan-upstream.md](phpstan-upstream.md#a-hook-in-phpstan-for-includes)), or headers declaring every variable an
  include-only file reads (the entry is then the header, and only the return direction is needed, which could then
  run lazily in the workers).

### A cold build is bound by its largest page walk

Scopes cannot leave a process, so a page's walk and the contexts it reaches on the way run in one worker; a cold build
takes at least that walk, and no number of workers shortens it (more workers than the machine's free cores make it
slower). A rebuild first looks the cached walks up in the main process ([Overview](#overview), "Workers") and forks no
more workers than there are walks left, none when every walk is a hit: forking every worker for one walk would cost
more than the walk. With the facts cache a warm build parses nothing, and what is left of an edit is the hashing of the
universe, the salt and the container, the walks the edit invalidates and the parse of the files they walk.

### Unions of an entry

A file many places include gets hundreds of types of one variable. Uniting them one after another compares every type
with all before it, shapes key by key. `TypeDescriptions::union()` unites them in one call and compares the number of
members before and after: members that do not merge all at once do not merge one after another either, while those that
do may merge into other types in another order, so these are united one after another. `EntryUnions` makes the unions of
many types in the build's workers and keeps every union of types naming no declaration of code for the next build.

### A long script

What is asked about an include must not grow with the length of the script times its variables:

- `Seam\Effects\IncludedValueReads::reachRead()` answers for all variables of an include together. The variables the
  body otherwise only reads share one question, as where the value may go does not depend on the name; the others are
  asked about in groups, as the core checks the assumptions of each question against the whole body.
- Which calls read or replace a global is asked once per call for a name no body mentions, and by name only where a
  body the call runs names it (`ReferenceArguments::globalNames()`).
- The questions go to copies of the flow, so the answers about one include are not kept while the next is analysed.
- What stands before the include and any loop around it is not asked about, nor, for the bootstrap criterion, what
  stands after them.

Pinned by the numbers of questions in `Unit\Seam\Effects\IncludedValueReadsTest`.

### Stores in a worker

Every PHPStan worker opens the summaries and needs those of the files it analyses and of what they include:

- The store (`Includes\StoreFile`) is a head every process reads (the graph's sites, the flags, the constants) and rows
  read when asked for: the summaries and what each include reaches. A worker keeps the file open and reads each row from
  it, so a store replaced meanwhile stays readable; the main process holds the whole contents, which its forked workers
  share. The dependencies of the walks are a row only the main process reads.
- The main process checks the digest of the files and the dependencies and names the store it checked or built in
  `runs/<its process id>` (`Seam\MainRun`); a worker it spawned opens that store without hashing anything. A worker is a
  process running PHPStan's worker command whose parent, or the parent of its shell, wrote the file, the process id
  and its start time both the same. Any other process, one whose system tells no parent included, checks the store itself.
- `names-<parse salt>.ser` spares a process that builds nothing the facts.

Pinned by `Unit\Includes\StoreFileTest` and `Unit\Seam\MainRunTest`.

### Files given on the command line

A run given files or directories of the configured paths has the same universe as a run over all of them, and shares its
summaries: `FileUniverse::getPaths()` leaves the given paths out, so they enter no salt. PHPStan looks a symbol up in the
given paths first, though, so they stay where that finds another declaration than the configured paths alone: a symbol
declared more than once among the configured paths and `scanFiles` (`GivenPaths`, by PHPStan's own symbol locators). Such
a run, and one given a file outside the configured paths, builds summaries of its own. Pinned by
`Integration\GivenPathsTest`.

### The number of workers and cache keys

- **The workers are PHPStan's number of processes**; the package has no option for it. `auto` resolves as PHPStan's
  scheduler does: the usable CPU cores (`parallel.loadLimit` applied), at most its `AUTO_PROCESSES_LIMIT`.
  `parallel.maximumNumberOfProcesses` is the string `auto` by default, and `min($cores, 'auto')` is `0` on PHP 7.4
  (`'auto'` compares as `0`) and every core on PHP 8, so it must not be passed to `min()`. Pinned by the core's
  `ForkedRunnerTest` and `Integration\ParallelBuildTest::testTheDefaultBuildForks` (the build through
  `SummaryResultCacheMeta::getHash()`, the restore path, no number forced).
- **The salt holds only what can change a summary**
  ([Caches and what invalidates them](#caches-and-what-invalidates-them)). The baseline file is included from the
  project's configuration, so it is not among `additionalConfigFiles` (only the `-c` file is); digesting it with the
  configuration files would put it into every walk key, and any edit of the baseline, any change of an unrelated
  installed package or of a reporting option would rebuild every walk, serially in the main process on the restore
  path.

### Measurements

**orisai/phpstan-nette-benchmark**, a copy of it, first run, 8 processes, PHP 8.4, PHPStan 2.4.0, on a 32-core
machine; variants interleaved A, B, A, B, two runs each; the findings identical in every run of every mode (666).
PHPStan reads the turbo extension's path under `phpstan.turboExtensionPath`, not `phpstan_turbo.extension_path`: pass
both names, or PHPStan's spawned workers and the build's subprocesses run without the extension.

| pcntl | Build | Wall | User | Peak |
|---|---|---|---|---|
| disabled | serial in the main process | 48.1 / 47.2 s | 226.0 / 227.4 s | 3,171 / 3,171 MB |
| disabled | spawned subprocesses | 40.3 / 40.0 s | 239.6 / 239.9 s | 948 / 988 MB |
| forked | forked workers | 35.1 / 38.6 s | 208.1 / 209.3 s | |

Spawning cuts the wall time of a build without `pcntl` by about 15 % and its peak by more than two thirds (the main
process does not hold what a serial build infers; the serial row was measured holding every file's syntax tree until the
build ended, which [Memory](#memory) no longer does), at
some 6 % more user CPU (the boots and the subprocesses' warming); forking stays the fastest. Subprocesses booting the
main process's container instead of compiling their own save 0.43 s of CPU each (13–17 s of user CPU over the 28
subprocesses of a first run, the wall time unchanged). In one such build each file is parsed
once per build process and each context walked once; the main process's walk-cache hits are the second graph round's
lookups, which find the first round's walks.

**The synthetic tree** (`Integration\SyntheticTree`, 100 pages and 20 parts, 128 files, so only the walks spawn),
`vendor/bin/phpstan`, PHP 8.4: with `pcntl` disabled 10.7 s wall and 11.9 s user serially, 6.2 s and 10.4 s spawned;
forked 3.0 s.

### Memory

PHPStan turns the cycle collector off, so a syntax tree is freed only by its reference count. A build drops the parse of
a file no walk reads right after its facts (`SourceFacts::extract()`, `SourceFiles::forget()`), forgets the tracing
core's facts kept on it first, and lets go of the facts once they are written (`SourceFacts::persist()`). Pinned by
`SourceFilesReleaseTest`. An included file without a statement to run (a library of functions) is parsed once more for
its walk (`FactsCacheTest`).

orisai/phpstan-nette-benchmark (3,022 PHP files, 210 scripts) with orisai/phpstan-nette, PHP 8.4, PHPStan 2.4.0 with
turbo, holding / releasing the parses and facts, interleaved, two runs each at one process and three at eight. The peaks
are resident memory, the highest of the runs; the total is the largest sum of proportional shares at one moment:

| Processes | Run | Main process | Largest PHPStan worker | Total |
|---|---|---|---|---|
| 1 | first | 3,503 / 1,510 MB | 5,012 / 3,061 MB | 5,879 / 3,909 MB |
| 1 | cold | 629 / 610 MB | 1,664 / 1,661 MB | 1,845 / 1,828 MB |
| 8 | first | 813 / 794 MB | 1,048 / 988 MB | 5,033 / 5,030 MB |
| 8 | cold | 632 / 613 MB | 690 / 669 MB | 3,572 / 3,570 MB |

The wall and user times and the findings did not change. The difference is at one process, where the main process builds
serially and the worker forked from it inherits its heap; at eight the parses live in the build's workers and end with
them.

## Spawned workers where PHP cannot fork

Without `pcntl_fork` (stock PHP Docker images, Windows, a `disable_functions` list), `Seam\BuildWorkers` hands the same
jobs to the tracing core's `Support\SpawnedRunner`: subprocesses running PHPStan's `diagnose` command, which boots the
project's container, each running its share (every n-th job, the largest files first) with the container's
`orisai.spaghetti.buildJob` (`Seam\BuildJob`). Jobs and results travel through files named by a digest; the class
hierarchy's snapshot is named in their environment (the runner prepares it before spawning; PHPStan's main process
builds it anyway), so no walk subprocess rebuilds it.

- **The facts** of a file are its own: a subprocess extracts them as a forked worker does.
- **A walk** needs the build as the main process has it. Before spawning, the main process writes the facts store
  (`SourceFacts::save()`) and a state file (`SummaryBuilder::state()`: the universe, the round's scope targets, the walk
  salt, the memo and the reached contexts, the entries of the included files' jobs); a subprocess resumes from it
  (`SummaryStore::resume()`: the constant table, the include graph and `prepare()` again, from the facts store) and
  runs its jobs as a forked worker would. A context's result does not depend on who computed it, and the walks share
  the walk cache, so the summaries are those of one process.
- **The same container** as the main process's: a subprocess boots it whether the configuration or the command line
  names the analysed paths, with a baseline generated and in editor mode, and refuses another, whose jobs the main
  process runs (the core's
  [architecture.md](https://github.com/orisai/phpstan-trace/blob/v1.x/docs/internals/architecture.md#spawned-workers));
  the file universe (`paths` and the analysed paths), the excludes and the class hierarchy's snapshot are the main
  process's.
- **Nothing is spawned** on a warm run (no facts missing, every job answered by the walk cache), where a step has
  fewer files than two workers are worth, outside PHPStan's CLI (`SpawnedRunner::create()`), and with
  `maximumNumberOfProcesses: 1`.
- **A failed subprocess's** jobs are run again in the main process, with a note on stderr
  (`orisai/phpstan-spaghetti: a spawned worker failed (…)`).
- **Thresholds** (`BuildWorkers` arguments `factsPerSpawnedWorker`, `walksPerSpawnedWorker`): a subprocess is spawned
  for at least 512 files whose facts are missing and 32 pages to walk. The cost model, measured with the turbo
  extension on: a subprocess costs 0.52 s of CPU until its first job (0.46–0.58 s), the facts of a file 2.0 ms in the
  main process and 2.3 ms in a subprocess, a page's job 47 ms and 76 ms (the subprocess warms its own reflection and
  phpstan-nette's traces). So a boot is worth 260 files' facts and 11 pages computed in the main process, 300 and 29
  counting what they cost more in a subprocess. On orisai/phpstan-nette-benchmark ([Measurements](#measurements),
  `pcntl` disabled, interleaved, two runs each) 256 and 16 (with phpstan-nette's 64 walked units instead of 32) won no
  wall time over 512 and 32 (40.0 / 42.6 s against 39.9 / 40.2 s) and cost 9–23 s of user CPU more.

Pinned by `Integration\BuildSpawnTest` in both modes (each file's facts and each page's job run once, in a worker
forked or spawned, never in the main process; the findings and the summaries those of one process; a warm run runs
no job; a project below the thresholds spawns nothing; paths on the command line, the configured directory relative
to the working directory and a single file, spawn as the configured paths do, each job once in a subprocess, the
findings and summaries those of one process and of the configured paths; the jobs of a failed spawned worker run again
in the main process) and `Unit\Seam\BuildWorkersTest`.

## Forked workers and OPcache on PHP 7.4

**Rule:** a forked worker switches OPcache off for itself (`ini_set('opcache.enable', '0')`, [Overview](#overview),
"Workers"); the redo of a failed worker's files stays as the safety net. Neither a one-process build nor spawned
workers are needed for it. PHPStan's forked analysis workers switch OPcache off the same way (`Parallel\ForkedProcess`,
for a map_ptr race on PHP 8).

**Cause.** PHPStan restarts the main process with `opcache.enable_cli=1` and its own buffers
(`Process\Restart\OpcacheSettings`, unless `PHPSTAN_RESTART` is set), whatever the php.ini says. Workers forked from it
share its OPcache memory (a `MAP_SHARED` mapping, `/dev/zero (deleted)` in the cores) and fill it at once. On PHP 7.4
that corrupts their heaps, in two forms: SIGSEGV in `_emalloc` → `zend_mm_alloc_small` popping a bin whose free-list
head is a pointer shifted by one byte, in a worker's first `hasClass()` (PHPStan's `LazySourceLocator::lazyInitialize()`
building the Composer source locators and compiling the classes the main process never loaded); and `Anonymous class
wasn't preloaded` at BetterReflection's `FindReflectionsInTree.php` (the anonymous class's key is missing from the
class table). Only the second and later workers fail: the first compiles a class first, the later ones race it.

**It is PHP's bug**, reproduced without PHPStan by a script forking 4 children that each autoload the same 3000
generated classes, every one with an anonymous class: on PHP 7.4.33 with `opcache.enable_cli=1` it loses a child in
about 59 % of the runs (the same SIGSEGV in `_emalloc`, under `zend_compile_class_decl()` of the anonymous class), with
`ini_set('opcache.enable', '0')` in each child in none. It needs all of:

- siblings filling the shared memory at once (one child: no failure; without OPcache: none);
- anonymous classes (none without);
- the shared interned strings (`opcache.interned_strings_buffer=0`: none);
- siblings with the same compiler state: a child that first declares as many throwaway anonymous classes as its number,
  so the siblings' `CG(rtd_key_counter)` differ, never fails. PHP 7.4 names an anonymous class
  `class@anonymous\0<file>:<line>$<counter>` and interns the name into the shared memory; siblings forked from one
  parent produce byte-identical names for the same class, which one process can never do.

PHP 8.4 and 8.5 do not fail. Ruled out as causes: a shared file descriptor, PCRE's JIT, the cycle collector, the
facts phase, signal handlers, destructors, the other extensions of the host (no failure without `opcache.so`),
PHPStan's turbo extension (built for PHP 8.2+ only, not loaded on 7.4).

Symbols for gdb without root: `apt-get download php7.4-cli-dbgsym php7.4-opcache-dbgsym` (Sury), `dpkg-deb -x` each,
`set debug-file-directory <dir>/usr/lib/debug` (debuginfod.debian.net does not serve Sury builds).
