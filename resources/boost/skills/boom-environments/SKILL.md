---
name: boom-environments
description: 'Activate when creating, entering, inspecting or removing a boom (an isolated Laravel Sail instance of the project in its own git worktree), when the working directory is inside a `<project>.booms/<name>` directory, or when the user mentions boom, booms, `boom create`, `boom destroy`, parallel environments or isolated Sail instances.'
license: MIT
---

<!-- Shipped with the aprivette/boom package. Do not edit this copy: it is overwritten whenever the skill is published again, by Laravel Boost (`php artisan boost:update`) or by `php artisan vendor:publish --tag=boom-skill --force`. -->

# Boom environments

A boom is an isolated Laravel Sail instance of the project: a git worktree at `../<project>.booms/<name>` on its own branch, its own Compose project and volumes holding a copy of the main checkout's data, and an OrbStack HTTPS domain. Work in one boom never touches the main checkout or other booms.

## Am I in a boom?

You are in a boom when the working directory is inside `<project>.booms/<name>`: a directory next to the main checkout, named after it with `.booms` appended. Nothing has to be read to tell. Run `vendor/bin/boom list --json` from the main checkout or any boom to see every boom with its `path`, URL, branch and status; the boom whose `path` contains the working directory is the one you are in.

## Creating a boom

The package installs the CLI as `vendor/bin/boom`; run it from the main checkout or any boom of the project (each boom has its own copy of `vendor`). Always pass `--json`: stdout then holds exactly one JSON document and progress goes to stderr.

```sh
vendor/bin/boom create --ticket ABC-123 --json        # name and domain abc-123, branch abc-123
vendor/bin/boom create login-fix --json               # branch boom/login-fix
vendor/bin/boom create login-fix --ticket ABC-123 --json   # name login-fix, branch abc-123-login-fix
```

- `--from <ref>` branches from that ref instead of the freshly fetched default branch.
- `--from-boom <name>` copies data from another boom instead of the main checkout.
- Names are lowercase letters, digits and dashes.
- A project can commit a `boom.json` listing `skip_services` (for example a scheduler or queue worker) and `empty_volumes` (for example the queue's data). A boom does not start those services and starts those volumes empty, so do not expect scheduled tasks or queued jobs to run in it unless you start the service yourself: `./vendor/bin/sail --profile boom-skipped up -d <service>`.

### It takes minutes

`create` usually runs for several minutes: it creates containers (pulling or building images when needed), copies every data volume, starts the containers, installs dependencies, runs migrations, and waits up to 60 seconds for the URL to answer. It runs in the foreground and exits when the boom is ready; it leaves no process behind.

- Give it a timeout of at least 10 minutes, or run it in the background and wait for it to exit.
- Progress is written to stderr as it happens: one `-> step` line per step, plus the live output of Docker, Composer and npm. Piping the command through `tail` or `head` hides all of it until the command exits, which looks like a hang.
- A step that prints nothing for 10 minutes is stopped and reported as an error. The volume copy is the exception: it is silent for as long as the data takes to copy.
- If the command was cut off before it printed its JSON, do not run `create` again: it refuses because the name is taken. Run `vendor/bin/boom info <name> --json` to see whether the boom exists and its `status`. A boom that was interrupted mid-create is incomplete: remove it with `vendor/bin/boom destroy <name> --force` and create it again.

The result:

```json
{
    "name": "abc-123",
    "project": "my-app",
    "path": "/Users/me/Projects/my-app.booms/abc-123",
    "url": "https://abc-123.my-app.local",
    "db_host": "pgsql.my-app-abc-123.orb.local",
    "branch": "abc-123",
    "status": "running",
    "compose_project": "my-app-abc-123",
    "warnings": []
}
```

Read every entry in `warnings`. One says `aprivette/boom is not installed`: the app then generates `http://` URLs behind OrbStack's HTTPS proxy and pages render blank in the browser until the project requires the package. One says `Migrations were not run` or `Migrations failed`: the boom's database may not match its code.

## Working in a boom

- Do all work inside `path`. Run `./vendor/bin/sail ...` there; it targets only this boom's containers.
- The app is served at `url` over HTTPS. From the host the database is at `db_host`; inside the containers `DB_HOST` works as usual.
- A boom serves built assets only: after frontend changes, run `./vendor/bin/sail npm run build` in the boom.
- Commit on the boom's branch. `create` never pulls, checks out or migrates in the main checkout; it only updates the packages there (`composer install`, `npm ci`) before cloning them. Nothing in a boom is shared with it.

## Other commands

Every command takes `--json`.

| Command | What it does |
| --- | --- |
| `vendor/bin/boom list` | Every boom of the project with branch, status and URL. |
| `vendor/bin/boom info <name>` | Path, URL, DB host, branch and status. |
| `vendor/bin/boom up <name>` | Start the boom's containers. |
| `vendor/bin/boom down <name>` | Stop and remove its containers. Volumes and data are kept. |
| `vendor/bin/boom destroy <name> [--force]` | Remove its containers, volumes, data and worktree. Refuses on uncommitted changes unless `--force`, which loses them. Deletes the branch only when it has no commits missing from the default branch. |

## Failures

Every command exits 1 on failure and, with `--json`, prints `{"error": "..."}`. A failed `create` rolls back what it can; when it leaves a partial boom behind, the error names the destroy command that removes it: `vendor/bin/boom destroy <name> --force`.

`create` pauses the source project's containers while it copies their volumes. If it is killed outright during that copy (a command timeout, `kill -9`), they stay paused until the next boom command of any kind, which unpauses them and says so on stderr. After a `create` that was cut off, run `vendor/bin/boom list --json` before anything else.
