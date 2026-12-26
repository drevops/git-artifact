# Security policy

This page is for anyone who finds a security issue in Git Artifact or wants to check that a release came from it.

## Supported versions

Security fixes go into the latest release only. Before you report an issue, confirm that it affects the latest release or `main`.

## Report a vulnerability

Report a vulnerability privately, so it stays hidden until a fix is out. Use either channel:

- Open a [private security advisory](https://github.com/drevops/git-artifact/security/advisories/new). The same form opens from **Report a vulnerability** on the repository's **Security** tab.
- Email security@drevops.com.

Keep the details out of public issues, pull requests and discussions.

Include the following in your report:

- The affected version, or the commit on `main`
- What an attacker can do with the issue
- The steps to reproduce it, with a proof of concept when you have one
- Any fix or workaround you know of

## What happens after you report

We reply to every report within 14 days. When we confirm the issue, we agree a disclosure date with you and prepare the fix in a private fork.

We disclose the issue in a GitHub security advisory, published with the release that fixes it. The advisory credits you unless you ask to stay anonymous, and it carries a CVE identifier when the issue needs one.

## Verify a PHP release asset

Each release carries the `git-artifact` binary, a GPG-signed checksum file and a build attestation. The attestation shows that this repository's release workflow built the binary. The signature shows that the maintainers' key signed its checksum.

To verify a downloaded binary:

1. Download the binary of the latest release:

   ```bash
   curl -fsSLO https://github.com/drevops/git-artifact/releases/latest/download/git-artifact
   ```

2. Check the attestation with [GitHub CLI](https://cli.github.com). Replace `TAG` with the release's tag in every command of this step. The check passes only for a file that the release workflow built from that tag:

   ```bash
   gh attestation verify git-artifact --repo drevops/git-artifact --signer-workflow drevops/git-artifact/.github/workflows/release-php.yml --source-ref refs/tags/TAG
   ```

   To check it offline, download `git-artifact-php-TAG.intoto.jsonl` from the release and save the trust roots with `gh attestation trusted-root > trusted_root.jsonl` while still online. Then add `--bundle git-artifact-php-TAG.intoto.jsonl --custom-trusted-root trusted_root.jsonl`.

   Or check the signature and the checksum with GPG. Download `git-artifact-php-TAG.sha256` and `git-artifact-php-TAG.sha256.asc` from the release, then run:

   ```bash
   curl -fsSL https://keys.openpgp.org/vks/v1/by-email/alex%2Bgit-artifact%40drevops.com | gpg --dearmor > release-key.gpg
   gpgv --keyring ./release-key.gpg git-artifact-php-TAG.sha256.asc git-artifact-php-TAG.sha256
   sha256sum --check --ignore-missing git-artifact-php-TAG.sha256
   ```

   On macOS, run `shasum -a 256 --check --ignore-missing git-artifact-php-TAG.sha256` for the last command.

   keys.openpgp.org returns the key for `alex+git-artifact@drevops.com` only after the maintainer confirms that address, and `gpgv` trusts only the key in `release-key.gpg`. A signature by any other key fails. The key's fingerprint is `1468 C246 213B 8658 33BE  4A60 5F86 D116 C8B2 2A96`.

   Releases up to 1.10.0 carry `SHA256SUMS` and `SHA256SUMS.asc` in place of the `.sha256` files. They're signed by the same key, so check them with `gpgv --keyring ./release-key.gpg SHA256SUMS.asc SHA256SUMS`.
3. Make the verified binary executable:

   ```bash
   chmod +x git-artifact
   ```

## Verify a Docker image

Each release image carries a build provenance attestation. Check it with [GitHub CLI](https://cli.github.com). Replace `TAG` with the release's version tag, such as `1.2.3`, which is also the image tag:

```bash
gh attestation verify oci://drevops/git-artifact:TAG --repo drevops/git-artifact --signer-workflow drevops/git-artifact/.github/workflows/release-docker.yml --source-ref refs/tags/TAG
```

The check needs a version tag, so it doesn't work for `latest` or `canary`. A name without a registry resolves to Docker Hub.
