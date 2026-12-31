Maintainer documentation; the user-facing guide is ../../../README.md. A bug report to post as a phpstan/phpstan issue:
the title below, then everything under "Body" as the issue text. The background is in
[phpstan-upstream.md](../phpstan-upstream.md#a-file-dependency-is-hashed-from-the-disk-in-editor-mode).

# Title

Editor mode does not re-analyse the files depending on the edited one through `trackFileDependency()`

# Body

### Bug report

With `--tmp-file` and `--instead-of`, a file whose rule declared a dependency by `DependencyTracker::trackFileDependency()`
on the edited file keeps its old errors from the result cache. After the same edit is saved, it is analysed again.
Checked in 2.4.1.

`rule.php`, a rule on calls that reads the file of the called function:

```php
<?php

use PhpParser\Node;
use PHPStan\Analyser\DependencyTracker;
use PHPStan\Analyser\Scope;
use PHPStan\Reflection\ReflectionProvider;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;

/** @implements Rule<Node\Expr\FuncCall> */
final class CallsEchoingRule implements Rule
{
	private ReflectionProvider $provider;

	public function __construct(ReflectionProvider $provider)
	{
		$this->provider = $provider;
	}

	public function getNodeType(): string
	{
		return Node\Expr\FuncCall::class;
	}

	public function processNode(Node $node, Scope $scope): array
	{
		if (!$node->name instanceof Node\Name || !$this->provider->hasFunction($node->name, $scope)) {
			return [];
		}

		$file = $this->provider->getFunction($node->name, $scope)->getFileName();
		if ($file === null || !$scope instanceof DependencyTracker) {
			return [];
		}

		$scope->trackFileDependency($file);

		return strpos((string) file_get_contents($file), 'echo') === false
			? []
			: [RuleErrorBuilder::message('Calls a function in a file with echo.')->identifier('test.echo')->build()];
	}
}
```

`src/show.php`:

```php
<?php

function show(): void
{
	echo 'x';
}
```

`src/page.php`:

```php
<?php

show();
```

`edited.php`, the unsaved `src/show.php`:

```php
<?php

function show(): void
{
}
```

`phpstan.neon`:

```neon
parameters:
	level: 0
	paths: [src]
rules:
	- CallsEchoingRule
```

```sh
vendor/bin/phpstan analyse -a rule.php -vv
# src/page.php:3 Calls a function in a file with echo.

vendor/bin/phpstan analyse -a rule.php -vv --tmp-file edited.php --instead-of src/show.php
# 1 file will be reanalysed.
# src/page.php:3 Calls a function in a file with echo.

cp edited.php src/show.php
vendor/bin/phpstan analyse -a rule.php -vv
# 2 files will be reanalysed.
# no errors
```

### Expected

The editor run analyses `src/page.php` again and reports nothing, as the run after saving does.

### Cause

`ResultCacheManager` takes the replacement into account for the exported nodes (`$this->fileReplacements`), but
`FileResultCacheValueExtension::getValue()` hashes the path in its key, which is the file on the disk. Its hash is the one
in the result cache, so the dependents are not analysed again. By reading the code,
`DirectoryResultCacheValueExtension` behind `trackDirectoryDependency()` hashes the files on the disk too.

Hashing the content of the temporary file for the replaced path in these extensions would be enough. The shared
`FileContentHasher` should stay as it is: the source locators store what they read from the path under its hash.
