<?php

namespace Modules\OpenCMU;

use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

final class RecordOutReport
{
    public function record(OutReport $report, string $station, string $sender): string
    {
        $session = DB::table('opencmu_sessions')->find($report->sessionId);
        if ($session === null || $session->station !== $station
            || !$report->authenticatesWith(Crypt::decryptString($session->encrypted_signing_key))) {
            return 'rejected';
        }

        $identity = ['session_id' => $report->sessionId, 'event_id' => $report->eventId];
        $payloadHash = hash('sha256', $report->signedBytes);

        try {
            DB::table('opencmu_events')->insert($identity + [
                'contract_version' => OutReport::VERSION,
                'event_type' => OutReport::TYPE,
                'observed_at' => $report->observedAt->format('Y-m-d H:i:s'),
                'received_at' => now('UTC')->format('Y-m-d H:i:s'),
                'source' => 'hoppie-peek',
                'sender' => $sender,
                'payload_hash' => $payloadHash,
            ]);
        } catch (UniqueConstraintViolationException $exception) {
            $existing = DB::table('opencmu_events')->where($identity)->first();
            if ($existing === null) {
                throw $exception;
            }

            return hash_equals($existing->payload_hash, $payloadHash) ? 'duplicate' : 'rejected';
        }

        return 'accepted';
    }
}
