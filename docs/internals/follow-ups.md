Maintainer documentation; the user-facing guide is ../../README.md.

# Follow-ups

What is not built, in the order it should be built. Each item names what exists to build on.

1. **Cold build time.** Each page is walked once and each included file once per context
   ([architecture.md](architecture.md#segment-wise-walks-2026-11-25)): 7.3 s (PHP 8.4 without `pcov`) to 11 s (with it)
   and 8.7 s (PHP 7.4) with 8 workers on the reference application, throughput-bound. What remains:
   - fewer contexts of the shared templates (`user_status_holder.php` 51, `header.php` 41, `menu.php` 38): a context is
     the read set's variables, and a read set is every name a file mentions; names a file always assigns before reading
     them do not matter to its walk (a definite-assignment pass over the top level would drop them);
   - without an up-front pass: a hook in PHPStan ([phpstan-hook-proposal.md](phpstan-hook-proposal.md)), or headers
     declaring every variable an include-only file reads (the entry is the header; the exits could then be computed
     lazily in PHPStan's workers through the same contexts).
2. **Inline `@var` on a forwarded variable** (settled 2026-11-25: kept as it is). PHPStan's `varTag.type` compares an inline `@var`
   with the variable's PHPDoc type. Since the header is the contract (2026-11-25), a variable the header declares has
   the declared type inside the file, so an inline `@var` there is compared with the header type (case a, quiet).
   Still reported (case b): `/** @var list<int> $ids */` on a variable no header declares, forwarded with the exact
   array an include site built (`array{1758, 3072}`), and the same in the includer after the include for a variable
   the included file wrote (pinned by `Integration\TrialTest`: one finding of each). Forwarding a generalized type
   (`list<int>`) would silence them at the cost of precision; a header declaring the variable silences them per file.
3. **What a file reads, remaining** (2026-11-25). The value-read set behind `headerVariableUnused`
   ([architecture.md](architecture.md#overview), "What the file reads") counts a read after the file's own assignment
   (`$x = 1; echo $x;` reads `$x`), so such a header tag is not reported; the definite-assignment pass of item 1 would
   drop it, from the read set and the contexts alike. `assert($string)` of a variable holding code (PHP 7 evaluates
   it) is not read by name.
4. **Include resolution, remaining.** Constants defined in bootstrap files or outside the analysed paths, and class
   constants inherited from a parent or an interface (`parent::`, `static::` of a subclass), resolve only through the
   scope: they work as edges the walks find (one more graph round), not in the constant table.
5. **Path-following through calls** (needs the sibling's `Composer::invokeScript()`, wired through
   `OriPhpstan\Spaghetti\Seam\`): an include in a function called from a script — the caller's `_once` flags,
   `global` variables of the caller's global scope, writes through `global`; `chdir()` and `set_include_path()`
   followed along the path; members of `$this` in a file included in a method (needs the file analysed in the class,
   like a trait; internal API).
6. **Context sensitivity, remaining.** Exits are per site (2026-11-25); the `_once` flags of a maybe-included file
   still lose the correlation between the branches (an `include_once` after a conditional one leaves its variables
   possibly assigned), and an include-only file is analysed once, with the union of its contexts.
7. **Header kept on an assignment.** A first statement assigning a variable its doc names keeps the whole doc, so the
   other variables it declares are applied after the include sites' types, by that statement, and the exit sees them
   as written by the file. Splitting such a doc into the assignment's tags and the header's would keep the header out
   of the exit.
8. **Cycles, remaining.** A plain back edge of a cycle that also has a `_once` edge is not followed: its value is
   `mixed`, it changes nothing and gives its target no context.
9. **Return direction, remaining.** References created by the included file are not linked at the include site; an
   include inside a larger expression (`if ((include 'x.php') === false)`) applies its value only.
10. **Fixer and ordering.** Not required by the chosen design. If wanted as documentation of the contract: generate or
   update the header from the summaries, in include order, as a PHPStan fixable error on the header.
11. **Narrowing to the types really passed** (owner, 2026-11-25: "some other day"). The site mode removed on
   2026-11-25 was meant to narrow accepted types to the ones the code really works with and to remove dead code for
   types that never arrive. That needs rules of its own (a header type wider than every site's type, a branch for a
   type no site passes), and the same logic applies to Latte templates, functions and methods; the summaries' entries
   (the union of the sites' types) are what such rules would compare against.
12. **Entry-point declaration.** A way to declare a file as both included and directly accessed (a PHPDoc tag or a
   configured list).
13. **Extraction of the tracing core.** When the sibling's `src/Tracing` and the generic parts of `src/Support` move to
    their own package, replace the `orisai/phpstan-nette` requirement with it; only `OriPhpstan\Spaghetti\Seam\`
    changes (`AnalysisRuntime` today). `ScopeValueTyper` and `PhpFactsCache` would have to move out of `Latte\Bridge`
    first if this package is to use them.
14. **CI.** A GitHub workflow running `make tests` with each profile (`php74`, `lowest`, `php74-lowest`), and a guard
    failing on a PHPStan release newer than the newest one checked, as the sibling has.
    Every vendor directory links the live checkout of the sibling (a path repository with `symlink: true`), so the
    tests here run against whatever the sibling's working tree holds: on 2026-11-25 `CombinedExtensionsTest` failed on
    the lowest profile while the sibling was mid-edit (an internal type error in its `ComponentAddExtractor`). Proposal:
    install the sibling as a copy (`symlink: false`, refreshed by `make update`/`make profile`) or pin a commit, so a
    run depends only on an installed version.
15. **For the sibling, orisai/phpstan-nette** (not changed here; this package no longer uses its salt).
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
