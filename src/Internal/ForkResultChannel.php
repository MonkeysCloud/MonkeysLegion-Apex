<?php

declare(strict_types=1);

namespace MonkeysLegion\Apex\Internal;

/**
 * @internal Single length-prefixed JSON result per fork. Only PHP arrays and
 * JSON scalars (finite numbers and valid UTF-8 strings) cross the channel.
 */
final class ForkResultChannel
{
    public const int MAX_BYTES = 1_048_576;
    private const int MAX_DEPTH = 64;

    public static function available(): bool
    {
        return function_exists('pcntl_fork') && function_exists('pcntl_waitpid')
            && function_exists('posix_kill') && function_exists('stream_socket_pair');
    }

    /**
     * @template T
     * @param list<T> $items
     * @param callable(T): array $worker
     * @param float $timeout Read budget per worker, in seconds, once collection starts.
     * @return \Generator<int, array|\RuntimeException|null> Null means no worker was started.
     */
    public static function map(array $items, callable $worker, float $timeout): \Generator
    {
        if (!is_finite($timeout) || $timeout < 0) {
            throw new \InvalidArgumentException('Worker IPC timeout must be finite and non-negative');
        }

        $children = [];
        try {
            foreach ($items as $index => $item) {
                $pair = @stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
                if ($pair === false) {
                    break;
                }

                $pid = pcntl_fork();
                if ($pid === -1) {
                    fclose($pair[0]);
                    fclose($pair[1]);
                    break;
                }
                if ($pid === 0) {
                    fclose($pair[0]);
                    foreach ($children as $child) {
                        fclose($child['socket']);
                    }
                    self::send($pair[1], $worker, $item);
                }

                fclose($pair[1]);
                $children[$index] = ['pid' => $pid, 'socket' => $pair[0]];
            }

            foreach ($items as $index => $_) {
                if (!isset($children[$index])) {
                    yield $index => null;
                    continue;
                }

                $child = $children[$index];
                try {
                    $result = self::receive($child['socket'], $timeout);
                } catch (\RuntimeException $e) {
                    $result = $e;
                } finally {
                    self::stop($child['pid'], $child['socket']);
                    unset($children[$index]);
                }
                yield $index => $result;
            }
        } finally {
            foreach ($children as $child) {
                self::stop($child['pid'], $child['socket']);
            }
        }
    }

    /** @param resource $socket */
    private static function send($socket, callable $worker, mixed $item): never
    {
        try {
            try {
                $envelope = ['result' => $worker($item)];
            } catch (\Throwable $e) {
                $envelope = ['error' => 'Worker failed: ' . $e->getMessage()];
            }

            // Use round-trip float precision in the worker, independent of app settings.
            ini_set('serialize_precision', '-1');
            try {
                $json = self::encode($envelope);
            } catch (\RuntimeException $e) {
                $json = self::encode(['error' => $e->getMessage()]);
            }

            $data = pack('N', strlen($json)) . $json;
            for ($offset = 0, $length = strlen($data); $offset < $length; $offset += $written) {
                $written = @fwrite($socket, substr($data, $offset, 65536));
                if ($written === false || $written === 0) {
                    break;
                }
            }
        } finally {
            fclose($socket);
            // Do not run the parent's inherited shutdown handlers in the child.
            posix_kill(getmypid(), SIGKILL);
            exit(0); // @codeCoverageIgnore
        }
    }

    /** @param resource $socket */
    private static function receive($socket, float $timeout): array
    {
        if (!stream_set_blocking($socket, false)) {
            throw new \RuntimeException('Could not configure worker IPC socket');
        }
        $deadline = hrtime(true) / 1e9 + $timeout;
        $length = unpack('Nlength', self::read($socket, 4, $deadline))['length'];
        if ($length < 1 || $length > self::MAX_BYTES) {
            throw new \RuntimeException('Invalid worker IPC frame length');
        }

        try {
            $envelope = json_decode(self::read($socket, $length, $deadline), true, self::MAX_DEPTH, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw new \RuntimeException('Invalid worker IPC JSON', previous: $e);
        }

        $budget = self::MAX_BYTES;
        self::validate($envelope, 0, $budget);
        if (is_array($envelope) && array_keys($envelope) === ['result'] && is_array($envelope['result'])) {
            return $envelope['result'];
        }
        if (is_array($envelope) && array_keys($envelope) === ['error'] && is_string($envelope['error'])) {
            throw new \RuntimeException($envelope['error']);
        }
        throw new \RuntimeException('Invalid worker IPC envelope');
    }

    /** @param resource $socket */
    private static function read($socket, int $length, float $deadline): string
    {
        $data = '';
        while (strlen($data) < $length) {
            $remaining = $deadline - hrtime(true) / 1e9;
            if ($remaining <= 0) {
                throw new \RuntimeException('Worker IPC timed out');
            }
            // Poll in at most one-second intervals, even for very large timeouts.
            $read = [$socket];
            $write = $except = null;
            $ready = @stream_select($read, $write, $except, 0, (int) ceil(min($remaining, 0.999999) * 1e6));
            if ($ready === false) {
                throw new \RuntimeException('Could not wait for worker IPC');
            }
            if ($ready === 0) {
                continue;
            }
            $chunk = @fread($socket, min(65536, $length - strlen($data)));
            if ($chunk === false || ($chunk === '' && feof($socket))) {
                throw new \RuntimeException('Incomplete worker IPC frame');
            }
            $data .= $chunk;
        }
        return $data;
    }

    /** @param resource $socket */
    private static function stop(int $pid, $socket): void
    {
        fclose($socket);
        do {
            $status = pcntl_waitpid($pid, $ignored, WNOHANG);
        } while ($status === -1 && pcntl_get_last_error() === PCNTL_EINTR);
        if ($status === 0) {
            posix_kill($pid, SIGKILL);
            do {
                $status = pcntl_waitpid($pid, $ignored);
            } while ($status === -1 && pcntl_get_last_error() === PCNTL_EINTR);
        }
    }

    private static function encode(array $envelope): string
    {
        $budget = self::MAX_BYTES;
        self::validate($envelope, 0, $budget);
        try {
            $json = json_encode(
                $envelope,
                JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES,
                self::MAX_DEPTH,
            );
        } catch (\JsonException $e) {
            throw new \RuntimeException('Unsupported worker IPC result: ' . $e->getMessage(), previous: $e);
        }
        if (strlen($json) > self::MAX_BYTES) {
            throw new \RuntimeException('Worker IPC result exceeds the byte limit');
        }
        return $json;
    }

    private static function validate(mixed $value, int $depth, int &$budget): void
    {
        if ($depth >= self::MAX_DEPTH) {
            throw new \RuntimeException('Unsupported worker IPC result: nesting limit exceeded');
        }
        // Bound traversal and encoder allocation before JSON escaping expands the data.
        $budget -= is_string($value) ? strlen($value) + 1 : 1;
        if ($budget < 0) {
            throw new \RuntimeException('Worker IPC result exceeds the byte limit');
        }
        if (is_array($value)) {
            foreach ($value as $key => $element) {
                if (is_string($key)) {
                    self::validate($key, $depth + 1, $budget);
                }
                self::validate($element, $depth + 1, $budget);
            }
        } elseif ($value !== null && !is_string($value) && !is_bool($value)
            && !is_int($value) && !(is_float($value) && is_finite($value))) {
            throw new \RuntimeException('Unsupported worker IPC result value: ' . get_debug_type($value));
        }
    }
}
