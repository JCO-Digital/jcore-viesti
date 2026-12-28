# JCORE Viesti

Sends all of the site's mail through J&Co Digital's mail router.

This file covers the repository and the development workflow. What the plugin does, and how to use it, is in [readme.txt](readme.txt).

## Requirements

-   PHP 8.2+
-   WordPress 6.7+
-   Node 22+ and [pnpm](https://pnpm.io/)
-   [Composer](https://getcomposer.org/) and [WP-CLI](https://wp-cli.org/) (WP-CLI is only needed for the translation targets)

## Getting started

```sh
pnpm install
composer install
pnpm build
```

Then run a throwaway WordPress with the plugin mounted:

```sh
pnpm playground
```

That serves [WordPress Playground](https://wordpress.org/playground/) on <http://localhost:8896> from `.wp/blueprint.json`, logged in as `admin` / `password`. Plugin Check is installed alongside it.

## How it works

| Part        | What it does                                                                                                                                   |
| ----------- | ---------------------------------------------------------------------------------------------------------------------------------------------- |
| `Mail`      | Swaps `$phpmailer` for `Mailer` on the `wp_mail` filter. Labels login mail for the router.                                                     |
| `Mailer`    | PHPMailer builds the message as usual. `postSend()` hands it to the router, or to the queue.                                                   |
| `Router`    | Calls the [viesti-router](https://github.com/JCO-Digital/viesti-router) API and tells temporary problems from refusals.                        |
| `Queue`     | Table `{base_prefix}jcore_viesti_queue`. Cron runs every minute, only while mail is waiting. Mail is never sent past the router.               |
| `Enrolment` | Trades a one-time code for the key and stores it as `JCORE_VIESTI_KEY` in `wp-config.php`, or in the database when that file can't be changed. |

-   **Standby:** until sending is enabled, only test mails go to the router.
-   **Local environments** (`WP_ENVIRONMENT_TYPE` is `local`) are left alone, so mail ends up in the local mail catcher.
-   **Login mail** is a Two Factor code, or a password reset for a user who can edit content. The label applies only to the next mail, and only if that user is its only recipient. A new 2FA plugin needs its own hook in `Mail`.
-   **`JCORE_VIESTI_ROUTER`** in `wp-config.php` overrides the saved router address.

## WP-CLI

| Command                                         | What it does                                                    |
| ----------------------------------------------- | --------------------------------------------------------------- |
| `wp jcore-viesti enrol <code> [--router=<url>]` | Connect the site. The key is never printed.                     |
| `wp jcore-viesti status [--format=json]`        | Connection, waiting mail, other mail plugins.                   |
| `wp jcore-viesti test <address>`                | Send a test mail and wait until a provider accepts it.          |
| `wp jcore-viesti enable [--force]`              | Send the site's mail through the router. Checks the connection. |
| `wp jcore-viesti disable`                       | Back to standby.                                                |
| `wp jcore-viesti flush`                         | Try to send waiting mail now.                                   |

## REST API

Namespace `jcore-viesti/v1`, for the settings screen. Every route needs `manage_options`, or `manage_network_options` on multisite.

| Route           | Parameters       | Returns                                      |
| --------------- | ---------------- | -------------------------------------------- |
| `GET /status`   |                  | The same as `wp jcore-viesti status`.        |
| `POST /enrol`   | `router`, `code` | The status.                                  |
| `POST /enabled` | `enabled`        | The status.                                  |
| `POST /test`    | `to`             | `status`: what the router did with the mail. |
| `POST /flush`   |                  | The status.                                  |

## Tests

`tests/e2e.sh` runs the plugin in a real WordPress against a real router, with Mailpit as the provider. It takes under a minute, needs Docker and Go, and cleans up after itself. The top of the file says how to run it.

## Scripts

| Command                                  | What it does                                                  |
| ---------------------------------------- | ------------------------------------------------------------- |
| `pnpm build`                             | Build `src/` into `build/`.                                   |
| `pnpm start`                             | Same, in watch mode.                                          |
| `pnpm check`                             | Everything CI lints: ESLint, Stylelint and PHPCS.             |
| `pnpm lint:js` / `lint:css` / `lint:php` | One linter at a time.                                         |
| `pnpm format`                            | Format `src/` with `wp-scripts format`.                       |
| `composer lint:fix`                      | Fix what PHPCBF can fix.                                      |
| `pnpm i18n`                              | Regenerate the POT, the MO files and the JS translation JSON. |
| `pnpm playground`                        | Serve the plugin in WordPress Playground.                     |

A `Makefile` wraps the same scripts (`make ci` is the entry point the shared publish workflow calls); it is a shim, not a second build system.

## Layout

```
jcore-viesti.php    Plugin header, constants, autoloader, bootstrap
uninstall.php   Removes stored data on delete
includes/       Classes; Jcore\Viesti\Foo_Bar lives in includes/class-foo-bar.php
src/            Sources built by @wordpress/scripts
tests/          End-to-end test
languages/      .po sources; .pot, .mo and .json are generated
```

## Releasing

Pushing to `main` runs `.github/workflows/release.yml`:

1. **check** – lint, build, then run Plugin Check against the tree minus `.distignore`. Also runs on pull requests.
2. **release** – [foonver](https://github.com/foonly/foonver) reads the conventional commits since the last tag, bumps the version, syncs it into `jcore-viesti.php`, `readme.txt` and `package.json`, writes the `== Changelog ==` section of `readme.txt` and pushes the tag.
3. **publish** – the reusable workflow in [jcore-update](https://github.com/JCO-Digital/jcore-update) builds the zip, attaches it to a GitHub release, registers the version with `update.jcore.fi`, pushes to the dist repository when `dist_deploy` is `true` and posts to Slack.

Every commit that reaches `main` produces a release, so work on branches and merge through pull requests. Commit messages must follow [Conventional Commits](https://www.conventionalcommits.org/).

`.distignore` is the single list of what does not ship.

## License

GPL-2.0-or-later. See [LICENSE](LICENSE).
