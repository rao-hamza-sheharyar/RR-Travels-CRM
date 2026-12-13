<?php

namespace App\Console\Commands;

use App\Services\PersonalDataCipher;
use Illuminate\Console\Command;

class EncryptExistingPersonalData extends Command
{
    protected $signature = 'gdpr:encrypt-existing {--force : Run without an interactive confirmation}';

    protected $description = 'Encrypt existing passenger names and passport values using the application AES-256 key.';

    public function handle(PersonalDataCipher $cipher): int
    {
        if (! $this->option('force') && ! $this->confirm('Encrypt existing passenger personal data now?')) {
            $this->warn('No records were changed.');

            return self::SUCCESS;
        }

        $results = [
            'booking_passengers' => $cipher->encryptTable('booking_passengers', [
                'first_name',
                'middle_name',
                'surname',
                'passport_no',
            ]),
            'bookings' => $cipher->encryptTable('bookings', [
                'passenger_first_name',
                'passenger_middle_name',
                'passenger_surname',
                'passenger_rows',
            ]),
            'crm_customers' => $cipher->encryptTable('crm_customers', ['passport_no']),
            'payments' => $cipher->encryptTable('payments', ['passport_no', 'passenger_rows']),
        ];

        $this->table(['Table', 'Rows changed'], collect($results)->map(fn (int $count, string $table): array => [$table, $count])->values()->all());
        $this->info('Existing personal data encryption completed.');

        return self::SUCCESS;
    }
}
