<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use RuntimeException;

class MetaAdsSheetImportService
{
    public function __construct(private LeadInquiryService $inquiries, private LeadSourceDateResolver $dates) {}

    public function import(?array $onlyTabs = null): array
    {
        $tabs = $onlyTabs ?: (array) config('meta_ads_sheets.tabs', []);
        if ($tabs === []) {
            throw new InvalidArgumentException('Configure META_ADS_SHEET_TABS with tab names and gids.');
        }

        $stats = $this->emptyStats();
        foreach ($tabs as $tabName => $gid) {
            $tabStats = $this->emptyTabStats();
            try {
                $rows = $this->fetchRows((string) $tabName, (string) $gid);
                $tabStats['rows_total'] = count($rows);
                $stats['rows_total'] += count($rows);
                foreach ($rows as $index => $row) {
                    $this->importRow((string) $tabName, (string) $gid, $index + 2, $row, $stats, $tabStats);
                }
                $stats['tabs_processed']++;
            } catch (\Throwable $exception) {
                $tabStats['errors']++;
                $stats['errors']++;
                $tabStats['error_messages'][] = $exception->getMessage();
            }

            $stats['per_tab_counts'][(string) $tabName] = $tabStats;
        }

        return $stats;
    }

    private function importRow(string $tabName, string $gid, int $rowNumber, array $row, array &$stats, array &$tabStats): void
    {
        if ($tabName === 'GAMBIA Leads' && ! in_array(preg_replace('/\D+/', '', (string) ($row['form_id'] ?? '')), ['1413401636838876', '2402450153917161'], true)) {
            return;
        }
        $createdAt = $this->dates->parse($this->pick($row, ['created_time', 'created at', 'created_at', 'date', 'timestamp']));
        if (! $createdAt) {
            $this->increment($stats, $tabStats, 'skipped_invalid_date');
            $this->sample($stats, $tabName, $rowNumber, 'invalid_date', $row);
            return;
        }
        $createdAt = $createdAt->copy()->setTimezone((string) config('app.timezone', 'Europe/London'));

        $name = $this->pick($row, ['name', 'full_name', 'full name', 'client_name', 'customer_name', 'first_name']);
        if (blank($name)) {
            $this->increment($stats, $tabStats, 'skipped_missing_name');
            $this->sample($stats, $tabName, $rowNumber, 'missing_name', $row);
            return;
        }

        $phone = $this->pick($row, ['phone', 'phone_number', 'phone number', 'mobile', 'mobile_number', 'whatsapp', 'whatsapp_number', 'contact_number', 'contact number']);
        if (blank($phone)) {
            $this->increment($stats, $tabStats, 'skipped_missing_phone');
            $this->sample($stats, $tabName, $rowNumber, 'missing_phone', $row);
            return;
        }

        $stats['leads_detected']++;
        $tabStats['leads_detected']++;

        $id = $this->pick($row, ['id', 'lead_id', 'meta_lead_id']);
        $sourceRecordId = filled($id)
            ? 'meta_ads:'.$tabName.':'.$id
            : 'meta_ads:'.$tabName.':'.hash('sha256', implode('|', [
                preg_replace('/\D+/', '', (string) $phone),
                $createdAt->toDateTimeString(),
                (string) $this->pick($row, ['form_id']),
                (string) $this->pick($row, ['campaign_id']),
            ]));

        $interest = $this->pick($row, ['city', 'country', 'destination', 'interested_destination', 'travel_destination'])
            ?: $this->pick($row, ['campaign_name', 'adset_name', 'ad_name', 'form_name']);
        $message = $this->pick($row, ['message', 'remarks', 'notes', 'customer_message'])
            ?: trim('Meta Ads lead'.($this->pick($row, ['platform']) ? ' from '.$this->pick($row, ['platform']) : ''));

        // LG4: Preserve existing contacts and agent assignments.
        // Treat every new Lagos Meta submission as a separate inquiry.
        $lagosBnpl = $tabName === 'LAGOS BNPL NOV 2026'
            && $gid === '300308430';

        if ($lagosBnpl) {
            $formId = (string) $this->pick($row, ['form_id']);

            if (! str_ends_with($formId, '1434487381554113')) {
                throw new RuntimeException('Unexpected Lagos BNPL form ID.');
            }

            // Do not re-import or update previously imported Lagos leads.
            if (DB::table('crm_leads')
                ->where('source', 'meta_ads')
                ->where('source_record_id', $sourceRecordId)
                ->exists()) {
                $this->increment(
                    $stats,
                    $tabStats,
                    'skipped_duplicates'
                );
                return;
            }
        }

        $result = $this->inquiries->import([
            'preserve_existing_contact_match' => $lagosBnpl,
            'sheet_row_id' => $sourceRecordId,
            'name' => $name,
            'phone' => $phone,
            'email' => $this->pick($row, ['email', 'email_address', 'email address']),
            'interest' => $interest,
            'destination' => $interest,
            'message' => $message,
            'notes' => $this->pick($row, ['remarks', 'notes']) ?: null,
            'created_time' => $createdAt->toDateTimeString(),
            'lead_received_at' => $createdAt->toDateTimeString(),
            'first_inquiry_at' => $createdAt->toDateTimeString(),
            'created_at' => $createdAt->toDateTimeString(),
            'source_payload' => [
                'source' => 'meta_ads',
                'sheet_tab' => $tabName,
                'sheet_gid' => $gid,
                'row_number' => $rowNumber,
                'raw' => $row,
            ],
        ], 'meta_ads');

        $key = $result['created'] ? 'imported_new' : 'updated_existing';
        $stats[$key]++;
        $tabStats[$key]++;
    }

    private function fetchRows(string $tabName, string $gid): array
    {
        $credentialsPath = trim((string) config('meta_ads_sheets.service_account_json'));
        if ($credentialsPath !== '') {
            return $this->fetchPrivateRows($tabName, $credentialsPath);
        }

        return $this->fetchPublicCsvRows($gid);
    }

    private function fetchPublicCsvRows(string $gid): array
    {
        $sheetId = trim((string) config('meta_ads_sheets.sheet_id'));
        if ($sheetId === '') {
            throw new InvalidArgumentException('Configure META_ADS_SHEET_ID.');
        }

        $url = 'https://docs.google.com/spreadsheets/d/'.rawurlencode($sheetId).'/export?format=csv&gid='.rawurlencode($gid);
        $response = Http::timeout(30)->retry(2, 750)->accept('text/csv')->get($url);
        if (! $response->successful()) {
            throw new RuntimeException('Meta Ads sheet CSV export returned HTTP '.$response->status().'.');
        }

        $body = $response->body();
        if ($this->looksLikeHtml($body)) {
            throw new RuntimeException('Meta Ads sheet returned HTML/login page. Share the Harare Leads - RR sheet with the service-account email or enable Anyone with link viewer access.');
        }

        return $this->parseCsv($body);
    }

    private function fetchPrivateRows(string $tabName, string $credentialsPath): array
    {
        $sheetId = trim((string) config('meta_ads_sheets.sheet_id'));
        if ($sheetId === '' || ! is_file($credentialsPath)) {
            throw new InvalidArgumentException('Configure META_ADS_SHEET_ID and a readable META_ADS_GOOGLE_SERVICE_ACCOUNT_JSON path.');
        }

        $credentials = json_decode(file_get_contents($credentialsPath), true, 512, JSON_THROW_ON_ERROR);
        $token = $this->serviceAccountToken($credentials);
        $range = "'".str_replace("'", "''", $tabName)."'!A:ZZ";
        $response = Http::timeout(30)->retry(2, 750)->withToken($token)
            ->get('https://sheets.googleapis.com/v4/spreadsheets/'.rawurlencode($sheetId).'/values/'.rawurlencode($range));

        if (! $response->successful()) {
            throw new RuntimeException('Google Sheets API returned HTTP '.$response->status().' for tab '.$tabName.'. Share the sheet with the service-account email.');
        }

        return $this->rowsFromValues((array) $response->json('values', []));
    }

    private function serviceAccountToken(array $credentials): string
    {
        if (blank($credentials['client_email'] ?? null) || blank($credentials['private_key'] ?? null)) {
            throw new InvalidArgumentException('Invalid Google service-account JSON file.');
        }

        $now = time();
        $encode = fn (array $value) => rtrim(strtr(base64_encode(json_encode($value, JSON_UNESCAPED_SLASHES)), '+/', '-_'), '=');
        $unsigned = $encode(['alg' => 'RS256', 'typ' => 'JWT']).'.'.$encode([
            'iss' => $credentials['client_email'],
            'scope' => 'https://www.googleapis.com/auth/spreadsheets.readonly',
            'aud' => 'https://oauth2.googleapis.com/token',
            'iat' => $now,
            'exp' => $now + 3600,
        ]);

        if (! openssl_sign($unsigned, $signature, $credentials['private_key'], OPENSSL_ALGO_SHA256)) {
            throw new RuntimeException('Could not sign Google service-account request.');
        }

        $assertion = $unsigned.'.'.rtrim(strtr(base64_encode($signature), '+/', '-_'), '=');
        $response = Http::asForm()->timeout(20)->post('https://oauth2.googleapis.com/token', [
            'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
            'assertion' => $assertion,
        ]);

        if (! $response->successful() || blank($response->json('access_token'))) {
            throw new RuntimeException('Google service-account authentication failed.');
        }

        return (string) $response->json('access_token');
    }

    private function parseCsv(string $csv): array
    {
        $stream = fopen('php://temp', 'r+');
        fwrite($stream, preg_replace('/^\xEF\xBB\xBF/', '', $csv));
        rewind($stream);
        $headers = array_map(fn ($value) => $this->header((string) $value), fgetcsv($stream) ?: []);
        if ($headers === []) {
            fclose($stream);
            throw new RuntimeException('Meta Ads CSV has no header row.');
        }

        $rows = [];
        while (($values = fgetcsv($stream)) !== false) {
            if (count(array_filter($values, fn ($value) => trim((string) $value) !== '')) === 0) {
                continue;
            }
            $rows[] = array_combine($headers, array_slice(array_pad($values, count($headers), null), 0, count($headers)));
        }
        fclose($stream);

        return $rows;
    }

    private function rowsFromValues(array $values): array
    {
        if (count($values) < 2) {
            return [];
        }

        $headers = array_map(fn ($value) => $this->header((string) $value), array_shift($values));
        return array_values(array_filter(array_map(
            fn ($row) => array_combine($headers, array_slice(array_pad((array) $row, count($headers), null), 0, count($headers))),
            $values
        ), fn ($row) => count(array_filter($row, fn ($value) => trim((string) $value) !== '')) > 0));
    }

    private function pick(array $row, array $keys): mixed
    {
        foreach ($keys as $key) {
            $normalized = $this->header($key);
            if (filled($row[$normalized] ?? null)) {
                return $row[$normalized];
            }
        }

        return null;
    }

    private function looksLikeHtml(string $body): bool
    {
        $sample = strtolower(ltrim(substr($body, 0, 500)));
        return str_starts_with($sample, '<!doctype html')
            || str_starts_with($sample, '<html')
            || str_contains($sample, 'serviceLogin')
            || str_contains($sample, 'accounts.google.com');
    }

    private function emptyStats(): array
    {
        return [
            'tabs_processed' => 0,
            'rows_total' => 0,
            'leads_detected' => 0,
            'imported_new' => 0,
            'updated_existing' => 0,
            'skipped_missing_phone' => 0,
            'skipped_missing_name' => 0,
            'skipped_invalid_date' => 0,
            'skipped_invalid_csv' => 0,
            'skipped_duplicates' => 0,
            'errors' => 0,
            'per_tab_counts' => [],
            'sample_skipped_rows' => [],
        ];
    }

    private function emptyTabStats(): array
    {
        return [
            'rows_total' => 0,
            'leads_detected' => 0,
            'imported_new' => 0,
            'updated_existing' => 0,
            'skipped_missing_phone' => 0,
            'skipped_missing_name' => 0,
            'skipped_invalid_date' => 0,
            'skipped_invalid_csv' => 0,
            'skipped_duplicates' => 0,
            'errors' => 0,
            'error_messages' => [],
        ];
    }

    private function increment(array &$stats, array &$tabStats, string $key): void
    {
        $stats[$key]++;
        $tabStats[$key]++;
    }

    private function sample(array &$stats, string $tabName, int $rowNumber, string $reason, array $row): void
    {
        if (count($stats['sample_skipped_rows']) >= 10) {
            return;
        }

        $stats['sample_skipped_rows'][] = [
            'tab' => $tabName,
            'row' => $rowNumber,
            'reason' => $reason,
            'data' => $row,
        ];
    }

    private function header(string $header): string
    {
        return trim(preg_replace('/_+/', '_', strtolower(preg_replace('/[^a-zA-Z0-9]+/', '_', trim($header)))), '_');
    }
}
