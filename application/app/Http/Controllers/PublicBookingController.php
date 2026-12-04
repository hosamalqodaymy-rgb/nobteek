<?php

namespace App\Http\Controllers;

use App\Services\BookingGuests;
use App\Services\GuestPhoneVerification;
use App\Services\PublicClinics;
use App\Support\YemeniPhone;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class PublicBookingController extends Controller
{
    public function directory(Request $request): Response
    {
        abort_unless(PublicClinics::enabled(), 404);
        $search = $request->validate(['q' => ['nullable', 'string', 'max:100']])['q'] ?? '';
        $clinics = PublicClinics::approved();
        if ($search !== '') {
            $pattern = '%'.addcslashes($search, '\\%_').'%';
            $clinics->where(fn ($query) => $query->whereLike('display_name', $pattern)
                ->orWhereLike('city', $pattern)->orWhereLike('address_landmark', $pattern));
        }
        $page = $clinics->orderBy('city')->orderBy('display_name')->orderBy('id')
            ->simplePaginate(24, ['id', 'display_name', 'city', 'address_landmark'])->withQueryString();

        return Inertia::render('PublicDirectory', [
            'clinics' => $page->getCollection()->map(fn ($clinic): array => [
                'id' => $clinic->id, 'display_name' => $clinic->display_name, 'city' => $clinic->city,
                'address_landmark' => $clinic->address_landmark, 'booking_url' => route('public.booking', $clinic->id),
            ])->all(),
            'search' => $search,
            'pagination' => ['previous' => $page->previousPageUrl(), 'next' => $page->nextPageUrl()],
        ]);
    }

    public function show(Request $request, string $clinic, BookingGuests $guests): Response
    {
        $requiresApproval = PublicClinics::requiresApproval();
        $guest = BookingGuests::isGuest($request);
        abort_if($requiresApproval && ! PublicClinics::enabled(), 404);
        $record = $requiresApproval ? PublicClinics::approved()->whereKey($clinic)->firstOrFail()
            : DB::table('clinics')->where('id', $clinic)->where('operational_state', 'active')->firstOrFail();
        $requiresPhone = $requiresApproval && $guest;
        $acceptsRequests = ! $requiresPhone || GuestPhoneVerification::available();
        if ($guest && $acceptsRequests) {
            $guests->issue($request);
        }
        $sessions = DB::table('clinic_sessions as s')->join('doctors as d', function ($join): void {
            $join->on('d.id', '=', 's.doctor_id')->on('d.clinic_id', '=', 's.clinic_id');
        })->join('memberships as m', function ($join): void {
            $join->on('m.user_id', '=', 'd.user_id')->on('m.clinic_id', '=', 's.clinic_id');
        })->join('users as u', 'u.id', '=', 'd.user_id')->where('s.clinic_id', $clinic)->where('s.state', '!=', 'closed')->where('s.ends_at', '>', now())
            ->where('s.starts_at', '<', now()->addDays(30))->where('d.active', true)->where('m.active', true)->where('m.role', 'doctor')->where('u.login_enabled', true)->where('u.access_suspended', false)
            ->orderBy('s.starts_at')->limit(40)->get(['s.id', 'd.display_name as doctor_name', 's.starts_at', 's.ends_at']);
        $options = $sessions->map(fn ($session) => ['id' => $session->id, 'doctor_name' => $session->doctor_name, 'starts_at' => CarbonImmutable::parse($session->starts_at)->utc()->toIso8601String(),
            'windows' => DB::table('arrival_windows')->where('clinic_id', $clinic)->where('session_id', $session->id)->where('ends_at', '>', now())->orderBy('starts_at')->get(['id', 'starts_at', 'ends_at'])->map(fn ($window) => ['id' => $window->id, 'starts_at' => CarbonImmutable::parse($window->starts_at)->utc()->toIso8601String(), 'ends_at' => CarbonImmutable::parse($window->ends_at)->utc()->toIso8601String()])->all()])->filter(fn ($session) => count($session['windows']) > 0)->values();

        return Inertia::render('PublicBooking', [
            'clinic' => ['display_name' => $record->display_name, 'city' => $record->city, 'address_landmark' => $record->address_landmark, 'contact_phone' => $record->contact_phone],
            'sessions' => $options, 'request_url' => route('bookings.request'), 'accepts_requests' => $acceptsRequests,
            'phone_verification' => $requiresPhone && $acceptsRequests ? [
                'start' => route('public.phone.start', $clinic), 'check' => route('public.phone.check', $clinic),
            ] : null,
        ]);
    }

    public function startPhone(Request $request, string $clinic, GuestPhoneVerification $verification): JsonResponse
    {
        $verification->start($request, $clinic, $this->phone($request));

        return response()->json(['sent' => true], 202);
    }

    public function checkPhone(Request $request, string $clinic, GuestPhoneVerification $verification): JsonResponse
    {
        $code = $request->validate(['code' => ['required', 'string', 'regex:/^[0-9]{6}$/D']])['code'];
        $verification->check($request, $clinic, $this->phone($request), $code);

        return response()->json(['verified' => true]);
    }

    private function phone(Request $request): string
    {
        $number = YemeniPhone::normalize($request->validate(['contact_phone' => ['required', 'string', 'max:40']])['contact_phone']);
        if ($number === null || ! preg_match('/^\\+9677[0-9]{8}$/D', $number)) {
            throw ValidationException::withMessages(['contact_phone' => 'أدخل جوالًا يمنيًا من تسعة أرقام يبدأ بسبعة.']);
        }

        return $number;
    }
}
