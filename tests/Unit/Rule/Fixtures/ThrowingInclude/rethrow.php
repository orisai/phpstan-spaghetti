<?php

try {
	throw new LogicException();
} catch (LogicException $e) {
	throw $e;
}
