Maintainer documentation; the user-facing guide is ../../../README.md. A feature request to post as a
phpstan/phpstan issue: the title below, then everything under "Body" as the issue text. The background is in
[phpstan-upstream.md](../phpstan-upstream.md#a-maybe-defined-variable-at-the-top-level-reads-as-mixed).

# Title

Let an extension say that no unknown variable exists at the top level of a file

# Body

### Feature request

A variable a script assigns on some paths only is `mixed` at the top level, also after `isset()`. In a function it keeps
its type. Checked in 2.4.1:

```php
<?php

if (rand(0, 1) === 1) {
	$limit = 10;
}

\PHPStan\dumpType($limit ?? null);  // mixed
if (isset($limit)) {
	\PHPStan\dumpType($limit);      // mixed~null
}

function inFunction(): void
{
	if (rand(0, 1) === 1) {
		$limit = 10;
	}

	\PHPStan\dumpType($limit ?? null);  // 10|null
	if (isset($limit)) {
		\PHPStan\dumpType($limit);      // 10
	}
}
```

`MutatingScope::getVariableType()` returns `mixed` for a maybe defined variable where `canAnyVariableExist()` holds, as
at the top level of every file. That is right for a file something else may include: the variable may come from the
includer. It is not for a script that is only run on its own, nor where an extension knows what the includers define.

The request: an extension that says so for a file:

```php
interface TopLevelScopeExtension
{
    /** Whether the file starts with exactly the variables its scope has, as a function does. */
    public function isClosed(string $file): bool;
}
```

`canAnyVariableExist()` would then be false at the top level of that file until an `extract()` or an include, as in a
function. Without an extension nothing changes.

### Use case

Applications whose pages are scripts. After the first `isset($limit)` or `$limit ?? 10` the rest of the page is analysed
with `mixed`, so no wrong argument, method or offset is found there. An extension that knows the entry scripts of the
application, or follows its includes, can tell which files are closed.

An `ExpressionTypeResolverExtension` cannot do it: a read of a variable does not ask one, and the narrowing after
`isset()` starts from the same `mixed`.
