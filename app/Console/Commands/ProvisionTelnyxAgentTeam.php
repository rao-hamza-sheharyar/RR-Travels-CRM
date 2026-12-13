<?php

namespace App\Console\Commands;

use App\Services\TelnyxCallControlClient;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

class ProvisionTelnyxAgentTeam extends Command
{
    protected $signature = 'telnyx:provision-agent-team
        {--roles=Agent : Comma-separated CRM roles to provision}
        {--replace : Rotate credentials that already exist}';

    protected $description = 'Provision Telnyx WebRTC credentials for active CRM calling agents';

    public function handle(TelnyxCallControlClient $client): int
    {
        $connectionId = trim((string) config('telnyx.contact_center.webrtc_connection_id'));
        if ($connectionId === '') {
            $this->error('TELNYX_WEBRTC_CONNECTION_ID is not configured.');
            return self::FAILURE;
        }
        if (blank(config('telnyx.api_key'))) {
            $this->error('TELNYX_API_KEY is not configured.');
            return self::FAILURE;
        }

        $roles = array_values(array_filter(array_map('trim', explode(',', (string) $this->option('roles')))));
        if ($roles === []) {
            $this->error('At least one role is required.');
            return self::FAILURE;
        }

        $users = DB::table('users')
            ->where('status', 'Active')
            ->whereIn('role', $roles)
            ->orderBy('id')
            ->get(['id', 'name', 'email', 'role']);

        if ($users->isEmpty()) {
            $this->warn('No active users matched the requested roles.');
            return self::SUCCESS;
        }

        $created = 0;
        $skipped = 0;
        $failed = 0;

        foreach ($users as $user) {
            $existing = DB::table('telnyx_agent_endpoints')->where('user_id', $user->id)->first();
            if (! $this->option('replace')
                && $existing
                && $existing->active
                && $existing->endpoint_type === 'webrtc'
                && filled($existing->telephony_credential_id)
                && filled($existing->sip_uri)) {
                $this->line('SKIP  #'.$user->id.' '.$user->name.' already has an active WebRTC endpoint.');
                $skipped++;
                continue;
            }

            try {
                $credential = $client->createTelephonyCredential($connectionId, [
                    'name' => 'RR CRM '.$user->name.' #'.$user->id,
                    'tag' => 'rr-travels-crm',
                    'expires_at' => now()->addYear()->toIso8601String(),
                ]);
                $credentialId = trim((string) ($credential['id'] ?? ''));
                $sipUsername = trim((string) ($credential['sip_username'] ?? ''));
                if ($credentialId === '' || $sipUsername === '') {
                    throw new RuntimeException('Telnyx did not return credential identifiers.');
                }

                $now = now();
                DB::table('telnyx_agent_endpoints')->updateOrInsert(
                    ['user_id' => $user->id],
                    [
                        'endpoint_type' => 'webrtc',
                        'sip_uri' => 'sip:'.$sipUsername.'@sip.telnyx.com',
                        'telephony_credential_id' => $credentialId,
                        'sip_username' => $sipUsername,
                        'display_name' => $user->name,
                        'priority' => $existing?->priority ?? 100,
                        'active' => true,
                        'status' => 'offline',
                        'current_session_uuid' => null,
                        'metadata' => json_encode(['credential_expires_at' => $credential['expires_at'] ?? null]),
                        'created_at' => $existing?->created_at ?? $now,
                        'updated_at' => $now,
                    ],
                );

                if ($existing?->telephony_credential_id
                    && $existing->telephony_credential_id !== $credentialId) {
                    try {
                        $client->deleteTelephonyCredential((string) $existing->telephony_credential_id);
                    } catch (Throwable) {
                        $this->warn('Created replacement for '.$user->name.' but could not revoke the old credential automatically.');
                    }
                }

                $this->info('READY #'.$user->id.' '.$user->name.' ('.$user->role.')');
                $created++;
            } catch (Throwable $exception) {
                $this->error('FAIL  #'.$user->id.' '.$user->name.': '.$exception->getMessage());
                $failed++;
            }
        }

        $this->newLine();
        $this->table(
            ['Provisioned', 'Skipped', 'Failed'],
            [[$created, $skipped, $failed]],
        );

        return $failed > 0 ? self::FAILURE : self::SUCCESS;
    }
}
