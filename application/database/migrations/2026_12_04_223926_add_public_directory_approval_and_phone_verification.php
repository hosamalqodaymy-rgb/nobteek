<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('clinics', function (Blueprint $table): void {
            $table->timestampTz('directory_approved_at')->nullable();
        });
        Schema::table('booking_guests', function (Blueprint $table): void {
            $table->jsonb('phone_verification')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('booking_guests', function (Blueprint $table): void {
            $table->dropColumn('phone_verification');
        });
        Schema::table('clinics', function (Blueprint $table): void {
            $table->dropColumn('directory_approved_at');
        });
    }
};
