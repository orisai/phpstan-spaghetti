<?php
extract($_GET);
echo $byName;
$name = 'by' . rand();
$$name = 1;
echo $byVariable;
