<?php

if (rand(0, 1) === 1) {
	throw new RuntimeException();
}
