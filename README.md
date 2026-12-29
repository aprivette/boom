# boom

`boom` creates and manages **booms**: isolated Laravel Sail instances of a project. Each boom has its own git worktree, containers, volumes, domain and copy of the data, so humans and agents can work in parallel without sharing a database, Redis or browser driver.

boom is a Composer package, shaped like Laravel Pint: it ships a prebuilt PHAR as its `bin`, plus a small service provider that makes each boom work over OrbStack's HTTPS with no changes to the project's code.

Requirements: macOS (APFS), [OrbStack](https://orbstack.dev), PHP 8.3+ on the host, git, and a Laravel 11, 12 or 13 Sail project with `vendor/bin/sail` installed. The project's directory name becomes a Compose project name and a `.local` domain label, so it may only contain letters, digits and dashes, starting and ending with a letter or digit (e.g. `my-app`, not `site.com` or `My Project`).

## Install the package in each project

OrbStack terminates HTTPS and forwards plain HTTP to the container. Unless the app trusts that proxy, Laravel generates `http://` asset, route and redirect URLs, and the browser blocks them as mixed content: the page renders blank. The package's service provider fixes this inside booms only, so every project that uses boom must require it.

Require [`aprivette/boom`](https://packagist.org/packages/aprivette/boom) from Packagist as a dev dependency, and commit `composer.json` and `composer.lock`:

```sh
composer require --dev aprivette/boom
```

If the project still has a `vcs` entry for `https://github.com/aprivette/boom` under `repositories` in its `composer.json`, remove it; it is no longer needed.

What the package adds to the project:

- `vendor/bin/boom`, the CLI.
- `Boom\Laravel\BoomServiceProvider`, registered by package discovery, with `config/boom.php` (`'name' => env('BOOM_NAME')`). `boom create` writes `BOOM_NAME=<name>` into each boom's `.env`. When `boom.name` is set and the app environment is `local`, the provider sets `trustedproxy.proxies` to `*`, which Laravel's `TrustProxies` middleware reads on every request. In every other case, including the main checkout and production, it does nothing. A proxy list the app sets itself with `$middleware->trustProxies(at: ...)` takes precedence.
- Laravel Boost guidelines and a `boom-environments` skill. Run `php artisan boost:update` (or `boost:install`) to pick them up. Without Boost, `php artisan vendor:publish --tag=boom-skill` writes the skill into `.claude/skills`; see [Using booms from an agent](#using-booms-from-an-agent).

`boom create` warns, and carries on, when the project does not have `aprivette/boom` installed.

## Install the CLI on your PATH (optional)

Inside a project that requires the package, `vendor/bin/boom` works from the main checkout and from every boom. To run plain `boom` anywhere, build and link it from a clone of this repository:

```sh
make install            # builds builds/boom-dev (PHAR) and symlinks it to ~/.local/bin/boom
make install PREFIX=/usr/local/bin
```

`~/.local/bin` must be on your `PATH`.

## Quick start

```sh
cd ~/Projects/my-app
boom create --ticket ABC-123       # worktree ../my-app.booms/abc-123, branch abc-123
open https://abc-123.my-app.local
cd ../my-app.booms/abc-123
./vendor/bin/sail artisan test     # plain Sail works inside the boom
boom destroy abc-123
```

## Commands

Run every command from inside a Sail project: its main checkout or any of its booms. Every command accepts `--json`. In JSON mode stdout holds exactly one JSON document (`{"error": "..."}` on failure, exit code 1); progress always goes to stderr.

`create` takes several minutes. Each step is announced on stderr and the output of Docker, Composer and npm is shown as it arrives. A step that prints nothing for 10 minutes is stopped with an error; the volume copy is exempt, because it is silent for as long as the data takes to copy.

| Command | What it does |
| --- | --- |
| `boom create [<name>] [--ticket ABC-123] [--from <ref>] [--from-boom <name>]` | Create a boom. The name defaults to the lowercased ticket ID. |
| `boom list` | List the project's booms with branch, status and URL. |
| `boom info <name>` | Path, URL, DB host, branch and status. |
| `boom up <name>` | Start the boom's containers. |
| `boom down <name>` | Stop and remove the boom's containers. Volumes are kept. |
| `boom destroy <name> [--force]` | Remove containers, volumes and worktree. Refuses on uncommitted changes unless `--force`. |

## What `boom create` does

1. Fetches the default branch from origin (`git fetch origin <default>`; nothing local is pulled, merged or checked out) and adds a worktree at `../<project>.booms/<name>` on a new branch started from `origin/<default>` (the local default branch when there is no origin), with no upstream. The branch is `boom/<name>`; with `--ticket ABC-123`, `abc-123`, or `abc-123-<name>` when a name is also given. `--from <ref>` branches from that ref instead and fetches nothing.
2. Updates the main checkout's packages in its running app container, so stale ones are never cloned: `composer install`, and `npm ci` when `node_modules` is missing or older than `package-lock.json` (`npm ci` deletes `node_modules` first, so a dev server running there needs a restart). Neither changes a lock file, and nothing is pulled: main gets the packages of the commit it has checked out. Composer scripts run as usual. When the main checkout is not running, or an install fails, `create` warns and the boom installs its own packages in step 7.
3. Clones every gitignored file and directory of the main checkout (`vendor`, `node_modules`, `.env`, `public/build`, ...) with APFS copy-on-write `cp -c`. `storage/logs`, `public/hot` (booms serve built assets only) and `bootstrap/cache` (a cached config would make the boom ignore its own `.env`; Laravel rebuilds the rest on boot) are skipped. So is any ignored directory, at any depth, that holds a `.git` file: that is a git worktree or submodule, and a copy of it would still act on the original's index and HEAD.
4. Writes `../<project>.booms/<name>.compose.yaml`, an override that removes every published host port, sets `dev.boom.project` / `dev.boom.name` labels and gives the app service the OrbStack domain `<ticket-or-name>.<project>.local` (HTTPS is automatic).
5. Rewrites the boom's `.env`: `APP_URL`, `COMPOSE_PROJECT_NAME=<project>-<name>`, `COMPOSE_FILE` (so plain `./vendor/bin/sail` works in the boom), `BOOM_NAME=<name>` (read by the package's service provider) and, when present, `SESSION_DOMAIN` and `SANCTUM_STATEFUL_DOMAINS`.
6. Raw-copies every named volume from the main checkout (or `--from-boom <name>`), except those `boom.json` lists in `empty_volumes`. The source's running containers are paused during the copy and unpaused on every exit path, including errors and Ctrl-C. If `create` is killed outright during the copy (`kill -9`, or an agent harness timing out), it cannot unpause anything itself: the next boom command you run, of any kind and in any project, unpauses those containers and says so. Until then, `docker unpause <container>` does the same by hand. Missing source volumes start empty with a warning.
7. Starts the boom, without the services `boom.json` lists in `skip_services`. If `composer.lock` differs from the main checkout it runs `composer install` in the container with `~/.composer/auth.json` passed as `COMPOSER_AUTH`; if `package-lock.json` differs it runs `npm ci`. It then warns when the boom's `vendor/composer/installed.json` does not list `aprivette/boom`.
8. Runs `php artisan migrate` in the boom, on its copy of the data. The main checkout's database is never migrated. Because the boom has a copy of the main checkout's `.env`, this only happens when the default connection is SQLite or its host (`DB_URL`, `DATABASE_URL` or `DB_HOST`) is a Compose service the boom runs; otherwise `create` warns and skips it. Only the default connection is checked: a migration that names another connection runs against whatever that connection points to. A failed migration is a warning, and the boom is kept.

Because `APP_URL` in the boom's `.env` is the boom's HTTPS domain, tests that depend on the request host can pass in the main checkout and fail in a boom. A project with such tests should pin the value in `phpunit.xml` (`<env name="APP_URL" value="http://localhost"/>`), so the suite does not depend on `.env`.

The database and other services are reachable from the host through OrbStack container domains, e.g. `pgsql.<project>-<name>.orb.local` (shown by `boom info`). No host ports are published, so booms never collide with each other or with the main checkout.

`create` refuses before touching anything when the boom's Compose project `<project>-<name>` already has containers or volumes (for example a sibling checkout named `<project>-<name>`), when another boom already uses the domain, or when the compose file uses `external: true` volumes or hardcodes volume `name:`s, either of which would make the boom share the source's data. If the boom's branch defines different volumes, the check is repeated after the worktree exists, and the worktree, branch and override are removed again on refusal.

Nothing about booms is stored: they are derived from `git worktree list` and the `dev.boom.*` Docker labels. The only file boom keeps is a lock in the system temp directory while a volume copy runs, which lists the containers paused for that copy and is emptied when they run again.

## `boom.json`: services a boom must not start, volumes it must not copy

By default a boom starts every Compose service and copies every named volume. For a project with a scheduler or a queue worker that means a second scheduler and a second worker, and a copied Redis or Valkey volume carries the source's pending jobs, so they can run twice against whatever external credentials the cloned `.env` holds.

Commit a `boom.json` at the project root to prevent that:

```json
{
    "skip_services": ["scheduler", "horizon"],
    "empty_volumes": ["sail-valkey"]
}
```

- `skip_services`: Compose service names a boom never starts. `boom create` gives each a Compose profile (`boom-skipped`) in the boom's override, so `boom up` and plain `./vendor/bin/sail up` inside the boom leave them out too. A volume that only skipped services mount is not created or copied. To run one on purpose: `./vendor/bin/sail --profile boom-skipped up -d <service>` in the boom.
- `empty_volumes`: Compose volume keys (the names under `volumes:` in the compose file) that start empty instead of being copied from the source.

Both keys are optional. `create` reads the file from the boom's own checkout, so it must be committed on the ref the boom is created from. It refuses, and removes the worktree and branch again, when the file is not valid, names a service or volume the project does not have, skips the app service, or skips a service that a started service `depends_on`.

A project without `boom.json` behaves as before.

## `boom destroy`

Removes the boom's containers, volumes, networks, worktree and compose override. Only Docker resources carrying both `dev.boom.project` and `dev.boom.name` labels are removed, never anything that merely shares the Compose project name. It refuses when the worktree has uncommitted or untracked changes unless `--force` is given.

`boom create` marks the branch it makes (`git config branch.<branch>.boom <name>`). Destroy finds the boom's branch by that marker, not by what the worktree has checked out, and deletes it only when it has no commits that are not already in `origin/<default>` (the local default branch without an origin; checked with `git cherry`); otherwise it is kept, reported and unmarked. Any other branch, such as `main` checked out inside the boom, is never deleted.

## Using booms from an agent

With Laravel Boost, the package's guideline tells agents what a boom is, to stay inside one when they are in it, and how to create one with `--json`; the `boom-environments` skill holds the full workflow. Whether agents must use booms is up to you: say so in your own instructions or the project's `CLAUDE.md`.

Without Laravel Boost, publish the skill into the project with the package's publish tag:

```sh
php artisan vendor:publish --tag=boom-skill --force
```

It writes `.claude/skills/boom-environments/SKILL.md` from the installed package into the app it is run in (the main checkout or a boom; through Sail it is `./vendor/bin/sail artisan ...`), and touches nothing else in `.claude/skills`. `--force` is what lets it replace an earlier copy. The file says it is shipped by the package and how it is replaced: do not edit it, and commit it. To keep it current without remembering the command, add it to the project's `composer.json`, so every `composer update` republishes it:

```json
"scripts": {
    "post-update-cmd": [
        "@php artisan vendor:publish --tag=boom-skill --force"
    ]
}
```

This works on any installed version, including a branch such as `dev-main`, because it is part of the package's PHP and not of the CLI build. The Boost guideline is not published this way; if you want its three lines in every agent session, copy them into the project's `CLAUDE.md` from `vendor/aprivette/boom/resources/boost/guidelines/core.blade.php`.

Agents never need to read `.env` to use booms: being inside `<project>.booms/<name>` is what makes a directory a boom, and `vendor/bin/boom list --json` lists every boom with its path.

`boom create --json` prints the boom's `path`, `url`, `db_host`, `branch` and any `warnings`. On failure every command exits 1 and, with `--json`, prints `{"error": "..."}`. A failed `create` may leave a partial boom behind; the error says so and names the `boom destroy <name> --force` to remove it.

## Releases

The released PHAR, `builds/boom`, is written only by the **Release** workflow (`.github/workflows/release.yml`). Run it with a version such as `1.0.0`: it builds `builds/boom` on PHP 8.3, commits it to `main` as `Release v1.0.0` (with `git add -f`; from then on `builds/boom` is tracked), tags `v1.0.0`, pushes and creates the GitHub release. Local builds (`make build`, `make install`) go to `builds/boom-dev`, which stays gitignored, so they never touch the released PHAR. Projects get a new release with `composer update aprivette/boom`.

Requiring a branch (`composer require --dev aprivette/boom:dev-main`) does not give you a newer CLI. The branch's PHP and docs are installed (the service provider, the Boost guideline and the skill), but `vendor/bin/boom` is `builds/boom`, which on every branch is still the build of the last release. `vendor/bin/boom --version` shows which one. `boom create` warns when the package is installed from a development branch. To run unreleased CLI changes, build them (`make build`) and run `builds/boom-dev`, or cut a release.

If the commit and tag were pushed but the GitHub release is missing, rerunning the workflow refuses the existing tag; create the release with `gh release create v1.0.0 --title v1.0.0 --generate-notes --verify-tag` (with the real version).

## Development

```sh
make test     # Pest, including the docker group (needs OrbStack running)
make lint     # Pint
make build    # PHAR only, into builds/boom-dev
```

CI (`.github/workflows/ci.yml`) runs Pint and Pest on macOS for pushes and pull requests, excluding the `docker` group.

## License

MIT. See [LICENSE](LICENSE).
