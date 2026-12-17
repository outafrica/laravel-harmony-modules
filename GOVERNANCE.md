# Governance

Laravel Harmony Modules is a small community project with one maintainer. It is built from nWidart/laravel-modules, but is a separate project: the people who maintain nWidart/laravel-modules have no role in it. This page says who decides what, and how the project keeps going.

## Roles

**Maintainer:** [@outafrica](https://github.com/outafrica). The maintainer:

- reviews and merges pull requests, and decides what goes into each release;
- runs releases, which publish to Packagist, and approves the `release` environment that guards them;
- handles security reports, as [SECURITY.md](SECURITY.md) describes;
- keeps the accounts that publish the package: GitHub and Packagist;
- enforces the [code of conduct](CODE_OF_CONDUCT.md).

**Contributors:** anyone who reports a problem, suggests a change, reviews a pull request or sends code. [CONTRIBUTING.md](CONTRIBUTING.md) says how. Contributors don't need any permission to take part.

**Reviewers:** contributors whom the maintainer asks to review pull requests. Their approval is wanted for changes to how requests are passed to Rust and Go, the companion secret, and the shared login. Nobody holds this role yet.

## How decisions are made

1. Proposals start as an issue or a pull request, in public.
2. Anyone may comment. The maintainer looks for agreement, and explains a decision when there is none.
3. The maintainer decides, guided by these rules, in this order:
   1. Security comes first. A change must not let anyone but the PHP app reach a companion, or let a visitor change what the app tells a module.
   2. Existing modules keep working. The PHP classes keep the `Nwidart\Modules` namespace, so apps can switch from nWidart/laravel-modules unchanged.
   3. A command behaves the same for a module in PHP, Rust or Go, or stops with a message saying why it can't.
   4. Behave as Laravel does, unless that would break one of the rules above.
4. Security problems are discussed privately until a fix is released, as [SECURITY.md](SECURITY.md) says. Everything else is public.

## Becoming a maintainer

A contributor who has sent several accepted changes and reviewed others may be invited to become a maintainer. A new maintainer gets write access to the repository and, once trusted with releases, access to the publishing accounts. The project wants at least two maintainers.

## Continuity

The project must be able to continue if the maintainer can't.

- The code is MIT licensed and public, so anyone may fork and continue it, as this project did from nWidart/laravel-modules.
- Releases can only be published from this repository's release workflow, through its protected `release` environment. Whoever controls the repository controls the releases.
- Until there is a second maintainer, the maintainer keeps a [GitHub successor](https://docs.github.com/en/account-and-profile/setting-up-and-managing-your-personal-account-on-github/managing-access-to-your-personal-repositories/maintaining-ownership-continuity-of-your-personal-accounts-repositories) named for their account, who can take over the repository.
- When a second maintainer joins, they are added as an owner on Packagist, and as a reviewer of the `release` environment.

## Changing this document

Changes to this document go through a pull request like any other, and are announced in the release notes.
