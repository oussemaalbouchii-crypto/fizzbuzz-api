.DEFAULT_GOAL := help

export UID := $(shell id -u)
export GID := $(shell id -g)

COMPOSE := docker compose
RUN := $(COMPOSE) run --rm --no-deps app
EXEC := $(COMPOSE) exec app

PROD_IMAGE := fizzbuzz-api:local
# Separate project name, so that the smoke test never touches the development stack or its volume.
# HTTP_PORT=0 publishes a random host port, so that it cannot collide with a running stack.
SMOKE := APP_SECRET=smoke-only-secret POSTGRES_PASSWORD=smoke-only-password HTTP_PORT=0 RATE_LIMIT_PER_MINUTE=10 \
	$(COMPOSE) -p fizzbuzz-smoke -f compose.yaml -f compose.prod.yaml

# Migrations are an explicit step of a deployment, never run when the web server starts: several
# instances starting together would race to apply them.
MIGRATE := run --rm -T app php bin/console doctrine:migrations:migrate --no-interaction --allow-no-migration

HADOLINT_IMAGE := hadolint/hadolint:v2.17.0-alpine@sha256:4bddb3dfc0f5183dfd32ddd0d63b4371a472b1845dd967aef63bc2cd7a89a480
TRIVY_IMAGE := aquasec/trivy:0.77.0@sha256:6c905f47039ccead7e05e9c452b9a880e02d5a410d7eb6b70fa71fd9f7f54a36
TRIVY := docker run --rm -v trivy-cache:/root/.cache/trivy
TRIVY_GATE := --severity HIGH,CRITICAL --exit-code 1
# Saves an item in the cache.app pool: no console command writes to a pool.
CACHE_WRITE := require "vendor/autoload.php"; (new Symfony\Component\Dotenv\Dotenv())->bootEnv(".env"); $$kernel = new App\Kernel("prod", false); $$kernel->boot(); $$pool = $$kernel->getContainer()->get("cache.app"); exit($$pool->save($$pool->getItem("smoke")->set(1)) ? 0 : 1);

.PHONY: help ci-setup install up down reset logs sh composer migrate test qa fix hooks prod-build prod-migrate prod-smoke lint-docker audit

help: ## List the available targets
	@grep -hE '^[a-zA-Z_-]+:.*## ' $(MAKEFILE_LIST) | awk 'BEGIN {FS = ":.*## "} {printf "  %-12s %s\n", $$1, $$2}'

ci-setup: ## Build the dev image and install the dependencies, without starting the stack
	$(COMPOSE) build app
	$(RUN) composer install --no-interaction --no-progress

install: ci-setup ## Build the images, install the dependencies and start the stack
	$(MAKE) hooks
	$(COMPOSE) up -d --wait
	$(MAKE) migrate
	@echo "Ready: http://localhost:$${HTTP_PORT:-8080}"

# --build: an image older than the Dockerfile healthcheck would make --wait return too early.
up: ## Start the stack, rebuilding the image if needed
	$(COMPOSE) up -d --build --wait

down: ## Stop the stack, keeping the database volume
	$(COMPOSE) down --remove-orphans

reset: ## Stop the stack and delete the database volume
	$(COMPOSE) down -v --remove-orphans

logs: ## Follow the logs
	$(COMPOSE) logs -f

sh: ## Open a shell in the running app container
	$(EXEC) sh

composer: ## Run Composer, e.g. make composer c="require foo/bar"
	$(RUN) composer $(c)

migrate: ## Apply the database migrations
	$(RUN:--no-deps=) php bin/console doctrine:migrations:migrate --no-interaction --allow-no-migration

test: ## Run the test suite against the test database
	$(COMPOSE) up -d --wait db
	$(RUN) php bin/console doctrine:database:create --env=test --if-not-exists
	$(RUN) php bin/console doctrine:migrations:migrate --env=test --no-interaction --allow-no-migration
	$(RUN) vendor/bin/phpunit

# "grumphp run" only sees tracked files: the list given on stdin adds the new, not yet added ones,
# and leaves out the files deleted or renamed without being staged.
qa: ## Run the quality checks of grumphp.yml on the whole code base
	$(RUN) sh -c 'php bin/console cache:warmup --quiet && git -c core.quotePath=false ls-files --cached --others --exclude-standard | while IFS= read -r file; do if [ -e "$$file" ]; then printf "%s\n" "$$file"; fi; done | vendor/bin/grumphp run'

fix: ## Fix the coding standard
	$(RUN) vendor/bin/php-cs-fixer fix

hooks: ## Install the git hooks, which run GrumPHP in the app container
	@if [ -f .git/HEAD ]; then $(RUN) vendor/bin/grumphp git:init; else echo "No .git directory: git hooks not installed."; fi

prod-build: ## Build the production image
	docker build --target prod -t $(PROD_IMAGE) .

# Needs APP_SECRET and POSTGRES_PASSWORD, like the production stack itself.
prod-migrate: prod-build ## Apply the database migrations to the production stack
	$(COMPOSE) -f compose.yaml -f compose.prod.yaml $(MIGRATE)

prod-smoke: prod-build ## Start the production stack, check its hardening, then delete it
	@failed=0; \
	trap 'status=$$?; $(SMOKE) down -v --remove-orphans || status=1; exit $$status' EXIT; \
	trap 'exit 130' INT TERM; \
	check() { if [ "$$1" -eq 0 ]; then echo "OK   $$2"; else echo "FAIL $$2"; failed=1; fi; }; \
	$(SMOKE) up -d --wait || { $(SMOKE) logs; exit 1; }; \
	uid=$$($(SMOKE) exec -T app id -u); \
	[ "$$uid" = 10001 ]; check $$? "app runs as UID 10001 (got $$uid)"; \
	$(SMOKE) exec -T app php bin/console dbal:run-sql "SELECT 1"; \
	check $$? "app queries the database"; \
	$(SMOKE) exec -T app touch /app/x 2>&1 | grep -q "Read-only file system"; \
	check $$? "root filesystem is read-only"; \
	get() { $(SMOKE) exec -T app curl -sS -w ' %{http_code}' "http://localhost:8080$$1"; }; \
	$(SMOKE) $(MIGRATE); check $$? "migrations are applied"; \
	health=$$(get /health); \
	[ "$$health" = '{"status":"ok","database":"up"} 200' ]; check $$? "health: $$health"; \
	body=$$(get '/fizzbuzz?int1=3&int2=5&limit=15&str1=fizz&str2=buzz'); \
	[ "$$body" = '["1","2","fizz","4","buzz","fizz","7","8","fizz","buzz","11","fizz","13","14","fizzbuzz"] 200' ]; \
	check $$? "fizzbuzz: $$body"; \
	expected='{"request":{"int1":3,"int2":5,"limit":15,"str1":"fizz","str2":"buzz"},"hits":1} 200'; \
	for attempt in 1 2 3 4 5; do stats=$$(get /stats); [ "$$stats" = "$$expected" ] && break; sleep 1; done; \
	[ "$$stats" = "$$expected" ]; check $$? "stats: $$stats"; \
	code=$$($(SMOKE) exec -T app sh -c 'for i in 1 2 3 4 5 6 7 8 9 10; do curl -sS -o /dev/null -w "%{http_code}\n" http://localhost:8080/stats; done' | tail -n 1); \
	[ "$$code" = 429 ]; check $$? "rate limit holds across requests (got $$code)"; \
	$(SMOKE) exec -T app php -r '$(CACHE_WRITE)'; \
	check $$? "cache.app pool is writable"; \
	docker run --rm $(PROD_IMAGE) sh -c '[ "$$(id -u)" = 10001 ] && for d in . src vendor var/cache/prod; do [ -d "$$d" ] && ! touch "$$d/x" 2>/dev/null || exit 1; done'; \
	check $$? "application code is not writable by its user, even on a writable filesystem"; \
	exit $$failed

lint-docker: ## Lint the Dockerfile with hadolint
	docker run --rm -i -v "$(CURDIR)/.hadolint.yaml:/.hadolint.yaml:ro" $(HADOLINT_IMAGE) \
		hadolint --config /.hadolint.yaml - < Dockerfile

# The image is streamed into the disposable scanner container: Trivy does not need the Docker socket,
# and no archive is written on the host.
# Every check runs even if a previous one failed; the target fails if any of them did.
audit: prod-build ## Audit the dependencies, the production image and the Dockerfile
	@failed=0; \
	trap 'exit 130' INT TERM; \
	check() { if [ "$$1" -eq 0 ]; then echo "OK   $$2"; else echo "FAIL $$2"; failed=1; fi; }; \
	$(RUN) composer audit --locked; \
	check $$? "dependency audit"; \
	docker save $(PROD_IMAGE) | $(TRIVY) -i --entrypoint sh $(TRIVY_IMAGE) \
		-c 'cat > /tmp/image.tar && trivy image --input /tmp/image.tar --ignore-unfixed $(TRIVY_GATE)'; \
	check $$? "production image scan"; \
	$(TRIVY) -v "$(CURDIR)/Dockerfile:/scan/Dockerfile:ro" $(TRIVY_IMAGE) config $(TRIVY_GATE) /scan/Dockerfile; \
	check $$? "Dockerfile scan"; \
	exit $$failed
