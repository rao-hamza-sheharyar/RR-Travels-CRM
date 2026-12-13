<?php

namespace App\Console\Commands;

use App\Support\CrmNightLockState;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Throwable;

final class CrmNightLockCommand extends Command
{
    protected $signature =
        'crm:night-lock {action : init|status|on|off}';

    protected $description =
        'Control automatic 10 PM Pakistan-time CRM access lock';

    public function handle(CrmNightLockState $state): int
    {
        $action = strtolower((string) $this->argument('action'));

        if (!in_array(
            $action,
            ['init', 'status', 'on', 'off'],
            true
        )) {
            $this->error('Use init, status, on or off.');
            return self::FAILURE;
        }

        try {
            $now = CarbonImmutable::now(CrmNightLockState::TZ);

            if ($action === 'init') {
                $state->initialize($now);
            } elseif ($action === 'on') {
                $state->open($now);
            } elseif ($action === 'off') {
                $state->close($now);
            }

            $locked = $state->isLockedAt($now);

            $this->line('TIMEZONE=Asia/Karachi');
            $this->line('DAILY_LOCK_TIME=22:00');
            $this->line(
                'STATE_INITIALIZED='
                .($state->isInitialized() ? 'YES' : 'NO')
            );
            $this->line(
                'CRM_STATUS='.($locked ? 'LOCKED' : 'OPEN')
            );
            $this->line('AUTO_REOPEN=NO');

            return self::SUCCESS;
        } catch (Throwable $exception) {
            $this->error($exception->getMessage());
            return self::FAILURE;
        }
    }
}
