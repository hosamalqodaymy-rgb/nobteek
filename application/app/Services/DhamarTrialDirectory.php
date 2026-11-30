<?php

namespace App\Services;

use Carbon\CarbonImmutable;
use DOMDocument;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Ramsey\Uuid\Uuid;
use RuntimeException;

class DhamarTrialDirectory
{
    public const SPECIALTIES = [
        'family' => 'طب الأسرة', 'general' => 'الطب العام', 'dentistry' => 'طب الأسنان', 'pediatrics' => 'الأطفال',
        'dermatology' => 'الجلدية', 'ophthalmology' => 'العيون', 'orthopedics' => 'العظام', 'gynecology' => 'النساء والولادة',
        'internal' => 'الباطنية', 'neuro' => 'الأعصاب', 'ent' => 'الأنف والأذن والحنجرة', 'lab' => 'المختبر',
        'physio' => 'العلاج الطبيعي', 'radiology' => 'الأشعة',
    ];

    private ?array $directory = null;

    public function clinics(): array
    {
        if ($this->directory === null) {
            $document = new DOMDocument;
            $document->loadHTMLFile(base_path('../android-preview/dhamar/web/index.html'), LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
            $data = $document->getElementById('dhamar-trial-directory')?->textContent;
            if (! $data) {
                throw new RuntimeException('The Dhamar trial directory is missing.');
            }
            $this->directory = json_decode($data, true, flags: JSON_THROW_ON_ERROR);
        }

        return $this->directory;
    }

    public static function id(string $key): string
    {
        return Uuid::uuid5(Uuid::NAMESPACE_URL, 'https://nobteek.test/dhamar/'.$key)->toString();
    }

    public static function providerCode(string $clinic, int $index): string
    {
        return sprintf('%s-%02d', $clinic, $index + 1);
    }

    public function profiles(): array
    {
        $profiles = [];
        foreach ($this->clinics() as $code => $clinic) {
            foreach ($clinic['profiles'] as $index => $profile) {
                $provider = self::providerCode($code, $index);
                $profiles[$provider] = [...$profile, 'clinic' => $code, 'bookable' => $clinic['bookingEnabled']];
            }
        }

        return $profiles;
    }

    /** Publish seven local calendar days of sample windows for registered, available practitioners. */
    public function ensureWeek(Collection $doctors, array $profiles, CarbonImmutable $today): void
    {
        $active = $doctors->filter(fn (object $doctor): bool => $profiles[$doctor->demo_code]['bookable'] ?? false);
        if ($active->isEmpty()) {
            return;
        }
        $roster = $active->pluck('id')->sort()->implode(',');
        $key = 'dhamar-week:'.$today->toDateString().':'.sha1($roster);
        Cache::remember($key, $today->addDay(), function () use ($active, $profiles, $today): bool {
            DB::transaction(function () use ($active, $profiles, $today): void {
                DB::statement("SELECT pg_advisory_xact_lock(hashtext('nobteek-dhamar-trial-week'))");
                foreach ($active as $doctor) {
                    foreach ($profiles[$doctor->demo_code]['hours'] as [$weekday, $from, $to, $minutes]) {
                        $offset = ($weekday - $today->dayOfWeekIso + 7) % 7;
                        $day = $today->addDays($offset);
                        $this->addShift($doctor, $day->setTimeFromTimeString($from), $day->setTimeFromTimeString($to), $minutes);
                    }
                }
            });

            return true;
        });
    }

    private function addShift(object $doctor, CarbonImmutable $start, CarbonImmutable $end, int $minutes): void
    {
        $code = $doctor->demo_code.'-'.$start->format('Ymd-Hi');
        $session = self::id('shift/'.$code);
        $created = DB::table('clinic_sessions')->insertOrIgnore([
            'id' => $session, 'clinic_id' => $doctor->clinic_id, 'doctor_id' => $doctor->id, 'demo_code' => $code,
            'starts_at' => $start->toIso8601String(), 'ends_at' => $end->toIso8601String(), 'state' => 'open',
        ]);
        if (! $created) {
            return;
        }
        $windows = [];
        foreach ([$start, $start->addMinutes($minutes), $end->subMinutes($minutes)] as $arrival) {
            if ($arrival->lt($start) || $arrival->addMinutes($minutes)->gt($end)) {
                continue;
            }
            $time = $arrival->format('Hi');
            $windows[$time] = [
                'id' => self::id('window/'.$code.'/'.$time), 'clinic_id' => $doctor->clinic_id, 'session_id' => $session,
                'starts_at' => $arrival->toIso8601String(), 'ends_at' => $arrival->addMinutes($minutes)->toIso8601String(), 'capacity' => 1,
            ];
        }
        DB::table('arrival_windows')->insert(array_values($windows));
    }
}
