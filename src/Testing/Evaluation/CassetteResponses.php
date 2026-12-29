<?php

declare(strict_types=1);

namespace MonkeysLegion\Apex\Testing\Evaluation;

use Closure;
use LogicException;
use MonkeysLegion\Apex\DTO\Response;
use MonkeysLegion\HttpClient\DTO\HttpResponse;
use MonkeysLegion\HttpClient\DTO\RequestContext;
use MonkeysLegion\HttpClient\Transport\CassetteTransport;
use RuntimeException;
use UnexpectedValueException;

final class CassetteResponses
{
    /**
     * Extract recorded completions using P3-B2's replay-only transport (HTTP Client 1.1+).
     * Requests sharing a cassette key consume replies FIFO in the supplied order.
     *
     * @param array<array-key, RequestContext> $requests Requests keyed by case ID.
     * @param (Closure(HttpResponse): (string|Response))|null $decode Defaults to using the body as text.
     * @return array<array-key, string|Response>
     */
    public static function replay(#[\SensitiveParameter] string $json, array $requests, ?Closure $decode = null): array
    {
        if (!class_exists(CassetteTransport::class)) {
            throw new LogicException('Evaluation cassette replay requires MonkeysLegion HTTP Client 1.1 or newer.');
        }

        $replay = CassetteTransport::replay($json);
        $recordings = [];
        foreach ($requests as $id => $request) {
            $response = $replay->send($request);
            if ($response->statusCode < 200 || $response->statusCode >= 300 || $response->body === '') {
                throw new RuntimeException('Expected a successful cassette response with a captured body.');
            }

            $recording = $decode === null ? $response->body : $decode($response);
            if (!is_string($recording) && !$recording instanceof Response) {
                throw new UnexpectedValueException('A cassette decoder must return text or an Apex Response.');
            }
            $recordings[$id] = $recording;
        }

        return $recordings;
    }
}
