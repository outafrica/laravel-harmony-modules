# Security policy

## Reporting a vulnerability

Don't open a public issue for a vulnerability. On GitHub, open this repository's **Security** tab and choose **Report a vulnerability**. Include the versions you use and the steps to reproduce the problem.

A problem that is also in `nwidart/laravel-modules`, which this package is built from, should be [reported there](https://github.com/nWidart/laravel-modules/security/advisories/new) too. A problem in the shared login belongs to [laravel-harmony](https://github.com/outafrica/laravel-harmony/security/advisories/new).

## What happens next

1. **Within 7 days:** the maintainer confirms the report, and says whether it is a vulnerability.
2. **Within 30 days:** a fix is ready, or the maintainer explains why it takes longer and what to do meanwhile. The fix is prepared in a private GitHub security advisory, with you invited to check it.
3. **On release:** the fix ships in a new patch version. The advisory is published, with a CVE when the problem is serious, and the release notes name it.

You are credited by name in the advisory and the release notes, unless you ask not to be. Please keep the problem private until the fix is released.

## Supported versions

| Version | Security fixes |
| --- | --- |
| Latest 0.2.x | Yes |
| Older versions | No. Update to the latest |

Before 1.0, only the latest release gets fixes. [CHANGELOG.md](CHANGELOG.md) lists what each version changes.

## Verifying a release

From 0.1.1, each release is signed with [Sigstore](https://www.sigstore.dev/) by the release workflow, with no key stored anywhere. The signature says which commit and workflow run made the file.

Composer installs from the release's tag. Each GitHub release has the same files as `laravel-harmony-modules-<version>.tar.gz`. Check it with the [GitHub CLI](https://cli.github.com/), and compare it with what you installed:

```bash
gh release download v0.2.0 --repo outafrica/laravel-harmony-modules --pattern '*.tar.gz'
gh attestation verify laravel-harmony-modules-0.2.0.tar.gz --repo outafrica/laravel-harmony-modules
```

From the first release after 0.1.1, the `v<version>` tag is signed too, with [gitsign](https://github.com/sigstore/gitsign), so it shows who made it and that it hasn't moved. GitHub doesn't list it as verified, since it doesn't know Sigstore's certificates. Check it with gitsign itself, in a clone of the repository:

```bash
git fetch --tags
gitsign verify-tag --certificate-identity https://github.com/outafrica/laravel-harmony-modules/.github/workflows/release.yml@refs/heads/main \
  --certificate-oidc-issuer https://token.actions.githubusercontent.com v<version>
```

A valid signature comes from the workflow `.github/workflows/release.yml` on `main` in this repository.

## What to expect

What the package protects, and what it leaves to you, is in the [assurance case](docs/assurance-case.md). In short:

- Only your PHP app can reach the Rust and Go companions. They listen on the same machine and need a secret made from `APP_KEY`.
- Your PHP middleware doesn't run for requests to Rust and Go modules. Check who may see a page in the module itself.
- Modules of one language share one companion, and aren't isolated from each other.
