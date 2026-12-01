# vim: set tabstop=8 softtabstop=8 noexpandtab:
-include arguments.mk
#########################
# Usage Examples
# @see README.md
#
# make setup  // first-time setup (env files, containers, composer install)
# make up     // docker environment start
# make cli    // cli of php container
# make logs   // follow container logs
# make art a="migrate"      // run an artisan command
# make npm c="install x"    // run an npm command
# make release              // zip for FTP deploy (release/)
############################

os := $(shell uname -s)
pwd := $(shell dirname $(realpath $(firstword $(MAKEFILE_LIST))))
volumeSync ?= default

dc := docker compose -f .docker/local/docker-compose.yml -f .docker/local/docker-compose-$(volumeSync).yml -p pixelforge --env-file $(pwd)/.env.local
dexec := $(dc) exec pixelforge-app
dexecnodebug := $(dc) exec -e XDEBUG_MODE=off pixelforge-app
# one-off containers (work even when the stack is down)
drunphp := $(dc) run --rm --no-deps -e XDEBUG_MODE=off pixelforge-app
drunnode := $(dc) run --rm --no-deps pixelforge-node

.PHONY: show-volumeSync sync-start sync-stop sync-restart cli cli-nodebug build up up-show down ps logs pull \
	rebuild restart setup composer php art npm node-cli assets release test cs

show-volumeSync:
	@echo $(volumeSync)

sync-start:
ifeq ($(volumeSync),default)
	@echo 'default sync started'
else
	docker-sync start || docker-sync start
endif

sync-stop:
ifeq ($(volumeSync),default)
	@echo 'default sync is stopped'
else
	docker-sync stop
endif

sync-restart: sync-stop sync-start

cli:
	$(dexec) bash

cli-nodebug:
	$(dexecnodebug) bash

build:
	make sync-start
	$(dc) build

up:
	make sync-start
	$(dc) up -d

up-show:
	make sync-start
	$(dc) up

down:
	$(dc) down --remove-orphans
	make sync-stop

ps:
	$(dc) ps

logs:
	$(dc) logs -f

pull:
	$(dc) pull

rebuild: down build up
restart: down up

setup:
	@cp -n arguments.mk.example arguments.mk || true  # copy only if it does not exist
	@cp -n .env.local.example .env.local || true      # copy only if it does not exist
	$(drunphp) composer install --no-interaction --prefer-dist --no-progress
	@grep -q '^APP_KEY=.' .env.local || $(drunphp) php artisan key:generate
	@touch database/database.sqlite
	$(drunphp) php artisan migrate --force
	$(drunnode) npm install
	@make up

composer:
	$(dexecnodebug) composer $(c)

a ?= list
art:
	$(dexec) php artisan $(a)

c ?= install
npm:
	$(drunnode) npm $(c)

node-cli:
	$(drunnode) bash

# Production build of the frontend assets into public/build
assets:
	$(drunnode) npm run build

# zip for FTP hosting (release/pixelforge-<timestamp>.zip): built assets, production vendor/, .env.prod, empty database
release: assets
	$(drunphp) sh .docker/release.sh

filter ?=
test:
	$(dexecnodebug) php artisan test $(if $(filter),--filter=$(filter),) --compact

cs:
	$(dexecnodebug) vendor/bin/pint

# Run an arbitrary PHP script inside the container, e.g. `make php f=bin/hello.php`
f ?= -v
php:
	$(dexecnodebug) php $(f)
