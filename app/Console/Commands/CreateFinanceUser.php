<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Hash;

class CreateFinanceUser extends Command
{
    protected $signature = 'finance:create-user {--name=} {--email=} {--password=}';

    protected $description = 'Create or update an active Finance Team user';

    public function handle(): int
    {
        $name = trim((string) ($this->option('name') ?: $this->ask('Name')));
        $email = strtolower(trim((string) ($this->option('email') ?: $this->ask('Email'))));
        $password = (string) ($this->option('password') ?: $this->secret('Password'));

        if ($name === '' || $email === '' || strlen($password) < 8) {
            $this->error('Name, email and an 8+ character password are required.');

            return self::FAILURE;
        }

        $user = User::updateOrCreate(
            ['email' => $email],
            [
                'name' => $name,
                'password' => Hash::make($password),
                'role' => 'Finance Team',
                'subscription' => 'active',
                'status' => 'Active',
                'must_change_password' => true,
            ]
        );

        $this->info('Finance Team user ready: '.$user->email);

        return self::SUCCESS;
    }
}
