# FizzBuzz API

A production-ready FizzBuzz REST API. This first commit delivers the technical stack only: there is no application endpoint yet. The endpoints arrive in the following commits.

## Requirements

- Docker with Docker Compose 2.24.0 or later (`compose.override.yaml` uses the `!reset` tag, which earlier versions do not apply reliably)
- `make`

Nothing else is needed on the host: PHP and Composer run in containers. The first build downloads images and packages, so it needs network access.

## Install

```bash
make install
```

This builds the development image, installs the Composer dependencies, installs the git hooks, starts the application and PostgreSQL, waits until PostgreSQL accepts connections and the web server is up, and applies the database migrations (none yet). The application then listens on <http://localhost:8080>.

To publish another host port:

```bash
make install HTTP_PORT=8090
```

The value is not saved: pass it again to every command that starts the stack, for example `make up HTTP_PORT=8090`.

## Commands

| Command | Description |
| --- | --- |
| `make help` | List the available targets (default) |
| `make ci-setup` | Build the dev image and install the dependencies, without starting the stack |
| `make install` | Build the images, install the dependencies and start the stack |
| `make up` | Start the stack, rebuilding the image if needed |
| `make down` | Stop the stack, keeping the database volume |
| `make reset` | Stop the stack and delete the database volume |
| `make logs` | Follow the logs |
| `make sh` | Open a shell in the running app container |
| `make composer` | Run Composer, e.g. `make composer c="require foo/bar"` |
| `make migrate` | Apply the database migrations |
| `make test` | Run the test suite against the test database |
| `make qa` | Run the quality checks of `grumphp.yml` on the whole code base |
| `make fix` | Fix the coding standard |
| `make hooks` | Install the git hooks, which run GrumPHP in the app container |
| `make prod-build` | Build the production image |
| `make prod-smoke` | Start the production stack, check its hardening, then delete it |
| `make lint-docker` | Lint the Dockerfile with hadolint |
| `make audit` | Audit the dependencies, the production image and the Dockerfile |

## Stack

| Component | Version | Reason |
| --- | --- | --- |
| Symfony | 7.4 LTS | Long-term support: bug fixes until November 2028, security fixes until November 2029. |
| PHP | 8.5 | Active support until the end of 2027, and the newest syntax the pinned PHP CS Fixer supports (8.6 dates from November 2026). |
| FrankenPHP | 1.14.3 | One container instead of a web server plus a PHP process manager. |
| FrankenPHP classic mode | | Each request starts from a clean state. |
| PostgreSQL | 18 | Supported until November 2030, with more minor releases behind it than 19. |
| Doctrine DBAL, no ORM | 4.6 | The data access will be a handful of explicit SQL statements. |

Docker images are pinned by tag and digest, PHP packages by `composer.lock`.

## Quality gates

`grumphp.yml` is the single definition of the quality checks:

- `composer.json` validation;
- PHP CS Fixer (Symfony rule sets, strict types);
- PHPStan at level `max`, with the strict rules and the Symfony and PHPUnit extensions;
- YAML lint;
- forbidden calls (`var_dump`, `dump`, `dd`, `print_r`, `var_export`, `exit`, `die`);
- Conventional Commits subject of 72 characters at most (commit message hook only).

The pre-commit hook runs these checks when you commit, and CI runs them on the whole code base with `make qa`. Tests are not part of the hook: they run with `make test` and in CI.

Git hooks are installed by `make install` or `make hooks` only. The GrumPHP Composer plugin is disabled on purpose, so that `composer install` never writes hooks. The hooks run GrumPHP inside the app container, so `make install` must have been run first.

## Production image

`make prod-build` builds `fizzbuzz-api:local`. The image runs as a non-root user (UID 10001). The application code and dependencies are owned by root; in the application directory, only `var/share` is writable.

`compose.prod.yaml` adds, for the application container, a read-only root filesystem, no Linux capabilities and `no-new-privileges`. `var/share` is then held in memory, so its content is lost when the container is recreated. The production stack is a separate Compose project (`fizzbuzz-api-prod`) with its own database volume.

`APP_SECRET` and `POSTGRES_PASSWORD` are required and have no default. The password is inserted as is into the database URL, so it must be URL-safe. PostgreSQL applies it when the volume is first created.

```bash
export APP_SECRET='<random secret>'
export POSTGRES_PASSWORD='<random URL-safe password>'
docker compose -f compose.yaml -f compose.prod.yaml up -d --build --wait
docker compose -f compose.yaml -f compose.prod.yaml down
```

The application serves plain HTTP on port 8080, published on all host interfaces (`HTTP_PORT` changes the host port). It is meant to sit behind a TLS-terminating reverse proxy or load balancer: do not expose it directly.

### Size

About 309 MB uncompressed on linux/amd64:

| Part | Size |
| --- | --- |
| FrankenPHP base image (Alpine, PHP, server) | 231 MB |
| Second copy of the FrankenPHP binary, written when its file capability is removed | 62 MB |
| PHP extensions and Alpine package upgrades | 3 MB |
| Application, dependencies and warmed cache | 13 MB |

### Smoke test

```bash
make prod-smoke
```

Builds the image, starts the production stack under a throwaway project name on a random host port, then deletes it with its volume. It checks that:

- the application runs as UID 10001;
- it can query the database;
- the root filesystem is read-only;
- the HTTP server answers without a server error;
- the `cache.app` pool is writable;
- the user of the image cannot write to the code, even on a writable filesystem.

### Security audit

```bash
make audit
```

Builds the image, then runs three checks. All of them run even if one fails, and the target fails if any did:

- `composer audit` on the locked dependencies;
- a Trivy scan of the production image, failing on HIGH and CRITICAL vulnerabilities that have a fix;
- a Trivy configuration scan of the Dockerfile, failing on HIGH and CRITICAL findings.

## Continuous integration

GitHub Actions ([ci.yml](.github/workflows/ci.yml)) runs make targets only:

| Job | Targets |
| --- | --- |
| `quality` | `make ci-setup`, `make qa` |
| `tests` | `make ci-setup`, `make test` |
| `docker` | `make lint-docker`, `make prod-smoke`, `make audit` |

The workflow runs on pull requests, on pushes to `main`, on manual dispatch and every Monday at 06:00 UTC. The weekly run exists because pinned versions also pin their vulnerabilities.
