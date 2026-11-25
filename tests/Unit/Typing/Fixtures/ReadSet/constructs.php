<?php

\PHPStan\Testing\assertType('true', isset($isset));
\PHPStan\Testing\assertType('true', empty($empty));
\PHPStan\Testing\assertType("'coalesce'", $coalesce ?? 'default');
\PHPStan\Testing\assertType("array{compacted: 'compacted'}", compact('compacted'));
\PHPStan\Testing\assertType("'interpolated'", "$interpolated");
\PHPStan\Testing\assertType("'braced'", "{$braced}");
\PHPStan\Testing\assertType("'heredoc'", <<<TEXT
$heredoc
TEXT);
\PHPStan\Testing\assertType("'r'", end($reference));
\PHPStan\Testing\assertType("array{'used'}", array_map(function () use ($used) {
	return $used;
}, [1]));
\PHPStan\Testing\assertType("array{'arrow'}", array_map(fn () => $arrow, [1]));
\PHPStan\Testing\assertType("'called'", $callback());
