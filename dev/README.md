# Developing TypeRocket

This folder is for people working on TypeRocket itself: Core, Pro, and the root project. It holds the setup notes and the file templates for a local environment that can run the test suites.

It is not part of the package. `/dev` is marked `export-ignore` in `.gitattributes`, so Composer installs of `typerocket/core` do not include it.

## Rules

1. **Make the local files, never commit them.** The Docker files, `.env`, and anything else you copy out of `dev/templates` must exist on your machine to run the tests. They must not be committed to the root project, Core, or Pro. The root project is what people get from `composer create-project`, and files like `compose.yaml` at its root would collide with their own setups.
2. **Templates live here, at template paths.** If you improve your local setup in a way others need, copy the change back into `dev/templates` and commit that.
3. **No proxy assumptions.** The templates serve the site on a plain host port. A reverse proxy is each developer's own choice and goes in `compose.override.yaml`.

## How the three repositories fit together

| Repository | Where it sits locally | What it is |
|---|---|---|
| `TypeRocket/typerocket` | project root | The root install: `app/`, `config/`, `wordpress/`, `galaxy` |
| `TypeRocket/core` | `vendor/typerocket/core` | The framework. Has the main test suite |
| `TypeRocket/professional` | `vendor/typerocket/professional` | Pro. Has its own tests |

Core and Pro are worked on as git checkouts inside the root project's `vendor` folder, each on its own branch. A change often spans more than one of them, and each is committed in its own repository.

## Setup

Run everything from the root project unless a step says otherwise.

### 1. Get the code

```bash
git clone git@github.com:TypeRocket/typerocket.git typerocket && cd typerocket
git clone git@github.com:TypeRocket/core.git vendor/typerocket/core
git clone git@github.com:TypeRocket/professional.git vendor/typerocket/professional
```

Check out the branch you are working on in each (for example `v7.0`).

### 2. Copy the templates

```bash
cp vendor/typerocket/core/dev/templates/compose.yaml compose.yaml
cp vendor/typerocket/core/dev/templates/env.example .env
cp -R vendor/typerocket/core/dev/templates/docker docker
```

### 3. Keep the copies out of git

```bash
cat vendor/typerocket/core/dev/templates/git-exclude.txt >> .git/info/exclude
```

`.git/info/exclude` is local to your clone. We use it instead of the root project's `.gitignore` because that file ships to everyone who starts a project from the root install.

### 4. Start the stack

```bash
docker compose up -d --build
```

This runs nginx, PHP-FPM, and MySQL with the project folder mounted into the containers. The site is at http://localhost:8080 unless you changed `APP_PORT` in `.env`.

Set the PHP version with `PHP_VERSION` in `.env` (for example `8.4` or `8.5`), then rebuild:

```bash
docker compose build php && docker compose up -d php
```

### 5. Install dependencies and WordPress

```bash
docker compose exec php composer install
docker compose exec php php galaxy root:install typerocket typerocket typerocket
```

`composer install` in the root project must not replace your Core and Pro checkouts. If it does, clone them again as in step 1.

Then edit the generated `wp-config.php`:

- set `DB_HOST` to `mysql`
- add these lines above the "stop editing" comment:

```php
define( 'TYPEROCKET_ALT_DATABASE_USER', 'typerocket' );
define( 'TYPEROCKET_ALT_DATABASE_PASSWORD', 'typerocket' );
define( 'TYPEROCKET_ALT_DATABASE_DATABASE', 'typerocket_alt' );
define( 'TYPEROCKET_ALT_DATABASE_HOST', 'mysql' );
define( 'TYPEROCKET_GOOGLE_MAPS_API_KEY', '12345678910' );
```

The MySQL container creates the `typerocket_alt` database and its `some_table` the first time its data volume is made. The tests need both.

Install WordPress:

```bash
docker compose exec php wp --allow-root --path=wordpress core install \
  --url=http://localhost:8080 --title="TypeRocket" \
  --admin_user=admin --admin_email=you@example.com --prompt=admin_password
```

### 6. Install Core's test tools

```bash
docker compose exec -w /var/www/html/vendor/typerocket/core php composer install
```

Pro does not need its own install. Its tests run with Core's PHPUnit.

### Optional: a reverse proxy

Copy `dev/templates/compose.override.proxy.yaml` to `compose.override.yaml` in the root project and change the host name and network to match your proxy. It is a Traefik example; any proxy that forwards to the `web` service on port 80 works. nginx already passes `X-Forwarded-Proto` through, so WordPress sees HTTPS.

## Running the tests

```bash
docker/bin/phpunit                       # Core, whole suite
docker/bin/phpunit --filter JobQueueTest # Core, matching tests
docker/bin/phpunit-pro                   # Pro, whole suite
docker/bin/phpunit-pro --filter Mailgun  # Pro, matching tests
```

Both wrappers pass any other PHPUnit arguments through.

Things to know:

- **The tests use the real local database.** They create and delete posts, users, terms, and Action Scheduler actions in the site you set up above. Do not point this at a site you care about.
- **Pro tests load Pro themselves.** The root project only requires `typerocket/core`, so Pro's test bootstrap registers Pro's classes and helper functions when the project has not.
- **Job queue tests run against the installed Action Scheduler.** Core allows `^3.9 || ^4.0`. To test the other major version, change the installed copy in the root project's `vendor/woocommerce/action-scheduler` and run the job tests again.
- **A failed run can leave data behind.** If a later run fails on a count that is off by a few, look for leftover test posts or actions before looking for a bug.

## Browser tests

Core and Pro have browser tests that compare pictures of their screens before and after a change, once per admin colour scheme. Run them before and after any change to the Sass or to field markup. They need the setup above plus a fixture plugin and Playwright:

- Core: `tests/ui/README.md` (form fields, the searchable select, items, search, repeater, tabs)
- Pro: `vendor/typerocket/professional/tests/ui/README.md` (the Editor field and the Dev Tools toolbar)

Baselines are made on each machine and are not committed.

## Testing a different PHP version

Change `PHP_VERSION` in `.env`, rebuild the `php` service as shown in step 4, and run both suites. Core's CI runs the Core suite on each supported PHP version; Pro is only tested locally.

## Changing the templates

The files in `dev/templates` are copies of a working setup. When you change one:

1. Make the change in your local copy and confirm the stack and tests still work.
2. Copy the file back into `dev/templates`.
3. Commit the template in Core. Do not commit your local copy.
