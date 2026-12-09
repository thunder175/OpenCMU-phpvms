<?php

namespace Modules\OpenCMU;

use App\Models\Aircraft;
use App\Models\Bid;
use App\Models\Enums\AircraftState;
use App\Models\Enums\AircraftStatus;
use App\Models\Subfleet;
use App\Models\User;
use App\Services\UserService;

final class EligibleAircraft
{
    public function __construct(private readonly UserService $users) {}

    public function forBid(User $pilot, Bid $bid, int $aircraftId): ?Aircraft
    {
        $flight = $bid->flight;
        if ($bid->aircraft_id !== null && $bid->aircraft_id !== $aircraftId) {
            return null;
        }

        $subfleetIds = $flight->subfleets()->pluck('subfleets.id');
        if ($subfleetIds->isEmpty() && setting('flights.only_company_aircraft', false)) {
            $subfleetIds = Subfleet::where('airline_id', $flight->airline_id)->pluck('id');
        }

        // Use native rank/type-rating eligibility and the schedule's fleet assignment.
        $aircraft = Aircraft::query()
            ->whereKey($aircraftId)
            ->where('state', AircraftState::PARKED)
            ->where('status', AircraftStatus::ACTIVE)
            ->whereIn('subfleet_id', $this->users->getAllowableSubfleets($pilot)->pluck('id'))
            ->when($subfleetIds->isNotEmpty(), fn ($query) => $query->whereIn('subfleet_id', $subfleetIds))
            ->when(setting('pireps.only_aircraft_at_dpt_airport'), fn ($query) => $query
                ->where('airport_id', $flight->dpt_airport_id))
            ->first();

        if ($aircraft === null) {
            return null;
        }

        // The current bid and its own dispatch plan can already hold this aircraft.
        if (setting('bids.block_aircraft') && Bid::query()->where('aircraft_id', $aircraftId)
            ->where('id', '<>', $bid->id)->exists()) {
            return null;
        }

        if (setting('simbrief.block_aircraft') && $aircraft->simbriefs()->whereNull('pirep_id')
            ->where(fn ($query) => $query->where('user_id', '<>', $pilot->id)
                ->orWhereNull('flight_id')->orWhere('flight_id', '<>', $flight->id))->exists()) {
            return null;
        }

        return $aircraft;
    }
}
