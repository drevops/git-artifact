# Releasing

Follow this guide to release a new version of Git Artifact. It's for maintainers with write access to the repository. It covers what a release publishes, the setup each release workflow needs and the steps to publish a version. To change the code, follow [`CONTRIBUTING.md`](CONTRIBUTING.md).

To change how this project releases, follow [Change the release process](#change-the-release-process).

## What a release publishes

A version tag is 3 numbers with an optional suffix, such as `1.2.3` or `1.2.3-rc.1`, with no `v`. Pushing a version tag starts the release workflows. Each release workflow checks the tag before it builds anything. It stops when the tag doesn't match the version format or the tagged commit isn't on `main`.

The `Draft release notes` workflow keeps a draft release, with notes for every pull request merged into `main` and every commit pushed to it without one.

### PHP release assets

`Release PHP` builds the `git-artifact` PHAR and publishes the release after it attaches the assets. A build attestation is a signed record of the workflow run that built an asset. In the asset names, `TAG` is the version tag. `Release PHP` attaches these assets:

| Asset | Content |
|---|---|
| `git-artifact` | The PHAR |
| `git-artifact-php-TAG.sha256` | The SHA-256 checksum of `git-artifact` |
| `git-artifact-php-TAG.sha256.asc` | The GPG signature of `git-artifact-php-TAG.sha256` |
| `git-artifact-php-TAG.intoto.jsonl` | The build attestation of `git-artifact` and `git-artifact-php-TAG.sha256` |

To verify the assets, follow [`SECURITY.md`](SECURITY.md).

`Release PHP` runs in 2 jobs. The `build` job builds, checksums and attests the assets, and it never reads a secret. The `publish` job signs the `.sha256` file and attaches the assets to the draft release. It then compares the name and SHA-256 digest of every asset on the draft with the files it built. It publishes the release only when they match.

### Docker image

`Release Docker` pushes the `drevops/git-artifact` image to Docker Hub for `linux/amd64` and `linux/arm64`, tagged with the version. The highest stable version also gets `latest`. The image carries build provenance, a software bill of materials (SBOM) and a build attestation.

To publish to another image name, set the `DOCKER_IMAGE` repository variable under **Settings > Secrets and variables > Actions > Variables**.

## Release environments

The publishing jobs run in 2 GitHub environments. An environment's rules decide which branches and tags can use its secrets, and who approves a job before it starts.

| Environment | Used by | Secrets |
|---|---|---|
| `release` | `Release PHP` and `Release Docker` | The [signing secrets](#release-signing), `DOCKER_USER` and `DOCKER_PASS` |
| `canary` | `Test Docker`, to push the `canary` image from `main` | `DOCKER_USER` and `DOCKER_PASS` |

`DOCKER_USER` is a Docker Hub username, and `DOCKER_PASS` is a Docker Hub access token.

To set up both environments:

1. Preview the changes to the repository. The command needs [GitHub CLI](https://cli.github.com) and a GitHub token in `SCAFFOLD_GITHUB_TOKEN`. It covers every section of the [GitHub repository setup](https://getscaffold.dev/github):

   ```bash
   curl -fsSL https://getscaffold.dev/install.sh | bash -s -- github --no-github-labels-prune --dry-run
   ```

2. Apply the changes by running the same command without `--dry-run`. It makes the token's user the reviewer of `release`. To pick other reviewers, add `--github-release-reviewers=LOGIN1,LOGIN2`.
3. Open **Settings > Environments**. Confirm that `release` has a required reviewer and allows only version tags, and that `canary` allows only `main`.
4. Store the Docker Hub credentials in both environments. Each command prompts for its value:

   ```bash
   gh secret set DOCKER_USER --env release --repo drevops/git-artifact
   gh secret set DOCKER_PASS --env release --repo drevops/git-artifact
   gh secret set DOCKER_USER --env canary --repo drevops/git-artifact
   gh secret set DOCKER_PASS --env canary --repo drevops/git-artifact
   ```

5. Delete the `DOCKER_USER` and `DOCKER_PASS` repository secrets. A workflow on any branch can read a repository secret, so the environments protect only credentials that have no repository copy.

## Release signing

The `publish` job signs `git-artifact-php-TAG.sha256` with the `Git Artifact Release Signing` key, fingerprint `1468 C246 213B 8658 33BE  4A60 5F86 D116 C8B2 2A96`. The public half of the key lives on [keys.openpgp.org](https://keys.openpgp.org) under the signing address `alex+git-artifact@drevops.com`. The job and verifiers fetch the key from there by that address.

keys.openpgp.org publishes an address on a key only after the address owner confirms it from that mailbox. A verifier who fetches the key by the address gets the key the maintainer confirmed. Someone who changes the repository's secrets can't replace that key without access to the mailbox.

The job reads these secrets from the `release` environment:

| Secret | Content |
|---|---|
| `GPG_PRIVATE_KEY` | The private key, exported on its own |
| `GPG_PASSPHRASE` | The key's passphrase, when it has one |
| `RELEASE_GPG_KEY_EMAIL` | The signing address |

The job stops unless `GPG_PRIVATE_KEY` holds exactly 1 key and keys.openpgp.org has confirmed that key for `RELEASE_GPG_KEY_EMAIL`. After signing, it checks the signature with `gpgv` against the keyserver copy only.

### Set up signing

Run these steps on a machine that holds the private key. They add the signing address to the key, publish the key and store the secrets:

1. Add the signing address to the key. The fingerprint stays the same:

   ```bash
   gpg --quick-add-uid 1468C246213B865833BE4A605F86D116C8B22A96 "Git Artifact Release Signing <alex+git-artifact@drevops.com>"
   ```

2. Upload the public key to keys.openpgp.org:

   ```bash
   gpg --export 1468C246213B865833BE4A605F86D116C8B22A96 | curl -T - https://keys.openpgp.org
   ```

3. Open the link that the upload prints, and request verification of `alex+git-artifact@drevops.com`. Confirm it from the email that keys.openpgp.org sends.
4. Confirm that keys.openpgp.org returns the key for the address:

   ```bash
   curl -fsSL https://keys.openpgp.org/vks/v1/by-email/alex%2Bgit-artifact%40drevops.com | gpg --show-keys
   ```

   The output shows the fingerprint `1468C246213B865833BE4A605F86D116C8B22A96`.

5. Store the key and the signing address in the `release` environment. The second command prompts for the address:

   ```bash
   gpg --armor --export-secret-keys 1468C246213B865833BE4A605F86D116C8B22A96 | gh secret set GPG_PRIVATE_KEY --env release --repo drevops/git-artifact
   gh secret set RELEASE_GPG_KEY_EMAIL --env release --repo drevops/git-artifact
   ```

### Extend or replace the key

The key expires on 2028-11-09. To extend it, run the following command, then repeat steps 2 and 5 of [Set up signing](#set-up-signing):

```bash
gpg --quick-set-expire 1468C246213B865833BE4A605F86D116C8B22A96 2y
```

Then replace the expiry date on this page with the one that `gpg --list-keys 1468C246213B865833BE4A605F86D116C8B22A96` prints.

To replace the key:

1. Create a key for the signing address. `gpg` asks for a passphrase and prints the new fingerprint:

   ```bash
   gpg --quick-generate-key "Git Artifact Release Signing <alex+git-artifact@drevops.com>" ed25519 sign 2y
   ```

2. Follow steps 2-5 of [Set up signing](#set-up-signing) with the new fingerprint, and store the new passphrase in `GPG_PASSPHRASE`. keys.openpgp.org links each address to 1 key, so confirming the address moves it to the new key.
3. Replace the fingerprint on this page and in [`SECURITY.md`](SECURITY.md).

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

3. On the **Actions** tab, open the `Release PHP` and `Release Docker` runs for the tag. When a run shows **Review deployments**, click it, select `release` and click **Approve and deploy**.
4. Confirm that both runs pass and that the release lists every asset in [PHP release assets](#php-release-assets). Re-run a canceled or failed run from the **Actions** tab.

To release a pre-release, tag a version with a suffix, such as `1.2.3-rc.1`. `Release PHP` creates a separate GitHub release with generated notes and marks it as a pre-release. The draft keeps its notes for the final release.

## Change the release process

The maintainers decide how this project releases. To change where a release starts or where its assets get built, change the release workflows in `.github/workflows`.

When the process changes, update this guide in the same pull request as the workflow change. Keep these parts of the guide current:

- Where a release starts, and the commands or buttons that start it
- What each workflow publishes, and where
- The secrets and settings each workflow needs
- The checks that confirm a release worked

The [Scaffold release documentation](https://getscaffold.dev/ci/release) explains each release workflow in depth.
