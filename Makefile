THIS := $(realpath $(lastword $(MAKEFILE_LIST)))
HERE := $(shell dirname $(THIS))

.PHONY: all fix lint audit test

all: lint test

fix:
	php $(HERE)/vendor/bin/php-cs-fixer fix --config=$(HERE)/.php-cs-fixer.php

lint:
	php $(HERE)/vendor/bin/php-cs-fixer fix --config=$(HERE)/.php-cs-fixer.php --dry-run --diff

audit: lint

test:
	php $(HERE)/vendor/bin/phpunit --configuration=$(HERE)/phpunit.xml
