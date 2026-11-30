<?php

namespace Tests\Feature;

use App\Models\User;
use Carbon\CarbonImmutable;
use Database\Seeders\DhamarTrialSeeder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Tests\ClinicOperationsTestCase;

#[Group('postgres')]
class DhamarTrialDirectoryTest extends ClinicOperationsTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-11-29T03:00:00Z'));
        config(['nobteek.community_enabled' => true]);
        $this->mfa($this->user('OWNER_A'));
        $this->seed(DhamarTrialSeeder::class);
    }

    public function test_the_full_week_is_returned_for_all_bookable_clinics_with_photos_and_weekly_hours(): void
    {
        $catalog = $this->getJson('/preview/dhamar/catalog')->assertOk()->json();
        $clinics = collect($catalog['clinics'])->where('listed', true);
        $this->assertCount(40, $clinics);
        $this->assertCount(5, $clinics->pluck('area')->unique());
        $this->assertCount(14, $clinics->pluck('specialties')->flatten()->unique());
        $this->assertSame(96, $clinics->sum(fn (array $clinic): int => count($clinic['profiles'])));
        foreach ($clinics as $clinic) {
            $this->assertCount(3, $clinic['photo']);
            foreach ($clinic['profiles'] as $profile) {
                $this->assertNotEmpty($profile['hours']);
                $this->assertContains($profile['name'], $clinic['doctors']);
            }
        }
        $windows = collect($catalog['windows'])->whereIn('clinic', $clinics->keys());
        $this->assertCount(1008, $windows);
        $available = $windows->pluck('clinic')->unique();
        $this->assertCount(35, $available);
        $this->assertEqualsCanonicalizing(['CLN-007', 'CLN-011', 'CLN-019', 'CLN-029', 'CLN-032'],
            $clinics->except($available)->pluck('directoryCode')->all());
        $this->assertSame('2026-12-05', $windows->max('date'));
        $this->assertCount(1008, $windows->pluck('id')->unique());
    }

    public function test_startup_at_night_keeps_both_foundation_shifts_within_an_aden_day_and_preserves_them_on_retry(): void
    {
        foreach ([
            ['2026-11-30T18:21:00Z', '2026-12-01T00:00:00+03:00'],
            ['2026-11-30T20:59:00Z', '2026-12-01T00:00:00+03:00'],
            ['2026-12-01T07:15:00Z', '2026-12-01T10:30:00+03:00'],
            ['2026-12-02T20:59:00Z', '2026-12-03T00:14:00+03:00'],
        ] as [$clock, $expectedStart]) {
            $this->travelTo(CarbonImmutable::parse($clock));
            $this->seed(DhamarTrialSeeder::class);
            $start = CarbonImmutable::parse($expectedStart);
            foreach (['A', 'B'] as $letter) {
                $session = DB::table('clinic_sessions')->where('demo_code', 'SESSION_'.$letter)->firstOrFail();
                $this->assertSame($expectedStart, CarbonImmutable::parse($session->starts_at)->toIso8601String());
                $this->assertSame($start->addHours(6)->timestamp, CarbonImmutable::parse($session->ends_at)->timestamp);
                $windows = DB::table('arrival_windows')->where('session_id', $session->id)->orderBy('starts_at')->get();
                $this->assertCount(2, $windows);
                foreach ($windows as $index => $window) {
                    $this->assertSame($start->addHours(3 * $index)->timestamp, CarbonImmutable::parse($window->starts_at)->timestamp);
                    $this->assertSame($start->addHours(3 * ($index + 1))->timestamp, CarbonImmutable::parse($window->ends_at)->timestamp);
                }
            }
        }

        $clinics = collect($this->getJson('/preview/dhamar/catalog')->assertOk()->json('clinics'));
        $this->assertCount(40, $clinics->where('listed', true));
    }

    public function test_two_clinics_accept_independent_requests_and_daily_rollover_preserves_bookings_and_closed_sessions(): void
    {
        $this->get('/preview/dhamar/index.html')->assertOk();
        $catalog = $this->getJson('/preview/dhamar/catalog')->assertOk()->json();
        $ids = collect($catalog['clinics'])->mapWithKeys(fn (array $row, string $id): array => [$row['directoryCode'] ?? $id => $id]);
        $this->assertSame('عيادة خطوة الندى', $catalog['clinics'][$ids['CLN-001']]['name']);
        $bookings = [];
        foreach (['CLN-001', 'CLN-040'] as $code) {
            $clinicId = $ids[$code];
            $window = collect($catalog['windows'])->where('clinic', $clinicId)->where('date', '2026-12-05')->firstOrFail();
            $data = ['session_id' => $window['serverSession'], 'window_id' => $window['id'], 'display_name' => 'زائر تجريبي', 'contact_phone' => '700000129'];
            $headers = $this->headers();
            $id = $this->postJson('/v1/booking-requests', $data, $headers)->assertCreated()->assertJsonPath('state', 'pending')->json('id');
            $this->postJson('/v1/booking-requests', $data, $headers)->assertCreated()->assertJsonPath('id', $id)->assertJsonPath('replayed', true);
            $bookings[$code] = [$id, $window];
        }

        $desk = User::where('username', 'qa_reception_cln_001')->firstOrFail();
        $this->actingAs($desk)->withSession(['security_version' => $desk->security_version, 'membership_id' => null]);
        $reason = ['reason_code' => 'booking_reviewed'];
        $this->postJson('/v1/bookings/'.$bookings['CLN-040'][0].'/confirm', $reason, $this->headers())->assertNotFound();
        [$id, $window] = $bookings['CLN-001'];
        $this->postJson('/v1/bookings/'.$id.'/confirm', $reason, $this->headers())->assertOk()->assertJsonPath('state', 'confirmed');
        DB::table('clinic_sessions')->where('id', $window['serverSession'])->update(['state' => 'closed']);

        $this->seed(DhamarTrialSeeder::class);
        Cache::flush();
        $this->travelTo(CarbonImmutable::parse('2026-11-30T03:00:00Z'));
        $next = collect($this->getJson('/preview/dhamar/catalog')->assertOk()->json('windows'));
        $this->assertSame('2026-12-06', $next->max('date'));
        $saved = $next->firstWhere('id', $window['id']);
        $this->assertFalse($saved['open']);
        $this->assertSame(1, $saved['occupied']);
        $this->assertDatabaseHas('bookings', ['id' => $id, 'state' => 'confirmed']);
    }
}
