<?php

declare(strict_types=1);

namespace DrevOps\GitArtifact\Tests\Unit\Ssh;

use DrevOps\GitArtifact\Ssh\KeyExchange;
use DrevOps\GitArtifact\Tests\Unit\UnitTestCase;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;

#[CoversClass(KeyExchange::class)]
final class KeyExchangeTest extends UnitTestCase {

  #[AllowMockObjectsWithoutExpectations]
  #[DataProvider('dataProviderGetPostQuantumAlgorithms')]
  public function testGetPostQuantumAlgorithms(int $exit_code, string $output, string $error_output, ?array $expected): void {
    $commands = [];
    $kex = $this->createKeyExchange('/opt/bin/ssh', [$exit_code, $output, $error_output], $commands);

    $this->assertSame($expected, $kex->getPostQuantumAlgorithms());
    $this->assertSame([['/opt/bin/ssh', '-Q', 'kex']], $commands);
  }

  public static function dataProviderGetPostQuantumAlgorithms(): \Iterator {
    yield 'all supported, client order ignored' => [
      0, "curve25519-sha256\nsntrup761x25519-sha512@openssh.com\nsntrup761x25519-sha512\nmlkem768x25519-sha256\n", '',
      ['mlkem768x25519-sha256', 'sntrup761x25519-sha512', 'sntrup761x25519-sha512@openssh.com'],
    ];
    yield 'sntrup only' => [
      0, "curve25519-sha256\nsntrup761x25519-sha512@openssh.com\n", '',
      ['sntrup761x25519-sha512@openssh.com'],
    ];
    yield 'classical only' => [
      0, "curve25519-sha256\ndiffie-hellman-group14-sha256\n", '',
      [],
    ];
    yield 'empty output' => [
      0, '', '',
      [],
    ];
    yield 'probe failure' => [
      127, "mlkem768x25519-sha256\n", 'ssh: command not found',
      NULL,
    ];
  }

  #[AllowMockObjectsWithoutExpectations]
  #[DataProvider('dataProviderGetVersion')]
  public function testGetVersion(int $exit_code, string $output, string $error_output, string $expected): void {
    $commands = [];
    $kex = $this->createKeyExchange('ssh', [$exit_code, $output, $error_output], $commands);

    $this->assertSame($expected, $kex->getVersion());
    $this->assertSame([['ssh', '-V']], $commands);
  }

  public static function dataProviderGetVersion(): \Iterator {
    yield 'stderr' => [0, '', "OpenSSH_10.0p2, OpenSSL 3.5.0 8 Apr 2025\n", 'OpenSSH_10.0p2, OpenSSL 3.5.0 8 Apr 2025'];
    yield 'stdout' => [0, "OpenSSH_9.6p1\n", '', 'OpenSSH_9.6p1'];
    yield 'empty' => [0, '', '', 'unknown'];
    yield 'failure' => [127, '', 'ssh: command not found', 'unknown'];
  }

  public function testRunProcess(): void {
    $result = $this->callProtectedMethod(new KeyExchange(), 'runProcess', [[PHP_BINARY, '-r', 'echo "out"; fwrite(STDERR, "err"); exit(3);']]);

    $this->assertSame([3, 'out', 'err'], $result);
  }

  public function testRunProcessCwd(): void {
    $result = $this->callProtectedMethod(new KeyExchange('ssh', __DIR__), 'runProcess', [[PHP_BINARY, '-r', 'echo getcwd();']]);

    $this->assertIsArray($result);
    $this->assertIsString($result[1]);
    $this->assertSame(realpath(__DIR__), realpath($result[1]));
  }

  public function testMissingBinary(): void {
    $kex = new KeyExchange('non-existing-ssh-binary');

    $this->assertSame('unknown', $kex->getVersion());
    $this->assertNull($kex->getPostQuantumAlgorithms());
  }

  #[DataProvider('dataProviderBuildCommand')]
  public function testBuildCommand(string $base, array $algorithms, string $expected): void {
    $this->assertSame($expected, KeyExchange::buildCommand($base, $algorithms));
  }

  public static function dataProviderBuildCommand(): \Iterator {
    yield 'plain ssh' => ['ssh', ['mlkem768x25519-sha256'], 'ssh -o KexAlgorithms=mlkem768x25519-sha256 -o ControlPath=none'];
    yield 'multiple algorithms' => ['ssh', ['mlkem768x25519-sha256', 'sntrup761x25519-sha512'], 'ssh -o KexAlgorithms=mlkem768x25519-sha256,sntrup761x25519-sha512 -o ControlPath=none'];
    yield 'existing options kept first' => ['ssh -i ~/.ssh/deploy -o KexAlgorithms=curve25519-sha256 ', ['mlkem768x25519-sha256'], 'ssh -i ~/.ssh/deploy -o KexAlgorithms=curve25519-sha256 -o KexAlgorithms=mlkem768x25519-sha256 -o ControlPath=none'];
    yield 'existing control path kept first' => ['ssh -o ControlPath=~/.ssh/cm-%C', ['mlkem768x25519-sha256'], 'ssh -o ControlPath=~/.ssh/cm-%C -o KexAlgorithms=mlkem768x25519-sha256 -o ControlPath=none'];
  }

  #[DataProvider('dataProviderResolveBinary')]
  public function testResolveBinary(string $command, string $expected): void {
    $this->assertSame($expected, KeyExchange::resolveBinary($command));
  }

  public static function dataProviderResolveBinary(): \Iterator {
    yield 'plain ssh' => ['ssh', 'ssh'];
    yield 'ssh with options' => ['ssh -i key', 'ssh'];
    yield 'absolute ssh' => ['/opt/openssh/bin/ssh -i key', '/opt/openssh/bin/ssh'];
    yield 'leading whitespace' => ['  /usr/bin/ssh', '/usr/bin/ssh'];
    yield 'wrapper' => ['my-ssh-wrapper --flag', 'my-ssh-wrapper'];
    yield 'env prefix' => ['env FOO=1 ssh', 'env'];
    yield 'empty' => ['', 'ssh'];
    yield 'double-quoted' => ['"/opt/open ssh/bin/ssh" -i key', '/opt/open ssh/bin/ssh'];
    yield 'single-quoted' => ["'/opt/openssh/bin/ssh' -i key", '/opt/openssh/bin/ssh'];
    yield 'quoted client' => ['"/opt/bin/my-ssh" -i key', '/opt/bin/my-ssh'];
    yield 'client with another name' => ['/opt/pq-client', '/opt/pq-client'];
    yield 'whitespace only' => ['   ', 'ssh'];
    yield 'relative' => ['../tools/ssh -i key', '../tools/ssh'];
  }

  #[DataProvider('dataProviderExtractServerOffer')]
  public function testExtractServerOffer(string $output, ?array $expected): void {
    $this->assertSame($expected, KeyExchange::extractServerOffer($output));
  }

  public static function dataProviderExtractServerOffer(): \Iterator {
    yield 'azure devops' => [
      "Unable to negotiate with 20.37.158.0 port 22: no matching key exchange method found. Their offer: diffie-hellman-group14-sha256,diffie-hellman-group16-sha512\nfatal: Could not read from remote repository.",
      ['diffie-hellman-group14-sha256', 'diffie-hellman-group16-sha512'],
    ];
    yield 'single algorithm' => [
      'no matching key exchange method found. Their offer: curve25519-sha256',
      ['curve25519-sha256'],
    ];
    yield 'trailing comma' => [
      'no matching key exchange method found. Their offer: curve25519-sha256,',
      ['curve25519-sha256'],
    ];
    yield 'other failure' => ['Permission denied (publickey).', NULL];
    yield 'empty' => ['', NULL];
  }

  /**
   * Create a key exchange with a mocked process runner.
   *
   * @param string $binary
   *   The SSH binary.
   * @param array{0: int, 1: string, 2: string} $result
   *   The process result to return.
   * @param array<int, list<string>> $commands
   *   Collects the commands that were run.
   */
  protected function createKeyExchange(string $binary, array $result, array &$commands): KeyExchange {
    $kex = $this->prepareMock(KeyExchange::class, [
      'runProcess' => function (array $command) use ($result, &$commands): array {
        $commands[] = $command;

        return $result;
      },
    ], [$binary]);

    if (!$kex instanceof KeyExchange) {
      throw new \RuntimeException('Unable to create a key exchange mock.');
    }

    return $kex;
  }

}
