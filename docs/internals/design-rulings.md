Maintainer documentation; the user-facing guide is ../../README.md.

# Design rulings

Decisions by the library's owner that bind every area. They are requirements, not descriptions of the current code:
where the code differs, the code is wrong or the migration is not finished. Each ruling names its date so a later one
can supersede it. Read this before designing or reviewing a rule, a finding or a change of the include model.

## Include model

- **An include runs in the including scope** (2026-11-24). An include is modelled as what PHP does: the included file
  runs in the scope of the including code at that point. Variables flow in with the types they have at the include;
  every assignment, new variable and `unset()` in the included file is visible at the include site afterwards. An
  include inside a function or method uses that function's local scope, a top-level include the global one. Functions
  and classes the included file declares are global.
- **Include paths** (2026-11-24). Constant-foldable paths (`__DIR__ . '/x.php'`, constants, literal concatenation)
  resolve statically. A variable in the path may still hold literal strings that can be modelled: a finite set of
  constant strings resolves each string, and the result is their union. A path that cannot be resolved to specific
  files is reported as not discoverable. Such a path breaks the closed-scope assumption, an assumption of the package,
  and is documented as such.
- **Entry points** (2026-11-24, confirmed). A file with no include site anywhere is an entry point, accessed
  directly. A file with at least one include site is include-only. Documented limitation for now: "an included file
  means that it is not accessed directly". A way to declare a file as both is future work.
- **Unresolvable paths** (2026-11-24, confirmed). A path that cannot be resolved is reported as not discoverable; it
  breaks the closed-scope assumption, and the documentation says so.

## Typing included files

- **The header is the included file's contract** (2026-11-25, supersedes "Header and forwarding" and "Header or site
  precedence is configurable" of 2026-11-24). Owner: "I guess it will be simpler to treat the phpdoc type similarly to
  method param type and throw away the headerPrecedence: site option. My intention with the site source was to narrow
  accepted types to the ones we really work with and remove dead code by removing code for types that never happen.
  But that will have to go through different rules and we will work on it some other day (the same logic applies to
  Latte files, functions and methods)." A PHPDoc at the top of an included file may declare its variables; like a
  method's parameter types, inside the file a declared variable has the declared type, and every include site must
  pass a subtype. `orisai.spaghetti.headerPrecedence` and its `site` mode are removed (no alias: nothing is
  released). A header does not change what the including file sees afterwards unless the file writes the variable.
  Narrowing to the types really passed and dead code for types that never arrive are future work, for templates,
  functions and methods alike ([follow-ups.md](follow-ups.md)).
- **Variables no header declares are forwarded** (2026-11-24, unchanged by the ruling above). Every variable the
  header does not declare is forwarded with the type available at the include. Several includers give the union; a
  variable that does not exist at all sites is possibly undefined.
- **A header variable possibly undefined at a site is reported** (2026-11-24). The header makes the variable certain
  inside the file; where a site may not define it, that is reported under a weaker "possibly" identifier
  (`headerVariablePossiblyUndefined`) than where a site does not define it at all (`headerVariableUndefined`). This is
  the owner's standing rule of the sibling: possibly undefined is always reported, under a weaker identifier than the
  certain case; conditional means maybe.
- **PHPStan's `varTag.nativeType` on a header is not reported** (2026-11-24, kept). Forwarded types are PHPDoc types
  over a native `mixed`; the package suppresses PHPStan's native-type check of a header, and the header rule
  reports the conflicts.
- **`unset()` in an included file is modelled exactly** (2026-11-24; route accepted 2026-11-25). After the include the
  variable is undefined, or possibly undefined when the unset is conditional or the file maybe runs. Owner: "Internal
  handler. We could also widen to never, in case the handler does not work." Accepted on 2026-11-25 in place of the
  internal handler: the public `IssetExpr` route removes the variable, and where removing it does not work it is
  `never` (a read is an error), never `mixed` and defined.
- **A possibly undefined forwarded variable may stay `mixed`** (2026-11-24, confirmed 2026-11-25). Owner: "Try to find
  a workaround. If not possible, document limitation and accept it." PHPStan types every possibly undefined variable at
  the top level of a file as `mixed` (and so does narrowing it); no workaround keeps narrowing working, so this is a
  documented limitation of PHPStan.
- **Fallback when forwarding is not feasible** (2026-11-24). If forwarding undeclared variables into PHPStan's own
  analysis is not feasible, the owner accepts: the header is required for every variable the file reads, missing and
  too narrow declarations are reported, and a fixer generates and updates the header from the include sites. Then
  both the analysis and the fixer process files in include order (an including file before the files it includes);
  otherwise fixing one file breaks another and many passes are needed.

## Cross-file analysis

- **Entry types up front** (2026-11-24). The entry types of each file are computed up front, in PHPStan's main process,
  and cached. They follow include chains of realistic depth, for example `template/init.php -> template/header.php ->
  template/menu.php -> content/form_edit.php -> content/form_reporting.php -> template/footer.php`.
- **Cycles** (2026-11-24, confirmed). Through `include_once` and `require_once` a back edge is "already included", a
  no-op at runtime. Only a cycle through plain `include` or `require` is reported, by a rule, and files on such a cycle
  are skipped by the tracing.
- **`_once` is path-dependent** (2026-11-24, confirmed). Whether a `_once` file runs at a site depends on the path: it
  "maybe runs here" unless the trace proves a first or a repeated include. When it is the only include site of that
  file, it is assumed to run. Both are documented assumptions.
- **Adoption waits for build performance** (2026-11-25). The package is adopted in the reference application only once
  the cost of the summary build is settled.

## Acceptance

- **Tests pin PHP's real behaviour** (2026-11-24). Tests execute real includes and pin what PHP does, as the ground
  truth the model follows: the header PHPDoc; passing variables into an included file; how the included file changes
  the including site's variables (plain assignment, new variables, `unset()`, objects, references); return values
  (`return` in the included file; `1` by default; `true` for a repeated `_once`; `false` and a warning for a failed
  `include`, a fatal error for a failed `require`); terminating calls (`exit()` and never-returning calls in the
  included file end the including path too); includes inside conditions, loops and functions.

## Dependencies

- **The tracing engine of orisai/phpstan-nette, for now** (2026-11-24). The package may rely on the tracing engine of
  `orisai/phpstan-nette` (its framework-neutral `src/Tracing` core, summaries, scripts, the scope-based value typing,
  its caches). The dependency is temporary (confirmed 2026-11-24): the tracing core will be extracted into its own
  package. Every use of
  phpstan-nette stays behind a thin seam, one namespace of this package that touches it.
