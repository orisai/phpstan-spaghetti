<?php

if ($flag) {
	throw new LogicException();
}

throw new RuntimeException();
