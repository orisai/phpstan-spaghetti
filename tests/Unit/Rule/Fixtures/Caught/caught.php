<?php
/**
 * @orisai-spaghetti-var-out int $late
 */
if (rand(0, 1) === 1) {
	try {
		throw new LogicException();
	} catch (RuntimeException $e) {
	}
}

if (rand(0, 1) === 1) {
	try {
		throw new UnexpectedValueException();
	} catch (RuntimeException $e) {
	}
}

if (rand(0, 1) === 1) {
	try {
		try {
			throw new InvalidArgumentException();
		} catch (RuntimeException $e) {
		}
	} catch (LogicException $e) {
	}
}

if (rand(0, 1) === 1) {
	try {
		throw new RuntimeException();
	} finally {
		echo 'finally';
	}
}

if (rand(0, 1) === 1) {
	try {
		throw new Exception();
	} catch (RuntimeException | LogicException $e) {
	}
}

if (rand(0, 1) === 1) {
	try {
		throw new DomainException();
	} catch (RuntimeException | LogicException $e) {
	}
}

$late = 1;
