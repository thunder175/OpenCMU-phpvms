<?php

use App\Contracts\Factory;
use App\Models\Aircraft;
use App\Models\Airline;
use App\Models\Airport;
use App\Models\Bid;
use App\Models\Enums\AircraftState;
use App\Models\Enums\AircraftStatus;
use App\Models\Flight;
use App\Models\Permission;
use App\Models\Rank;
use App\Models\Role;
use App\Models\SimBrief;
use App\Models\Subfleet;
use App\Models\User;
use App\Repositories\SettingRepository;
use App\Services\BidService;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Foundation\Testing\TestCase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Modules\OpenCMU\OutReport;
use Modules\OpenCMU\PeekResponse;

final class MilestoneTest extends TestCase
{
    use DatabaseTransactions;

    private const SESSION_URL = 'https://localhost/api/opencmu/v1/sessions';
    private const DISPATCH_URL = '/admin/opencmu/dispatch';
    private const STATION = 'DEMO-GND';
    private const OBSERVED = '2025-02-15T14:05:09Z';
    private const EVENT_ID = 'd79200d9-97b4-4fc2-b311-970574cedb69';

    private User $pilot;
    private Flight $flight;
    private Aircraft $aircraft;
    private Bid $bid;

    public function createApplication(): Application
    {
        $app = require getcwd().'/bootstrap/app.php';
        $app->make(Kernel::class)->bootstrap();
        if (!$app->environment('testing') || $app['config']->get('database.default') !== 'sqlite') {
            throw new RuntimeException('Run this suite against the disposable SQLite test installation.');
        }

        return $app;
    }

    protected function setUp(): void
    {
        parent::setUp();
        Factory::guessFactoryNamesUsing(fn (string $model) => 'App\\Database\\Factories\\'.class_basename($model).'Factory');
        $this->setting('pireps.restrict_aircraft_to_rank', true);
        $this->setting('pireps.only_aircraft_at_dpt_airport', true);
        $this->setting('bids.block_aircraft', true);
        $this->setting('simbrief.block_aircraft', true);

        $airline = Airline::factory()->create(['icao' => 'CPX', 'iata' => 'CPX', 'name' => 'Capitol Logistics']);
        $departure = Airport::factory()->create(['id' => 'KAAA']);
        $arrival = Airport::factory()->create(['id' => 'KBBB']);
        $fleet = Subfleet::factory()->create(['airline_id' => $airline->id]);
        $rank = Rank::factory()->create();
        $rank->subfleets()->attach($fleet);
        $this->pilot = User::factory()->create(['airline_id' => $airline->id, 'rank_id' => $rank->id]);
        $this->aircraft = Aircraft::factory()->create([
            'subfleet_id' => $fleet->id,
            'airport_id' => $departure->id,
            'registration' => 'N123DM',
            'landing_time' => null,
        ]);
        $this->flight = Flight::factory()->create([
            'airline_id' => $airline->id,
            'flight_number' => '421',
            'route_code' => '',
            'route_leg' => 2,
            'dpt_airport_id' => $departure->id,
            'arr_airport_id' => $arrival->id,
        ]);
        $this->flight->subfleets()->attach($fleet);
        $this->bid = app(BidService::class)->addBid($this->flight, $this->pilot, $this->aircraft);
    }

    public function testPilotCanOpenSessionAndRetryWithTheSameRequestId(): void
    {
        $request = $this->sessionRequest();
        $created = $this->open($request)->assertCreated()->assertHeader('cache-control', 'no-store, private');
        $session = $created->json();
        $created->assertJson([
            'flight_id' => (string) $this->flight->id,
            'flight_ident' => 'CPX421/L.2',
            'bid_id' => $this->bid->id,
            'aircraft_id' => $this->aircraft->id,
            'station' => self::STATION,
            'contract_version' => 1,
        ]);
        self::assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $session['signing_key']);
        $stored = DB::table('opencmu_sessions')->find($session['session_id']);
        self::assertSame($this->pilot->id, $stored->pilot_id);
        self::assertStringNotContainsString($session['signing_key'], $stored->encrypted_signing_key);
        $this->assertDatabaseCount('opencmu_sessions', 1);

        // Idempotency survives native bid cleanup after the first request.
        $this->bid->delete();
        $this->open($request)->assertOk()->assertExactJson($session);
        $this->open(array_replace($request, ['aircraft_id' => $this->aircraft->id + 1]))->assertConflict();
        $this->assertDatabaseCount('opencmu_sessions', 1);
    }

    public function testMissingInvalidAndInsecureCredentialsAreRejected(): void
    {
        $request = $this->sessionRequest();
        $this->postJson(self::SESSION_URL, $request)->assertUnauthorized();
        $invalidKey = 'synthetic-invalid-key';
        $this->postJson(self::SESSION_URL, $request, ['X-API-Key' => $invalidKey])
            ->assertUnauthorized()->assertDontSee($invalidKey);
        $this->postJson('http://localhost/api/opencmu/v1/sessions', $request, $this->headers($this->pilot))
            ->assertForbidden();
        $this->assertDatabaseCount('opencmu_sessions', 0);
    }

    public function testAnotherPilotsBidAndAnOutOfScopeAirlineAreRejected(): void
    {
        $this->postJson(self::SESSION_URL, $this->sessionRequest(), $this->headers(User::factory()->create()))
            ->assertNotFound();
        config(['opencmu.airline_icao' => 'ZZZ']);
        $this->open($this->sessionRequest())->assertNotFound();
        $this->assertDatabaseCount('opencmu_sessions', 0);
    }

    public function testAircraftMustMatchTheReservationAndBeActiveParkedAndAtDeparture(): void
    {
        $other = Aircraft::factory()->create([
            'subfleet_id' => $this->aircraft->subfleet_id,
            'airport_id' => $this->flight->dpt_airport_id,
        ]);
        $request = $this->sessionRequest();
        $this->open(array_replace($request, ['aircraft_id' => $other->id]))->assertUnprocessable();
        $this->aircraft->update(['status' => AircraftStatus::MAINTENANCE]);
        $this->open($request)->assertUnprocessable();
        $this->aircraft->update(['status' => AircraftStatus::ACTIVE, 'state' => AircraftState::IN_USE]);
        $this->open($request)->assertUnprocessable();
        $this->aircraft->update(['state' => AircraftState::PARKED, 'airport_id' => $this->flight->arr_airport_id]);
        $this->open($request)->assertUnprocessable();
        $this->assertDatabaseCount('opencmu_sessions', 0);
    }

    public function testUnreservedBidStillChecksOtherReservationsAndPilotSubfleets(): void
    {
        $this->bid->fresh()->update(['aircraft_id' => null]);
        $other = User::factory()->create();
        $otherFlight = Flight::factory()->create();
        $blockingBid = Bid::create([
            'user_id' => $other->id, 'flight_id' => $otherFlight->id, 'aircraft_id' => $this->aircraft->id,
        ]);
        $request = $this->sessionRequest();
        $this->open($request)->assertUnprocessable();
        $blockingBid->delete();

        $plan = SimBrief::factory()->create([
            'user_id' => $other->id, 'flight_id' => $otherFlight->id, 'aircraft_id' => $this->aircraft->id,
        ]);
        $this->open($request)->assertUnprocessable();
        $plan->update(['user_id' => $this->pilot->id, 'flight_id' => $this->flight->id]);

        $this->pilot->rank->subfleets()->detach();
        $this->open($request)->assertUnprocessable();
        $this->pilot->rank->subfleets()->attach($this->aircraft->subfleet_id);
        $this->open($request)->assertCreated();
    }

    public function testSignedOutAppearsOnceOnTheServerBoundFlight(): void
    {
        $session = $this->open($this->sessionRequest())->assertCreated()->json();
        $payload = $this->sign($session);
        $capture = "ok {24680 DEMO123 telex {{$payload}}}";
        $this->freezeSecond(function ($now) use ($capture, $session) {
            $this->replay($capture, 'accepted=1 duplicate=0 rejected=0 ignored=0');
            $this->assertDatabaseHas('opencmu_events', [
                'session_id' => $session['session_id'],
                'event_id' => self::EVENT_ID,
                'observed_at' => '2025-02-15 14:05:09',
                'received_at' => $now->utc()->toDateTimeString(),
                'source' => 'hoppie-peek',
                'sender' => 'DEMO123',
            ]);
        });
        $this->replay($capture, 'accepted=0 duplicate=1 rejected=0 ignored=0');
        $this->replay("ok {24681 DIFFERENT telex {{$payload}}}", 'accepted=0 duplicate=1 rejected=0 ignored=0');
        $this->assertDatabaseCount('opencmu_events', 1);

        $admin = User::factory()->create();
        $admin->addRole(Role::where('name', 'admin')->firstOrFail());
        $response = $this->actingAs($admin, 'web')->get(self::DISPATCH_URL)
            ->assertOk()->assertSee('CPX421')->assertSee('KAAA → KBBB')->assertSee('N123DM')
            ->assertSee('2025-02-15 14:05:09')->assertSee('Hoppie PEEK · DEMO123');
        self::assertSame(1, substr_count($response->getContent(), 'data-flight-id="'.$this->flight->id.'"'));
    }

    public function testInvalidUnknownConflictingAndMalformedReportsAreIsolated(): void
    {
        $session = $this->open($this->sessionRequest())->assertCreated()->json();
        $valid = $this->sign($session);
        $conflict = $this->sign($session, '2025-02-15T14:06:09Z');
        $unknown = $this->sign(array_replace($session, ['session_id' => (string) Str::uuid()]));
        $invalid = substr($valid, 0, -64).str_repeat('0', 64);
        $badDate = $this->sign($session, '2025-02-30T14:05:09Z');

        $this->replay("ok {1 DEMO123 telex {{$valid}}}", 'Capture station must match OPENCMU_HOPPIE_STATION.', 1, 'OTHER');
        $this->assertDatabaseCount('opencmu_events', 0);
        $this->replay(<<<PEEK
            ok {1 DEMO123 telex {{$invalid}}}
            {2 DEMO123 telex {{$unknown}}}
            {3 DEMO123 telex {{$badDate}}}
            {4 DEMO123 telex {ORDINARY {TELEX}}}
            {5 DEMO123 telex {BROKEN}
            {6 DEMO123 telex {{$valid}}}
            {7 DEMO123 telex {{$conflict}}}
            PEEK, 'accepted=1 duplicate=0 rejected=5 ignored=1', 1);
        $this->assertDatabaseCount('opencmu_events', 1);
        $this->assertDatabaseHas('opencmu_events', ['event_id' => self::EVENT_ID, 'observed_at' => '2025-02-15 14:05:09']);
    }

    public function testDispatchRequiresNativeAdminAccess(): void
    {
        $this->get(self::DISPATCH_URL)->assertRedirect(route('login'));
        $this->actingAs($this->pilot, 'web')->get(self::DISPATCH_URL)->assertRedirect('/');

        $staff = User::factory()->create();
        $staff->givePermission(Permission::where('name', 'admin-access')->firstOrFail());
        $this->actingAs($staff, 'web')->get(self::DISPATCH_URL)->assertOk()->assertSee('No OUT reports received.');
    }

    public function testCommittedSyntheticFixtureIsAValidKnownAnswer(): void
    {
        $capture = file_get_contents(__DIR__.'/fixtures/synthetic-peek.txt');
        $packets = iterator_to_array(PeekResponse::packets($capture));
        self::assertCount(1, $packets);
        $report = OutReport::parse($packets[0]['payload']);
        self::assertNotNull($report);
        self::assertSame(self::EVENT_ID, $report->eventId);
        self::assertTrue($report->authenticatesWith('000102030405060708090a0b0c0d0e0f101112131415161718191a1b1c1d1e1f'));
    }

    private function setting(string $key, bool $value): void
    {
        app(SettingRepository::class)->store($key, $value);
    }

    private function sessionRequest(): array
    {
        return [
            'request_id' => (string) Str::uuid(),
            'bid_id' => $this->bid->id,
            'aircraft_id' => $this->aircraft->id,
        ];
    }

    private function headers(User $pilot): array
    {
        return ['X-API-Key' => $pilot->api_key];
    }

    private function open(array $request): TestResponse
    {
        return $this->postJson(self::SESSION_URL, $request, $this->headers($this->pilot));
    }

    private function sign(array $session, string $observed = self::OBSERVED): string
    {
        $message = implode('|', ['OCMU1', $session['session_id'], self::EVENT_ID, 'OUT', $observed]);

        return $message.'|'.hash_hmac('sha256', $message, hex2bin($session['signing_key']));
    }

    private function replay(string $body, string $output, int $status = 0, string $station = self::STATION): void
    {
        $path = tempnam(sys_get_temp_dir(), 'synthetic-peek-');
        try {
            file_put_contents($path, $body);
            $this->artisan('opencmu:replay-peek', ['file' => $path, '--station' => $station])
                ->expectsOutput($output)->assertExitCode($status)->run();
        } finally {
            unlink($path);
        }
    }
}
