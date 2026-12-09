<?php

namespace Modules\OpenCMU;

use DateTimeImmutable;
use DateTimeZone;

final class OutReport
{
    public const VERSION = 1;
    public const TYPE = 'OUT';
    public const UUID_V4 = '[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}';
    private const TIME_FORMAT = 'Y-m-d\TH:i:s\Z';

    private function __construct(
        public readonly string $sessionId,
        public readonly string $eventId,
        public readonly DateTimeImmutable $observedAt,
        public readonly string $signedBytes,
        private readonly string $tag,
    ) {}

    public static function parse(string $payload): ?self
    {
        $uuid = self::UUID_V4;
        $pattern = '/\A(OCMU1\|('.$uuid.')\|('.$uuid.')\|OUT\|'
            .'([1-9][0-9]{3}-[0-9]{2}-[0-9]{2}T[0-9]{2}:[0-9]{2}:[0-9]{2}Z))\|([0-9a-f]{64})\z/';

        if (!preg_match($pattern, $payload, $parts)) {
            return null;
        }

        [, $signedBytes, $sessionId, $eventId, $observed, $tag] = $parts;
        $time = DateTimeImmutable::createFromFormat('!'.self::TIME_FORMAT, $observed, new DateTimeZone('UTC'));
        if ($time === false || $time->format(self::TIME_FORMAT) !== $observed) {
            return null;
        }

        return new self($sessionId, $eventId, $time, $signedBytes, $tag);
    }

    public function authenticatesWith(string $hexKey): bool
    {
        return hash_equals(hash_hmac('sha256', $this->signedBytes, hex2bin($hexKey)), $this->tag);
    }
}
