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
   scope: they work as edges the walks find (one more graph round), not in the constant table. Conditional targets
   (2026-11-29): the branches of a ternary or `match` in the path resolve without a scope, a variable's few strings
   through the walks; what stays unresolved is a path that may hold a non-literal string (a parameter, a function's
   return value, `$_GET`) or more than 32 strings. On the reference application (the standalone build, the round's
   scratch `sp18/count.php`) all 473 include sites of the analysed files resolve without a scope before and after,
   none is conditional; outside them, two stay unresolved by design: `Translator::loadDictionary()`'s `include $path`
   (a method's return value) and `libs/functions.php`'s `includeRawFile()` wrapper (`include $phpFile` after
   `extract($vars)`, a parameter).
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
13. **Entry-point declaration** (built 2026-11-29: `orisai.spaghetti.entryScripts`, additive,
   [design-rulings.md](design-rulings.md#include-model)). Open, not built until needed (coordinator's default,
   reported 2026-11-29, owner-confirmed 2026-12-04): a switch "only the listed files are entry scripts", making every file nobody includes and
   nobody lists include-only with no entry.
14. **Extraction of the tracing core.** When the sibling's `src/Tracing` and the generic parts of `src/Support` move to
    their own package, replace the `orisai/phpstan-nette` requirement with it; only `OriPhpstan\Spaghetti\Seam\`
    changes (`AnalysisRuntime` today). `ScopeValueTyper` and `PhpFactsCache` would have to move out of `Latte\Bridge`
    first if this package is to use them.
15. **CI** (done 2026-11-28, `.github/workflows/ci.yaml`, [gates.md](gates.md#gates-and-ci)). The sibling is no longer
    a path repository linking the live checkout: every vendor directory, locally and on CI, holds the commit Packagist
    serves for `1.x-dev` (`make update-sibling` updates it), and the gates record that commit instead of the
    checkout's state. Open: a guard failing on a PHPStan release newer than the newest one checked, as the sibling has.
    The sibling's exact findings on the form fixtures (`CombinedExtensionsTest::testFormsAcrossIncludes` and the
    `testGap…` tests, group `sibling-output`) run on CI in a job no status check requires; they belong to the shared
    benchmark application (orisai/phpstan-ext-bench) as the cross-package test, leaving here the seam's behaviour (the
    sibling's findings unchanged by this extension, its trace past the include markers).
16. **Forked summary workers crashed on PHP 7.4** (2026-11-25, resolved 2026-11-26: a worker switches OPcache off,
    [architecture.md](architecture.md#overview), "Workers"; the redo of a failed worker's files stays as the safety
    net). The evidence:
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
    - Captured backtraces and the reproduction script: the round's scratch directory (`sp10/keep`), not kept in the
      repository. Symbols for gdb without root: `apt-get download php7.4-cli-dbgsym php7.4-opcache-dbgsym` (Sury),
      `dpkg-deb -x` each, `set debug-file-directory <dir>/usr/lib/debug` (debuginfod.debian.net does not serve Sury
      builds).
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
18. **Nette forms across includes** (owner's question of 2026-11-28; design and the owner's answers in
    [forms-bridge.md](forms-bridge.md)). First step built on 2026-11-28: the sibling's `IncludeResolver` contract (its
    commit `5725c957`) implemented by `Seam\IncludeResolver` from the include graph, the value-read and the write sets
    ([architecture.md](architecture.md#the-seam-to-orisaiphpstan-nette)); an include of a file that never touches the
    form leaves it closed (`unrelated/` flipped), and the 117 reads of the reference application all follow includes
    answered without the form variable. Next, the design's step 2: the trace runs the included file in the including
    scope and an included file's form is the join of the traces running it; the names an included file reads
    unguarded are checked at each include site against that site's form, certain findings in an included file are
    possible while an unresolved include could reach it, and a header's class does not cut the shape. The `testGap…`
    methods of `Integration\CombinedExtensionsTest` that still stand wait for it (an included file's own reads need
    the join, the includer's reads of what the target adds need the inlining; `built/main.php` stays open because
    `built/handler.php` does reach `$form`). Open: a path the scope resolves names only the includer as the answer's
    dependency, not the files that gave the variable its strings.
19. **What an included file gives its includers** (owner's observation of 2026-11-28; rulings of the same day in
    [design-rulings.md](design-rulings.md#typing-included-files): both mechanisms). Built: the automatic check,
    `orisai.spaghetti.variableDefinedByInclude` with the `bootstrapFiles` option
    ([architecture.md](architecture.md#overview), "What an include defines"); on the reference application 7 findings
    at 4 sites (the round's scratch `sp14/count`). Built on 2026-11-28 too, the declared outputs (`@var-out`, `@phpstan-var-out`;
    [design-rulings.md](design-rulings.md#typing-included-files), "Declared outputs, as built"). Open:
    - a header kept on a first assignment it describes (item 8) types that assignment, so an output assigned there
      gets the `@var` type, not what is assigned (the `phpDoc.phpstanTag` of a header kept on a first `foreach`,
      `static` or `global` statement is gone since 2026-11-29: the tags are header-only and PHPStan's error is dropped
      everywhere);
    - adoption: the reference application's bootstrap `template/init.php` would declare 49 outputs (the union of its
      exits over its 4 contexts, the standalone build of the round's scratch `sp15/count.txt`), 15 of them possibly
      undefined at its end: each such output is a `headerOutputPossiblyUndefined` until the file defines it on every
      path, so the tag block is the contract to grow into, not a drop-in.
    On the owner's other concern (scopes exploding on long chains and widely included files): exits already keep only
    what the includers need (the demand sets), and contexts only the names a target may read. Measured on the
    reference application with the standalone build: 209 stored contexts over 123 summarized files, the most per file
    32 (`template/footer.php`), then 12, 11, 10; exit sizes median 5, 90th percentile 6, largest 52 (the bootstrap
    `template/init.php`). Nothing more is needed for size today; item 1's definite-assignment pass would cut the
    contexts further.
    **Decided** (2026-11-28, owner: "Count it."): a later include reading the variable first counts as a read for
    `variableDefinedByInclude` (`IncludeReach::readsFirst()`, as built;
    [design-rulings.md](design-rulings.md#typing-included-files)).
20. **A variable the included file only tests became defined in the includer** (resolved 2026-11-28). The exit
    forwarded every variable whose certainty or type differed between the file's start and end, and PHPStan's scope
    at the end holds a variable only tested (`isset($flag) && $flag`). Now an exit holds only what the file, or a file
    it includes at the top level, may write, or what was defined on entry (keeping its entry certainty, and its type
    unless the end's is narrower) ([architecture.md](architecture.md#overview)). In the reference application
    `template/footer.php`'s `$addOverlay` and `$overlayInner` and `template/menu.php`'s `$showProjectBar` were in the
    exits of 31, 30 and 5 contexts before (240 include-site rows), in none after.
21. **Requirements, remaining** (built 2026-11-29, [design-rulings.md](design-rulings.md#typing-included-files)). The
    drop of PHPStan's `variable.undefined` inside an included file (`Rule\RequirementIgnoreExtension`) is by variable
    name per file, so where one variable is both a requirement and, on another path, unset by the file itself,
    PHPStan's report of the latter is dropped too. After an unresolved include the type findings keep their tier
    (coordinator's default, reported 2026-11-29, owner-confirmed 2026-12-04); dropping them (the include may have assigned the declared type)
    would need the fully sound model of such an include, not built.
22. **Reads and writes of variables, one notion** (owner, 2026-11-29: "To make reads and writes of variables consistent
    and to track local shape references and modifications to them, this should be generalized in the tracing"). The
    package has seven notions of a read or a write today, inventoried as input for the design study in
    [variable-effects-inventory.md](variable-effects-inventory.md).
23. **PHPStan 2.4.0, not adopted** (2026-12-04, the floor since; what it lifted or replaced is adopted, see
    [phpstan-upstream.md](phpstan-upstream.md): none of the limitations listed there, recursive types in
    `TypeDescriptions`). Open:
    - `Reflection\SideEffects` (`@api`, a reflection's `getSideEffects()`) says which parameters a call may write
      (`writes-args`), also for `end()`, `reset()`, `next()`, `settype()`. Whether a by-reference argument may be
      written is the tracing core's question (`ScopeFeed`, `ArgumentScope`), which resolves the callee itself; a source
      for the core, not for this package. It does not say whether the callee promises the write (an out type), so the
      package's ruling that `end()`/`reset()`/`settype()` are possible writes stays. Adopted by the core as the scope
      tier's call defaults (core `d6152ea`): 49 of this suite's 378 fed calls changed effect, all of calls handed no
      object (`rand`, `getenv`, `preg_match`, `parse_str`, `array_push`, `settype`, …); confirmed 2026-12-04 on the
      whole suite (2,038 tests on PHP 8.4 and every profile, no expectation moved) and the reference application
      (summaries and include reach unchanged). The package reads only by-reference arguments' write tier and
      PHPStan's write-back (`FileFlow::promises()`); the listed effects never make a write certain and touch only
      by-value arguments' object effects otherwise (`preg_match()`'s pattern and subject are by value: NEVER written
      now, never a variable write before either), so no package decision can use them.
    - Bleeding edge's witnessed `mixed` (`checkMixedWitnessTypes`, reported at level 5 when a path gives a wrong type
      next to `mixed`) reads the same scope as the package's type findings; with bleeding edge a user may see PHPStan's
      `argument.type` where a forwarded variable is `mixed` on some sites. The suite's two analyses with bleeding edge
      (`Integration\TrialTest`, `Integration\MarkerLeakTest`) report the same on 2.4.0; the rule fixtures run without
      it, to be compared when bleeding edge becomes the default.
    - `projectType: closed` (bleeding edge, for `--fix` of return types) is no closed top level: the "closed top level"
      of [phpstan-upstream.md](phpstan-upstream.md) is still to be proposed.
    - The tracing core's `ScopeFeed::completeFile()` (core `9995192`) completes the top level since 2026-12-04
      (`OutputFlows::complete()`); it is an API, not a signal: when the walk ended is still the package's inference
      (the end marker, or the `UnreachableStatementNode` holding it), since PHPStan 2.4.0 has no node after a file's
      top-level walk (the upstream request in [phpstan-upstream.md](phpstan-upstream.md)). With such a node the
      collector's `UnreachableStatementNode` inference goes; the end marker stays while PHPStan's scope at the end is
      read there (unless the node carries that scope).
24. **`variableDefinedByInclude` reduced to explicit in/out variables** (owner, 2026-12-04, on the first mention by
    evaluation order: "Keep it. We might reduce it to explicit in/out variables later to stop reporting common patterns
    as the one with $i you have noted"; [design-rulings.md](design-rulings.md#typing-included-files)). Not decided,
    nothing built. Today (`IncludeDefinedVariableRule`): at an include of a file declaring no output, a variable the
    include defines is reported when the includer reads it afterwards or a later include of the same body may read it
    before writing it (`IncludeReach::readsFirst()`); neither file's header is consulted (only a file declaring an
    output exempts what its header declares, and reports the rest as `undeclaredIncludeOutput`). What the reduction
    would mean:
    - **The rule.** Hidden coupling is reported only for a variable neither file declares in its header: the defining
      file's `@var-out`, or the reading file's `@var`/`@var-optional` (for a later include: the target that reads it
      first). A declared variable is a contract, checked by the header rules instead: the reader's site gets
      `includedVariableType`/`includedVariableUndefined` against the declared type, the definer's end
      `headerOutput*`. Variant A stops there: an undeclared counter stays reported until one of the two files declares
      it. Variant B, what "stop reporting common patterns" needs without an edit: a later include's first mention
      counts as a read only for a variable its header declares, so an undeclared continuation is never reported.
    - **The patterns it silences.** A counter or accumulator continued by a later include: `$i++`, `$i += 1`,
      `$count = $count + 1` (the evaluation-order case, `Rule\Fixtures\FirstMention/count.php`), `$total += $x`,
      `$html .= …` on a variable an earlier include left defined. On the reference application the
      owner's `$i`: `content/form_edit.php` line 799 includes `form_edit_javascript.php` (`$i = 0;` and `$i++` in a
      loop filling a JavaScript array), and a later `index_settings.php` does `$i++` (line 177) with no write of `$i`
      before it; under A it stays reported until `index_settings.php` declares `@var int $i` (or initialises `$i`), under
      B it is silent as it stands.
    - **What would be lost.** Under B, every later-include coupling in files without headers, i.e. all of the
      reference application but `template/init.php`: a counter that starts at what an unrelated loop left (the `$i`
      above starts at the number of reservations, not at 0: harmless only if nothing reads its value) and an
      accumulator that silently carries an earlier page part's total are exactly the bugs the rule exists for; the
      direct case (the includer itself reads after the include) would keep reporting, so the rule would answer
      differently for `include 'a.php'; $i++;` and `include 'a.php'; include 'b.php';` with `b.php` doing `$i++`.
      Under A nothing is lost in detection, but a declared input does not say where the value should come from: a
      header `@var int $i` is satisfied by the leftover counter too, so the coupling becomes declared, not checked
      for intent. Either way `$count = $count + 1` and `$count++` stay one notion (both read first).
    - **To build.** The headers of both ends are in the summaries (`SummaryStore::contractOf()`); A is a condition in
      `IncludeDefinedVariableRule` plus `readsFirst()` per target with the target's declared inputs; B moves the header
      test into `IncludeReach` (a declared-inputs set per file), changing the include-reach digest of the reference
      application. Pins: `FirstMention` with a header on `count.php`, and an undeclared counter kept or dropped per
      variant.
25. **A catch that does not take what an always-throwing include throws** (owner, 2026-12-04: "Add it"; the summaries
    carry the ends since then, [design-rulings.md](design-rulings.md#typing-included-files), "A file that always
    throws carries the thrown classes"). No finding changes yet; to make `try { require 'throws.php'; } catch
    (LogicException $e) {}` (it throws `RuntimeException`) skip the catch:
    - **PHPStan** (decides requirements, closed outputs, definedness and the output's type at a stopping point): an
      include's throw point is implicit (`ExprHandler\IncludeHandler`, `InternalThrowPoint::createImplicit()`), and
      `TryCatchHandler` takes implicit throw points into every catch that has no matching explicit one, so the
      `LogicException` catch and a `Throwable` catch after an exit-only file are walked as reachable. No extension can
      type an include's throws (the dynamic throw-type extensions are for calls; the same gap as phpstan-nette's
      `clone`, [phpstan-upstream.md](phpstan-upstream.md)). Needed upstream: a throw-type extension for includes (or
      the include's throw point taken from an expression type resolver's explicit `never` plus a thrown type).
    - **The core** (decides which writes reach a stopping point): a termination with a set of classes (today one,
      `CallEffect::terminating(?string)`); the operation's throw edge cut per catch by that set (today the block's
      single throw edge leads into every catch, kept by a termination); the class hierarchy resolved by the consumer
      (the core compares names only, `VariableEffects::caught()`: the exact class or `Throwable`), e.g. the catches an
      operation reaches stated with the termination, which the package can decide with `ObjectType::isSuperTypeOf()`;
      a `finally` still run; and `exit` (no class) never caught (today a `Throwable` catch gives such a stopping point
      CERTAIN).
    - **Decided** (owner, 2026-12-04): the core's extension (a class set per termination, per-catch edges, the
      hierarchy resolved by the consumer) stays a follow-up until PHPStan can type an include's throws (the upstream
      request "An extension cannot give an include a throw type" in [phpstan-upstream.md](phpstan-upstream.md)).
    - **Order.** Only both together: with the core alone the write before the include would stop reaching the end
      while PHPStan's type there still carries the catch path, so the finding would lose its line ("… given at the end
      of the file." with no write named).
