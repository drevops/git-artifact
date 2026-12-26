# Contributing

Thank you for considering a contribution to this project. Follow this guide to install the dependencies and run the same linters and tests that CI runs on your pull request. Run the section for each stack your change touches, from the repository root.

## PHP

The functional tests commit to real git repositories, so set `user.name` and `user.email` in your git config first.

Install the dependencies, then run the linters and the tests:

```bash
composer install
composer lint
composer test
```

To fix the PHP_CodeSniffer and Rector issues that the linters report, run `composer lint-fix`. To write a coverage report to `.logs/`, enable the PCOV or Xdebug extension and run `composer test-coverage`. Xdebug also needs `XDEBUG_MODE=coverage`.

To build the standalone PHAR into `.build/git-artifact`, run `composer build`.

## Docker

Lint the `Dockerfile`, build the image and run a container from it:

```bash
docker run --rm -i hadolint/hadolint:v2.15.1@sha256:32dac94127fd60b7b7e3fbfc65e1383b9b5e25c9bfd7b8536de7a539fe68a12d < Dockerfile
docker build -t drevops/git-artifact .
docker run --rm drevops/git-artifact --help
```

The container prints the `git-artifact` help.

## Issues and pull requests

Report a bug or request a feature in [GitHub issues](https://github.com/drevops/git-artifact/issues). Report a vulnerability privately, as [`SECURITY.md`](SECURITY.md) describes.

To submit a change, push it to a branch of your fork and open a pull request against `main`. Follow 2 rules for every pull request:

- Add tests with every new feature and every bug fix, in `tests/Unit` or `tests/Functional`.
- Run `composer lint` and `composer test` until both pass.

A pull request merges after the checks that the `main` ruleset requires pass:

| Checks | Source |
|---|---|
| **PHP `VERSION`, Deps `DEPS`, ubuntu-latest**, for `VERSION` 8.3, 8.4, 8.5 and 8.6 and `DEPS` normal and lowest | `test-php.yml` |
| **Build PHAR**, **deploy-branch** and **deploy-force-push** | `test-php.yml` |
| **Docker** | `test-docker.yml` |
| **Security**, **CodeQL** and **Semgrep OSS** | `audit.yml` |
| **ci/circleci: build**, **ci/circleci: deploy-branch** and **ci/circleci: deploy-force-push** | `.circleci/config.yml` |

The ruleset also blocks a merge when CodeQL or Semgrep finds a new alert of high or critical severity, or a new error.

## Releasing

To release a version or change the release signing key, follow [`RELEASING.md`](RELEASING.md).
