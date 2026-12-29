<?php

declare(strict_types=1);

namespace MonkeysLegion\Apex\Guard;

use MonkeysLegion\Apex\Guard\Validator\PIIDetectorValidator;

/** Opt-in filtering for diagnostic text and metadata, not an anonymization guarantee. */
final readonly class DiagnosticScrubber
{
    private const string MASK = '[REDACTED]';

    public function __construct(private PIIDetectorValidator $pii = new PIIDetectorValidator()) {}

    public function text(string $value): string
    {
        if (strlen($value) > 100_000 || !mb_check_encoding($value, 'UTF-8')) {
            return self::MASK;
        }
        $result = $this->pii->validate($value);
        return $result->passed ? $value : ($result->redactedText ?? self::MASK);
    }

    /** @param array<array-key, mixed> $metadata @return array<array-key, mixed> */
    public function metadata(array $metadata): array
    {
        $remaining = 512;
        return $this->map($metadata, 0, $remaining);
    }

    private function map(array $values, int $depth, int &$remaining): array
    {
        $clean = [];
        foreach ($values as $key => $value) {
            if ($remaining-- <= 0) {
                break;
            }
            if (is_string($key)) {
                $key = $this->text($key);
                if (array_key_exists($key, $clean)) {
                    continue;
                }
                // Normalize naming styles (e.g. apiKey, API_KEY, access-token).
                $normalized = preg_replace('/[^a-z0-9]/', '', strtolower($key));
                if ($normalized === null || preg_match('/(?:authorization|cookie|password|passwd|secret|token|apikey|credential|privatekey)$/', $normalized)) {
                    $clean[$key] = self::MASK;
                    continue;
                }
            }
            $clean[$key] = match (true) {
                is_string($value) => $this->text($value),
                is_array($value) && $depth < 8 => $this->map($value, $depth + 1, $remaining),
                $value === null, is_bool($value), is_int($value), is_float($value) && is_finite($value) => $value,
                default => self::MASK,
            };
        }
        return $clean;
    }
}
