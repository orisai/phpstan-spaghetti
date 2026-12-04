<?php

namespace Other\Place;

use Tests\OriPhpstan\Spaghetti\Unit\Summary\Fixtures\Zoo\Model\Box;
use Tests\OriPhpstan\Spaghetti\Unit\Summary\Fixtures\Zoo\Model\Facade as F;
use Tests\OriPhpstan\Spaghetti\Unit\Summary\Fixtures\Zoo\Model\ProjectFormFacade;
use Tests\OriPhpstan\Spaghetti\Unit\Summary\Fixtures\Zoo\Model\Suit;

/**
 * @template T of F
 * @param T $template
 * @param array<int, string> $map
 * @phpstan-type Tree array<Tree>|ProjectFormFacade|null
 */
function zoo($template, array $map, int $int): void
{
	/** @var ProjectFormFacade $exact_object */
	$exact_object = null;
	/** @var Box<ProjectFormFacade> $exact_generic */
	$exact_generic = null;
	/** @var array{id: int, facade: ProjectFormFacade, tags?: list<non-empty-string>} $exact_shape */
	$exact_shape = null;
	/** @var ProjectFormFacade|Box<ProjectFormFacade>|null $exact_union */
	$exact_union = null;
	/** @var F&ProjectFormFacade $exact_intersection */
	$exact_intersection = null;
	/** @var callable(ProjectFormFacade, int=): Box<ProjectFormFacade> $exact_callable */
	$exact_callable = null;
	/** @var \Closure(F): ?ProjectFormFacade $exact_closure */
	$exact_closure = null;
	/** @var class-string<ProjectFormFacade> $exact_class_string */
	$exact_class_string = null;
	/** @var Suit::Hearts $exact_enum_case */
	$exact_enum_case = null;
	/** @var Suit $exact_enum */
	$exact_enum = null;
	/** @var Box::LIMIT $exact_class_constant */
	$exact_class_constant = null;
	/** @var 'a'|'b'|3|4.5|true $exact_literals */
	$exact_literals = null;
	/** @var non-empty-string $exact_non_empty_string */
	$exact_non_empty_string = null;
	/** @var non-empty-list<int<0, max>> $exact_non_empty_list */
	$exact_non_empty_list = null;
	/** @var non-empty-array<string, F> $exact_non_empty_array */
	$exact_non_empty_array = null;
	/** @var numeric-string|lowercase-string $exact_accessory */
	$exact_accessory = null;
	/** @var iterable<int, ProjectFormFacade> $exact_iterable */
	$exact_iterable = null;
	/** @var object{facade: ProjectFormFacade} $exact_object_shape */
	$exact_object_shape = null;
	/** @var key-of<array{a: 1, b: 2}> $exact_key_of */
	$exact_key_of = null;
	/** @var value-of<array{a: 1, b: Suit::Spades}> $exact_value_of */
	$exact_value_of = null;
	/** @var ($int is positive-int ? ProjectFormFacade : null) $mapped_conditional */
	$mapped_conditional = null;
	$mapped_this = (new Box())->self();
	$mapped_static = Box::create();
	$mapped_template = $template;
	/** @var Tree $mapped_recursive */
	$mapped_recursive = null;
	/** @var list<Tree>|int $mapped_recursive_member */
	$mapped_recursive_member = null;
	$exact_map = $map;
	capture();
}
