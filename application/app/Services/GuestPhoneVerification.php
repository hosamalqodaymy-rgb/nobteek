<?php

namespace App\Services;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;

class GuestPhoneVerification
{
    public function __construct(private BookingGuests $guests) {}

    public static function available(): bool
    {
        $settings = config('services.twilio_verify');

        return PublicClinics::enabled() && config('nobteek.intake_enabled')
            && preg_match('/^VA[a-fA-F0-9]{32}$/D', (string) $settings['service_sid']) === 1
            && preg_match('/^SK[a-fA-F0-9]{32}$/D', (string) $settings['key_sid']) === 1
            && filled($settings['key_secret']);
    }

    public function start(Request $request, string $clinic, #[\SensitiveParameter] string $phone): void
    {
        $this->ensureGuest($request, $clinic);
        DB::transaction(function () use ($request, $clinic, $phone): void {
            $guest = $this->guests->lock($request);
            $digest = $this->digest($clinic, $phone);
            $challenge = $this->challenge($guest, $digest);
            if ($challenge && now()->timestamp < $challenge['sent_at'] + 30) {
                return;
            }

            $rateKey = 'guest-verification-send:'.$this->digest('all-clinics', $phone);
            abort_if(RateLimiter::increment($rateKey, 600) > 3, 429, 'محاولات إرسال كثيرة. أعد المحاولة بعد بضع دقائق.');
            $response = $this->provider('Verifications', ['To' => $phone, 'Channel' => 'sms']);
            $sid = $response->json('sid');
            abort_unless($response->successful() && is_string($sid) && preg_match('/^VE[a-fA-F0-9]{32}$/D', $sid)
                && $response->json('status') === 'pending', 503, 'تعذّر إرسال رمز التحقق. أعد المحاولة لاحقًا.');

            $this->save($guest, [
                'phone_digest' => $digest, 'sid' => $sid, 'sent_at' => now()->timestamp,
                'expires_at' => now()->addMinutes(10)->timestamp, 'verified' => false,
            ]);
        });
    }

    public function check(Request $request, string $clinic, #[\SensitiveParameter] string $phone, #[\SensitiveParameter] string $code): void
    {
        $this->ensureGuest($request, $clinic);
        DB::transaction(function () use ($request, $clinic, $phone, $code): void {
            $guest = $this->guests->lock($request);
            $challenge = $this->challenge($guest, $this->digest($clinic, $phone));
            if (! $challenge) {
                throw ValidationException::withMessages(['code' => 'اطلب رمز تحقق لهذا الرقم أولًا.']);
            }
            if ($challenge['verified']) {
                return;
            }
            $rateKey = 'guest-verification-check:'.$this->digest('all-clinics', $phone);
            abort_if(RateLimiter::increment($rateKey, 600) > 5, 429, 'محاولات تحقق كثيرة. انتظر قبل المحاولة مجددًا.');
            $response = $this->provider('VerificationCheck', ['VerificationSid' => $challenge['sid'], 'Code' => $code]);
            if ($response->status() === 404 || ($response->successful() && $response->json('status') !== 'approved')) {
                throw ValidationException::withMessages(['code' => 'رمز التحقق غير صالح أو انتهت صلاحيته.']);
            }
            abort_unless($response->successful() && $response->json('sid') === $challenge['sid']
                && $response->json('to') === $phone, 503, 'تعذّر تأكيد رقم الهاتف. أعد المحاولة لاحقًا.');
            $this->save($guest, [...$challenge, 'verified' => true]);
        });
    }

    public function requireForBooking(string $guest, string $clinic, #[\SensitiveParameter] string $phone): void
    {
        if (! PublicClinics::requiresApproval()) {
            return;
        }
        abort_unless(self::available(), 503, 'الحجز الإلكتروني غير متاح الآن. تواصل مع العيادة.');
        PublicClinics::approved()->whereKey($clinic)->sharedLock()->firstOrFail(['id']);
        $challenge = $this->challenge($guest, $this->digest($clinic, $phone));
        if (! ($challenge['verified'] ?? false)) {
            throw ValidationException::withMessages(['contact_phone' => 'تحقّق من رقم الهاتف لهذا الحجز أولًا.']);
        }
    }

    private function ensureGuest(Request $request, string $clinic): void
    {
        abort_unless(PublicClinics::enabled() && BookingGuests::isGuest($request), 404);
        PublicClinics::approved()->whereKey($clinic)->firstOrFail(['id']);
        abort_unless(self::available(), 503, 'التحقق من الهاتف غير متاح الآن.');
    }

    private function digest(string $scope, #[\SensitiveParameter] string $phone): string
    {
        return hash_hmac('sha256', $scope.':'.$phone, (string) config('app.key'));
    }

    /** @return array{phone_digest:string,sid:string,sent_at:int,expires_at:int,verified:bool}|null */
    private function challenge(string $guest, string $digest): ?array
    {
        $encoded = DB::table('booking_guests')->where('id', $guest)->value('phone_verification');
        if ($encoded === null) {
            return null;
        }
        $challenge = json_decode($encoded, true, flags: JSON_THROW_ON_ERROR);

        return $challenge['expires_at'] > now()->timestamp && hash_equals($challenge['phone_digest'], $digest) ? $challenge : null;
    }

    private function save(string $guest, array $challenge): void
    {
        DB::table('booking_guests')->where('id', $guest)->update(['phone_verification' => json_encode($challenge, JSON_THROW_ON_ERROR)]);
    }

    private function provider(string $method, #[\SensitiveParameter] array $fields): Response
    {
        $settings = config('services.twilio_verify');
        try {
            return Http::asForm()->acceptJson()->withBasicAuth($settings['key_sid'], $settings['key_secret'])
                ->withoutRedirecting()->connectTimeout(4)->timeout(8)
                ->post('https://verify.twilio.com/v2/Services/'.$settings['service_sid'].'/'.$method, $fields);
        } catch (ConnectionException) {
            abort(503, 'تعذّر الاتصال بخدمة التحقق. أعد المحاولة لاحقًا.');
        }
    }
}
