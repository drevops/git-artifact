# Threat model: Git Artifact
<!-- threat-model-format: 1 -->

This file guides security reviews of Git Artifact. Entries marked `(assumed)` aren't stated elsewhere in the repository, so a maintainer needs to confirm them.

## System

Git Artifact is a PHP command-line tool. It commits a source repository's working tree, minus ignored files, and pushes the commit to a destination Git repository.
It ships as a PHAR on GitHub releases, a Docker image on Docker Hub and a Composer package on Packagist.
It mostly runs in CI jobs that hold push credentials for the destination `(assumed)`. It opens no network port and stores no credentials.
`tests/`, `.circleci/` and the demo deployment jobs in `test-php.yml` don't ship.

## Principals

- P1 Fork contributor: anyone who opens a pull request from a fork. Controls: the pull request's code, branch name and title. Trusted for: nothing.
- P2 Source repository contributor: a person who can push branches or tags to a repository that Git Artifact packages. Controls: filenames, file content, symlinks, nested repositories, branch names and tag names. Trusted for: the content of the artifact.
- P3 Destination server: the Git server that receives the push. Controls: its branch names, commit dates, default branch and error output. Trusted for: storing the artifact.
- P4 Upstream publisher: the publisher of a Composer package, GitHub Action or base image that this project uses. Controls: the content of new releases. Trusted for: releases older than the cooldown `(assumed)`.
- P5 Collaborator: a person with write access to this repository. Controls: branches, tags and draft releases. Trusted for: merging code, but not for replacing release assets `(assumed)`.
- P6 Operator: the person or CI configuration that runs Git Artifact. Controls: every argument, environment variable and Git configuration value. Trusted for: everything on the machine that runs it.

## Assets

- A1 Destination repository: an attacker who can push to it controls what gets deployed.
- A2 Push credentials: the SSH agent or credential helper of the job that runs Git Artifact.
- A3 Source files that must stay private: secrets that the packaging `.gitignore` excludes from the artifact.
- A4 Release signing key: the `GPG_PRIVATE_KEY` secret. Its holder can sign a malicious binary.
- A5 Docker Hub credentials: their holder can replace the published image.
- A6 Published releases: the PHAR and image that other projects run with their own push credentials.

## Wanted

- W1 A filename, branch name or tag name from P2 that runs a command or adds an option to `git`. Where: S1. Why: the job holds push credentials `(assumed)`.
- W2 A file that the packaging `.gitignore` excludes but that still reaches the destination. Where: S1. Why: it can publish secrets `(assumed)`.
- W3 A file deleted outside the source repository, for example through a symlink. Where: S1. Why: packaging deletes files `(assumed)`.
- W4 Stale cleanup that deletes the default branch, the pushed branch or a branch that no pattern matches. Where: S2. Why: the deletion runs on the destination `(assumed)`.
- W5 An SSH push that uses a classical key exchange without a warning. Where: S3. Why: the README promises a post-quantum key exchange.
- W6 A release that contains a file the release run didn't build. Where: S4. Why: users run it with their own credentials `(assumed)`.
- W7 A workflow that lets P1 read a secret or write to the repository. Where: S4, S5. Why: P1 is anyone `(assumed)`.

## Not wanted

## Validation

- V1 A finding names the principal, the input it controls and the code path to the harmful operation `(assumed)`.
- V2 A finding that needs only the operator's own arguments or environment shows how a less trusted principal reaches them `(assumed)`.
- V3 Packaging, cleanup and key exchange behavior is covered by the tests in `tests/Functional`. Run them with `composer test`.

## Surfaces

### S1 Packaging

- paths: `src/Commands/ArtifactCommand.php`, `src/Git/ArtifactGitRepository.php`, `src/Traits/FilesystemTrait.php`, `src/Traits/TokenTrait.php`
- reached by: P2, P6
- input: filenames, symlinks, nested `.git` directories, branch names and tag names of the source repository
- invariants:
  - I1 Every `git` command goes through the runner as an argument list, never as a concatenated shell string. Enforced: `src/Git/ArtifactGitRepository.php` `run`.
  - I2 The destination branch name is validated after its tokens are replaced and before it's used. Enforced: `src/Commands/ArtifactCommand.php` `resolveOptions`, `src/Git/ArtifactGitRepository.php` `isValidBranchName`.
  - I3 The remote is an existing local path or matches the accepted URL format. Enforced: `src/Git/ArtifactGitRepository.php` `addRemote`, `isValidRemote`.
  - I4 Tracked files and symlinks that the packaging `.gitignore` ignores are removed before the commit. Enforced: `src/Git/ArtifactGitRepository.php` `removeIgnoredFiles`.
  - I5 A dry run doesn't push. Enforced: `src/Commands/ArtifactCommand.php` `doExecute`.
- sinks: `git` processes, recursive file deletion, a forced push

### S2 Stale branch cleanup

- paths: `src/Commands/ArtifactCommand.php`, `src/Git/ArtifactGitRepository.php`
- reached by: P2, P3, P6
- input: branch names, commit dates and the default branch that the destination reports
- invariants:
  - I6 The pushed branch and the destination's default branch are never deleted. Enforced: `src/Git/ArtifactGitRepository.php` `filterStaleBranches`.
  - I7 Cleanup deletes nothing when the default branch is unknown. Enforced: `src/Commands/ArtifactCommand.php` `cleanupStaleBranches`.
  - I8 Cleanup needs at least 1 pattern, and it deletes only branches that match a pattern and are older than the set age. Enforced: `src/Commands/ArtifactCommand.php` `resolveOptions`, `src/Git/ArtifactGitRepository.php` `filterStaleBranches`.
- sinks: `git push --delete` on the destination

### S3 SSH key exchange

- paths: `src/Ssh/**`, `src/Commands/ArtifactCommand.php`
- reached by: P3, P6
- input: the SSH command of the operator, the client's algorithm list and the server's error output
- invariants:
  - I9 A push to an SSH remote allows only post-quantum algorithms, or it logs a warning that names the reason. Enforced: `src/Commands/ArtifactCommand.php` `configureKeyExchange`.
  - I10 The push stops when the local client supports no post-quantum algorithm. Enforced: `src/Commands/ArtifactCommand.php` `configureKeyExchange`.
  - I11 A push limited to post-quantum algorithms opens its own SSH connection. Enforced: `src/Ssh/KeyExchange.php` `buildCommand`.
- sinks: the SSH client process, `GIT_SSH_COMMAND`

### S4 Release pipeline

- paths: `.github/workflows/release-php.yml`, `.github/workflows/release-docker.yml`, `.github/workflows/draft-release-notes.yml`, `.github/release-drafter.yml`, `box.json`, `Dockerfile`
- reached by: P4, P5
- input: version tags, draft release assets, pull request titles, Composer packages and base images
- invariants:
  - I12 A release starts only from a version tag on a commit of the default branch. Enforced: `.github/workflows/release-php.yml` and `.github/workflows/release-docker.yml` `Check release tag`.
  - I13 The job that builds the PHAR reads no secret. Enforced: `.github/workflows/release-php.yml` `build`.
  - I14 The signing key must match the key that keys.openpgp.org returns for the signing address. Enforced: `.github/workflows/release-php.yml` `Sign checksums`.
  - I15 A release is published only when the tag still points to the built commit, and the name and SHA-256 digest of every draft asset match the built files. Enforced: `.github/workflows/release-php.yml` `Publish the release`.
  - I16 Jobs that use the signing key or release Docker Hub credentials run in the `release` environment. Enforced: `.github/workflows/release-php.yml` `publish`, `.github/workflows/release-docker.yml` `push-release-to-registry`.
- sinks: GitHub releases, Docker Hub, build attestations

### S5 Test pipeline and dependencies

- paths: `.github/workflows/test-php.yml`, `.github/workflows/test-docker.yml`, `.github/workflows/audit.yml`, `.github/workflows/assign-author.yml`, `.circleci/config.yml`, `composer.json`, `composer.lock`, `vendor-bin/box/**`, `renovate.json`
- reached by: P1, P4, P5
- input: pull request code and branch names, and new dependency releases
- invariants:
  - I17 Workflows grant no permission by default, and each job declares the ones it needs. Enforced: `.github/workflows/test-php.yml` and `.github/workflows/test-docker.yml` `permissions`.
  - I18 Pull request code runs under the `pull_request` trigger, never `pull_request_target`. Enforced: `.github/workflows/test-php.yml`, `.github/workflows/test-docker.yml` and `.github/workflows/assign-author.yml` `on`.
  - I19 Only a push to `main` publishes the `canary` image, and the job runs in the `canary` environment. Enforced: `.github/workflows/test-docker.yml` `push-canary-to-registry`.
  - I20 Composer installs in the workflows run no package scripts. Enforced: `.github/workflows/test-php.yml` `Install dependencies`.
  - I21 New dependency releases wait for a cooldown before they enter `composer.lock`, except the packages that `composer.json` exempts. The `lowest` jobs of `test-php.yml` skip the cooldown, and their resolved set is never committed. Enforced: `composer.json` `config.policy.cooldown`, `renovate.json` `minimumReleaseAge`.
  - I22 Major, security, lock file and runtime dependency updates need a person to merge them. Enforced: `renovate.json` `vulnerabilityAlerts`, `lockFileMaintenance` and `packageRules`.
- sinks: jobs that load the deploy key, the `canary` image

## Global invariants

- G1 Every GitHub Action is pinned to a commit hash, and every base image is pinned to a digest. Enforced: `.github/workflows/*.yml` `uses`, `Dockerfile` `FROM`, `renovate.json` `pinDigests`.
- G2 The `release` and `canary` environments protect their secrets only while their deployment rules are set and no repository-level copy of the secrets exists. Enforced: the repository settings that `RELEASING.md` describes, which this repository can't show.
