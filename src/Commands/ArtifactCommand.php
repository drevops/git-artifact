<?php

declare(strict_types=1);

namespace DrevOps\GitArtifact\Commands;

use CzProject\GitPhp\GitException;
use DrevOps\GitArtifact\Exception\BranchNotFoundException;
use DrevOps\GitArtifact\Git\ArtifactGitRepository;
use DrevOps\GitArtifact\Ssh\KeyExchange;
use DrevOps\GitArtifact\Traits\FilesystemTrait;
use DrevOps\GitArtifact\Traits\LoggerTrait;
use DrevOps\GitArtifact\Traits\TokenTrait;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Filesystem\Filesystem;

/**
 * Artifact Command.
 */
class ArtifactCommand extends Command {

  use TokenTrait;
  use FilesystemTrait;
  use LoggerTrait;

  const GIT_REMOTE_NAME = 'dst';

  const MODE_BRANCH = 'branch';

  const MODE_FORCE_PUSH = 'force-push';

  const CLEANUP_STALE_AGE_DEFAULT = 7;

  const ENV_ALLOW_CLASSICAL_KEX = 'GIT_ARTIFACT_ALLOW_CLASSICAL_KEX';

  protected const SUMMARY_SEPARATOR = '----------------------------------------------------------------------';

  protected const SUMMARY_LABEL_WIDTH = 22;

  protected const SUMMARY_DATE_FORMAT = 'Y/m/d H:i:s';

  /**
   * Current Git repository.
   */
  protected ArtifactGitRepository $repo;

  /**
   * Path to the dir of the source git repository.
   */
  protected string $sourceDir = '';

  /**
   * Mode in which artifact packaging runs.
   *
   * Available modes: branch, force-push.
   */
  protected string $mode;

  /**
   * Original branch in current repository.
   */
  protected string $originalBranch = '';

  /**
   * Destination branch with optional tokens.
   */
  protected string $destinationBranch = '';

  /**
   * Local branch where artifact will be built.
   */
  protected string $artifactBranch = '';

  /**
   * Remote name.
   */
  protected string $remoteName = '';

  /**
   * Remote URL, either a URI or a local path.
   */
  protected string $remoteUrl = '';

  /**
   * Gitignore file to be used during artifact creation.
   *
   * If not set, the current `.gitignore` will be used, if any.
   */
  protected ?string $gitignoreCustom = NULL;

  /**
   * Commit message with optional tokens.
   */
  protected string $commitMessage = '';

  /**
   * Flag to specify if using dry run.
   */
  protected bool $isDryRun = FALSE;

  /**
   * Flag to specify if cleanup is required to run after packaging.
   */
  protected bool $needCleanup = TRUE;

  /**
   * Path to the log file.
   */
  protected string $logFile = '';

  /**
   * Flag to show changes made to the repo during packaging in the output.
   */
  protected bool $showChanges = FALSE;

  /**
   * Flag to fail artifact packaging when branch is missing.
   *
   * By default (false), artifact packaging is skipped with exit code 0.
   * When true, artifact packaging fails with exit code 1.
   */
  protected bool $failOnMissingBranch = FALSE;

  /**
   * Flag indicating artifact packaging was skipped due to missing branch.
   */
  protected bool $isPackagingSkipped = FALSE;

  /**
   * Flag to enable deletion of stale branches in the remote repository.
   */
  protected bool $cleanupStale = FALSE;

  /**
   * Patterns of remote branches eligible for stale cleanup.
   *
   * Each entry is a shell glob or a regex literal, as distinguished by
   * ArtifactGitRepository::isRegexPattern().
   *
   * @var list<string>
   */
  protected array $cleanupPatterns = [];

  /**
   * Age in days after which a matching remote branch is considered stale.
   */
  protected int $cleanupAge = self::CLEANUP_STALE_AGE_DEFAULT;

  /**
   * Flag to allow a classical SSH key exchange with SSH remotes.
   */
  protected bool $allowClassicalKex = FALSE;

  /**
   * Post-quantum key exchange algorithms required for an SSH remote.
   *
   * Empty when the remote does not use SSH or the requirement is not enforced.
   *
   * @var list<string>
   */
  protected array $kexAlgorithms = [];

  /**
   * Description of the SSH key exchange for the info table.
   *
   * Empty when the remote does not use SSH.
   */
  protected string $kexSummary = '';

  /**
   * Internal option to set current timestamp.
   */
  protected int $now;

  /**
   * Output interface.
   */
  protected OutputInterface $output;

  /**
   * Artifact constructor.
   *
   * @param string|null $name
   *   Command name.
   * @param \Symfony\Component\Filesystem\Filesystem|null $fs
   *   File system.
   */
  public function __construct(
    ?string $name = NULL,
    ?Filesystem $fs = NULL,
  ) {
    parent::__construct($name);
    $this->fs = $fs ?? new Filesystem();
  }

  /**
   * Configure command.
   */
  protected function configure(): void {
    $this->setName('artifact');

    $this->setDescription('Assemble a code artifact from your codebase, remove unnecessary files, and push it into a separate Git repository.');

    $this->addArgument('remote', InputArgument::REQUIRED, 'Path to the remote git repository.');

    // @formatter:off
    // phpcs:disable Generic.Functions.FunctionCallArgumentSpacing.TooMuchSpaceAfterComma
    // phpcs:disable Drupal.WhiteSpace.Comma.TooManySpaces
    $this
      ->addOption('branch',                 NULL, InputOption::VALUE_REQUIRED, 'Destination branch with optional tokens.', '[branch]')
      ->addOption('dry-run',                NULL, InputOption::VALUE_NONE,     'Run without pushing to the remote repository.')
      ->addOption('gitignore',              NULL, InputOption::VALUE_REQUIRED, 'Path to gitignore file to replace current .gitignore. Leave empty to use current .gitignore.')
      ->addOption('message',                NULL, InputOption::VALUE_REQUIRED, 'Commit message with optional tokens.', 'Deployment commit')
      ->addOption('mode',                   NULL, InputOption::VALUE_REQUIRED, 'Mode of artifact packaging: branch, force-push. Defaults to force-push.', self::MODE_FORCE_PUSH)
      ->addOption('no-cleanup',             NULL, InputOption::VALUE_NONE,     'Do not cleanup after run.')
      ->addOption('now',                    NULL, InputOption::VALUE_REQUIRED, 'Internal value used to set internal time.')
      ->addOption('log',                    NULL, InputOption::VALUE_REQUIRED, 'Path to the log file.')
      ->addOption('root',                   NULL, InputOption::VALUE_REQUIRED, 'Path to the root for file path resolution. If not specified, current directory is used.')
      ->addOption('show-changes',           NULL, InputOption::VALUE_NONE,     'Show changes made to the repo during packaging in the output.')
      ->addOption('source',                 NULL, InputOption::VALUE_REQUIRED, 'Directory where source repository is located. If not specified, root directory is used.')
      ->addOption('src',                    NULL, InputOption::VALUE_REQUIRED, 'Deprecated alias of --source. Will be removed in a future major release.')
      ->addOption('fail-on-missing-branch', NULL, InputOption::VALUE_NONE,     'Fail artifact packaging if source branch cannot be determined. By default, artifact packaging is skipped gracefully.')
      ->addOption('cleanup-stale',          NULL, InputOption::VALUE_NONE,     'Delete stale branches in the remote repository that match --cleanup-pattern and are older than --cleanup-age days.')
      ->addOption('cleanup-pattern',        NULL, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'Remote branches eligible for stale cleanup. Repeatable; each value is a comma-separated list of globs (e.g. "feature/*,bugfix/*") or a single regex literal (e.g. "/^feature\/.+$/"). A branch matching any pattern is eligible. Required when --cleanup-stale is set.')
      ->addOption('cleanup-age',            NULL, InputOption::VALUE_REQUIRED, 'Age in days after which a matching remote branch is considered stale.', (string) self::CLEANUP_STALE_AGE_DEFAULT)
      ->addOption('allow-classical-kex',    NULL, InputOption::VALUE_NONE,     'Allow a classical SSH key exchange with SSH remotes that cannot negotiate a post-quantum one. Can also be set with the ' . self::ENV_ALLOW_CLASSICAL_KEX . ' environment variable.');
    // @formatter:on
    // phpcs:enable Generic.Functions.FunctionCallArgumentSpacing.TooMuchSpaceAfterComma
    // phpcs:enable Drupal.WhiteSpace.Comma.TooManySpaces
  }

  /**
   * Perform actual command.
   *
   * @param \Symfony\Component\Console\Input\InputInterface $input
   *   Input.
   * @param \Symfony\Component\Console\Output\OutputInterface $output
   *   Output.
   *
   * @return int
   *   Status code.
   *
   * @throws \Exception
   */
  protected function execute(InputInterface $input, OutputInterface $output): int {
    $this->output = $output;

    $this->loggerInit((string) $this->getName(), $input, $output);

    try {
      $remote = $input->getArgument('remote');
      if (!is_string($remote) || empty(trim($remote))) {
        throw new \RuntimeException('Remote argument must be a non-empty string.');
      }

      $this->checkRequirements();

      $this->resolveOptions($remote, $input->getOptions());

      if ($this->isPackagingSkipped) {
        return Command::SUCCESS;
      }

      $this->configureKeyExchange();

      $this->doExecute();
    }
    catch (\Exception $exception) {
      $this->output->writeln([
        '<error>Processing failed with an error:</error>',
        '<error>' . $exception->getMessage() . '</error>',
      ]);

      return Command::FAILURE;
    }

    $this->output->writeln('<info>Artifact packaged successfully.</info>');

    return Command::SUCCESS;
  }

  /**
   * Assemble a code artifact from the codebase.
   */
  protected function doExecute(): void {
    $error = NULL;

    try {
      $this->repo->addRemote($this->remoteName, $this->remoteUrl);

      $this->showInfo();

      // Keep these as separate calls; a chained call is harder to debug.
      $repo = $this->repo;
      $repo->switchToBranch($this->artifactBranch, TRUE);
      $repo->removeSubRepositories();
      $repo->disableLocalExclude();
      $repo->replaceGitignoreFromCustom();
      // A custom .gitignore can change the set of ignored files. Add them as
      // changes first so that removeIgnoredFiles() reports them as excluded.
      $repo->addAllChanges();
      $repo->removeIgnoredFiles();
      $repo->removeOtherFiles();
      $changes = $repo->commitAllChanges($this->commitMessage);

      if ($this->showChanges) {
        $this->output->writeln(sprintf('Added changes: %s', implode("\n", $changes)));
        $this->logger->notice(sprintf('Added changes: %s', implode("\n", $changes)));
      }

      if ($this->isDryRun) {
        $this->output->writeln('<info>Cowardly refusing to push to remote. Use without --dry-run to perform an actual push.</info>');
      }
      else {
        $ref = sprintf('refs/heads/%s:refs/heads/%s', $this->artifactBranch, $this->destinationBranch);

        if ($this->mode === self::MODE_FORCE_PUSH) {
          $this->repo->push([$this->remoteName, $ref], ['--force']);
        }
        else {
          $this->repo->push([$this->remoteName, $ref]);
        }

        $this->output->writeln(sprintf('<info>Pushed branch "%s" with commit message "%s".</info>', $this->destinationBranch, $this->commitMessage));
      }

      $this->cleanupStaleBranches();
    }
    catch (GitException $exception) {
      $result = $exception->getRunnerResult();
      if (!$result) {
        // @codeCoverageIgnoreStart
        throw new \RuntimeException('Unknown error occurred.', $exception->getCode(), $exception);
        // @codeCoverageIgnoreEnd
      }

      $error = $result->getOutputAsString();
      if (!empty($result->hasErrorOutput())) {
        $error .= PHP_EOL . $result->getErrorOutputAsString();
      }

      $offer = $this->kexAlgorithms === [] ? NULL : KeyExchange::extractServerOffer($error);
      if ($offer !== NULL) {
        $error = sprintf('Unable to negotiate a post-quantum SSH key exchange with remote "%s". The server offers %s. Use --allow-classical-kex to allow a classical key exchange.', $this->remoteUrl, self::formatQuotedList($offer));
      }
    }
    catch (\Exception $exception) {
      // Capture message to allow showing a report.
      $error = $exception->getMessage();
    }

    $this->showReport($error === NULL);

    if ($this->needCleanup && $error === NULL) {
      $this->logger->notice('Cleaning up.');
      $this->repo->resetToPreviousCommit();
      $this->repo->restoreGitignoreToCustom();
      $this->repo->restoreLocalExclude();
      $this->repo->unstageAllChanges();
      $this->repo->switchToBranch($this->originalBranch);
      $this->repo->removeBranch($this->artifactBranch, TRUE);
      $this->repo->removeRemote($this->remoteName);
    }

    if (!empty($this->logFile)) {
      $this->loggerDump($this->logFile);
    }

    if ($error !== NULL) {
      $error = empty($error) ? 'Unknown error occurred.' : $error;
      throw new \RuntimeException($error);
    }
  }

  /**
   * Delete stale branches in the remote repository.
   *
   * Eligible branches match the configured patterns and have a tip commit
   * older than the configured age. The destination branch and the remote's
   * default branch are always preserved. Cleanup is best-effort: the push has
   * already succeeded, so a failure is logged and never fails the deployment.
   */
  protected function cleanupStaleBranches(): void {
    if (!$this->cleanupStale) {
      return;
    }

    try {
      $branches = $this->repo->getRemoteBranchesInfo($this->remoteName);
    }
    catch (GitException $exception) {
      $this->output->writeln('<comment>Unable to list remote branches for cleanup.</comment>');
      $this->logger->warning('Unable to list remote branches for cleanup: ' . $exception->getMessage());

      return;
    }

    $default_branch = $this->repo->getRemoteDefaultBranch($this->remoteName);
    if ($default_branch === NULL) {
      $this->output->writeln('<comment>Unable to determine the remote default branch; skipping stale cleanup for safety.</comment>');
      $this->logger->warning('Unable to determine the remote default branch; skipping stale cleanup for safety.');

      return;
    }

    $protected_branches = [$this->destinationBranch, $default_branch];

    $stale = ArtifactGitRepository::filterStaleBranches($branches, $this->cleanupPatterns, $this->cleanupAge * 86400, $this->now, $protected_branches);

    if ($stale === []) {
      $this->output->writeln('<info>No stale branches to clean up.</info>');
      $this->logger->notice('No stale branches to clean up.');

      return;
    }

    foreach ($stale as $branch) {
      if ($this->isDryRun) {
        $this->output->writeln(sprintf('<info>Would delete stale branch "%s".</info>', $branch));
        $this->logger->notice(sprintf('Would delete stale branch "%s".', $branch));

        continue;
      }

      try {
        $this->repo->removeRemoteBranch($this->remoteName, $branch);
        $this->output->writeln(sprintf('<info>Deleted stale branch "%s".</info>', $branch));
        $this->logger->notice(sprintf('Deleted stale branch "%s".', $branch));
      }
      catch (GitException $exception) {
        $this->output->writeln(sprintf('<comment>Failed to delete stale branch "%s".</comment>', $branch));
        $this->logger->warning(sprintf('Failed to delete stale branch "%s": %s', $branch, $exception->getMessage()));
      }
    }
  }

  /**
   * Resolve and validate CLI options values into internal values.
   *
   * @param string $url
   *   Remote URL.
   * @param array<mixed> $options
   *   Array of CLI options.
   */
  protected function resolveOptions(string $url, array $options): void {
    if (!empty($options['root']) && is_scalar($options['root'])) {
      $this->fsSetRootDir((string) $options['root']);
    }

    $this->remoteUrl = $url;
    $this->now = empty($options['now']) ? time() : (is_scalar($options['now']) ? (int) $options['now'] : time());
    $this->remoteName = sprintf('%s-%s-%s', self::GIT_REMOTE_NAME, $this->now, random_int(1000, 9999));
    $this->showChanges = !empty($options['show-changes']);
    $this->needCleanup = empty($options['no-cleanup']);
    $this->isDryRun = !empty($options['dry-run']);
    $this->failOnMissingBranch = !empty($options['fail-on-missing-branch']);
    $this->allowClassicalKex = !empty($options['allow-classical-kex']) || filter_var(getenv(self::ENV_ALLOW_CLASSICAL_KEX), FILTER_VALIDATE_BOOLEAN);
    $this->logFile = empty($options['log']) || !is_string($options['log']) ? '' : $this->fsGetAbsolutePath($options['log']);

    $this->cleanupStale = !empty($options['cleanup-stale']);
    if ($this->cleanupStale) {
      $raw_patterns = $options['cleanup-pattern'] ?? [];
      $raw_patterns = is_array($raw_patterns) ? $raw_patterns : [$raw_patterns];
      $raw_patterns = array_filter($raw_patterns, is_string(...));

      $patterns = [];
      foreach ($raw_patterns as $raw_pattern) {
        $raw_pattern = trim($raw_pattern);
        if ($raw_pattern === '') {
          continue;
        }

        // A value is either a single regex literal or a comma-separated list of
        // globs, so only globs are split - commas inside a regex are preserved.
        if (ArtifactGitRepository::isRegexPattern($raw_pattern)) {
          $patterns[] = $raw_pattern;
          continue;
        }

        foreach (explode(',', $raw_pattern) as $glob) {
          $glob = trim($glob);
          if ($glob !== '') {
            $patterns[] = $glob;
          }
        }
      }

      $patterns = array_values(array_unique($patterns));
      if ($patterns === []) {
        throw new \RuntimeException('The --cleanup-pattern option is required when --cleanup-stale is set.');
      }

      foreach ($patterns as $pattern) {
        if (ArtifactGitRepository::isRegexPattern($pattern) && !ArtifactGitRepository::isValidRegex($pattern)) {
          throw new \RuntimeException(sprintf('The --cleanup-pattern value "%s" is not a valid regular expression.', $pattern));
        }
      }

      $this->cleanupPatterns = $patterns;

      $age = $options['cleanup-age'] ?? NULL;
      if (!is_numeric($age) || (float) $age != (int) $age || (int) $age < 1) {
        throw new \RuntimeException('The --cleanup-age option must be a positive integer number of days.');
      }
      $this->cleanupAge = (int) $age;
    }

    $this->setMode(is_string($options['mode']) ? $options['mode'] : '', $options);

    $this->sourceDir = $this->resolveSourceDir($options);

    $this->repo = new ArtifactGitRepository($this->sourceDir, NULL, $this->logger);

    try {
      $this->originalBranch = $this->repo->getOriginalBranch();
    }
    catch (BranchNotFoundException $exception) {
      if ($this->failOnMissingBranch) {
        throw new \RuntimeException('Unable to determine source branch. Artifact packaging failed. ' . $exception->getMessage(), $exception->getCode(), $exception);
      }

      $commit_hash = $exception->getCommitHash();
      $this->logger->notice('Source branch not found. Artifact packaging will be skipped.');
      $this->logger->notice('Commit: ' . $commit_hash);

      $this->output->writeln('<comment>Source branch not found. Artifact packaging skipped.</comment>');
      $this->output->writeln('<comment>Commit: ' . $commit_hash . '</comment>');
      $this->output->writeln('<info>Use --fail-on-missing-branch to fail artifact packaging instead.</info>');

      $this->isPackagingSkipped = TRUE;

      return;
    }

    $branch = $this->tokenProcess(is_string($options['branch']) ? $options['branch'] : '');
    if (!ArtifactGitRepository::isValidBranchName($branch)) {
      throw new \RuntimeException(sprintf('Incorrect value "%s" specified for git remote branch.', $branch));
    }
    $this->destinationBranch = $branch;

    $this->artifactBranch = $this->destinationBranch . '-artifact';

    $this->commitMessage = $this->tokenProcess(is_string($options['message']) ? $options['message'] : '');

    if (!empty($options['gitignore']) && is_string($options['gitignore'])) {
      $gitignore = $this->fsGetAbsolutePath($options['gitignore']);
      $this->fsAssertPathsExist($gitignore);

      $contents = file_get_contents($gitignore);
      if (!$contents) {
        // @codeCoverageIgnoreStart
        throw new \RuntimeException(sprintf('Unable to load contents of "%s".', $gitignore));
        // @codeCoverageIgnoreEnd
      }

      $this->logger->debug('-----Custom .gitignore---------');
      $this->logger->debug($contents);
      $this->logger->debug('-----.gitignore---------');

      $this->gitignoreCustom = $gitignore;
      $this->repo->setGitignoreCustom($this->gitignoreCustom);
    }
  }

  /**
   * Require a post-quantum SSH key exchange for an SSH remote.
   *
   * The SSH command starts from GIT_SSH_COMMAND, then core.sshCommand, then
   * plain "ssh", and gets a KexAlgorithms option limited to the post-quantum
   * algorithms that the local client supports. A GIT_SSH program cannot take
   * extra options, so the requirement is not enforced for it.
   *
   * The first word of the SSH command is probed as the client. A wrapper that
   * does not answer "-Q kex" falls back to probing "ssh" from PATH.
   */
  protected function configureKeyExchange(): void {
    $this->kexAlgorithms = [];
    $this->kexSummary = '';

    if (!ArtifactGitRepository::isSshRemote($this->remoteUrl)) {
      return;
    }

    // A dry run without stale cleanup never contacts the remote.
    if ($this->isDryRun && !$this->cleanupStale) {
      return;
    }

    if ($this->allowClassicalKex) {
      $this->kexSummary = 'Classical allowed (--allow-classical-kex)';
      $this->logger->warning(sprintf('The push to remote "%s" may use a classical SSH key exchange because --allow-classical-kex is set.', $this->remoteUrl));

      return;
    }

    $base = getenv('GIT_SSH_COMMAND');
    $base = is_string($base) && trim($base) !== '' ? $base : $this->repo->getConfigValue('core.sshCommand');

    $git_ssh = getenv('GIT_SSH');
    if ($base === NULL && is_string($git_ssh) && trim($git_ssh) !== '') {
      $this->kexSummary = 'Not enforced (GIT_SSH)';
      $this->logger->warning(sprintf('The post-quantum SSH key exchange is not enforced for remote "%s" because GIT_SSH is set. Use GIT_SSH_COMMAND instead to enforce it.', $this->remoteUrl));

      return;
    }

    $base ??= 'ssh';

    // SSH uses the first KexAlgorithms value, so one already in the command
    // replaces the post-quantum list.
    if (preg_match('/kexalgorithms/i', $base)) {
      $this->kexSummary = 'Set by the SSH command (KexAlgorithms option)';
      $this->logger->warning(sprintf('The post-quantum SSH key exchange is not enforced for remote "%s" because the SSH command sets its own KexAlgorithms option.', $this->remoteUrl));

      return;
    }

    $binary = KeyExchange::resolveBinary($base);
    $kex = new KeyExchange($binary, $this->sourceDir);
    $algorithms = $kex->getPostQuantumAlgorithms();

    if ($algorithms === NULL && $binary !== 'ssh') {
      $this->logger->debug(sprintf('Unable to query key exchange algorithms from "%s"; querying "ssh" instead.', $binary));
      $kex = new KeyExchange('ssh', $this->sourceDir);
      $algorithms = $kex->getPostQuantumAlgorithms();
    }

    $version = $kex->getVersion();
    $this->logger->debug(sprintf('SSH client version: %s', $version));

    if ($algorithms === NULL || $algorithms === []) {
      throw new \RuntimeException(sprintf('The local SSH client "%s" does not support a post-quantum key exchange. Upgrade to OpenSSH 8.5 or later, or use --allow-classical-kex to allow a classical key exchange.', $version));
    }

    $this->logger->debug(sprintf('SSH key exchange algorithms: %s', implode(',', $algorithms)));

    $this->kexAlgorithms = $algorithms;
    $this->kexSummary = sprintf('Post-quantum (%s)', implode(', ', $algorithms));
    $this->repo->setSshCommand(KeyExchange::buildCommand($base, $algorithms));
  }

  /**
   * Resolve the source repository directory from the CLI options.
   *
   * The --src option is a deprecated alias of --source, and the 2 options
   * cannot be combined.
   *
   * @param array<mixed> $options
   *   Array of CLI options.
   *
   * @return string
   *   Absolute path to the source repository, or the root directory when
   *   neither option is set.
   */
  protected function resolveSourceDir(array $options): string {
    $source = isset($options['source']) && is_string($options['source']) && $options['source'] !== '' ? $options['source'] : NULL;
    $src = isset($options['src']) && is_string($options['src']) && $options['src'] !== '' ? $options['src'] : NULL;

    if ($source !== NULL && $src !== NULL) {
      throw new \RuntimeException('The --source and --src options cannot be used together.');
    }

    if ($src !== NULL) {
      $message = 'The --src option is deprecated and will be removed in a future major release. Use --source instead.';
      $this->output->writeln('<comment>' . $message . '</comment>');
      $this->logger->notice($message);

      $source = $src;
    }

    return $source === NULL ? $this->fsGetRootDir() : $this->fsGetAbsolutePath($source);
  }

  /**
   * Show artifact packaging information.
   */
  protected function showInfo(): void {
    $rows = $this->getSummaryRows();
    $rows['Will push'] = $this->isDryRun ? 'No' : 'Yes';

    if ($this->cleanupStale) {
      $label = count($this->cleanupPatterns) === 1 ? 'pattern' : 'patterns';
      $rows['Cleanup stale'] = sprintf('Yes (%s %s, older than %d days)', $label, self::formatQuotedList($this->cleanupPatterns), $this->cleanupAge);
    }

    if ($this->kexSummary !== '') {
      $rows['SSH key exchange'] = $this->kexSummary;
    }

    $lines = self::formatSummary('Artifact information', $rows);

    $this->output->writeln($lines);

    foreach ($lines as $line) {
      $this->logger->notice($line);
    }
  }

  /**
   * Log the artifact report.
   *
   * @param bool $result
   *   Whether the packaging run finished without an error.
   */
  protected function showReport(bool $result): void {
    $rows = $this->getSummaryRows();
    $rows['Commit message'] = $this->commitMessage;
    $rows['Push result'] = $result ? 'Success' : 'Failure';

    foreach (self::formatSummary('Artifact report', $rows) as $line) {
      $this->logger->notice($line);
    }
  }

  /**
   * Get the summary rows describing the packaging parameters.
   *
   * @return array<string, string>
   *   Row values keyed by label.
   */
  protected function getSummaryRows(): array {
    return [
      'Packaging timestamp' => date(self::SUMMARY_DATE_FORMAT, $this->now),
      'Mode' => $this->mode,
      'Source repository' => $this->sourceDir,
      'Remote repository' => $this->remoteUrl,
      'Remote branch' => $this->destinationBranch,
      'Gitignore file' => $this->gitignoreCustom ?: 'No',
    ];
  }

  /**
   * Format a summary block framed by separator lines.
   *
   * Labels are padded to a fixed width, so values in every block start in the
   * same column. A label wider than that width keeps 1 space before its value.
   *
   * @param string $title
   *   Block title.
   * @param array<string, string> $rows
   *   Row values keyed by label.
   *
   * @return list<string>
   *   Block lines.
   */
  protected static function formatSummary(string $title, array $rows): array {
    $lines = [self::SUMMARY_SEPARATOR, ' ' . $title, self::SUMMARY_SEPARATOR];

    foreach ($rows as $label => $value) {
      $lines[] = ' ' . str_pad($label . ':', self::SUMMARY_LABEL_WIDTH) . ' ' . $value;
    }

    $lines[] = self::SUMMARY_SEPARATOR;

    return $lines;
  }

  /**
   * Format a list of values as a comma-separated list of quoted items.
   *
   * @param array<string> $items
   *   Items to format.
   *
   * @return string
   *   The list, e.g. '"a", "b"'.
   */
  protected static function formatQuotedList(array $items): string {
    return implode(', ', array_map(static fn(string $item): string => sprintf('"%s"', $item), $items));
  }

  /**
   * Set packaging mode.
   *
   * @param string $mode
   *   Mode to set.
   * @param array<mixed> $options
   *   Array of CLI options.
   */
  protected function setMode(string $mode, array $options): void {
    switch ($mode) {
      case self::MODE_FORCE_PUSH:
        // Intentionally empty.
        break;

      case self::MODE_BRANCH:
        if (is_scalar($options['branch'] ?? NULL) && !self::tokenExists((string) $options['branch'])) {
          $this->output->writeln('<comment>WARNING! Provided branch name does not have a token.
                    Pushing of the artifact into this branch will fail on second and follow-up pushes to remote.
                    Consider adding tokens with unique values to the branch name.</comment>');
        }
        break;

      default:
        throw new \RuntimeException(sprintf('Invalid mode provided. Allowed modes are: "%s", "%s".', self::MODE_FORCE_PUSH, self::MODE_BRANCH));
    }

    $this->mode = $mode;
  }

  /**
   * Check that all requirements are met to run this command.
   */
  protected function checkRequirements(): void {
    $this->logger->notice('Checking requirements.');

    if (!$this->fsIsCommandAvailable('git')) {
      // @codeCoverageIgnoreStart
      throw new \RuntimeException('Git command is not available.');
      // @codeCoverageIgnoreEnd
    }

    $this->logger->notice('All requirements were met.');
  }

  /**
   * Token callback to get current branch.
   *
   * @return string
   *   Branch name.
   *
   * @throws \Exception
   */
  protected function getTokenBranch(): string {
    return $this->repo->getCurrentBranchName();
  }

  /**
   * Token callback to get current branch as a safe string.
   *
   * @return string
   *   Branch name.
   *
   * @throws \Exception
   */
  protected function getTokenSafebranch(): string {
    $name = $this->repo->getCurrentBranchName();

    $replacement = preg_replace('/[^a-z0-9-]/i', '-', strtolower($name));

    if (empty($replacement)) {
      // @codeCoverageIgnoreStart
      throw new \RuntimeException('Safe branch name is empty.');
      // @codeCoverageIgnoreEnd
    }

    return $replacement;
  }

  /**
   * Token callback to get tags.
   *
   * @param string|null $delimiter
   *   Token delimiter. Defaults to '-'.
   *
   * @return string
   *   String of tags.
   *
   * @throws \Exception
   */
  protected function getTokenTags(?string $delimiter = NULL): string {
    $delimiter ??= '-';

    return implode($delimiter, $this->repo->getTagsPointingToHead());
  }

  /**
   * Token callback to get current timestamp.
   *
   * @param string|null $format
   *   Date format suitable for date() function. Defaults to 'Y-m-d_H-i-s'.
   *
   * @return string
   *   Date string.
   */
  protected function getTokenTimestamp(?string $format = NULL): string {
    $format ??= 'Y-m-d_H-i-s';

    return date($format, $this->now);
  }

}
