<?php

namespace App\Services;

use App\Models\Clinic;
use Illuminate\Database\Eloquent\Builder;

class PublicClinics
{
    public static function enabled(): bool
    {
        return config('nobteek.public_directory_enabled') && ! config('nobteek.demo_seed_enabled')
            && blank(config('nobteek.connected_preview_origin')) && blank(config('nobteek.connected_preview_code'));
    }

    public static function requiresApproval(): bool
    {
        return app()->isProduction() || (bool) config('nobteek.public_directory_enabled');
    }

    /** @return Builder<Clinic> */
    public static function approved(): Builder
    {
        return Clinic::where('operational_state', 'active')->whereNull('demo_code')->whereNotNull('directory_approved_at');
    }
}
