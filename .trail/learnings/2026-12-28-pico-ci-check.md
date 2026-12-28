---
title: CI checks that the package installs with Pico
scope: repo
status: active
touches:
  - .github/workflows/tests.yml
---

The "PHP with Pico" job installs the package with Pico (picophp.dev) and runs `pico run-script test`. Pico reads `composer.json` and installs from Packagist like Composer, so users on Pico need nothing from us; the job only shows that it keeps working.

It uses `continue-on-error`, because Pico is at 0.2 and its failures shouldn't block a pull request or a release. It runs only in the Tests workflow, not when `release.yml` calls it.

This package is the one most likely to break under Pico: the `test` script calls `Composer\Config::disableProcessTimeout`, and the package allows `wikimedia/composer-merge-plugin`, while Pico stops on some plugin operations (see picophp.dev/differences).

Pico is pinned to one release, downloaded from GitHub and checked against the SHA-256 GitHub lists for `pico_linux_amd64`. To update it, change `PICO_VERSION` and `PICO_SHA256` together.
