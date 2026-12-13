<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

class ReplaceHarryWithShaunAgent extends Command
{
    protected $signature = 'crm:replace-harry-with-shaun {--force : Run without confirmation}';

    protected $description = 'Deactivate Harry and create/update Shaun as an active RR Travels Agent.';

    public function handle(): int
    {
        if (! $this->option('force') && ! $this->confirm('Deactivate Harry and create/update Shaun as Agent?')) {
            $this->warn('No changes made.');

            return self::SUCCESS;
        }

        $harry = User::query()->where('email', 'harry@rrtravels.co.uk')->first();
        if ($harry) {
            $updates = ['role' => 'Agent'];
            if (Schema::hasColumn('users', 'status')) {
                $updates['status'] = 'Inactive';
            }
            if (Schema::hasColumn('users', 'subscription')) {
                $updates['subscription'] = 'inactive';
            }
            if (Schema::hasColumn('users', 'is_approved')) {
                $updates['is_approved'] = false;
            }

            $harry->forceFill($updates)->save();
            $this->info('Harry deactivated: harry@rrtravels.co.uk');
        } else {
            $this->line('Harry user was not found; nothing to deactivate.');
        }

        $password = 'RR-'.Str::upper(Str::random(4)).'-'.Str::upper(Str::random(4)).'-'.Str::upper(Str::random(4));
        $shaun = User::query()->firstOrNew(['email' => 'shaun@rrtravels.co.uk']);
        $shaun->forceFill([
            'name' => 'Shaun',
            'password' => Hash::make($password),
            'role' => 'Agent',
        ]);

        if (Schema::hasColumn('users', 'status')) {
            $shaun->status = 'Active';
        }
        if (Schema::hasColumn('users', 'subscription')) {
            $shaun->subscription = 'active';
        }
        if (Schema::hasColumn('users', 'is_approved')) {
            $shaun->is_approved = true;
        }
        if (Schema::hasColumn('users', 'approved_at')) {
            $shaun->approved_at = now();
        }

        $shaun->save();

        $this->warn('Copy Shaun temporary password now. It is not stored in plain text.');
        $this->line('Email: shaun@rrtravels.co.uk');
        $this->line('Temporary password: '.$password);
        $this->info('Shaun is active with Agent role.');

        return self::SUCCESS;
    }
}
