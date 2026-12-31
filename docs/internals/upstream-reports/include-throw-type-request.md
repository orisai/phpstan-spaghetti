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
