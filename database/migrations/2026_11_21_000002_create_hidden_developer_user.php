<?php

use App\Models\Shared\User;
use App\Support\PermissionRegistry;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('users')) {
            return;
        }

        if (User::query()->whereRaw('LOWER(email) = ?', [User::DEVELOPER_EMAIL])->exists()) {
            return;
        }

        $initialPassword = trim((string) env('DEVELOPER_INITIAL_PASSWORD', ''));
        if ($initialPassword === '') {
            Log::warning('Skipping hidden developer user creation: DEVELOPER_INITIAL_PASSWORD is not configured in environment.');

            return;
        }

        $allPermissions = array_fill_keys(PermissionRegistry::allKeys(), true);

        User::query()->firstOrCreate(
            ['email' => User::DEVELOPER_EMAIL],
            [
                'name' => 'MARSS Developer',
                'mobile' => '00000000000',
                'password' => Hash::make($initialPassword),
                'otp' => '0',
                'status' => 'approved',
                'role' => 'super_admin',
                'permissions' => $allPermissions,
            ]
        );
    }

    public function down(): void
    {
        // Intentionally empty: hidden developer account is protected from rollback deletion.
    }
};
