<?php
if (rand(0, 1) === 1) {
	$jumped = 1;
	goto end;
}

end:
echo $jumped;
