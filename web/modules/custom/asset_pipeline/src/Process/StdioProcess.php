<?php

declare(strict_types=1);

namespace Drupal\asset_pipeline\Process;

/**
 * Runs one short-lived process: payload on stdin, both streams collected.
 *
 * The command is an argv array, so no shell is involved and nothing in a
 * payload or a configuration value can be interpolated into a command line.
 *
 * All pipes are non-blocking, so neither a large payload nor a process that
 * stops reading can hang the request: the loop polls the process status and
 * terminates it at the deadline. A full non-blocking pipe reports a write of 0
 * (EAGAIN), which is not a closed pipe: treating it as one truncated the
 * payload at the pipe buffer size.
 *
 * For callers that talk JSON over stdin/stdout to one process per call, such
 * as transpiler plugins and SSR transports.
 */
final class StdioProcess {

  /**
   * The environment for build tools: PATH and HOME only.
   *
   * A child process never inherits the PHP process' environment, which may
   * hold credentials (database URLs, API keys from settings).
   *
   * @return array<string, string>
   *   The environment variables.
   */
  public static function minimalEnvironment(): array {
    return [
      'PATH' => getenv('PATH') ?: '/usr/local/bin:/usr/bin:/bin',
      'HOME' => getenv('HOME') ?: sys_get_temp_dir(),
    ];
  }

  /**
   * An executable, resolved through PATH, or NULL when it is missing.
   *
   * @param string $configured
   *   A bare name, looked up in the PATH of the PHP process, or a path, used
   *   as is.
   */
  public static function findExecutable(string $configured): ?string {
    if (str_contains($configured, '/')) {
      return is_file($configured) && is_executable($configured) ? $configured : NULL;
    }
    $path = getenv('PATH') ?: '/usr/local/bin:/usr/bin:/bin';
    foreach (explode(PATH_SEPARATOR, $path) as $directory) {
      if ($directory !== '' && is_file($directory . '/' . $configured) && is_executable($directory . '/' . $configured)) {
        return $directory . '/' . $configured;
      }
    }
    return NULL;
  }

  /**
   * Grace for a process that has to print a timeout error after the deadline.
   *
   * The payloads carry their own timeout, so the process normally exits on its
   * own; killing it at exactly the deadline would cut off the error message
   * that explains why nothing came back.
   */
  private const KILL_GRACE = 0.5;

  /**
   * Runs a command and waits for it.
   *
   * @param list<string> $command
   *   The command as an argv array: executable first, then its arguments.
   * @param string|false $input
   *   The payload for stdin, FALSE when encoding it failed.
   * @param string $cwd
   *   The working directory of the process.
   * @param array<string, string> $env
   *   The complete environment of the process.
   * @param float $timeout
   *   Seconds until the process is terminated.
   *
   * @return array{0: string, 1: string, 2: int|null}|null
   *   stdout, stderr and the exit code (NULL when the process was killed),
   *   NULL when the process could not be started at all.
   */
  public static function run(array $command, string|false $input, string $cwd, array $env, float $timeout): ?array {
    $descriptors = [
      0 => ['pipe', 'r'],
      1 => ['pipe', 'w'],
      2 => ['pipe', 'w'],
    ];
    // The argv array form skips the shell entirely; proc_open warns and
    // returns FALSE when the executable vanished between the check and here.
    $process = @proc_open($command, $descriptors, $pipes, $cwd, $env);
    if (!\is_resource($process)) {
      return NULL;
    }

    [$stdin, $stdout, $stderr] = [$pipes[0], $pipes[1], $pipes[2]];
    foreach ([$stdin, $stdout, $stderr] as $pipe) {
      stream_set_blocking($pipe, FALSE);
    }

    $offset = 0;
    $length = $input === FALSE ? 0 : \strlen($input);
    $output = '';
    $errors = '';
    $exit = NULL;
    $deadline = microtime(TRUE) + $timeout + self::KILL_GRACE;

    while (TRUE) {
      if ($stdin !== NULL && $offset < $length) {
        $written = @fwrite($stdin, substr($input, $offset, 8192));
        if ($written === FALSE) {
          // The process closed stdin (crashed on start-up). Stop writing; the
          // exit code and stderr explain the rest.
          fclose($stdin);
          $stdin = NULL;
        }
        elseif ($written === 0) {
          // A full non-blocking pipe reports 0 (EAGAIN), not FALSE. The process
          // is alive but has not read yet: keep the pipe open and retry. The
          // loop still polls the process status and the deadline below, so a
          // process that never reads is killed instead of blocking here.
          usleep(1000);
        }
        else {
          $offset += $written;
        }
      }
      elseif ($stdin !== NULL) {
        fclose($stdin);
        $stdin = NULL;
      }

      $output .= (string) stream_get_contents($stdout);
      $errors .= (string) stream_get_contents($stderr);

      $status = proc_get_status($process);
      if (!$status['running']) {
        // proc_get_status() reports the exit code exactly once.
        $exit = $status['exitcode'];
        break;
      }
      if (microtime(TRUE) > $deadline) {
        proc_terminate($process, 9);
        break;
      }
      usleep(1000);
    }

    $output .= (string) stream_get_contents($stdout);
    $errors .= (string) stream_get_contents($stderr);
    foreach ([$stdin, $stdout, $stderr] as $pipe) {
      if (\is_resource($pipe)) {
        fclose($pipe);
      }
    }
    proc_close($process);

    return [$output, $errors, $exit];
  }

}
