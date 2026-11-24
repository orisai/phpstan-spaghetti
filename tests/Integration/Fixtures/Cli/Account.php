<?php

#[Attribute]
final class AccountMarker
{

}

#[AccountMarker]
final class Account
{

	/** @var string */
	#[AccountMarker]
	public $name = '';

}
