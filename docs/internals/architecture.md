Maintainer documentation; the user-facing guide is ../../README.md.

# Architecture

How the types of an include site reach PHPStan's analysis of the included file, and back. The decisions it follows
are in [design-rulings.md](design-rulings.md); what is not built yet is in [follow-ups.md](follow-ups.md).

## Overview

1. **Include graph** (`Includes\IncludeGraphBuilder`, `IncludeGraph`). For every file of the universe (`%paths%` and
   `%analysedPaths%` through PHPStan's analyse file finder, `Summary\FileUniverse`) the per-file facts
   (`Includes\SourceFacts`, below) give its include sites with their path expressions, and each site is resolved by
   `Includes\IncludePathResolver`: literal strings,
   `__DIR__`, `__FILE__`, `dirname()`, constants of the `ConstantTable` (every `define()` and `const` outside functions
   and classes and every class constant in the universe, as `lowercased\class::NAME`, `self::`/`static::` of the
   declaring class, folded in the defining file, a few rounds for constants built from constants; only those an
   include path names, directly or through other constants, since the table is part of every walk's key), then the
   scope's constant strings; a relative path in PHP's order (`./`, `../` from the working directory; any other one
   from the include path, the including file's directory, the working directory — `Behaviour\IncludeBehaviourTest`
   pins it). A file with an include
   site is include-only, any other one is an entry point. A site the graph cannot resolve without a scope may still be
   resolved by the walks (a variable holding a few literal strings, a constant defined at runtime): the targets each
   walk resolves it to are collected, and when a sweep ends with new ones the graph is built again with them as the
   site's targets and the sweeps resume from the summaries so far (at most four graph rounds, `graphRounds` in the
   statistics), so such an edge orders the files, makes its targets include-only and gives them entries as a literal
   one does (`Typing\ScopeEdgeTypeInferenceTest`). A path of which only some strings name a file reports the others
   (`IncludedFileNotFoundRule`, `includedFilePossiblyNotFound`); `include` then also gives `false` and its effects
   are possibly applied (an empty exit is one of the targets), `require` ends the script on that path. `getOrder()` sorts includers before the files they include.
   Files on a cycle of plain includes (a strongly connected component of the plain edges) are left out and reported
   (`IncludeCycleRule`); a back edge through `_once` met by a depth-first walk from the ordered files is a no-op site
   (`getNoOpSites()`): its value is `true`, it has no effects and gives the target no entry. The store keeps both for
   the analysis, under the `graph` value dependency.
2. **Summaries, up front** (`Summary\SummaryBuilder`, `SummaryStore`). Each file with an include site or included
   somewhere is walked by PHPStan's own `NodeScopeResolver::processNodes()` with a fresh scope, *with this extension
   active*, so the file starts with the entry its includers gave it. A file is parsed with the rich parser
   (`Includes\SourceFiles`) at most once per process of a build: for its facts when its content changed, and for a walk
   in the process that walks it (below). The walk
   records the scope at every include site, at every top-level `return` and at the end of the file. A file's summary
   (`FileSummary`) is
   - its entry: the variables of all its include sites, the union of their types, certain only when every site has
     them;
   - its exit: the variables it writes (assigned or unset syntactically at the top level, or whose type or certainty
     differs between what the file sees after its header and entry markers and its end), with their type at the end
     and whether they are certain there, `null` for one it unsets, a "may be unset" flag for one defined on entry and
     possibly undefined at the end (or unset syntactically); written superglobals with their type at the end; `null`
     when no path reaches the end or a `return`;
   - its include type: the union of its `return` values, `1` when the end is reachable, `never` when nothing returns;
   - its sites, as the next build's starting point;
   - its header: the variables the file's header PHPDoc declares (not those of a first statement's own assignment),
     with the declared type and the doc's line, for the include-site rule.

   A file that only declares (no executable statement, so no `end` marker) returns `1` and writes nothing.

   **What flows.** A site forwards only the variables its target may read (`ReadVariablesVisitor`: every name the
   target's top level mentions, its `@var` tags included, and transitively what the files it includes at the top level
   may read; all of them when the target reads by name: `extract()`, `compact()`, `get_defined_vars()`, `eval`,
   `parse_str()` without a result, `$$name`, `$GLOBALS`, a dynamic function name, or an include whose path is not
   resolved). An exit keeps only what an includer needs afterwards: what the includer mentions, what the other files
   it includes may read (and the file's own read set when it is included again or in a loop or a file with `goto`),
   and what the includer's own includers need from it; all of it for a site in a function. Neither changes a type a
   file can observe (pinned by `ReadSetTypeInferenceTest`; the analysis output of every fixture directory and every
   summary of the synthetic tree were compared before and after).

   **Order.** An includer needs the exit of a file it includes *before* that file's entry is final (`header.php` then
   `menu.php` in one page: `menu.php`'s entry depends on `header.php`'s exit). The builder sweeps the files in reverse
   include order (included files first, so an includer sees their exits; their entries come from the includers'
   previous walks) and walks a file only when its inputs changed: its entry, or the part of a consumed file's exit and
   include type it needs (the store records which summaries a walk read). It stops when a sweep changes nothing; a
   file still changing after 16 sweeps keeps its last summary and is reported
   (`orisai.spaghetti.summaryNotSettled`). Types are kept as their precise description (`Summary\TypeDescriptions`)
   and resolved back with `TypeStringResolver`, so the main process, a worker and a warm run read the same strings.

   **Levels and workers.** A sweep goes through the files by their height in the include graph (`levels()`: a file
   one above the highest file it includes, no-op sites left out; the leaves first, the entry pages, the most expensive
   files, usually one level). A level is handled in three steps: each file's entry, inputs digest and walk-cache
   lookup; the walks that are still needed, by `Summary\WalkRunner`; then, in the level's order, the cache entries,
   the summaries and the include-site records. Every walk of a level therefore sees the state from before the level
   (a walk puts its own provisional summary back when it ends), with one process or several, and the result does not
   depend on the number of workers or on which walk ends first (`Integration\ParallelBuildTest`: byte-identical
   summaries, the same walks and sweeps with 1 and 4 workers on all fixtures and on a generated tree). Within a sweep
   the files of a level neither include each other nor, through the graph, read each other's summaries, so this is
   the sequential sweep of before, reordered. `WalkRunner` forks (`pcntl_fork`) up to `orisai.spaghetti.workers`
   processes minus one for a level with at least two walks; the main process walks too. The summary build runs in
   PHPStan's result-cache hook, before PHPStan starts its own workers, with the container, the parsed files and the
   store already in memory: a forked child inherits them for free, where a spawned process would have to boot the
   container from the configuration and parse again (no reliable way to get the command line's options inside the
   hook either), so spawning is not implemented. Each process takes the next file from a queue in a lock-protected
   counter file (`flock`), the largest file first, writes its results (`serialize()` of the walks, kilobytes per file)
   to a file under `%tmpDir%/orisai-spaghetti/workers/` and ends itself with `SIGKILL`, so no shutdown function or
   destructor of the copied main process runs. The main process waits for every child, reads the results and merges
   them in the level's order. A child that throws, dies or exits without a result fails the build with an exception
   naming the files left without a summary and the worker's error (its own error output goes to PHPStan's); nothing
   is persisted then. `workers: null` (default) takes as many processes as PHPStan's parallel analysis would
   (`CpuCoreCounter`, at most `parallel.maximumNumberOfProcesses`); `1`, or a PHP without `pcntl_fork`,
   `pcntl_waitpid` and `posix_kill` (Windows, `disable_functions`), walks in the main process. A forked process holds
   what the main process holds plus its walks (memory is shared until written).

   **Per-file facts** (`Includes\SourceFacts`). What the rich parse of a file gives the build besides the walk: the
   constants it defines and the include sites with their path expressions (as plain arrays, `Includes\PathExpressions`,
   folded again each build, since a target depends on the constant table of the whole universe and on which files
   exist), whether it has an executable statement, the names it may read (`ReadVariablesVisitor`) and the names of
   functions, classes and constants it mentions (for the salt). They are kept in
   `%tmpDir%/orisai-spaghetti/facts-<parse salt>.ser` under each file's content hash; the parse salt is the PHPStan
   version, the PHP version analysed for, this package's code and the classes of the rich parser's node visitors. A
   build extracts the facts of the changed files only, several at once in forked processes like the walks (largest
   first), so a warm build parses nothing and an edit parses the edited file and the files it walks, each in the process
   walking it. `Integration\FactsCacheTest` compares the persisted summaries built from parsed and from cached facts
   (and after an edit with a cold build) on all fixtures and a generated tree; the digests of the 100-page synthetic
   tree and the reference application are those of the build before the cache.

   **Cache.** `%tmpDir%/orisai-spaghetti/summaries-<salt>.ser` holds the summaries under a digest of the universe's
   contents and a salt (`Summary\SummarySalt`) of what the summaries depend on besides those contents: the parse salt;
   the PHP runtime's major and minor version; the universe's roots; the parameters except those naming one run (paths of
   the analysed files on the command line, `tmpDir`, the working directory, the debug mode, …) and those
   `parametersNotInvalidatingCache` lists, at any depth (`orisai.spaghetti.workers`); the contents of the bootstrap,
   stub and scanned files; the configuration files of the extensions (the project's own give the parameters) and the
   class files of the services under PHPStan's type-extension, statement- and expression-handler tags; the installed
   packages; and the internal functions, classes and constants the running PHP defines among the names the scripts
   mention. Loaded PHP extensions count only that way: PHPStan reflects a symbol its stubs do not know from the running
   PHP (`spx_profiler_stop()` is `*ERROR*` without the spx extension and `mixed` with it), so loading a profiler
   changes nothing unless a script calls it (`Integration\SummarySaltTest`). The files of the four most recent salts
   are kept, so switching back to a configuration (another PHP binary) is a warm run. A run
   with the same digest builds nothing. Otherwise the build starts from the previous summaries and sites (when the
   salt matches) and looks every walk up in `walks/` (`Summary\WalkCache`: up to eight walks per file, the latest
   first, the provisional walks of earlier sweeps included; an `index` maps the entries to their files, and the
   entries of a file that no longer exists are deleted at the end of a build): a walk is reused when the file's
   content, entry, read and demand sets, the graph and the salt are the same and every summary it consumed gives the
   same digest, so an edit walks only the edited file and what its changed exit or sites reach, and undoing an edit
   finds the earlier walks.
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
   `leaveMaybe` branch, so possibly assigned). A file with a single include site runs there.
4. **Result cache.** The extensions declare value dependencies (`Summary\SummaryValueExtension`): an included file
   depends on `entry:<file>` (its entry and sites), an includer on `exit:<target>` and, through the include-site rule,
   on `header:<target>`. The values are digests of the summaries, so editing an includer re-analyses the files it
   includes, and editing an included file (its header included, `Integration\HeaderInvalidationTest`) re-analyses its
   includers. `SummaryResultCacheMeta` (the deprecated meta extension, the only hook run once in the main process
   before the files go to the workers) builds the summaries and writes them to `%tmpDir%/orisai-spaghetti/` (above); a
   worker reads them from there (a forked worker inherits them) and rebuilds only when the digest differs.
5. **Rules.** `IncludeNotDiscoverableRule` reports an include the resolver cannot resolve;
   `IncludedFileNotFoundRule` one whose paths name no file; `IncludeCycleRule` a site on a cycle of plain includes;
   `IncludeHeaderRule` an include statement passing a variable the included file's header declares with a type the
   header does not accept, or not defining it (with the scope PHPStan analyses the including file with).

## What sees the inserted statements

PHPStan hands the analysed AST, markers included, to more than the scope resolver. Checked on 2.3.6/2.3.7 (php-parser
5.9):

| Consumer | Hazard | State |
|---|---|---|
| Fixes (`RuleErrorTransformer::fix()`, `--fix`, `fixable` in the output, PHPStan Pro, editor mode) | A rule error with a `fixNode()`/`removeNode()` fix (core: useless casts of strict-rules, overriding attributes, backticks, `FunctionCallParametersCheck`, …) is diffed by php-parser's format-preserving printer over the *analysed* statements against the file's tokens. A node without a token range was fatal on PHP 7.4 (`getIndentationBefore(-1)`, an internal error that also leaves the result cache unsaved) and printed garbage on PHP 8 (the whole file appended again, so `--fix` corrupted it). | Fixed: with an empty range a marker is a kept original node that prints as nothing, so the diff is the one PHPStan computes without this extension. Pinned by `Typing\MarkerFixTest` (fixes next to every marker kind, compared with plain PHPStan's output), `Typing\MarkerPositionsTest` (every fixture prints back byte-identical, every statement list keeps its token order) and `Integration\CliFixTest` (`--fix` on a copy, worker and main process, PHP 7.4 and 8.4). Should the printer fall back to pretty-printing a node whose statements hold markers (it does for some removals and insertions without the extension too), each marker is still a cloned original node and prints through its empty range, so at most an empty line, never code (by construction of `PrettyPrinterAbstract::p()`, not pinned: no core fix was found to take that path). |
| Template-argument inference (`StatementsHandler`, `TemplateArgumentResolver::locateStatement()`) | Binary search over the statements' start token positions; `-1` of a marker broke the order. | Fixed by the same ranges, pinned by `MarkerPositionsTest`. |
| `deadCode.unreachable` | After an include of a file that always ends the script, the first unreachable statement is a leave marker, so PHPStan's error was dropped with it. | `Typing\UnreachableAfterMarkerRule` reports the first real statement after the markers with PHPStan's message and identifier, only where PHPStan's rule is registered (level 4+); the ignore extension keeps it (metadata). Pinned by `UnreachableAfterMarkerRuleTest`, `CliFixTest`. |
| PHPDoc name scope (`FileTypeMapper`) | The file's PHPDocs resolve names with the imports seen before its first statement that is not an import, a declare, inline HTML or an include statement. A marker before the imports (an enter marker, or the leave markers of a leading `require`) froze the scope without them: every `@var Foo` of a script with `use App\Foo` became the global `Foo` (`class.notFound`, and `varTag.nativeType` against the real class), and such types travelled on to the included files. | Fixed: the enter markers go after the leading imports, and imports that follow a leading include are repeated before its markers, inside an empty synthetic `declare` block (PHP-Parser's name resolution would reject a repeated import, and PHPStan's `use.nameInUse` check does not look into the block). Pinned by `Typing\ImportsTypeInferenceTest` and the trial fixture of `Integration\TrialTest`. |
| Type descriptions (`Summary\TypeDescriptions`) | Types travel between files as PHPStan's precise description, read back in the global namespace. | Class names are fully qualified there; `static`/`$this` become their class, a template type its bound, a late-resolvable type (conditional, `key-of`, `value-of`) what it resolves to, an error or implicit `never` `mixed`; a description that does not read back as the type or a wider one is generalized, then `mixed`. Pinned over a type zoo with a declaring and a receiving namespace by `Summary\TypeDescriptionsTest`. |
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
- **Context-insensitive.** One entry per file, the union over the sites; the exit applies the same written variables at
  every site. A variable the file does not write keeps the including site's own type.
- **Working directory and include path are fixed** (`orisai.spaghetti.workingDirectory`, default the including file's
  directory; `orisai.spaghetti.includePath`, default `.`); `chdir()` and `set_include_path()` are not followed.
- **Statement includes.** An include statement and an include assigned to a variable apply the file's exit; an include
  elsewhere in an expression gets its value only.
- **Files outside the analysed paths** are not followed: their value is `mixed` and they change nothing.
- **Function scope.** An include in a function or method gets its local variables, `$this` included (as the class's
  object type; its members are `*ERROR*` in the included file, which is not analysed in the class), and its writes
  stay local. `global` in the included file gives `mixed`; a `static` there restarts at every include (pinned).
- **References** the included file creates give both variables their types but do not link them afterwards.

## The seam to orisai/phpstan-nette

Only `OriPhpstan\Spaghetti\Seam\` names `OriPhpstan\Nette\` (`Architecture\SeamTest`). It holds `AnalysisRuntime`, which the summary build calls first: in the main process the
build runs from the result-cache
hook, before PHPStan loads its runtime stubs for PHP < 8 (`ReflectionAttribute` & co., which BetterReflection's
adapters extend) and before it runs `bootstrapFiles`. `AnalysisRuntime` loads both through phpstan-nette's
`Support\PhpstanRuntimeStubs` and `Support\BootstrapFilesLoader`, as the sibling's own pre-analysis build does. A
crash of exactly this kind on PHP 7.4 is pinned by `CliAnalysisTest` under `make tests PROFILE=php74` and `PROFILE=php74-lowest`.

The summaries themselves come from PHPStan's own walk, not from the sibling's tracing. What the next steps need:

| phpstan-nette class | Needed for | Nette/Latte-specific (blocks extraction) |
|---|---|---|
| `Tracing\Parse\SharedRichParser`, `RetainingParser` | sharing the build's rich parse with PHPStan's own AST cache; not used: the main process does not analyse files (workers do), so `Includes\SourceFiles` parses once per build instead | no |
| `Tracing\Compose\Composer` (`invokeScript()`), `TraceHooks`, `Values`, `PathState`, `ConvergingState`, `Flow`, `Frame` | context-sensitive summaries (an exit per site instead of the union), includes reached through a called function (the caller's variables, `global`, `_once` flags changed by the call), `chdir()`/`set_include_path()` followed along the path. `_once` inside a file and along include chains does not need it: PHPStan's own scope carries the flags. | no |
| `Tracing\Summary\MethodSummaries`, `SummaryBuilder`, `MethodSummary` | functions and methods containing includes, called from scripts | no |
| `Support\BootstrapFilesLoader`, `PhpstanRuntimeStubs` (used) | runtime stubs and bootstrap files before the main-process build | no (generic, under the sibling's `Support`) |
| `Support\PhpstanConfigSalt`, `FileHashes`, `SourceTreeDigest` | not used: `Summary\SummarySalt` salts the summaries with what they depend on (see [Cache](#overview) and the recommendation in [follow-ups.md](follow-ups.md)) | no (generic, under the sibling's `Support`) |
| `Latte\Bridge\Tracing\ScopeValueTyper` | a scope pass per body with its dependencies and a per-body cache, instead of the builder's own walk | **yes**: lives in `Latte\Bridge`, uses `LatteAnalysisCache`, `ValueDependencyLog`, `PhpDocTypeQualifier` |
| `Latte\Bridge\PhpFactsCache` | caching walks per file across runs | **yes**: Latte discovery types |

## Cost

Measured 2026-11-24, PHP 8.4, PHPStan 2.3.7, one process, the summary build alone (`SummaryStore::ensureBuilt()`), on
a 32-core machine shared with another agent (the 1-minute load is given; counts do not depend on it).

**Synthetic tree** of the reference application's shape, regenerated by a script: 100 pages, each including
`template/init.php` (`require_once`, with a nested `maintenance.php` that exits and `require_once` of three function
libraries), `header.php` (with a nested `user_status.php` and a conditional top-level `return`), `menu.php`,
`footer.php`, four of seven `user_status_holder.php` (with a nested `project_logo.php`), and 0–3 of 30 content parts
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
`footer.php` 57, the most 349 (`content/new_publishing.php`, which reads by name).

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
level: `content/form_edit.php` (4,068 lines) takes 6.0–6.9 s a walk under that load, `reservations.php` 5.6–6.0 s,
`overview.php` 5.1–5.4 s, so the pages' level cannot drop below one such walk per sweep however many workers there
are; 16 workers do not beat 8. The sweeps cannot drop by reordering: a page's walk needs the exits of the files it
includes and gives them their entries, and a later include's entry depends on an earlier include's exit within the
same page (`menu.php` after `header.php`), so the first walk of a page in a cold build only produces provisional
entries whatever the order (a top-down first pass walks the page with no exits at all, which gives the later sites
the same provisional entries a bottom-up pass gives); levels walked top-down then bottom-up walk the pages as often.
What would remove the page's second walk is walking it in segments, the included files between them (a page stops
at an include, its entry is final once every site of it stopped there), see [follow-ups.md](follow-ups.md). Within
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
of the reference application on PHP 7.4 and 8.4 (260 and 257 walks, other entries of `template/project_logo.php` and
some overview parts, the same `phpVersion: 70400`), which is why the salt keeps the runtime's minor version. What is
left of an edit is the hashing of the universe, the salt and the container; a cold build still extracts every file's
facts, now in the workers, then walks as before.
