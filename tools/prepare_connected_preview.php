<?php

use App\Models\User;
use Database\Seeders\DhamarTrialSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

try {
    $seedFoundationIfEmpty = true;
    require __DIR__.'/prepare_p12_browser.php';

    $patientPassword = getenv('NOBTEEK_QA_PATIENT_PASSWORD');
    if (! config('nobteek.community_enabled') || ! is_string($patientPassword) || strlen($patientPassword) < 16) {
        throw new RuntimeException('Connected QA requires an isolated patient password.');
    }

    foreach (['demo_patient' => 'مراجع تجريبي', 'demo_patient_b' => 'مراجع تجريبي آخر', 'demo_support' => 'موظف دعم تجريبي'] as $username => $name) {
        $staff = $username === 'demo_support';
        $user = User::query()->firstOrNew(['username' => $username]);
        $user->forceFill([
            'display_name' => $name,
            'password' => Hash::make($staff || $username !== 'demo_patient' ? $password : $patientPassword),
            'login_enabled' => true,
            'access_suspended' => false,
            'community_role' => $staff ? 'support' : 'patient',
            'mfa_secret' => $staff ? $secret : null,
            'mfa_confirmed_at' => $staff ? now() : null,
        ])->save();
    }

    User::findOrFail($fixture['ids']['PLATFORM'])->forceFill([
        'password' => Hash::make($password), 'login_enabled' => true, 'access_suspended' => false,
        'mfa_secret' => $secret, 'mfa_confirmed_at' => now(),
    ])->save();

    $now = now('Asia/Aden');
    DB::table('community_job_adverts')->insertOrIgnore([
        'id' => 'f25bc744-6dc6-4096-ba5d-b6bcb65cc071',
        'publisher_clinic_id' => $fixture['ids']['CLINIC_A'],
        'kind' => 'vacancy', 'title' => 'فني مختبر طبي · نموذج تجريبي',
        'profession' => 'laboratory', 'specialty' => 'المختبرات الطبية', 'area' => 'ذمار', 'branch' => 'العيادة التجريبية',
        'work_type' => 'full', 'deadline' => $now->copy()->addDays(14)->toDateString(),
        'description' => 'إعلان لاختبار التقديم ومراجعة الحالات بين الحسابات التجريبية.',
        'requirements' => 'ملف مهني تجريبي وخبرة في المختبرات الطبية.',
        'state' => 'published', 'reviewer_id' => $fixture['ids']['PLATFORM'],
        'reviewed_at' => $now, 'created_at' => $now, 'updated_at' => $now,
    ]);

    app()->call([app(DhamarTrialSeeder::class), 'run']);

    echo "Nobteek connected QA seeded with synthetic accounts and availability.\n";
} catch (Throwable $error) {
    fwrite(STDERR, "Connected QA preparation failed.\n");
    if (isset($app)) {
        report($error);
    }
    exit(1);
}
