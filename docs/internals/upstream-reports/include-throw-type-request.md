Maintainer documentation; the user-facing guide is ../../../README.md. A feature request to post as a
phpstan/phpstan issue: the title below, then everything under "Body" as the issue text. The background is in
[phpstan-upstream.md](../phpstan-upstream.md#an-extension-cannot-give-an-include-a-throw-type).

# Title

Let an extension say what an `include` throws

# Body

### Feature request

`IncludeHandler` gives every include one implicit throw point, whatever the included file does. `TryCatchHandler` sends
an implicit throw point into each catch without a matching explicit one, so every catch around an include is reachable
with the scope from before the include. The dynamic throw-type extensions are asked for calls only. Checked in 2.4.1:

```php
<?php // main.php

$a = 1;
try {
	$a = 'before';
	require __DIR__ . '/throws.php';   // <?php throw new RuntimeException();
} catch (LogicException $e) {
	\PHPStan\dumpType($a);             // 'before', but the catch cannot run
}

try {
	require __DIR__ . '/exits.php';    // <?php exit(1);
} catch (Throwable $e) {
	\PHPStan\dumpType($e);             // Throwable, but the catch cannot run
}
```

The request: an extension asked for an include as the others are for a call:

```php
interface DynamicIncludeThrowTypeExtension
{
    /** null: PHPStan's implicit throw point; never: nothing is thrown */
    public function getThrowTypeFromInclude(Include_ $include, Scope $scope): ?Type;
}
```

`IncludeHandler` would create an explicit throw point of the type in place of the implicit one, or none for `never`.
Without an extension nothing changes.

### Use case

An extension that follows includes knows what the included file throws. It can already give the include the type `never`
through an `ExpressionTypeResolverExtension`, which ends the path after it, but PHPStan still walks each catch around
it. Code in such a catch is analysed with variables that never get there.

### The variables in the catch

A file shares its variables with the including code, so a `catch` around the include should also see what the file wrote
before it threw:

```php
<?php // main.php

$a = 1;
try {
	require __DIR__ . '/writes.php';   // <?php $a = 'text'; throw new RuntimeException();
} catch (RuntimeException $e) {
	\PHPStan\dumpType($a);             // 1, PHP has 'text'
}
```

The extension could return the types of the variables at the throw together with the type of the exception; the scope of the
throw point would be the one before the include with these types.

A `@throws` above the statement (`/** @throws RuntimeException */ require …;`) sets the thrown type today, but not from
an extension, not for an include inside a larger statement, and not the variables.
