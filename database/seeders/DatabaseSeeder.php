<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;

class DatabaseSeeder extends Seeder
{
    use WithoutModelEvents;

    /**
     * Seed the application's database.
     */
    public function run(): void
    {
        if (env('CRM_ADMIN_EMAIL') && env('CRM_ADMIN_PASSWORD')) {
            User::updateOrCreate(
                ['email' => env('CRM_ADMIN_EMAIL')],
                [
                    'name' => env('CRM_ADMIN_NAME', 'CRM Admin'),
                    'password' => Hash::make(env('CRM_ADMIN_PASSWORD')),
                    'role' => 'Admin',
                    'subscription' => 'active',
                ],
            );
        }

        // CRM records intentionally start empty so you can add your own agency data.
    }
}
