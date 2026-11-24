<?php
/**
 * @var int $a
 * @var list<\stdClass> $b
 * @var \ArrayObject<int, string> $c
 * @var array{id: int, name?: string} $d
 */


\PHPStan\Testing\assertType('int', $a);
\PHPStan\Testing\assertType('list<stdClass>', $b);
\PHPStan\Testing\assertType('ArrayObject<int, string>', $c);
\PHPStan\Testing\assertType('array{id: int, name?: string}', $d);
