# Security policy

This page is for anyone who finds a security issue in Git Artifact or wants to check that a release came from it.

## Supported versions

Security fixes go into the latest release only. Before you report an issue, confirm that it affects the latest release or `main`.

## Report a vulnerability

Report a vulnerability privately, so it stays hidden until a fix is out. Use either channel:

- Open a [private security advisory](https://github.com/drevops/git-artifact/security/advisories/new). The same form opens from **Report a vulnerability** on the repository's **Security** tab.
- Email alex@drevops.com.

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

2. Check the attestation with [GitHub CLI](https://cli.github.com):

   ```bash
   gh attestation verify git-artifact --repo drevops/git-artifact --signer-workflow drevops/git-artifact/.github/workflows/release-php.yml
   ```

   To check it offline, download `git-artifact-php-TAG.intoto.jsonl` from the release and save the trust roots with `gh attestation trusted-root > trusted_root.jsonl` while still online. Then add `--bundle git-artifact-php-TAG.intoto.jsonl --custom-trusted-root trusted_root.jsonl`. Replace `TAG` with the release's tag.

   Or check the signature and the checksum with GPG:

   ```bash
   BASE=https://github.com/drevops/git-artifact/releases/latest/download
   RAW=https://raw.githubusercontent.com/drevops/git-artifact/main

   curl -fsSLO $BASE/SHA256SUMS
   curl -fsSLO $BASE/SHA256SUMS.asc
   curl -fsSLO $RAW/release-key.asc

   gpg --show-keys --with-fingerprint release-key.asc
   gpg --import release-key.asc
   gpg --verify SHA256SUMS.asc SHA256SUMS
   sha256sum -c SHA256SUMS    # macOS: shasum -a 256 -c SHA256SUMS
   ```

   Confirm that `gpg --verify` reports a good signature from the key with this fingerprint:

   ```text
   1468 C246 213B 8658 33BE  4A60 5F86 D116 C8B2 2A96
   ```

   `gpg` also warns that the key isn't certified with a trusted signature. That warning is normal for a newly imported key, and the fingerprint match is the check that counts.

3. Make the verified binary executable:

   ```bash
   chmod +x git-artifact
   ```

## Verify a Docker image

Each published image carries a build provenance attestation. Check it with [GitHub CLI](https://cli.github.com):

```bash
gh attestation verify oci://drevops/git-artifact:TAG --repo drevops/git-artifact --signer-workflow drevops/git-artifact/.github/workflows/release-docker.yml
```

Replace `TAG` with the image tag. A name without a registry resolves to Docker Hub.
