<?php

namespace App\Console\Commands;

use App\Services\LeadInquiryService;
use App\Services\LeadSourceDateResolver;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

class ImportGoogleSheetCsv extends Command
{
    protected $signature = 'inquiries:import-google-csv {file : Google Sheet CSV export file} {--source=google_sheet : google_sheet or meta_lead_form}';
    protected $description = 'Import Google Sheet CSV leads using source dates without overwriting existing inquiry dates';

    public function handle(LeadInquiryService $service, LeadSourceDateResolver $dates): int
    {
        $file = (string) $this->argument('file');
        $source = (string) $this->option('source');

        if (! is_file($file) || ! is_readable($file)) {
            $this->error('Provide a readable Google Sheet CSV file.');
            return self::FAILURE;
        }

        if (! in_array($source, ['google_sheet', 'meta_lead_form'], true)) {
            $this->error('Supported sources are google_sheet and meta_lead_form.');
            return self::FAILURE;
        }

        $stats = [
            'csv_rows_total' => 0,
            'date_header_rows' => 0,
            'invalid_date_rows' => 0,
            'lead_rows_detected' => 0,
            'imported_new' => 0,
            'updated_existing' => 0,
            'skipped_duplicates' => 0,
            'skipped_missing_phone' => 0,
            'skipped_missing_name' => 0,
            'skipped_missing_date' => 0,
            'skipped_invalid_date' => 0,
            'skipped_other' => 0,
        ];
        $sampleSkipped = [];
        $currentInquiryAssignedDate = null;

        foreach ($this->rows($file) as $index => $row) {
            $stats['csv_rows_total']++;
            $rowNumber = $index + 2;
            $rowDateText = trim((string) ($row['inquiry_assigned_date'] ?? ''));
            $rowDate = $dates->parse($rowDateText);
            $hasClientData = filled($row['client_name'] ?? null) || filled($row['client_information'] ?? null) || filled($row['remarks'] ?? null);

            if ($rowDateText !== '' && ! $rowDate) {
                $stats['invalid_date_rows']++;
                $stats['skipped_invalid_date']++;
                $this->sampleSkipped($sampleSkipped, $rowNumber, 'invalid_date', $row);
                continue;
            }

            if ($rowDate && ! $hasClientData) {
                $currentInquiryAssignedDate = $rowDate;
                $stats['date_header_rows']++;
                continue;
            }

            if ($rowDate) {
                $currentInquiryAssignedDate = $rowDate;
            }

            $mapped = $this->mapRow($row, $source, $rowNumber, $currentInquiryAssignedDate);
            if (blank($mapped['name'])) {
                $stats['skipped_missing_name']++;
                $this->sampleSkipped($sampleSkipped, $rowNumber, 'missing_name', $row);
                continue;
            }
            if (blank($mapped['phone']) && blank($mapped['email'])) {
                $stats['skipped_missing_phone']++;
                $this->sampleSkipped($sampleSkipped, $rowNumber, 'missing_phone', $row);
                continue;
            }
            if (blank($mapped['lead_received_at'])) {
                $stats['skipped_missing_date']++;
                $this->sampleSkipped($sampleSkipped, $rowNumber, 'missing_date', $row);
                continue;
            }

            $stats['lead_rows_detected']++;
            $result = $service->import($mapped, $source);
            $result['created'] ? $stats['imported_new']++ : $stats['updated_existing']++;
        }

        foreach ($stats as $label => $value) {
            $this->line($label.': '.$value);
        }
        if ($sampleSkipped !== []) {
            $this->line('sample_skipped_rows:');
            foreach ($sampleSkipped as $sample) {
                $this->line(json_encode($sample, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
            }
        }
        $this->info("Imported {$stats['imported_new']} new, updated {$stats['updated_existing']} existing, skipped ".array_sum(array_intersect_key($stats, array_flip(['skipped_duplicates', 'skipped_missing_phone', 'skipped_missing_name', 'skipped_missing_date', 'skipped_invalid_date', 'skipped_other']))).' Google Sheet lead row(s).');
        return self::SUCCESS;
    }

    private function rows(string $file): array
    {
        $handle = fopen($file, 'r');
        $headers = array_map(fn ($value) => $this->header((string) $value), fgetcsv($handle) ?: []);
        $rows = [];

        while (($values = fgetcsv($handle)) !== false) {
            if (count(array_filter($values, fn ($value) => trim((string) $value) !== '')) === 0) {
                continue;
            }

            $values = array_pad($values, count($headers), null);
            $rows[] = array_combine($headers, array_slice($values, 0, count($headers)));
        }

        fclose($handle);
        return $rows;
    }

    private function mapRow(array $row, string $source, int $rowNumber, $inquiryDate): array
    {
        $pick = fn (array $keys) => collect($keys)->map(fn ($key) => $row[$key] ?? null)->first(fn ($value) => filled($value));
        $clientInformation = trim((string) $pick(['client_information', 'client_info', 'information']));
        $phone = $pick(['phone', 'phone_number', 'mobile', 'mobile_number', 'whatsapp_number']) ?: $this->extractPhone($clientInformation);
        $email = $pick(['email', 'email_address']);
        $external = $pick(['sheet_row_id', 'lead_id', 'meta_lead_id', 'id']);
        $name = $pick(['client_name', 'name', 'full_name', 'customer_name', 'first_name']);
        $remarks = (string) $pick(['remarks', 'message', 'comments', 'comment', 'notes', 'question', 'customer_message']);
        $interest = $pick(['interest', 'country_package_interest', 'country', 'package', 'destination', 'travel_destination', 'what_are_you_interested_in']) ?: $this->extractDestination($clientInformation);
        $status = (string) $pick(['status', 'inquiry_status', 'stage']);
        $receivedAt = $inquiryDate?->toDateTimeString();
        $sourceRecordId = $external ?: hash('sha256', implode('|', [
            $source,
            preg_replace('/\D+/', '', (string) $phone),
            $receivedAt,
            Str::lower(trim((string) $name)),
            hash('sha256', $remarks.'|'.$clientInformation),
        ]));

        return $row + [
            'sheet_row_id' => $sourceRecordId,
            'name' => $name,
            'phone' => $phone,
            'email' => $email,
            'interest' => $interest,
            'destination' => $interest,
            'message' => $remarks ?: $clientInformation,
            'notes' => $remarks ?: null,
            'stage' => $status ?: null,
            'inquiry_status' => $status ? $this->normalizeStatus($status) : null,
            'lead_received_at' => $receivedAt,
            'first_inquiry_at' => $receivedAt,
            'created_at' => $receivedAt,
            'source_payload' => $row,
        ];
    }

    private function extractPhone(string $value): ?string
    {
        if ($value === '') {
            return null;
        }

        if (preg_match('/p\s*:\s*([+\d][\d\s().-]{7,})/i', $value, $matches)) {
            return trim($matches[1]);
        }

        if (preg_match('/[+\d][\d\s().-]{7,}/', $value, $matches)) {
            return trim($matches[0]);
        }

        return null;
    }

    private function extractDestination(string $value): ?string
    {
        if ($value === '') {
            return null;
        }

        $beforePhone = preg_split('/,\s*p\s*:/i', $value)[0] ?? '';
        $beforePhone = trim($beforePhone, " \t\n\r\0\x0B,");

        return $beforePhone !== '' && ! preg_match('/^\+?\d+$/', $beforePhone) ? $beforePhone : null;
    }

    private function normalizeStatus(string $status): string
    {
        return match (Str::lower(trim($status))) {
            'qualified' => 'new',
            'not qualified', 'not_qualified', 'invalid' => 'invalid',
            'converted' => 'converted',
            'lost' => 'lost',
            default => 'new',
        };
    }

    private function sampleSkipped(array &$samples, int $rowNumber, string $reason, array $row): void
    {
        if (count($samples) >= 10) {
            return;
        }

        $samples[] = ['row' => $rowNumber, 'reason' => $reason, 'data' => $row];
    }

    private function header(string $header): string
    {
        return trim(preg_replace('/_+/', '_', strtolower(preg_replace('/[^a-zA-Z0-9]+/', '_', trim($header)))), '_');
    }
}
