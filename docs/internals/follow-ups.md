Maintainer documentation; the user-facing guide is ../../README.md.

# Follow-ups

What the slice does not build, in the order it should be built. Each item names what exists to build on.

1. **Full include resolution.** Paths of user constants (`define()` in an analysed or bootstrap file) resolved without
   a scope, so the graph sees them (the rule sees them through the scope already); `include_path` other than `.`;
   a finite-string variable resolved in the graph: today only the walk and the rule ask the scope, so an edge found
   only through a variable does not order the files — add it to the graph after the first round and re-sort.
   Measure on the reference application: 476 of its 479 sites fold syntactically.
2. **Cycles, remaining.** Done: `IncludeCycleRule` reports a site on a cycle of plain includes (strongly connected
   components of the plain edges); those files get no summary. Among the remaining files, a depth-first walk entered
   from the ordered files drops back edges: through `_once` they are no-ops (`true`, no effects, no entry for the
   target), and a plain back edge of a cycle that also has a `_once` edge only stops ordering the target, which then
   misses that site in its entry. Still missing: which `_once` edge of such a mixed cycle runs first depends on the
   path (item 3).
3. **`_once` path dependence.** "Maybe runs here" unless the trace proves a first or a repeated include on the path;
   the only site of a file is assumed to run. The value of a repeated `_once` is `true`, and its exit applies maybe.
   Needs path-sensitive tracing over the script (the sibling's `Composer::invokeScript()`), see the seam.
4. **Functions and local scope.** An include inside a function already uses its local scope; still missing: a function
   or method that contains an include and is called from a script (the include site's variables are the function's,
   but its definedness depends on the call), `global` statements in the included file, `$this` in an include inside a
   method, `static` variables.
5. **Return direction, completed.** `unset()` in the included file widens to `mixed` instead of making the variable
   undefined (no public API removes a variable; the internal `StmtHandler` route of the spike can, and could replace the
   leave marker if the owner accepts it); references created by the included file (`$a = &$b`); an include used as an
   expression applies its value but not its writes; per-site exits instead of one context-insensitive exit (a variable
   reassigned to a type that differs between sites keeps the site's own type only when the file never writes it).
6. **Terminating includes.** A file that always ends the script already ends the including path, and a file ending
   on some paths gives its exit from the returning paths. Still missing: the include type of a file that may be
   missing, `false` and a warning for `include`, a fatal error (`never`) for `require`.
7. **Header and forwarding.** Open for the owner: a header variable possibly undefined at a site (it is made certain
   today, unreported); PHPStan's own `varTag.nativeType` on the header with `reportAnyTypeWideningInVarTag` (hand it
   over to `HeaderTypeRule`?); possibly undefined forwarded variables are `mixed` at the top level (PHPStan's own
   behaviour). A header on a first statement that is an assignment (`/** @var Foo $x */ $x = …;`) stays a plain `@var`
   of that statement and is not narrowed by the sites.
8. **Fixer and ordering.** Not required by the chosen design. If wanted as documentation of the contract: generate or
   update the header from the summaries, in include order (the builder's order), as a PHPStan fixable error on the
   header or a separate command.
9. **Entry-point declaration.** A way to declare a file as both included and directly accessed (a PHPDoc tag or a
   configured list); such a file starts with its sites' variables only maybe, plus nothing for the direct access.
10. **Performance and caching.** The builder walks every file of the include graph in every round (at most 8) in the
    main process, and each file is parsed by PHPStan again: share the parse (the sibling's `SharedRichParser`), walk
    only what a changed summary affects (a worklist instead of whole rounds), cache walks per file under
    the file's source and entry digest, salt the summaries with the PHPStan configuration (`PhpstanConfigSalt`), run
    `bootstrapFiles` before the build (`BootstrapFilesLoader`), prune old summary files. Measure on the reference
    application before and after.
11. **Extraction of the tracing core.** When the sibling's `src/Tracing` (and the generic parts of `src/Support`)
    moves to its own package, replace the `orisai/phpstan-nette` requirement with it; only the `Tracing\` namespace of
    this package changes. `ScopeValueTyper` and `PhpFactsCache` would have to move out of `Latte\Bridge` first if this
    package is to use them.
12. **CI and profiles.** A GitHub workflow, a PHP 7.4 profile running the tests (today only `make lint` covers PHP
    7.4, plus a one-off CLI run), the lowest dependency set, and a guard failing on a PHPStan release newer than the
    newest one checked, as the sibling has.
