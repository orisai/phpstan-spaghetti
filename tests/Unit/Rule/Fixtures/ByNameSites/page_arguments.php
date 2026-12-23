<?php
use Tests\OriPhpstan\Spaghetti\Unit\Rule\Fixtures\ByNameSites\Arguments;

function argumentsOfMethods(Arguments $object, string $name): void
{
	$object->value($$name);
	Arguments::staticValue($$name);
	new Arguments($$name);
	include __DIR__ . '/needs.php';
	$object->reference($$name);
	include __DIR__ . '/needs.php';
}

function argumentOfAStaticMethod(string $name): void
{
	Arguments::staticReference($$name);
	include __DIR__ . '/needs.php';
}

/**
 * @param list<int> $rest
 */
function argumentBesideUnpackedOnes(Arguments $object, string $name, array $rest): void
{
	$object->value($$name, ...$rest);
	include __DIR__ . '/needs.php';
}
