<?php

namespace Database\Seeders;

use App\Services\DhamarTrialDirectory;
use Carbon\CarbonImmutable;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class DhamarTrialSeeder extends Seeder
{
    public function run(DhamarTrialDirectory $directory): void
    {
        $db = (string) config('database.connections.pgsql.database');
        if (! app()->environment('testing') || config('database.default') !== 'pgsql' || ! preg_match('/^nobteek_test(?:_[a-z0-9_]+)?$/D', $db)
            || ! config('nobteek.demo_seed_enabled') || ! config('nobteek.community_enabled') || config('nobteek.real_patient_data')) {
            throw new RuntimeException('The connected directory requires the isolated synthetic QA database.');
        }
        $access = DB::table('users')->where('username', 'demo_owner_a')->where('login_enabled', true)->whereNotNull('mfa_confirmed_at')->first();
        if (! $access?->mfa_secret || ! $access->password) {
            throw new RuntimeException('Prepare the synthetic QA staff credentials first.');
        }

        $clinics = $users = $memberships = $doctors = [];
        foreach ($directory->clinics() as $code => $clinic) {
            $clinicId = DhamarTrialDirectory::id($code);
            $clinics[] = [
                'id' => $clinicId, 'demo_code' => $code, 'display_name' => $clinic['name'],
                'city' => $clinic['area'], 'address_landmark' => $clinic['address'],
            ];
            $people = [
                ['owner', 'مالك · '.$clinic['name'], null, null],
                ['reception', 'استقبال · '.$clinic['name'], null, null],
            ];
            foreach ($clinic['profiles'] as $index => $profile) {
                $people[] = ['doctor', $profile['name'], DhamarTrialDirectory::providerCode($code, $index), $profile['specialty']];
            }
            foreach ($people as [$role, $name, $provider, $specialty]) {
                $suffix = $provider ?? $code;
                $user = DhamarTrialDirectory::id('user/'.$role.'/'.$suffix);
                $owner = $role === 'owner';
                $users[] = [
                    'id' => $user, 'username' => 'qa_'.$role.'_'.str_replace('-', '_', strtolower($suffix)),
                    'display_name' => $name, 'password' => $access->password, 'login_enabled' => true,
                    'mfa_secret' => $owner ? $access->mfa_secret : null, 'mfa_confirmed_at' => $owner ? $access->mfa_confirmed_at : null,
                ];
                $memberships[] = [
                    'id' => DhamarTrialDirectory::id('membership/'.$user), 'clinic_id' => $clinicId, 'user_id' => $user, 'role' => $role,
                ];
                if ($provider !== null) {
                    $doctors[] = [
                        'id' => DhamarTrialDirectory::id('doctor/'.$provider), 'demo_code' => $provider, 'clinic_id' => $clinicId,
                        'user_id' => $user, 'display_name' => $name, 'specialty_optional' => DhamarTrialDirectory::SPECIALTIES[$specialty],
                    ];
                }
            }
        }
        DB::transaction(function () use ($clinics, $users, $memberships, $doctors): void {
            $this->refreshFoundationSessions(CarbonImmutable::now('Asia/Aden'));
            DB::table('clinics')->insertOrIgnore($clinics);
            DB::table('users')->insertOrIgnore($users);
            DB::table('memberships')->insertOrIgnore($memberships);
            DB::table('doctors')->insertOrIgnore($doctors);
        });
    }

    private function refreshFoundationSessions(CarbonImmutable $now): void
    {
        $start = $now->addMinutes(15);
        if (! $start->isSameDay($start->addHours(6))) {
            $start = $start->addDay()->startOfDay();
        }
        $middle = $start->addHours(3)->toIso8601String();
        $end = $start->addHours(6)->toIso8601String();
        $startAt = $start->toIso8601String();

        foreach (['A', 'B'] as $letter) {
            $updated = DB::table('clinic_sessions')->where('demo_code', 'SESSION_'.$letter)
                ->where('ends_at', '<=', $now->toIso8601String())
                ->update(['starts_at' => $startAt, 'ends_at' => $end, 'state' => 'open']);
            if ($updated) {
                DB::table('arrival_windows')->where('demo_code', 'W1_'.$letter)->update(['starts_at' => $startAt, 'ends_at' => $middle]);
                DB::table('arrival_windows')->where('demo_code', 'W2_'.$letter)->update(['starts_at' => $middle, 'ends_at' => $end]);
            }
        }
    }
}
