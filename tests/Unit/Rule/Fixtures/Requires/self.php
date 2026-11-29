<?php
if (rand(0, 1) === 1) {
	$project = 1;
}

echo $_GET['x'] ?? $project;
