<?php

namespace Tests\Feature;

use App\Models\Clinic;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\Group;
use Tests\ClinicOperationsTestCase;

#[Group('postgres')]
class PublicLaunchTest extends ClinicOperationsTestCase
{
    private const PHONE = '+967700000099';

    private const SERVICE = 'VAaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

    private const VERIFICATION = 'VEbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';

    private function enableDirectory(bool $intake = false): void
    {
        config([
            'nobteek.public_directory_enabled' => true,
            'nobteek.demo_seed_enabled' => false,
            'nobteek.intake_enabled' => $intake,
            'services.twilio_verify.service_sid' => self::SERVICE,
            'services.twilio_verify.key_sid' => 'SKcccccccccccccccccccccccccccccccc',
            'services.twilio_verify.key_secret' => 'synthetic-secret',
        ]);
        Http::preventStrayRequests();
    }

    private function eligibleClinic(string $code, bool $approved = true): Clinic
    {
        $clinic = Clinic::findOrFail($this->id($code));
        $clinic->forceFill(['demo_code' => null, 'directory_approved_at' => $approved ? now() : null])->save();

        return $clinic;
    }

    private function booking(string $clinic = 'A', string $phone = self::PHONE): array
    {
        return [
            'session_id' => $this->id('SESSION_'.$clinic),
            'window_id' => $this->id('W1_'.$clinic),
            'display_name' => 'مراجع اختبار الإطلاق',
            'contact_phone' => $phone,
        ];
    }

    private function verifyUrl(string $method): string
    {
        return 'https://verify.twilio.com/v2/Services/'.self::SERVICE.'/'.$method;
    }

    public function test_public_directory_lists_only_approved_active_non_demo_clinics_and_supports_search(): void
    {
        $this->get('/clinics')->assertNotFound();
        $this->enableDirectory();
        $listed = Clinic::factory()->create(['display_name' => 'مركز الدليل التجريبي', 'city' => 'ذمار', 'directory_approved_at' => now()]);
        Clinic::factory()->create(['display_name' => 'عيادة قيد الاعتماد']);
        Clinic::factory()->create(['demo_code' => 'DEMO-PUBLIC', 'directory_approved_at' => now()]);
        Clinic::factory()->create(['operational_state' => 'suspended', 'directory_approved_at' => now()]);

        $this->get('/clinics?q='.rawurlencode('ذمار'))->assertInertia(fn (Assert $page) => $page->component('PublicDirectory')
            ->has('clinics', 1)->where('clinics.0.id', $listed->id)->missing('clinics.0.contact_phone'));
        $this->get('/clinics?q=%25')->assertInertia(fn (Assert $page) => $page->has('clinics', 0));
        $this->get("/clinics/{$listed->id}/book")->assertInertia(fn (Assert $page) => $page->where('accepts_requests', false)->where('phone_verification', null));
        $this->postJson("/clinics/{$listed->id}/phone/start", ['contact_phone' => self::PHONE])->assertServiceUnavailable();
        Http::assertNothingSent();

        config(['nobteek.demo_seed_enabled' => true]);
        $this->get('/clinics')->assertNotFound();
    }

    public function test_only_platform_admin_can_approve_and_clinic_profile_edits_clear_approval(): void
    {
        $this->enableDirectory();
        $clinic = $this->eligibleClinic('CLINIC_A', false);
        $endpoint = "/platform/clinics/{$clinic->id}/directory";
        $this->get("/clinics/{$clinic->id}/book")->assertNotFound();
        $this->postJson($endpoint, ['published' => true, 'version' => 1])->assertUnauthorized();

        $this->owner();
        $this->postJson($endpoint, ['published' => true, 'version' => 1])->assertForbidden();
        $this->signIn('PLATFORM', true);
        $this->postJson('/platform/clinics/'.$this->id('CLINIC_B').'/directory', ['published' => true, 'version' => 1])->assertNotFound();
        $this->postJson($endpoint, ['published' => true, 'version' => 1])->assertOk()->assertJsonPath('published', true);
        $this->assertDatabaseHas('security_events', ['event_type' => 'clinic_directory_visibility_changed', 'clinic_id' => $clinic->id]);

        $this->owner();
        $this->post('/workspace/clinic', [
            'version' => 2, 'display_name' => 'مركز بعد تعديل البيانات', 'city' => 'ذمار', 'address_landmark' => 'معلم جديد',
        ])->assertRedirect('/workspace/clinic');
        $this->assertDatabaseHas('clinics', ['id' => $clinic->id, 'directory_approved_at' => null]);
        $this->signIn('PLATFORM', true);
        $this->postJson($endpoint, ['published' => true, 'version' => 2])->assertUnprocessable();
        $this->postJson($endpoint, ['published' => true, 'version' => 3])->assertOk();
        $this->postJson($endpoint, ['published' => false, 'version' => 4])->assertOk();
        $this->get("/clinics/{$clinic->id}/book")->assertNotFound();
    }

    public function test_guest_verification_is_bound_to_the_number_clinic_and_session_and_booking_replays_remain_safe(): void
    {
        $this->enableDirectory(intake: true);
        $first = $this->eligibleClinic('CLINIC_A');
        $second = $this->eligibleClinic('CLINIC_B');
        $this->user('DOCTOR_A');
        $this->user('DOCTOR_B');
        $this->get("/clinics/{$first->id}/book")->assertInertia(fn (Assert $page) => $page->where('accepts_requests', true)->has('phone_verification.start'));
        $headers = $this->headers();
        $this->postJson('/v1/booking-requests', $this->booking(), $headers)->assertUnprocessable()->assertJsonValidationErrors('contact_phone');

        Http::fake([
            $this->verifyUrl('Verifications') => Http::response(['sid' => self::VERIFICATION, 'status' => 'pending'], 201),
            $this->verifyUrl('VerificationCheck') => Http::sequence()
                ->push(['status' => 'pending'], 200)
                ->push(['sid' => self::VERIFICATION, 'status' => 'approved', 'to' => self::PHONE], 200),
        ]);
        $start = "/clinics/{$first->id}/phone/start";
        $check = "/clinics/{$first->id}/phone/check";
        $this->postJson($start, ['contact_phone' => '٧٠٠٠٠٠٠٩٩'])->assertAccepted()->assertExactJson(['sent' => true]);
        $this->postJson($start, ['contact_phone' => self::PHONE])->assertAccepted();
        Http::assertSentCount(1);
        Http::assertSent(fn (Request $request): bool => $request->url() === $this->verifyUrl('Verifications')
            && $request['To'] === self::PHONE && $request['Channel'] === 'sms');
        $originalGuest = session('booking_guest_id');

        $this->postJson("/clinics/{$second->id}/phone/check", ['contact_phone' => self::PHONE, 'code' => '123456'])->assertUnprocessable();
        $this->postJson($check, ['contact_phone' => '+967700000098', 'code' => '123456'])->assertUnprocessable();
        $this->withSession(['booking_guest_id' => null])->get("/clinics/{$first->id}/book")->assertOk();
        $this->postJson($check, ['contact_phone' => self::PHONE, 'code' => '123456'])->assertUnprocessable();
        Http::assertSentCount(1);
        $this->withSession(['booking_guest_id' => $originalGuest]);
        $this->postJson($check, ['contact_phone' => self::PHONE, 'code' => '000000'])->assertUnprocessable();
        $this->postJson($check, ['contact_phone' => self::PHONE, 'code' => '123456'])->assertOk()->assertExactJson(['verified' => true]);
        Http::assertSent(fn (Request $request): bool => $request->url() === $this->verifyUrl('VerificationCheck')
            && $request['VerificationSid'] === self::VERIFICATION && $request['Code'] === '123456');

        $this->postJson('/v1/booking-requests', $this->booking(phone: '+967700000098'), $this->headers())->assertUnprocessable();
        $this->postJson('/v1/booking-requests', $this->booking('B'), $this->headers())->assertUnprocessable();
        $created = $this->postJson('/v1/booking-requests', $this->booking(), $headers)->assertCreated()->assertJsonPath('state', 'pending')->json('id');
        $this->travel(11)->minutes();
        $this->postJson('/v1/booking-requests', $this->booking(), $headers)->assertCreated()->assertJsonPath('id', $created)->assertJsonPath('replayed', true);
        $this->postJson('/v1/booking-requests', $this->booking(), $this->headers())->assertUnprocessable();
        Http::assertSentCount(3);
    }

    public function test_provider_errors_leave_the_phone_unverified_and_sends_remain_bounded(): void
    {
        $this->enableDirectory(intake: true);
        $clinic = $this->eligibleClinic('CLINIC_A');
        $this->get("/clinics/{$clinic->id}/book")->assertOk();
        $start = "/clinics/{$clinic->id}/phone/start";
        $check = "/clinics/{$clinic->id}/phone/check";
        Http::fake([$this->verifyUrl('Verifications') => Http::response(['message' => 'internal provider details'], 500)]);
        for ($attempt = 0; $attempt < 3; $attempt++) {
            $this->postJson($start, ['contact_phone' => self::PHONE])->assertServiceUnavailable()->assertJsonMissing(['message' => 'internal provider details']);
        }
        $this->postJson($start, ['contact_phone' => self::PHONE])->assertTooManyRequests();
        $this->postJson($check, ['contact_phone' => self::PHONE, 'code' => '123456'])->assertUnprocessable();
        Http::assertSentCount(3);
    }
}
