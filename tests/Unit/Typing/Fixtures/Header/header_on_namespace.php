<?php
/** @var \DateTimeInterface $when */
namespace Header\OnNamespace;
use DateTime;
\PHPStan\Testing\assertType('DateTimeInterface', $when);
echo DateTime::class;
