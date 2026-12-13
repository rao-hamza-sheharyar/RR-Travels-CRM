<?php

namespace App\Console\Commands;

use App\Models\SubscriptionAccessCode;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

class CreateSubscriptionAccessCode extends Command
{
    protected $signature = 'access-codes:create {--label=Agent unlock} {--uses=1} {--expires=30}';

    protected $description = 'Create a one-time visible CRM subscription unlock access code.';

    public function handle(): int
    {
        $maxUses = max(1, (int) $this->option('uses'));
        $expiresInDays = max(1, (int) $this->option('expires'));
        $code = 'RR-'.Str::upper(Str::random(4)).'-'.Str::upper(Str::random(4)).'-'.Str::upper(Str::random(4));

        SubscriptionAccessCode::query()->create([
            'label' => (string) $this->option('label'),
            'code_hash' => SubscriptionAccessCode::hashCode($code),
            'max_uses' => $maxUses,
            'used_count' => 0,
            'expires_at' => now()->addDays($expiresInDays),
            'is_active' => true,
            'created_by' => null,
        ]);

        $this->warn('Copy this code now. It is not stored in plain text and cannot be shown again.');
        $this->line($code);
        $this->info("Uses: {$maxUses}; Expires in {$expiresInDays} day(s).");

        return self::SUCCESS;
    }
}
