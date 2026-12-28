.PHONY: help build-php-image composer-install test-php analyse lint format \
        test-go vet-go build-agent build-agent-image verify-compose verify-all \
        dev-up dev-down dev-logs e2e-up e2e-down e2e-wan-cut e2e-wan-restore

PHP_IMAGE      ?= librenms-proxy-php:8.4
GO_IMAGE       ?= golang:1.27-alpine
UID_GID        ?= $(shell id -u):$(shell id -g)
DOCKER_SEC_OPT ?= --security-opt label=disable
COMPOSER_VOL   ?= librenms_proxy_composer_cache
VENDOR_VOL     ?= librenms_proxy_vendor
GOMOD_VOL      ?= librenms_proxy_gomod
GOCACHE_VOL    ?= librenms_proxy_gocache

# Copy workspace into native Linux /build inside Docker so vendor/ & Pint run fast
# even when the host repo resides on an NTFS/FUSE mount (e.g. NTFS/FUSE/network mounts).
PHP_STAGE_CMD = cp /src/composer.json /src/phpunit.xml /src/phpstan.neon /src/pint.json /build/ && \
                cp -r /src/config /src/database /src/deploy /src/resources /src/routes /src/src /src/tests /build/

help: ## Show available setup, verification, and build commands
	@awk 'BEGIN {FS = ":.*##"; printf "\nUsage:\n  make \033[36m<target>\033[0m\n\nTargets:\n"} /^[a-zA-Z0-9_-]+:.*?##/ { printf "  \033[36m%-20s\033[0m %s\n", $$1, $$2 }' $(MAKEFILE_LIST)

build-php-image: ## Build local PHP 8.4 + rrdtool + Composer test image
	docker build -f docker/Dockerfile.php -t $(PHP_IMAGE) .

composer-install: ## Install PHP plugin dependencies into persistent Linux Docker volume
	docker run --rm $(DOCKER_SEC_OPT) -e COMPOSER_HOME=/tmp/composer \
		-v "$(PWD):/src:ro" -v $(VENDOR_VOL):/build/vendor -v $(COMPOSER_VOL):/tmp/composer \
		-w /build $(PHP_IMAGE) sh -c "$(PHP_STAGE_CMD) && composer validate --strict && composer install --no-interaction --prefer-dist"

test-php: ## Run PHPUnit (Unit + Feature + real rrdtool zero-gap tests)
	docker run --rm $(DOCKER_SEC_OPT) -v "$(PWD):/src:ro" -v $(VENDOR_VOL):/build/vendor \
		-w /build $(PHP_IMAGE) sh -c "$(PHP_STAGE_CMD) && composer test"

analyse: ## Run PHPStan static analysis (level 6)
	docker run --rm $(DOCKER_SEC_OPT) -v "$(PWD):/src:ro" -v $(VENDOR_VOL):/build/vendor \
		-w /build $(PHP_IMAGE) sh -c "$(PHP_STAGE_CMD) && composer analyse"

lint: ## Check PHP code style via Laravel Pint (all 25 files)
	docker run --rm $(DOCKER_SEC_OPT) -v "$(PWD):/src:ro" -v $(VENDOR_VOL):/build/vendor \
		-w /build $(PHP_IMAGE) sh -c "$(PHP_STAGE_CMD) && composer lint"

format: ## Auto-format PHP code via Laravel Pint directly on workspace
	docker run --rm $(DOCKER_SEC_OPT) -u $(UID_GID) -v "$(PWD):/src" -v $(VENDOR_VOL):/build/vendor \
		-w /src $(PHP_IMAGE) /build/vendor/bin/pint

vet-go: ## Run Go vet on Edge Agent
	docker run --rm $(DOCKER_SEC_OPT) -v $(GOMOD_VOL):/go/pkg/mod -v $(GOCACHE_VOL):/root/.cache/go-build \
		-v "$(PWD)/agent:/src" -w /src $(GO_IMAGE) go vet ./...

test-go: ## Run Go Edge Agent tests (SQLite WAL + HMAC chain + WAN outage replay)
	docker run --rm $(DOCKER_SEC_OPT) -v $(GOMOD_VOL):/go/pkg/mod -v $(GOCACHE_VOL):/root/.cache/go-build \
		-v "$(PWD)/agent:/src" -w /src $(GO_IMAGE) go test -v -count=1 ./...

build-agent: ## Cross-compile static CGO_ENABLED=0 Go binaries for linux/amd64 and linux/arm64
	mkdir -p agent/bin
	docker run --rm $(DOCKER_SEC_OPT) -u $(UID_GID) -e GOCACHE=/tmp/go-build -e GOMODCACHE=/go/pkg/mod \
		-v $(GOMOD_VOL):/go/pkg/mod -v "$(PWD)/agent:/src" -w /src $(GO_IMAGE) sh -c "\
		CGO_ENABLED=0 GOOS=linux GOARCH=amd64 go build -trimpath -ldflags='-s -w' -o bin/librenms-proxy-agent-linux-amd64 ./cmd/librenms-proxy-agent && \
		CGO_ENABLED=0 GOOS=linux GOARCH=arm64 go build -trimpath -ldflags='-s -w' -o bin/librenms-proxy-agent-linux-arm64 ./cmd/librenms-proxy-agent"

build-agent-image: ## Build production non-root Go Edge Agent container image
	docker build -f docker/Dockerfile.agent -t librenms-proxy-agent:dev .

verify-compose: ## Validate Docker Compose stacks (dev + branch)
	docker compose -f docker/compose.yaml config -q
	LIBRENMS_PROXY_CENTRAL_URL=https://example.test LIBRENMS_PROXY_UUID=test LIBRENMS_PROXY_TOKEN=test LIBRENMS_PROXY_SIGNING_SECRET=test docker compose -f deploy/docker/compose.branch.yaml config -q

verify-all: test-php analyse lint vet-go test-go verify-compose ## Run full PHP + Go + Compose verification suite

dev-up: ## Start local LibreNMS 26.11 + MariaDB + Redis + RRDCached dev stack
	docker compose -f docker/compose.yaml up -d

dev-down: ## Stop local dev stack
	docker compose -f docker/compose.yaml down

dev-logs: ## Tail LibreNMS Central logs from dev stack
	docker compose -f docker/compose.yaml logs -f librenms

e2e-up: ## Boot full Live E2E stack (LibreNMS 26.11 + plugin + simulated NAT branch + Go agent)
	docker compose -f docker/compose.yaml up -d db redis rrdcached librenms branch-device-a
	sh docker/e2e-bootstrap.sh

e2e-down: ## Tear down Live E2E stack
	docker compose -f docker/compose.yaml --profile edge down

e2e-wan-cut: ## Simulate live WAN outage between Branch Proxy Agent and Central LibreNMS
	docker network disconnect librenms-proxy-dev_central_net librenms-proxy-e2e-agent

e2e-wan-restore: ## Restore WAN link and watch chronological zero-gap replay
	docker network connect librenms-proxy-dev_central_net librenms-proxy-e2e-agent

loadtest-replay: ## Run Fase 3 10-branch 24h burst replay (28,800 samples) + live HA failover test
	sh docker/e2e-loadtest-ha.sh
