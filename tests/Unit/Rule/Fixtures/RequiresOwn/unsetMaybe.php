<?php
echo $title;
if (rand(0, 1) === 1) {
	unset($title);
}

echo $title;
