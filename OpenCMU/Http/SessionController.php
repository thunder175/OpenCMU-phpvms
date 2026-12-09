<?php

namespace Modules\OpenCMU\Http;

use App\Models\Bid;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Modules\OpenCMU\EligibleAircraft;
use Modules\OpenCMU\OutReport;

final class SessionController
{
    public function __invoke(Request $request, EligibleAircraft $eligibility): JsonResponse
    {
        if (!$request->isJson()) {
            return response()->json(['message' => 'Use Content-Type: application/json.'], 415);
        }

        $validator = Validator::make(['session' => json_decode($request->getContent(), true)], [
            'session' => 'required|array:request_id,bid_id,aircraft_id',
            'session.request_id' => ['required', 'string', 'regex:/\A'.OutReport::UUID_V4.'\z/'],
            'session.bid_id' => 'required|integer|min:1',
            'session.aircraft_id' => 'required|integer|min:1',
        ]);

        if ($validator->fails()) {
            return response()->json(['message' => 'Invalid session request.', 'errors' => $validator->errors()], 422);
        }

        $validated = $validator->validated()['session'];
        $pilot = $request->user();
        $bidId = (int) $validated['bid_id'];
        $aircraftId = (int) $validated['aircraft_id'];
        $sessions = DB::table('opencmu_sessions')->where([
            'pilot_id' => $pilot->id,
            'request_id' => $validated['request_id'],
        ]);

        if ($existing = $sessions->first()) {
            return $this->existing($existing, $bidId, $aircraftId);
        }

        $bid = Bid::with('flight.airline')->where('user_id', $pilot->id)->find($bidId);
        $flight = $bid?->flight;
        $airline = config('opencmu.airline_icao');
        if (!$flight?->active || ($airline !== '' && $flight->airline?->icao !== $airline)) {
            return response()->json(['message' => 'Eligible bid not found.'], 404);
        }

        $aircraft = $eligibility->forBid($pilot, $bid, $aircraftId);
        if ($aircraft === null) {
            return response()->json(['message' => 'Aircraft is not eligible for this bid.'], 422);
        }

        $station = config('opencmu.station');
        if (!preg_match('/\A[A-Z0-9-]{1,16}\z/', $station)) {
            return response()->json(['message' => 'OpenCMU ground station is unavailable.'], 503);
        }

        $session = [
            'id' => (string) Str::uuid(),
            'pilot_id' => $pilot->id,
            'request_id' => $validated['request_id'],
            'bid_id' => $bid->id,
            'flight_id' => $flight->id,
            'aircraft_id' => $aircraft->id,
            'flight_ident' => $flight->ident,
            'departure' => $flight->dpt_airport_id,
            'arrival' => $flight->arr_airport_id,
            'aircraft_registration' => $aircraft->registration,
            'station' => $station,
            'encrypted_signing_key' => Crypt::encryptString(bin2hex(random_bytes(32))),
            'created_at' => now('UTC')->format('Y-m-d H:i:s'),
        ];

        try {
            DB::table('opencmu_sessions')->insert($session);
        } catch (UniqueConstraintViolationException $exception) {
            $existing = $sessions->first();
            if ($existing === null) {
                throw $exception;
            }

            return $this->existing($existing, $bidId, $aircraftId);
        }

        return $this->response((object) $session, 201);
    }

    private function existing(object $session, int $bidId, int $aircraftId): JsonResponse
    {
        if ((int) $session->bid_id !== $bidId || (int) $session->aircraft_id !== $aircraftId) {
            return response()->json(['message' => 'Request ID was already used with a different payload.'], 409);
        }

        return $this->response($session, 200);
    }

    private function response(object $session, int $status): JsonResponse
    {
        return response()->json([
            'session_id' => $session->id,
            'contract_version' => OutReport::VERSION,
            'flight_id' => $session->flight_id,
            'flight_ident' => $session->flight_ident,
            'bid_id' => (int) $session->bid_id,
            'aircraft_id' => (int) $session->aircraft_id,
            'station' => $session->station,
            'signing_key' => Crypt::decryptString($session->encrypted_signing_key),
        ], $status);
    }
}
