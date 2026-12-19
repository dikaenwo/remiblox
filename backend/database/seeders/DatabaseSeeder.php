<?php

namespace Database\Seeders;

use App\Models\User;
use App\Support\DefaultStoreData;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;

class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        // 1. Admin Account for /admin (Laravel Sanctum)
        User::query()->updateOrCreate(
            ['email' => 'admin@remiblox.id'],
            [
                'name' => 'Owner REMIBLOX',
                'password' => Hash::make('RemiAdmin123!'),
                'role' => 'admin',
                'email_verified_at' => now(),
            ]
        );

        // 2. Real Store Settings, 16 Login Packages, and 3 Active Promo Codes
        // Zero dummy orders & zero dummy reviews — 100% real data only.
        DefaultStoreData::resetStoreDefaults();
    }
}
