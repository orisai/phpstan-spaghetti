Maintainer documentation; the user-facing guide is ../../../README.md. A bug report to post as a phpstan/phpstan issue:
the title below, then everything under "Body" as the issue text. The background is in
[phpstan-upstream.md](../phpstan-upstream.md#a-global-keeps-its-type-across-a-call-that-writes-it).

# Title

A global variable keeps its type after a call of a function that writes it

# Body

### Bug report

A function can change a variable of the top level through `global` or `$GLOBALS`. PHPStan goes on with the type from
before the call and reports conditions that are not always false or true. Checked in 2.4.1 at level 9:

```php
<?php

function set(): void
{
	global $x;
	$x = 'text';
}

function drop(): void
{
	unset($GLOBALS['x']);
}

$x = 1;
set();
if ($x === 'text') {  // Strict comparison using === between 1 and 'text' will always evaluate to false.
	echo 'set';       // runs
}

$x = 1;
drop();
if (isset($x)) {      // Variable $x in isset() always exists and is not nullable.
	echo 'still set'; // does not run
}
```

### Expected

No finding on the two conditions. Two ways to get there:

1. PHPStan knows which globals a function writes and forgets the type of those after a call at the top level. It would
   need the names from the body of each function called;
2. an extension point asked after a call at the top level, which returns the variables the call may have changed, with
   their types:

```php
interface CalledGlobalsExtension
{
    /** @return array<string, Type|null> the globals the call may write; null: undefined after it */
    public function getWrittenGlobals(CallLike $call, Scope $scope): array;
}
```

### Use case

Applications whose pages are scripts keep their state in globals, and functions fill and reset them. An extension that
reads the called bodies knows the values, but has no way to give them to the scope, so its own findings would contradict
those of PHPStan on the next line.
