<?php

namespace Modules\OpenCMU;

use Generator;

final class PeekResponse
{
    public const HEADER = '/\A\s*ok(?=\s|\{|\z)\s*/';

    /**
     * PEEK rows carry a relay ID, sender, type and payload. The receiving station
     * comes from the capture context. A null row marks malformed framing.
     *
     * @return Generator<array{sender: string, type: string, payload: string}|null>
     */
    public static function packets(string $body): Generator
    {
        $body = preg_replace(self::HEADER, '', $body, 1);
        $length = strlen($body);
        $stack = [];
        $closing = [];

        // Index balanced groups first so a missing brace cannot consume a later packet.
        for ($offset = 0; $offset < $length; $offset++) {
            if ($body[$offset] === '{') {
                $stack[] = $offset;
            } elseif ($body[$offset] === '}' && $stack !== []) {
                $closing[array_pop($stack)] = $offset;
            }
        }

        $cursor = 0;
        while ($cursor < $length) {
            $cursor += strspn($body, " \t\r\n", $cursor);
            if ($cursor === $length) {
                break;
            }

            if (!isset($closing[$cursor])) {
                yield null;
                // Resume at the next possible PEEK row, skipping broken payload fragments.
                $cursor = preg_match('/\{[0-9]+\s/', $body, $next, PREG_OFFSET_CAPTURE, $cursor + 1)
                    ? $next[0][1]
                    : $length;

                continue;
            }

            $end = $closing[$cursor];
            $start = $cursor;
            $cursor = $end + 1;

            if (!preg_match('/\G\{[0-9]+\s+([A-Z0-9-]{1,16})\s+([a-z][a-z0-9-]*)\s+\{/i', $body, $parts, 0, $start)) {
                yield null;

                continue;
            }

            $payloadStart = $start + strlen($parts[0]) - 1;
            if (($closing[$payloadStart] ?? null) !== $end - 1) {
                yield null;

                continue;
            }

            yield [
                'sender' => $parts[1],
                'type' => strtolower($parts[2]),
                'payload' => substr($body, $payloadStart + 1, $end - $payloadStart - 2),
            ];
        }
    }
}
