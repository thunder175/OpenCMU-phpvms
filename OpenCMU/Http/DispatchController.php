<?php

namespace Modules\OpenCMU\Http;

use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\DB;
use Modules\OpenCMU\OutReport;

final class DispatchController
{
    public function __invoke(): View
    {
        $reports = DB::table('opencmu_events as events')
            ->join('opencmu_sessions as sessions', 'sessions.id', '=', 'events.session_id')
            ->where('events.event_type', OutReport::TYPE)
            ->orderByDesc('events.received_at')
            ->orderByDesc('events.id')
            ->select([
                'sessions.flight_id', 'sessions.flight_ident', 'sessions.departure',
                'sessions.arrival', 'sessions.aircraft_registration',
                'events.observed_at', 'events.sender',
            ])->paginate(50);

        return view('opencmu::dispatch', ['reports' => $reports]);
    }
}
