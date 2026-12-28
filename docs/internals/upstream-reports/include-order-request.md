Maintainer documentation; the user-facing guide is ../../../README.md. A feature request to post as a
phpstan/phpstan issue: the title below, then everything under "Body" as the issue text. The background is in
[phpstan-upstream.md](../phpstan-upstream.md#a-hook-in-phpstan-for-includes).

# Title

Let an extension type an `include`, and analyse some files after others with the data collected from them

# Body

### Feature request

An included script runs in the scope of its includer, and the includer goes on with what the script left there. PHPStan
analyses each file on its own, from an empty scope, in any order, so an extension that follows variables through
includes has to infer the including files itself before the analysis starts. PHPStan then infers the same files again.
Two extension points would make that second inference unnecessary. Checked in 2.4.1.

**1. The result of an include.** `IncludeHandler` returns `mixed` and the scope after `afterExtractCall()`. An extension
asked first could give both:

```php
interface IncludeExpressionExtension
{
    /** null: PHPStan's own result */
    public function processInclude(Include_ $include, string $file, Scope $scope, IncludeProcessor $processor): ?IncludeResult;
}

interface IncludeProcessor
{
    /** Infers the statements of $file from $scope, with no rules called: the final scope, the returned type, whether it always ends. */
    public function process(string $file, Scope $scope): IncludeResult;
}
```

**2. Files analysed after others.** An extension names the files whose analysis needs data of other files. They are
analysed once the other files are done, from a scope the extension builds from the collected data:

```php
interface DeferredFileExtension
{
    /**
     * @param list<string> $analysedFiles
     * @return list<string> the files analysed after all the others
     */
    public function getDeferredFiles(array $analysedFiles): array;

    /** The scope the file's analysis starts with, null for an empty one. */
    public function getInitialScope(string $file, Scope $emptyScope, CollectedDataNode $collected): ?Scope;
}
```

Where it would fit:
- `AnalyserRunner::runAnalyser()` would schedule the files in two groups, the second after the first one is finished;
  without such an extension there is one group, as now;
- the workers of the second group need the first group's collected data;
- `FileAnalyser::analyseFile()` creates the scope of the file with `ScopeFactory::create()` and would ask the extension;
- the result cache has to analyse a deferred file again when its initial scope changes. A value dependency
  (`ResultCacheValueExtension`) can say so, if it is compared after the first group.

Two groups are enough where a deferred file is included by files of the first one, directly or through other included
files, because the first extension point infers the whole chain while the first group is analysed.

### Use case

Applications whose pages are scripts: a page includes a header, a few templates and a footer, which read the page's
variables. Without the includer's scope every variable in a template is undefined, and every variable a script defines
is unknown to the page. The first point alone gives a page what its includes define. The second one gives a template the
types it is included with, so that errors inside it can be reported.

### What extensions must do today

- infer every including file with the internal `NodeScopeResolver::processFileNodes()` before the analysis, from a
  `ResultCacheMetaExtension`, which is deprecated and the only code called once before the workers start;
- store the scopes of the include sites on the disk for the workers;
- insert marker statements after every include and at the start of every included file through an own parser, and handle
  them with an own statement handler, because neither the include expression nor the initial scope can be given.

Collectors cannot replace it: their data is available at the end of the run, when the included files were already
analysed without it. Using the data of the previous run would make the first run report different errors than the
second.

The large scripts are inferred twice. In one application they are a hundred scripts, and inferring them before the
analysis takes over a tenth of the CPU time of the whole first run.
