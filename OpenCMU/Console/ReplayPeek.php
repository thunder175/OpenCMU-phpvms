<?php

namespace Modules\OpenCMU\Console;

use Illuminate\Console\Command;
use Modules\OpenCMU\OutReport;
use Modules\OpenCMU\PeekResponse;
use Modules\OpenCMU\RecordOutReport;

final class ReplayPeek extends Command
{
    protected $signature = 'opencmu:replay-peek {file : Saved Hoppie PEEK response body}
        {--station= : Callsign used to request this capture}';
    protected $description = 'Ingest OpenCMU OUT reports from a local Hoppie PEEK capture';

    private const MAX_BYTES = 1_048_576;

    public function handle(RecordOutReport $recorder): int
    {
        $station = strtoupper(trim((string) $this->option('station')));
        if (!preg_match('/\A[A-Z0-9-]{1,16}\z/', $station) || $station !== config('opencmu.station')) {
            $this->error('Capture station must match OPENCMU_HOPPIE_STATION.');

            return self::FAILURE;
        }

        $path = $this->argument('file');
        $body = is_file($path) && is_readable($path)
            ? @file_get_contents($path, false, null, 0, self::MAX_BYTES + 1)
            : false;

        if ($body === false || strlen($body) > self::MAX_BYTES || !preg_match(PeekResponse::HEADER, $body)) {
            $this->error('Expected a readable successful PEEK response of at most 1 MiB.');

            return self::FAILURE;
        }

        $counts = ['accepted' => 0, 'duplicate' => 0, 'rejected' => 0, 'ignored' => 0];
        foreach (PeekResponse::packets($body) as $packet) {
            if ($packet === null) {
                $counts['rejected']++;
            } elseif ($packet['type'] !== 'telex' || !str_starts_with($packet['payload'], 'OCMU')) {
                $counts['ignored']++;
            } else {
                $report = OutReport::parse($packet['payload']);
                $result = $report === null ? 'rejected' : $recorder->record($report, $station, $packet['sender']);
                $counts[$result]++;
            }
        }

        $this->info(vsprintf('accepted=%d duplicate=%d rejected=%d ignored=%d', array_values($counts)));

        return $counts['rejected'] > 0 ? self::FAILURE : self::SUCCESS;
    }
}
