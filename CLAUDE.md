# boom

A Pint-style Composer package (`aprivette/boom`) that ships two things: a Laravel Zero CLI (PHP 8.3+) built into the PHAR `builds/boom`, which creates isolated Laravel Sail instances ("booms") of a project (a git worktree, its own Compose project, an OrbStack `.local` domain, and copies of the source's gitignored files and Docker volumes); and a service provider that projects load through package discovery so booms work over OrbStack HTTPS. Read `README.md` for the user-facing behaviour; this file covers working on the code.

## Commands

- `make test` - Pest. Tests in the `docker` group (`WorktreeLifecycleTest.php` and two in `BoomTest.php`) need a running Docker daemon (OrbStack). CI runs `--exclude-group=docker`.
- `make lint` - Pint. Run before finishing any change.
- `make build` - builds a local PHAR into `builds/boom-dev`. Laravel Zero is a dev dependency, so `box.json` keeps dev packages (`exclude-dev-files: false`).
- `make install` - builds and symlinks `builds/boom-dev` to `~/.local/bin/boom`. Rebuild after every change you want to try for real; the installed `boom` does not see source edits otherwise.

## Package shape

- `composer.json`: `"bin": ["builds/boom"]`; `require` holds only `illuminate/support` (Laravel 11 to 13), everything the CLI needs is in `require-dev`; `config.platform.php` is pinned to 8.3.0 so the lock installs on the release runner.
- `builds/boom` is written only by `.github/workflows/release.yml`, which commits it to `main` with `git add -f`; after the first release it is tracked. Local builds go to `builds/boom-dev`, which stays gitignored, so they never dirty or replace the released PHAR. Never commit a local build; CI fails pull requests that change `builds/boom`.
- Projects install from Packagist; see the README.

## Layout

- `app/Commands/` - thin Artisan commands. `BoomCommand` is the base: detects the `Project`, runs `perform()`, renders text or `--json`, and turns every exception into one error (rethrown with `-v`).
- `app/Booms/Project.php` - the main checkout: detection, git helpers, default branch/ref, compose files, boom discovery.
- `app/Booms/Boom.php` - one boom: paths, compose project name, domain, URL, DB host.
- `app/Booms/Creator.php` / `Destroyer.php` - the two multi-step workflows. All create/destroy logic lives here.
- `app/Booms/BoomConfig.php` - the project's committed `boom.json` (`skip_services`, `empty_volumes`), read from the boom's checkout during `create` only. Skipped services become a Compose profile in the override, so nothing else needs to know about them.
- `app/Booms/Docker.php` - every `docker` and `sail` call. `ComposeOverride.php` renders the per-boom override YAML. `EnvFile.php` reads and writes `.env`. `Worktree.php` parses `git worktree list`.
- `app/Support/Shell.php` - the only place processes are spawned (Symfony Process, argument arrays only). Every process is stopped after 10 silent minutes except the volume copy; `live` commands (the Sail steps) forward their output to stderr. Tests replace it with `tests/Support/FakeShell.php`: real git and cp, in-memory Docker and Sail.
- `app/Laravel/BoomServiceProvider.php` and `config/boom.php` - run inside users' Laravel apps, not in the CLI. They may only use what Laravel 11 to 13 provide; nothing from Laravel Zero or the CLI classes.
- `resources/boost/` - the Boost guideline (`guidelines/core.blade.php`) and the `boom-environments` skill. The guideline only describes; it mandates nothing.

## Invariants (do not break these)

- No state about booms is stored. The one file boom writes outside a boom is the per-source lock of a running volume copy (`PauseRecord`), which lists the containers paused for it and is emptied when they run again; it only has content after a crash. Booms are derived from `git worktree list`, the `dev.boom.project` / `dev.boom.name` Docker labels, and the `git config branch.<branch>.boom <name>` marker.
- Never touch the main checkout's working tree: no pull, checkout or writes to tracked files. `create` updates its `vendor` and `node_modules` with `composer install` and `npm ci` only (never a command that writes a lock file), under the source lock, before cloning them. Otherwise it only fetches, and branches from `origin/<default>` with `--no-track`.
- Migrations run only in a boom, never in the main checkout, and only when the default connection in the boom's `.env` is SQLite or one of the boom's own Compose services.
- `create` never clones an ignored directory that holds a `.git` file (a worktree or submodule), at any depth: the copy would act on the original's index and HEAD.
- `create` refuses before creating anything when a boom could share or clobber someone else's resources: domain in use, Compose project with existing containers, existing target volume, hardcoded volume `name:`, `external: true` volume. A copy must never run with source == target.
- Source containers paused for a volume copy are unpaused on every exit path (`finally`, signal handlers, shutdown function), under a per-source `flock`. Their IDs are written to the lock file before pausing, so after a SIGKILL the next boom command (any command, any project) finds the unlocked, non-empty record and unpauses them. Never unpause containers boom did not pause: recovery touches only IDs in a record, and only those still paused.
- `destroy` removes only Docker resources carrying both `dev.boom.*` labels, and deletes only the branch carrying this boom's marker when it has no unique commits. It resolves the default ref before removing anything.
- A failed `create` rolls back every step it can and reports the original error first.
- `--json` mode prints exactly one JSON document to stdout; progress goes to stderr.
- `.env` writes go through `EnvFile::set` (quoted when needed, temp file + `rename()` so symlinks are replaced, not written through).
- All subprocess input goes through argument arrays, never a shell string.
- The service provider changes `trustedproxy.proxies` only when `boom.name` is set and the environment is `local`. Its only other effect is registering the `boom-skill` publish tag when running in the console, which does nothing until someone runs `vendor:publish` with it.
- The skill and guideline never tell agents to read `.env`: projects may deny that.

## Conventions

- Every behaviour change gets a test that fails without it. Prefer `FakeShell`-backed feature tests for create/destroy flows; keep real-daemon tests for what only Docker can prove, and tag them `->group('docker')`.
- Do not add flags, config options or abstractions that no command needs.
- Use neutral examples (`my-app`, `ABC-123`) in code, tests and docs.
- Never use the em dash character; use a plain dash.
- No attribution to any tool or agent in code, comments, docs or commits.
- When testing against a real Sail project, leave it exactly as found and destroy every boom you create.
