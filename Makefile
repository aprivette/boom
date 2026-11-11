PREFIX ?= $(HOME)/.local/bin
VERSION ?= $(shell git describe --tags --always --dirty 2>/dev/null || echo dev)

.PHONY: build install uninstall test lint

vendor: composer.json composer.lock
	composer install --no-interaction
	touch vendor

## Build a local PHAR into builds/boom-dev. builds/boom is written only by the Release workflow.
## Laravel Zero is a dev dependency, so box.json keeps dev packages.
build: vendor
	php -d phar.readonly=0 boom app:build boom-dev --build-version=$(VERSION) --no-interaction

## Build, then symlink builds/boom-dev to $(PREFIX)/boom (default ~/.local/bin)
install: build
	mkdir -p $(PREFIX)
	ln -sf $(CURDIR)/builds/boom-dev $(PREFIX)/boom
	@echo "Installed: $(PREFIX)/boom -> $(CURDIR)/builds/boom-dev"

uninstall:
	rm -f $(PREFIX)/boom

test: vendor
	vendor/bin/pest

lint: vendor
	vendor/bin/pint
