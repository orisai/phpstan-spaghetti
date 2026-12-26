# shellcheck shell=bash disable=SC2034
# The gates of make gates, in the order they run; sourced by tools/gates/gates.sh.

keep=20
tmpdir=var/tmp/gates
clean=(var/tests var/tools)
tally='tools/tally/tally.php tools/tally/accept.php tools/tally/compare.php'
siblings=()

gate tooling 'make tests-tooling'
sets local
inputs tools/gates tools/tests tools/text Makefile

gate shellcheck 'make shellcheck'
sets local
inputs tools/gates Makefile
tool 'shellcheck --version | sed -n 2p'

gate cs 'make cs'
sets local
inputs src tests $tally tools/phpcs.xml composer.json Makefile
untracked composer.lock
tool 'php -v'

gate lint 'make lint'
sets local
inputs src Makefile
tool 'php7.4 -v'

gate phpstan 'make phpstan'
sets local
inputs src tests $tally extension.neon tools/phpstan.neon tools/phpstan.baseline.neon tools/installed.php composer.json tools/tally/composer.json Makefile
untracked composer.lock
untracked tools/tally/composer.lock
tool 'php -v'
tool 'cd vendor && php phpstan/phpstan/phpstan.phar --version'
tool 'php tools/installed.php vendor orisai/phpstan-nette'
tool 'php tools/installed.php vendor orisai/phpstan-trace'

for profile in default php74 lowest php74-lowest; do
	if [ "$profile" = default ]; then
		gate tests 'make tests'
		sets local
		untracked composer.lock
		tool 'php -v'
		tool 'cd vendor && php phpstan/phpstan/phpstan.phar --version'
		tool 'php tools/installed.php vendor orisai/phpstan-nette'
		tool 'php tools/installed.php vendor orisai/phpstan-trace'
	else
		php=$(php tools/profile.php "$profile" --php)
		gate "tests-$profile" "make tests PROFILE=$profile"
		if [ "$profile" = php74-lowest ]; then
			sets local
		fi
		inputs "tools/profiles/$profile.json"
		untracked "composer.$profile.json" "composer.$profile.lock"
		tool "$php -v"
		tool "cd vendor-$profile && $php phpstan/phpstan/phpstan.phar --version"
		tool "php tools/installed.php vendor-$profile orisai/phpstan-nette"
		tool "php tools/installed.php vendor-$profile orisai/phpstan-trace"
	fi
	inputs src tests extension.neon tools/phpunit.xml tools/profile.php tools/installed.php composer.json Makefile
done
