<?php

declare(strict_types=1);

namespace DrevOps\GitArtifact\Tests\Functional;

use DrevOps\GitArtifact\Commands\ArtifactCommand;
use DrevOps\GitArtifact\Git\ArtifactGitRepository;
use DrevOps\GitArtifact\Ssh\KeyExchange;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;

#[CoversClass(ArtifactCommand::class)]
#[CoversClass(ArtifactGitRepository::class)]
#[CoversClass(KeyExchange::class)]
final class SshKeyExchangeTest extends FunctionalTestCase {

  /**
   * Key exchange list of a client that supports both post-quantum families.
   */
  protected const array CLIENT_KEX_POST_QUANTUM = ['curve25519-sha256', 'sntrup761x25519-sha512', 'sntrup761x25519-sha512@openssh.com', 'mlkem768x25519-sha256'];

  /**
   * Key exchange list of a client without post-quantum support.
   */
  protected const array CLIENT_KEX_CLASSICAL = ['curve25519-sha256', 'diffie-hellman-group14-sha256'];

  /**
   * Environment variables changed by the test, keyed to their original value.
   *
   * @var array<string, string|false>
   */
  protected array $envBackup = [];

  /**
   * Directory with the fake "ssh" binary and its state files.
   */
  protected string $sshDir;

  /**
   * SSH URL of the destination repository.
   */
  protected string $sshRemote;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    $this->sshDir = $this->fixtureDir . DIRECTORY_SEPARATOR . 'fake-ssh';
    $this->createFakeSsh();
    $this->setClientKex(self::CLIENT_KEX_POST_QUANTUM);

    // The SSH URL needs a ".git" suffix to pass remote validation.
    symlink($this->dst, $this->dst . '.git');
    $this->sshRemote = 'git@localhost:' . $this->dst . '.git';

    // A developer's global or system core.sshCommand would bypass the fake
    // client, so git reads only an identity from a fixture global config.
    $global_config = $this->fixtureDir . DIRECTORY_SEPARATOR . 'gitconfig';
    $this->fs->dumpFile($global_config, "[user]\n\tname = Test User\n\temail = test@example.com\n");
    $this->setEnv('GIT_CONFIG_GLOBAL', $global_config);
    $this->setEnv('GIT_CONFIG_NOSYSTEM', '1');

    $this->setEnv('PATH', $this->sshDir . PATH_SEPARATOR . getenv('PATH'));
    $this->setEnv('GIT_SSH_COMMAND', NULL);
    $this->setEnv('GIT_SSH', NULL);
    $this->setEnv(ArtifactCommand::ENV_ALLOW_CLASSICAL_KEX, NULL);

    $this->gitCreateFixtureCommits(1);
  }

  /**
   * {@inheritdoc}
   */
  protected function tearDown(): void {
    foreach ($this->envBackup as $name => $value) {
      putenv($value === FALSE ? $name : $name . '=' . $value);
    }

    parent::tearDown();
  }

  public function testPostQuantumByDefault(): void {
    $output = $this->assertArtifactCommandSuccess(['remote' => $this->sshRemote, '--log' => $this->fixtureDir . DIRECTORY_SEPARATOR . 'artifact.log']);

    $this->assertStringContainsString('SSH key exchange:      Post-quantum (mlkem768x25519-sha256, sntrup761x25519-sha512, sntrup761x25519-sha512@openssh.com)', $output);
    $this->assertStringContainsString('SSH client version: OpenSSH_fake', $output);
    $this->assertStringContainsString('SSH key exchange algorithms: mlkem768x25519-sha256,sntrup761x25519-sha512,sntrup761x25519-sha512@openssh.com', $output);

    $this->assertSame(['-Q kex', '-V'], $this->getSshProbes());
    $this->assertSame(['-o KexAlgorithms=mlkem768x25519-sha256,sntrup761x25519-sha512,sntrup761x25519-sha512@openssh.com', '-S none'], $this->getSshConnectionOptions());
    $this->gitAssertFilesCommitted($this->dst, ['f1'], 'testbranch');
  }

  public function testClientSubsetOfPostQuantum(): void {
    $this->setClientKex(['curve25519-sha256', 'sntrup761x25519-sha512@openssh.com']);

    $output = $this->assertArtifactCommandSuccess(['remote' => $this->sshRemote]);

    $this->assertStringContainsString('SSH key exchange:      Post-quantum (sntrup761x25519-sha512@openssh.com)', $output);
    $this->assertSame(['-o KexAlgorithms=sntrup761x25519-sha512@openssh.com', '-S none'], $this->getSshConnectionOptions());
  }

  public function testExistingGitSshCommand(): void {
    $this->setEnv('GIT_SSH_COMMAND', 'ssh -o ConnectTimeout=7');

    $this->assertArtifactCommandSuccess(['remote' => $this->sshRemote]);

    $this->assertSame(['-o ConnectTimeout=7', '-o KexAlgorithms=mlkem768x25519-sha256,sntrup761x25519-sha512,sntrup761x25519-sha512@openssh.com', '-S none'], $this->getSshConnectionOptions());
  }

  public function testExistingCoreSshCommand(): void {
    (new ArtifactGitRepository($this->src))->run('config', 'core.sshCommand', 'ssh -o ConnectTimeout=9');

    $this->assertArtifactCommandSuccess(['remote' => $this->sshRemote]);

    $this->assertSame(['-o ConnectTimeout=9', '-o KexAlgorithms=mlkem768x25519-sha256,sntrup761x25519-sha512,sntrup761x25519-sha512@openssh.com', '-S none'], $this->getSshConnectionOptions());
  }

  public function testGitSshCommandTakesPrecedenceOverCoreSshCommand(): void {
    (new ArtifactGitRepository($this->src))->run('config', 'core.sshCommand', 'ssh -o ConnectTimeout=9');
    $this->setEnv('GIT_SSH_COMMAND', 'ssh -o ConnectTimeout=7');

    $this->assertArtifactCommandSuccess(['remote' => $this->sshRemote]);

    $this->assertSame(['-o ConnectTimeout=7', '-o KexAlgorithms=mlkem768x25519-sha256,sntrup761x25519-sha512,sntrup761x25519-sha512@openssh.com', '-S none'], $this->getSshConnectionOptions());
  }

  public function testRelativeSshClientIsProbedFromSource(): void {
    // Drop the fake client from PATH, so only the relative path reaches it.
    $this->setEnv('PATH', (string) $this->envBackup['PATH']);
    (new ArtifactGitRepository($this->src))->run('config', 'core.sshCommand', '../fake-ssh/ssh -o ConnectTimeout=9');

    $this->assertArtifactCommandSuccess(['remote' => $this->sshRemote]);

    $this->assertSame(['-Q kex', '-V'], $this->getSshProbes());
    $this->assertSame(['-o ConnectTimeout=9', '-o KexAlgorithms=mlkem768x25519-sha256,sntrup761x25519-sha512,sntrup761x25519-sha512@openssh.com', '-S none'], $this->getSshConnectionOptions());
  }

  public function testClientWithAnotherName(): void {
    $this->fs->copy($this->sshDir . DIRECTORY_SEPARATOR . 'ssh', $this->sshDir . DIRECTORY_SEPARATOR . 'pq-client');
    $this->fs->chmod($this->sshDir . DIRECTORY_SEPARATOR . 'pq-client', 0755);
    // Drop the fake "ssh" from PATH, so the probe has to use "pq-client".
    $this->setEnv('PATH', (string) $this->envBackup['PATH']);
    $this->setEnv('GIT_SSH_COMMAND', $this->sshDir . DIRECTORY_SEPARATOR . 'pq-client -o ConnectTimeout=7');

    $this->assertArtifactCommandSuccess(['remote' => $this->sshRemote]);

    $this->assertSame(['-Q kex', '-V'], $this->getSshProbes());
    $this->assertContains('-o KexAlgorithms=mlkem768x25519-sha256,sntrup761x25519-sha512,sntrup761x25519-sha512@openssh.com', $this->getSshConnectionOptions());
  }

  public function testWrapperFallsBackToSsh(): void {
    $this->setEnv('GIT_SSH_COMMAND', 'env ssh -o ConnectTimeout=7');

    $output = $this->assertArtifactCommandSuccess(['remote' => $this->sshRemote, '--log' => $this->fixtureDir . DIRECTORY_SEPARATOR . 'artifact.log']);

    $this->assertStringContainsString('Unable to query key exchange algorithms from "env"; querying "ssh" instead.', $output);
    $this->assertStringContainsString('SSH key exchange:      Post-quantum (mlkem768x25519-sha256, sntrup761x25519-sha512, sntrup761x25519-sha512@openssh.com)', $output);
    $this->assertContains('-o KexAlgorithms=mlkem768x25519-sha256,sntrup761x25519-sha512,sntrup761x25519-sha512@openssh.com', $this->getSshConnectionOptions());
  }

  public function testExistingKexAlgorithmsOption(): void {
    $this->setClientKex(self::CLIENT_KEX_CLASSICAL);
    $this->setEnv('GIT_SSH_COMMAND', 'ssh -o KexAlgorithms=curve25519-sha256');

    $output = $this->assertArtifactCommandSuccess(['remote' => $this->sshRemote]);

    $this->assertStringContainsString(sprintf('The post-quantum SSH key exchange is not enforced for remote "%s" because the SSH command sets its own KexAlgorithms option.', $this->sshRemote), $output);
    $this->assertStringContainsString('SSH key exchange:      Set by the SSH command (KexAlgorithms option)', $output);
    $this->assertSame([], $this->getSshProbes());
    $this->assertSame(['-o KexAlgorithms=curve25519-sha256'], $this->getSshConnectionOptions());
  }

  public function testStatusResetBetweenRuns(): void {
    $this->assertArtifactCommandSuccess(['remote' => $this->sshRemote]);

    $output = $this->assertArtifactCommandSuccess(['--branch' => 'testbranch2'], 'testbranch2');

    $this->assertStringNotContainsString('SSH key exchange', $output);
  }

  public function testDryRunSkipsRequirement(): void {
    $this->setClientKex(self::CLIENT_KEX_CLASSICAL);

    $output = $this->runArtifactCommand(['remote' => $this->sshRemote, '--dry-run' => TRUE, '--branch' => 'testbranch']);

    $this->assertStringContainsString('Artifact packaged successfully.', $output);
    $this->assertStringNotContainsString('SSH key exchange', $output);
    $this->assertSame([], $this->getSshCalls());
  }

  public function testDryRunWithCleanupEnforcesRequirement(): void {
    $this->setClientKex(self::CLIENT_KEX_CLASSICAL);

    $output = $this->runArtifactCommand([
      'remote' => $this->sshRemote,
      '--dry-run' => TRUE,
      '--cleanup-stale' => TRUE,
      '--cleanup-pattern' => 'deployment/*',
      '--branch' => 'testbranch',
    ], TRUE);

    $this->assertStringContainsString('does not support a post-quantum key exchange', $output);
  }

  public function testGitSshOnly(): void {
    $this->setEnv('GIT_SSH', $this->sshDir . DIRECTORY_SEPARATOR . 'ssh');

    $output = $this->assertArtifactCommandSuccess(['remote' => $this->sshRemote]);

    $this->assertStringContainsString(sprintf('The post-quantum SSH key exchange is not enforced for remote "%s" because GIT_SSH is set. Use GIT_SSH_COMMAND instead to enforce it.', $this->sshRemote), $output);
    $this->assertStringContainsString('SSH key exchange:      Not enforced (GIT_SSH)', $output);
    $this->assertSame([], $this->getSshProbes());
    $this->assertSame([], $this->getSshConnectionOptions());
  }

  public function testClientWithoutPostQuantum(): void {
    $this->setClientKex(self::CLIENT_KEX_CLASSICAL);

    $output = $this->assertArtifactCommandFailure(['remote' => $this->sshRemote]);

    $this->assertStringContainsString('The local SSH client "OpenSSH_fake" does not support a post-quantum key exchange. Upgrade to OpenSSH 8.5 or later, or use --allow-classical-kex to allow a classical key exchange.', $output);
    $this->assertSame(['-Q kex', '-V'], $this->getSshProbes());
    $this->gitAssertBranchesNotExist($this->dst, ['testbranch']);
    $this->gitAssertBranchesNotExist($this->src, ['testbranch-artifact']);
  }

  public function testServerWithoutPostQuantum(): void {
    $this->fs->dumpFile($this->sshDir . DIRECTORY_SEPARATOR . 'offer', 'diffie-hellman-group14-sha256,diffie-hellman-group-exchange-sha256');

    $output = $this->assertArtifactCommandFailure(['remote' => $this->sshRemote]);

    $this->assertStringContainsString(sprintf('Unable to negotiate a post-quantum SSH key exchange with remote "%s". The server offers "diffie-hellman-group14-sha256", "diffie-hellman-group-exchange-sha256". Use --allow-classical-kex to allow a classical key exchange.', $this->sshRemote), $output);
    $this->assertStringNotContainsString('no matching key exchange method found', $output);
    $this->gitAssertBranchesNotExist($this->dst, ['testbranch']);
  }

  public function testServerFailureUnrelatedToKex(): void {
    $this->fs->dumpFile($this->sshDir . DIRECTORY_SEPARATOR . 'deny', '1');

    $output = $this->assertArtifactCommandFailure(['remote' => $this->sshRemote]);

    $this->assertStringContainsString('Permission denied (publickey).', $output);
    $this->assertStringNotContainsString('Unable to negotiate a post-quantum SSH key exchange', $output);
  }

  public function testServerWithoutPostQuantumBypassed(): void {
    $this->fs->dumpFile($this->sshDir . DIRECTORY_SEPARATOR . 'offer', 'diffie-hellman-group14-sha256');

    $output = $this->assertArtifactCommandFailure(['remote' => $this->sshRemote, '--allow-classical-kex' => TRUE]);

    // The fake server always refuses, so the raw SSH error is kept as is.
    $this->assertStringContainsString('no matching key exchange method found. Their offer: diffie-hellman-group14-sha256', $output);
    $this->assertStringNotContainsString('Unable to negotiate a post-quantum SSH key exchange', $output);
  }

  #[DataProvider('dataProviderAllowClassicalKex')]
  public function testAllowClassicalKex(array $args, ?string $env, bool $expect_bypass): void {
    $this->setClientKex(self::CLIENT_KEX_CLASSICAL);
    $this->setEnv(ArtifactCommand::ENV_ALLOW_CLASSICAL_KEX, $env);

    if (!$expect_bypass) {
      $output = $this->assertArtifactCommandFailure(['remote' => $this->sshRemote] + $args);
      $this->assertStringContainsString('does not support a post-quantum key exchange', $output);

      return;
    }

    $output = $this->assertArtifactCommandSuccess(['remote' => $this->sshRemote] + $args);

    $this->assertStringContainsString(sprintf('The push to remote "%s" may use a classical SSH key exchange because --allow-classical-kex is set.', $this->sshRemote), $output);
    $this->assertStringContainsString('SSH key exchange:      Classical allowed (--allow-classical-kex)', $output);
    $this->assertSame([], $this->getSshProbes());
    $this->assertSame([], $this->getSshConnectionOptions());
    $this->gitAssertFilesCommitted($this->dst, ['f1'], 'testbranch');
  }

  public static function dataProviderAllowClassicalKex(): \Iterator {
    yield 'option' => [['--allow-classical-kex' => TRUE], NULL, TRUE];
    yield 'env 1' => [[], '1', TRUE];
    yield 'env true' => [[], 'true', TRUE];
    yield 'env yes' => [[], 'yes', TRUE];
    yield 'env 0' => [[], '0', FALSE];
    yield 'env false' => [[], 'false', FALSE];
    yield 'env empty' => [[], '', FALSE];
    yield 'not set' => [[], NULL, FALSE];
  }

  public function testLocalRemoteIsNotChanged(): void {
    $this->setClientKex(self::CLIENT_KEX_CLASSICAL);

    $output = $this->assertArtifactCommandSuccess();

    $this->assertStringNotContainsString('SSH key exchange', $output);
    $this->assertStringNotContainsString('--allow-classical-kex', $output);
    $this->assertFileDoesNotExist($this->sshDir . DIRECTORY_SEPARATOR . 'log');
  }

  public function testLocalRemoteIgnoresBypass(): void {
    $output = $this->assertArtifactCommandSuccess(['--allow-classical-kex' => TRUE]);

    $this->assertStringNotContainsString('classical SSH key exchange', $output);
    $this->assertStringNotContainsString('SSH key exchange', $output);
  }

  /**
   * Create a fake "ssh" binary.
   *
   * The binary answers "-Q kex" from the "kex" file and "-V" with a fixed
   * version, records every call in the "log" file, refuses connections when
   * the "offer" or "deny" file exists, and otherwise runs the requested git
   * command locally so the push lands in the destination repository.
   */
  protected function createFakeSsh(): void {
    $script = <<<'SH_WRAP'
    #!/bin/sh
    dir=$(dirname "$0")
    printf '%s\n' "$*" >> "$dir/log"
    
    if [ "$1" = "-Q" ] && [ "$2" = "kex" ]; then
      cat "$dir/kex"
      exit 0
    fi
    
    if [ "$1" = "-V" ]; then
      echo "OpenSSH_fake" >&2
      exit 0
    fi
    
    if [ -f "$dir/offer" ]; then
      echo "Unable to negotiate with 127.0.0.1 port 22: no matching key exchange method found. Their offer: $(cat "$dir/offer")" >&2
      exit 255
    fi
    
    if [ -f "$dir/deny" ]; then
      echo "git@localhost: Permission denied (publickey)." >&2
      exit 255
    fi
    
    for last; do :; done
    exec sh -c "git ${last#git-}"
    SH_WRAP;

    $path = $this->sshDir . DIRECTORY_SEPARATOR . 'ssh';
    $this->fs->dumpFile($path, $script);
    $this->fs->chmod($path, 0755);
  }

  /**
   * Set the key exchange algorithms reported by the fake "ssh -Q kex".
   *
   * @param array<string> $algorithms
   *   Algorithms.
   */
  protected function setClientKex(array $algorithms): void {
    $this->fs->dumpFile($this->sshDir . DIRECTORY_SEPARATOR . 'kex', implode("\n", $algorithms) . "\n");
  }

  /**
   * Get the probing calls made to the fake "ssh" binary.
   *
   * @return array<string>
   *   Arguments of the "-Q kex" and "-V" calls, in call order.
   */
  protected function getSshProbes(): array {
    return array_values(array_filter($this->getSshCalls(), static fn(string $call): bool => in_array($call, ['-Q kex', '-V'], TRUE)));
  }

  /**
   * Get the "-o" options passed to the fake "ssh" binary for connections.
   *
   * @return array<string>
   *   Options of every connection call, in order, e.g. "-o Name=value".
   */
  protected function getSshConnectionOptions(): array {
    $options = [];

    foreach ($this->getSshCalls() as $call) {
      if (in_array($call, ['-Q kex', '-V'], TRUE)) {
        continue;
      }

      preg_match_all('/-o (?!SendEnv=)\S+|-S \S+/', $call, $matches);
      $options = [...$options, ...$matches[0]];
    }

    return array_values(array_unique($options));
  }

  /**
   * Get the calls recorded by the fake "ssh" binary.
   *
   * @return array<string>
   *   Space-joined arguments of every call.
   */
  protected function getSshCalls(): array {
    $log = $this->sshDir . DIRECTORY_SEPARATOR . 'log';

    if (!$this->fs->exists($log)) {
      return [];
    }

    return array_values(array_filter(explode("\n", (string) file_get_contents($log))));
  }

  /**
   * Set or unset an environment variable for the duration of the test.
   *
   * @param string $name
   *   Variable name.
   * @param string|null $value
   *   Value, or NULL to unset the variable.
   */
  protected function setEnv(string $name, ?string $value): void {
    if (!array_key_exists($name, $this->envBackup)) {
      $this->envBackup[$name] = getenv($name);
    }

    putenv($value === NULL ? $name : $name . '=' . $value);
  }

}
