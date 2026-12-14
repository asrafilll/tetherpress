# Contributing to TetherPress

Thanks for helping. TetherPress is GPL-2.0-or-later and built for every WordPress user, so changes have to work on bare WordPress 6.9+, on shared hosting, and with any MCP client.

## Before you start

- Read [AGENTS.md](AGENTS.md). It holds the project rules, and it applies to people and AI agents alike.
- For anything bigger than a bug fix, open an issue first so we can agree on the approach.
- New screens are drawn in [design/tetherpress.lembar](design/) before they are coded.

## Set up

Requires Docker and Node.

```sh
docker run --rm -v "$PWD":/app -w /app composer:2 install
npx @wordpress/env@10 start
bin/smoke.sh
```

`bin/smoke.sh` runs the end-to-end check over MCP and the Abilities REST API against the local site at http://localhost:8888 (user `admin`, password `password`).

## Pull requests

- Branch from `development` and open the pull request against `development`. `main` is the released version.
- Keep one change per pull request, and say how you tested it.
- `bin/smoke.sh` must pass.
- Clean-room rule: do not copy code, prompts or text from other MCP plugins, commercial or not. Work from WordPress and plugin documentation.

## Plugin support (packs)

Support for a specific plugin (a page builder, an SEO or translation plugin) lives in an optional pack that turns on only when that plugin is active. Core never assumes it is installed.
