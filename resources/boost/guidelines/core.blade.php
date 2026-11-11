# Boom

- A boom is an isolated Laravel Sail instance of this project: its own git worktree at `../<project>.booms/<name>`, branch, containers, volumes, copy of the data and HTTPS domain. Booms run side by side without sharing a database, Redis or browser driver.
- You are in a boom when the working directory is inside `<project>.booms/<name>` or `.env` sets `BOOM_NAME`. Stay inside it: run Sail, Artisan, tests and git there only, never in the main checkout or in another boom.
- To create one, run `vendor/bin/boom create <name> --json` (or `vendor/bin/boom create --ticket <TICKET> --json`) from the main checkout, then work in the `path` from the JSON. The `boom-environments` skill covers the full workflow.
