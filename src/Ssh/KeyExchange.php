<?php

declare(strict_types=1);

namespace DrevOps\GitArtifact\Ssh;

use Symfony\Component\Process\Process;

/**
 * Post-quantum SSH key exchange negotiation helpers.
 */
class KeyExchange {

  /**
   * Post-quantum key exchange algorithms, in order of preference.
   */
  const POST_QUANTUM_ALGORITHMS = [
    'mlkem768x25519-sha256',
    'sntrup761x25519-sha512',
    'sntrup761x25519-sha512@openssh.com',
  ];

  /**
   * Key exchange constructor.
   *
   * @param string $binary
   *   The SSH client binary to probe.
   * @param string|null $cwd
   *   The directory to run the probes in, so a relative binary path resolves
   *   the same way it does for git. NULL uses the current directory.
   */
  public function __construct(protected string $binary = 'ssh', protected ?string $cwd = NULL) {
  }

  /**
   * Get the post-quantum algorithms supported by the SSH client.
   *
   * @return list<string>|null
   *   Supported algorithms in the order of POST_QUANTUM_ALGORITHMS, an empty
   *   list when the client supports none, or NULL when the binary does not
   *   answer "-Q kex".
   */
  public function getPostQuantumAlgorithms(): ?array {
    [$exit_code, $output] = $this->runProcess([$this->binary, '-Q', 'kex']);

    if ($exit_code !== 0) {
      return NULL;
    }

    $supported = array_map(trim(...), explode("\n", $output));

    return array_values(array_intersect(self::POST_QUANTUM_ALGORITHMS, $supported));
  }

  /**
   * Get the SSH client version string.
   *
   * @return string
   *   The version reported by the client, or "unknown".
   */
  public function getVersion(): string {
    [$exit_code, $output, $error_output] = $this->runProcess([$this->binary, '-V']);

    // OpenSSH prints its version to stderr.
    $version = trim($error_output !== '' ? $error_output : $output);

    return $exit_code === 0 && $version !== '' ? $version : 'unknown';
  }

  /**
   * Build an SSH command that restricts the key exchange algorithms.
   *
   * SSH uses the first value it receives for an option, so a KexAlgorithms or
   * ControlPath option already present in the base command takes precedence.
   * ControlPath=none stops the push from reusing a multiplexed connection
   * that negotiated a different key exchange.
   *
   * @param string $base
   *   The SSH command to extend.
   * @param array<string> $algorithms
   *   Key exchange algorithms to allow.
   *
   * @return string
   *   The SSH command with the KexAlgorithms and ControlPath options appended.
   */
  public static function buildCommand(string $base, array $algorithms): string {
    return sprintf('%s -o KexAlgorithms=%s -o ControlPath=none', trim($base), implode(',', $algorithms));
  }

  /**
   * Resolve the SSH client binary used by an SSH command.
   *
   * @param string $command
   *   The SSH command, e.g. "/opt/openssh/bin/ssh -i key". The first word may
   *   be wrapped in single or double quotes.
   *
   * @return string
   *   The first word of the command, or "ssh" when the command is empty.
   */
  public static function resolveBinary(string $command): string {
    preg_match('/^\s*(?:"([^"]*)"|\'([^\']*)\'|(\S+))/', $command, $matches);
    $binary = ($matches[1] ?? '') . ($matches[2] ?? '') . ($matches[3] ?? '');

    return $binary === '' ? 'ssh' : $binary;
  }

  /**
   * Extract the server key exchange offer from an SSH negotiation failure.
   *
   * @param string $output
   *   Output of the failed command.
   *
   * @return list<string>|null
   *   The algorithms offered by the server, or NULL when the output does not
   *   report a key exchange negotiation failure.
   */
  public static function extractServerOffer(string $output): ?array {
    if (!preg_match('/no matching key exchange method found\.\s*Their offer:\s*(\S+)/i', $output, $matches)) {
      return NULL;
    }

    return array_values(array_filter(explode(',', $matches[1]), static fn(string $algorithm): bool => $algorithm !== ''));
  }

  /**
   * Run a process.
   *
   * @param list<string> $command
   *   The command and its arguments.
   *
   * @return array{0: int, 1: string, 2: string}
   *   The exit code, the output and the error output.
   */
  protected function runProcess(array $command): array {
    $process = new Process($command, $this->cwd);
    $process->run();

    return [(int) $process->getExitCode(), $process->getOutput(), $process->getErrorOutput()];
  }

}
