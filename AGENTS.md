# Working on TypeRocket Core

Read `dev/README.md` first. It explains the local environment, the three repositories (root project, Core, Pro), and how to run the tests.

Rules that are easy to get wrong:

- **Make local setup files, never commit them.** Docker files, `.env`, and anything copied from `dev/templates` must exist to run tests and must stay out of every commit in the root project, Core, and Pro. Change the templates in `dev/templates` instead.
- **Do not add files to the root project for tooling.** It is what people install with `composer create-project`.
- **Stay backward compatible.** Many sites run this code. Keep existing defaults; make new behavior opt-in. Keep source changes small.
- **Commit locally only.** Do not push, tag, or open pull requests unless asked.
- **Run the tests before calling work done:** `docker/bin/phpunit` for Core and `docker/bin/phpunit-pro` for Pro, from the root project.
- **Tests use the real local database** and clean up after themselves. A test you add must do the same.
