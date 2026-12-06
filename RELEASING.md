# Releasing

Follow this guide to release a new version of Git Artifact. It's for maintainers with write access to the repository. It covers what a release publishes, the setup each release workflow needs and the steps to publish a version. To change the code, follow [`CONTRIBUTING.md`](CONTRIBUTING.md).

To change how this project releases, follow [Change the release process](#change-the-release-process).

## What a release publishes

A version tag is 3 numbers with an optional suffix, such as `1.2.3` or `1.2.3-rc.1`, with no `v`. Pushing a version tag starts the release workflows. Each release workflow checks the tag before it builds anything. It stops when the tag doesn't match the version format or the tagged commit isn't on `main`.

The `Draft release notes` workflow keeps a draft release, with notes for every pull request merged into `main`.

### PHP release assets

`Release PHP` builds the `git-artifact` PHAR and publishes the release after it attaches the assets. A build attestation is a signed record of the workflow run that built an asset. In the asset names, `TAG` is the version tag. `Release PHP` attaches these assets:

| Asset | Content |
|---|---|
| `git-artifact` | The PHAR |
| `SHA256SUMS` | The SHA-256 checksum of `git-artifact` |
| `SHA256SUMS.asc` | The GPG signature of `SHA256SUMS` |
| `git-artifact-php-TAG.sha256` | The SHA-256 checksums of `git-artifact` and `SHA256SUMS` |
| `git-artifact-php-TAG.intoto.jsonl` | The build attestation of `git-artifact`, `SHA256SUMS` and `git-artifact-php-TAG.sha256` |

To verify the assets, follow [`SECURITY.md`](SECURITY.md).

`Release PHP` runs in 2 jobs. The `build` job builds, checksums and attests the assets, and it never reads a secret. The `publish` job signs `SHA256SUMS`, attaches the assets to the draft release and publishes it.

### Docker image

`Release Docker` pushes the `drevops/git-artifact` image to Docker Hub for `linux/amd64` and `linux/arm64`, tagged with the version and `latest`. The image carries build provenance, a software bill of materials (SBOM) and a build attestation.

To add the Docker Hub secrets that `Release Docker` signs in with:

1. In the repository, open **Settings > Secrets and variables > Actions**.
2. On the **Secrets** tab, add a `DOCKER_USER` secret with your Docker Hub username.
3. Add a `DOCKER_PASS` secret with a Docker Hub access token.

To publish to another image name, set the `DOCKER_IMAGE` repository variable on the **Variables** tab of the same page.

## Release signing

The `publish` job signs `SHA256SUMS` with the `Git Artifact Release Signing` key. It reads the private key from the `GPG_PRIVATE_KEY` secret, plus `GPG_PASSPHRASE` when the key has one. Both secrets live in the `release` environment.

The job then checks the signature against `release-key.asc` and the fingerprint pinned in `GPG_FINGERPRINT` in `release-php.yml`. `release-key.asc` in the repository root is the public half of the key, so the signature must verify against the key that users download.

The key has the fingerprint `1468 C246 213B 8658 33BE  4A60 5F86 D116 C8B2 2A96` and expires on 2028-11-09.

To extend the key before it expires, run the following commands. The fingerprint stays the same, so only `release-key.asc` and the `GPG_PRIVATE_KEY` secret change:

```bash
gpg --quick-set-expire 1468C246213B865833BE4A605F86D116C8B22A96 2y
gpg --armor --output release-key.asc --export 1468C246213B865833BE4A605F86D116C8B22A96
gpg --armor --export-secret-keys 1468C246213B865833BE4A605F86D116C8B22A96 | gh secret set GPG_PRIVATE_KEY --env release --repo drevops/git-artifact
```

Then replace the expiry date on this page with the one that `gpg --list-keys 1468C246213B865833BE4A605F86D116C8B22A96` prints.

To replace the key, update 3 places:

1. Export the new key and the previous one together into `release-key.asc`, so the signatures of earlier releases still verify:

   ```bash
   gpg --armor --output release-key.asc --export NEW_FINGERPRINT 1468C246213B865833BE4A605F86D116C8B22A96
   ```

   `NEW_FINGERPRINT` is the fingerprint of the new key.

2. Set `GPG_FINGERPRINT` in `release-php.yml` to the new fingerprint, and list both fingerprints in [Verify a PHP release asset](SECURITY.md#verify-a-php-release-asset) in `SECURITY.md`.
3. Store the new key in the `GPG_PRIVATE_KEY` and `GPG_PASSPHRASE` secrets of the `release` environment.

To have a reviewer approve each release before the `publish` job reads the key, add **Required reviewers** to the `release` environment under **Settings > Environments**. If you limit the environment's deployment branches, allow the version tags.

## Release a version

A release starts on your machine, with a version tag. Follow 2 rules for every release:

- Release only by pushing the tag. `Release PHP` stops when the release for the tag is already published, so clicking **Publish release** on the draft leaves the release without its assets.
- Push 1 version tag at a time. Runs of `Release PHP` publish 1 at a time. GitHub keeps 1 run waiting and cancels any run that waited before it.

To release a version:

1. Optional: On the repository's **Releases** page, open the draft release and edit its notes.
2. On an up-to-date `main`, tag the commit and push the tag:

   ```bash
   git tag 1.2.3
   git push origin 1.2.3
   ```

3. On the **Actions** tab, open the `Release PHP` and `Release Docker` runs for the tag. Confirm that both runs pass and that the release lists every asset in [PHP release assets](#php-release-assets). Re-run a canceled or failed run from the same tab.

To release a pre-release, tag a version with a suffix, such as `1.2.3-rc.1`. `Release PHP` marks its GitHub release as a pre-release.

## Change the release process

The maintainers decide how this project releases. To change where a release starts or where its assets get built, change the release workflows in `.github/workflows`.

When the process changes, update this guide in the same pull request as the workflow change. Keep these parts of the guide current:

- Where a release starts, and the commands or buttons that start it
- What each workflow publishes, and where
- The secrets and settings each workflow needs
- The checks that confirm a release worked

The [Scaffold release documentation](https://getscaffold.dev/ci/release) explains each release workflow in depth.
