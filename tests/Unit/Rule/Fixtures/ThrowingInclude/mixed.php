<?php

if (rand(0, 1) === 1) {
	exit;
}

throw new RuntimeException();
