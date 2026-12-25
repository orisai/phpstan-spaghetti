<?php
/** @var int $either */
echo $either;
extract(get_defined_vars());
include $_GET['file'];
