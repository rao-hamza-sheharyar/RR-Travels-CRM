<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;

class SyncRrAgents extends Command
{
    protected $signature = 'crm:sync-rr-agents {--force : Skip confirmation}';

    protected $description = 'Safely deactivate Harry/Zara and provision Shaun, Zoya and Arfa Malik as Agents.';

    public function handle(): int
    {
        if (! $this->option('force') && ! $this->confirm('Deactivate Harry/Zara and provision Shaun, Zoya and Arfa Malik?', false)) {
            $this->warn('No changes made.');

            return self::SUCCESS;
        }

        $agents = [
            ['name' => 'Shaun', 'email' => 'shaun@rrtravels.co.uk'],
            ['name' => 'Zoya', 'email' => 'zoya@rrtravels.co.uk'],
            ['name' => 'Arfa Malik', 'email' => 'arfa.malik@rrtravels.co.uk'],
        ];
        $passwords = [];

        foreach ($agents as $agent) {
            $password = (string) $this->secret("Temporary password for {$agent['name']}");
            $validator = Validator::make(['password' => $password], [
                'password' => ['required', 'string', 'min:12'],
            ]);
            if ($validator->fails()) {
                $this->error("A password of at least 12 characters is required for {$agent['name']}. No changes made.");

                return self::FAILURE;
            }
            $passwords[$agent['email']] = $password;
        }

        foreach (['harry@rrtravels.co.uk', 'zara@rrtravels.co.uk'] as $email) {
            $user = User::query()->where('email', $email)->first();
            if (! $user) {
                $this->line("Not found: {$email}");
                continue;
            }

            $updates = ['role' => 'Agent'];
            if (Schema::hasColumn('users', 'status')) $updates['status'] = 'Inactive';
            if (Schema::hasColumn('users', 'subscription')) $updates['subscription'] = 'inactive';
            if (Schema::hasColumn('users', 'is_approved')) $updates['is_approved'] = false;
            $user->forceFill($updates)->save();
            $this->info("Deactivated without deleting history: {$email}");
        }

        foreach ($agents as $agent) {
            $user = User::query()->firstOrNew(['email' => $agent['email']]);
            $updates = [
                'name' => $agent['name'],
                'password' => Hash::make($passwords[$agent['email']]),
                'role' => 'Agent',
                'must_change_password' => true,
            ];
            if (Schema::hasColumn('users', 'status')) $updates['status'] = 'Active';
            if (Schema::hasColumn('users', 'subscription')) $updates['subscription'] = 'active';
            if (Schema::hasColumn('users', 'is_approved')) $updates['is_approved'] = true;
            if (Schema::hasColumn('users', 'approved_at')) $updates['approved_at'] = now();
            $user->forceFill($updates)->save();
            $this->info("Active Agent ready: {$agent['name']} <{$agent['email']}>");
        }

        $this->warn('Temporary passwords were hashed and were not printed or logged. Each agent must change password at first login.');

        return self::SUCCESS;
    }
}
