<?php
/** @var DateTime $when */
declare(strict_types = 1);
namespace Header\BeforeNamespace;
use DateTime;
\PHPStan\Testing\assertType('DateTime', $when);
