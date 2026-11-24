Maintainer documentation; the user-facing guide is ../../README.md.

# Follow-ups

What is not built, in the order it should be built. Each item names what exists to build on.

1. **Decisions open for the owner** (behaviour kept until decided):
   - `unset()` in an included file widens the variable to `mixed` but leaves it defined (no public API removes a
     variable; the internal `StmtHandler` route of the spike can);
   - possibly undefined forwarded variables are `mixed` at the top level (PHPStan's own behaviour);
   - a header variable possibly undefined at a site is made certain, unreported;
   - `varTag.nativeType` on a header: since the header is applied before the forwarded types (ruling of 2026-11-24),
     PHPStan no longer reports it there; whether `HeaderTypeRule` should report a native conflict instead.
2. **Performance and caching.** Measured on a synthetic tree of the reference application's shape (see
   [architecture.md](architecture.md#cost)): quadratic in the pages, not usable at the application's size yet. First
   forward only the variables an included file (or a file it includes) reads. Then: the builder walks every file of
   the include graph in every round (at most 8) in the main process and parses each file three times (constants,
   graph, walk) besides PHPStan's own parse:
   share the parse (the sibling's `SharedRichParser`), walk only what a changed summary affects (a worklist instead of
   whole rounds), cache walks per file under the file's source and entry digest, salt the summaries with the PHPStan
   configuration (`PhpstanConfigSalt`), prune old summary files.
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
