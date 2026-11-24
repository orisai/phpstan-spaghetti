Maintainer documentation; the user-facing guide is ../../README.md.

# Architecture

How the types of an include site reach PHPStan's analysis of the included file, and back. The decisions it follows
are in [design-rulings.md](design-rulings.md); what is not built yet is in [follow-ups.md](follow-ups.md).

## Overview

1. **Include graph** (`Includes\IncludeGraphBuilder`, `IncludeGraph`). Every file of the universe (`%paths%` and
   `%analysedPaths%` through PHPStan's analyse file finder, `Summary\FileUniverse`) is parsed without PHPStan's
   visitors, and each `include`/`require` site is resolved by `Includes\IncludePathResolver`. A file with an include
   site is include-only, any other one is an entry point. `getOrder()` sorts includers before the files they include.
   Files on a cycle of plain includes (a strongly connected component of the plain edges) are left out and reported
   (`IncludeCycleRule`); a back edge through `_once` met by a depth-first walk from the ordered files is a no-op site
   (`getNoOpSites()`): its value is `true`, it has no effects and gives the target no entry. The store keeps both for
   the analysis, under the `graph` value dependency.
2. **Summaries, up front** (`Summary\SummaryBuilder`, `SummaryStore`). In include order, each file with an include
   site or included somewhere is walked by
   PHPStan's own `NodeScopeResolver::processNodes()` with a fresh scope, *with this extension active*, so the file
   starts with the entry the previous files gave it. The walk records the scope at every include site, at every
   top-level `return` and at the end of the file. A file's summary (`FileSummary`) is
   - its entry: the variables of all its include sites, the union of their types, certain only when every site has
     them;
   - its exit: the variables it writes (assigned or unset syntactically at the top level, or whose type or certainty
     differs between entry and end), with their type at the end, `null` for one it unsets; `null` when no path
     reaches the end or a `return`;
   - its include type: the union of its `return` values, `1` when the end is reachable, `never` when nothing returns;
   - its sites, for the header rule.

   An includer needs the exit of a file it includes *before* that file's entry is final (`header.php` then `menu.php`
   in one page: `menu.php`'s entry depends on `header.php`'s exit). The builder therefore repeats the walk of all files
   until the summaries stop changing (at most 8 rounds); the first round assumes an included file writes nothing.
   Types are kept as their precise description (`Summary\TypeDescriptions`) and resolved back with
   `TypeStringResolver`, so the main process, a worker and a warm run read the same strings.
3. **Seeding PHPStan's analysis** (`Typing\`). `SeedVisitor`, a rich-parser node visitor, inserts marker statements:

   ```php
   \OriPhpstan\Spaghetti\Typing\Seed::enter();                                   // before the first statement
   if (\OriPhpstan\Spaghetti\Typing\Seed::maybe()) { \OriPhpstan\Spaghetti\Typing\Seed::enterMaybe(); }
   include __DIR__ . '/header.php';
   \OriPhpstan\Spaghetti\Typing\Seed::leave();                                   // after every include statement
   if (\OriPhpstan\Spaghetti\Typing\Seed::maybe()) { \OriPhpstan\Spaghetti\Typing\Seed::leaveMaybe(); }
   \OriPhpstan\Spaghetti\Typing\Seed::end();                                     // after the last statement
   ```

   The markers are the same for every file of a source, so PHPStan's AST cache (keyed by the source) may share them;
   everything file-specific is read at analysis time. `SeedTypeSpecifyingExtension` (a static-method type-specifying
   extension, asked in the null context after the statement) answers `enter()` with the certain entry variables of
   `$scope->getFile()` and `enterMaybe()` with the possibly undefined ones, as overwriting sure types; merging the
   `if` with its empty else makes them possibly undefined. `leave()`/`leaveMaybe()` do the same with the exit of the
   include before them (the node carries it in an attribute). `IncludeTypeExtension` (an expression type resolver)
   types the include expression with the include type; `never` ends the statement, because PHPStan ends a statement
   whose expression is an explicit `never`. `SyntheticNodeIgnoreExtension` drops any error reported on a marker.
4. **Result cache.** The extensions declare value dependencies (`Summary\SummaryValueExtension`): an included file
   depends on `entry:<file>` (its entry and sites), an includer on `exit:<target>`. The values are digests of the
   summaries, so editing an includer re-analyses the files it includes, and editing an included file re-analyses its
   includers. `SummaryResultCacheMeta` (the deprecated meta extension, the only hook run once in the main process
   before the files go to the workers) builds the summaries and writes them to `%tmpDir%/orisai-spaghetti/` under a
   digest of the universe's contents and this package's source; a worker reads them from there (a forked worker
   inherits them) and rebuilds only when the digest differs.
5. **Rules.** `IncludeNotDiscoverableRule` reports an include the resolver cannot resolve;
   `HeaderTypeRule` reports a header `@var` type which does not accept a site's type.

## The spike: how site types reach PHPStan

Verified on PHPStan 2.3.6 and 2.3.7 (the newest installed), with the turbo extension active in the CLI runs
(`CliAnalysisTest`, PHP 8.4) and without it in the in-process tests and on PHP 7.4.

| Mechanism | Result | Evidence |
|---|---|---|
| File-level `@var` (PHPStan's own) | Works for one and several variables, separate doc blocks, generics and shapes, before or after `declare`, after inline HTML, before `use`, inside a namespace, on the first statement. A declared variable is certainly defined; an undeclared one is `mixed` and "might not be defined" (`variable.undefined`). Inside a function a `@var` does not define the variable (`*ERROR*`, `variable.undefined`, `varTag.variableNotFound`). A header overrides an earlier type of the variable. | `Spike\NativeHeaderTypeTest`, `NativeHeaderRulesTest`, `NativeHeaderVarTagRuleTest` |
| Marker statements + type-specifying extension (**chosen**) | Entry variables certain and possibly undefined, exit assignments, include value, `never` ends the including path, includes in functions use the local scope, chains of any depth; cold, warm, worker and main-process runs agree; editing an includer re-analyses exactly the included files. `unset()` cannot be expressed: the variable is widened to `mixed` instead. | `Typing\ChainTypeInferenceTest`, `Integration\CliAnalysisTest` |
| Marker statement + own `StmtHandler` (internal `phpstan.stmtHandler`) | Works too, and can `unset()` (`MutatingScope::invalidateExpression()`), but through internal API (`StmtHandler`, `MutatingScope::assignVariable()`, `InternalStatementResult`) and a custom `Stmt` class every rule and printer must tolerate. The result after `unset()` is the same `mixed` and maybe, see below. | `Spike\StmtHandler\StmtHandlerSeedingTest` |
| Expression type resolver for `Variable` + ignore extension | Rejected. A read gets the type, but narrowing does not: since 2.3.6 `isset()`, `??` and comparisons narrow from the scope state, which skips the resolvers (`$user !== null` gives `mixed~null`), and the variable stays possibly undefined. | `Spike\VariableResolver\VariableResolverSeedingTest` |
| Custom parser prepending a generated header | Works by construction (it is the first row), but needs file-specific content at parse time: replacing `defaultAnalysisParser` (internal service), defeating the source-keyed AST cache, and a parse that cannot declare dependencies (the sibling's "Parsers get no DependencyTracker"). Not prototyped; the chosen design makes it unnecessary. | — |
| Own `ExprHandler` for `Include_` (internal `phpstan.exprHandler`) | Not usable: handlers are matched by node class in registration order, and PHPStan's `IncludeHandler` is asked first; a handler registered in the configuration was never called. | one-off prototype on 2.3.7, not kept |

PHPStan behaviour the design has to live with:

- **A possibly undefined variable at the top level of a script is `mixed`** (`MutatingScope::getVariableType()`: any
  variable can exist there). Forwarded maybe-variables are therefore `mixed`, whatever the sites' types. Only a type
  resolver could restore the type, and it would lose it again on every narrowing (row 4).
- **After any include, any variable may exist** (`IncludeHandler` calls `afterExtractCall()`), inside functions too:
  an unknown name is maybe, and a possibly undefined variable is `mixed` from there on. Undoing it needs private scope
  state.
- **PHPStan does not invalidate known variables at an include**; without this extension, `$a = 1; include 'x.php';`
  keeps `$a` as `1` whatever the file does.
- **`__DIR__` and `__FILE__` are not constant strings** unless `usePathConstantsAsConstantString` is on, so
  `$scope->getType()` cannot resolve the usual paths; `IncludePathResolver` folds them itself, as PHPStan's
  `RequireFileExistsRule` does, and asks the scope only for the other parts.
- **Overwriting sure types also sets the native type.** Forwarded types are native for PHPStan: with
  `reportAnyTypeWideningInVarTag` a header is reported against them (`varTag.nativeType`), and
  `treatPhpDocTypesAsCertain: false` does not soften checks of forwarded variables.
- **`FileNode` copies the attributes of the first statement**, a marker, so the ignore extension checks the node kind.

## Typing design and what the developer sees

Forwarding works, so no header is required:

- An included file is analysed with the variables of its include sites. Nothing to write.
- A header is optional. `SeedVisitor` moves its doc comments from the first statement to a `Seed::header()`
  statement of their own before the `enter` markers (not from a first statement a `@var` may describe by itself: an
  assignment, `foreach`, `static`, `global`), so PHPStan applies the declared types first. `enter()` then overwrites a
  declared variable with the sites' type when the declared type accepts it, and leaves the declared type otherwise or
  when no site has the variable (ruling of 2026-11-24). A header variable possibly undefined at a site becomes certain
  with the sites' type. Errors on the header statement are kept (it is not a synthetic node). `HeaderTypeRule` (`orisai.spaghetti.headerTypeTooNarrow`) reports a declared
  type which does not accept a site's type, naming the including file (the tip names the line).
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

- `@api`: `StaticMethodTypeSpecifyingExtension`, `SpecifiedTypes`, `ExpressionTypeResolverExtension`,
  `IgnoreErrorExtension`, `ResultCacheValueExtension`, `DependencyTracker`, `ScopeFactory`, `ScopeContext::create()`,
  `NodeScopeResolver::processNodes()`, `TypeStringResolver`, `FileTypeMapper`, `Container`.
- Not covered by the backward compatibility promise (accepted as in the sibling's ruling of 2026-11-18): the tag
  `phpstan.parser.richParserNodeVisitor`; the services `currentPhpVersionRichParser`,
  `currentPhpVersionSimpleDirectParser` and `fileFinderAnalyse` (`FileFinder::findFiles()`); the deprecated
  `ResultCacheMetaExtension`.

## Assumptions

- **Closed scope.** Every include of a file is visible. An unresolvable path breaks it and is reported; a file included
  from outside the universe (another project, a dynamic path) gets nothing from there.
- **Include-only files are not accessed directly.** A file with an include site starts only with its sites' variables.
- **`_once` runs.** A `_once` include is treated like a plain one: it runs, its value is the file's.
- **Context-insensitive.** One entry per file, the union over the sites; the exit applies the same written variables at
  every site. A variable the file does not write keeps the including site's own type.
- **Working directory.** `./` and `../` paths resolve from `orisai.spaghetti.workingDirectory`, by default from the
  including file's directory; other relative paths from it and from the including file's directory, as PHP's
  `include_path` of `.` does.
- **Statement includes.** Only an include used as a statement applies the file's exit; one used as an expression gets
  its value.

## The seam to orisai/phpstan-nette

Only `OriPhpstan\Spaghetti\Seam\` names `OriPhpstan\Nette\` (`Architecture\SeamTest`). It holds
`AnalysisRuntime`, which the summary build calls first: in the main process the build runs from the result-cache
hook, before PHPStan loads its runtime stubs for PHP < 8 (`ReflectionAttribute` & co., which BetterReflection's
adapters extend) and before it runs `bootstrapFiles`. `AnalysisRuntime` loads both through phpstan-nette's
`Support\PhpstanRuntimeStubs` and `Support\BootstrapFilesLoader`, as the sibling's own pre-analysis build does. A
crash of exactly this kind on PHP 7.4 is pinned by `CliAnalysisTest` under `make tests-php74`.

The summaries themselves come from PHPStan's own walk, not from the sibling's tracing. What the next steps need:

| phpstan-nette class | Needed for | Nette/Latte-specific (blocks extraction) |
|---|---|---|
| `Tracing\Parse\SharedRichParser`, `RetainingParser` | one rich parse per file shared with PHPStan's cache (the builder parses every file again today) | no |
| `Tracing\Compose\Composer` (`invokeScript()`), `TraceHooks`, `Values`, `PathState`, `ConvergingState`, `Flow`, `Frame` | path-dependent `_once` (first or repeated include on a path), includes reached through function calls | no |
| `Tracing\Summary\MethodSummaries`, `SummaryBuilder`, `MethodSummary` | functions and methods containing includes, called from scripts | no |
| `Support\BootstrapFilesLoader`, `PhpstanRuntimeStubs` (used) | runtime stubs and bootstrap files before the main-process build | no (generic, under the sibling's `Support`) |
| `Support\PhpstanConfigSalt`, `FileHashes`, `SourceTreeDigest` | salting the summaries with the configuration | no (generic, under the sibling's `Support`) |
| `Latte\Bridge\Tracing\ScopeValueTyper` | a scope pass per body with its dependencies and a per-body cache, instead of the builder's own walk | **yes**: lives in `Latte\Bridge`, uses `LatteAnalysisCache`, `ValueDependencyLog`, `PhpDocTypeQualifier` |
| `Latte\Bridge\PhpFactsCache` | caching walks per file across runs | **yes**: Latte discovery types |
