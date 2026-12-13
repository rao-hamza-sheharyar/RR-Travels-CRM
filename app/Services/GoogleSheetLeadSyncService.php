<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;
use InvalidArgumentException;
use RuntimeException;

class GoogleSheetLeadSyncService
{
    public function __construct(private LeadInquiryService $inquiries, private LeadSourceDateResolver $dates) {}

    public function sync(?string $url = null, ?string $source = null): array
    {
        $url = trim((string) ($url ?: config('services.google_sheet_leads.csv_url')));
        $source = (string) ($source ?: config('services.google_sheet_leads.source', 'meta_lead_form'));

        if (! in_array($source, ['google_sheet', 'meta_lead_form'], true)) {
            throw new InvalidArgumentException('Unsupported lead source.');
        }

        $rows = $url !== '' ? $this->fetchCsvRows($url) : $this->fetchPrivateRows();
        $created = $updated = $skipped = 0;

        $currentInquiryAssignedDate = null;
        foreach ($rows as $index => $row) {
            $rowDate = $this->dates->parse((string) ($row['inquiry_assigned_date'] ?? ''));
            $hasClientData = filled($row['client_name'] ?? null) || filled($row['client_information'] ?? null) || filled($row['remarks'] ?? null);
            if ($rowDate && ! $hasClientData) {
                $currentInquiryAssignedDate = $rowDate;
                $skipped++;
                continue;
            }
            if ($rowDate) {
                $currentInquiryAssignedDate = $rowDate;
            }

            $mapped = $this->mapRow($row, $source, $index + 2, $currentInquiryAssignedDate);
            if (blank($mapped['phone']) && blank($mapped['email'])) {
                $skipped++;
                continue;
            }

            $result = $this->inquiries->import($mapped, $source);
            $result['created'] ? $created++ : $updated++;
        }

        return ['fetched' => count($rows), 'created' => $created, 'updated' => $updated, 'skipped' => $skipped];
    }

    private function fetchCsvRows(string $url): array
    {
        $this->validateUrl($url);
        $response = Http::timeout(30)->retry(2, 750)->accept('text/csv')->get($url);
        if (! $response->successful()) throw new RuntimeException('Google Sheet returned HTTP '.$response->status().'.');
        return $this->parseCsv($response->body());
    }

    private function fetchPrivateRows(): array
    {
        $sheetId = trim((string) config('services.google_sheet_leads.sheet_id'));
        $range = trim((string) config('services.google_sheet_leads.range', 'Sheet1!A:Z'));
        $credentialsPath = trim((string) config('services.google_sheet_leads.service_account_json'));
        if ($sheetId === '' || $credentialsPath === '' || ! is_file($credentialsPath)) {
            throw new InvalidArgumentException('Configure a Sheet ID and readable Google service-account JSON file.');
        }

        $credentials = json_decode(file_get_contents($credentialsPath), true, 512, JSON_THROW_ON_ERROR);
        $token = $this->serviceAccountToken($credentials);
        $response = Http::timeout(30)->retry(2, 750)->withToken($token)
            ->get('https://sheets.googleapis.com/v4/spreadsheets/'.rawurlencode($sheetId).'/values/'.rawurlencode($range));
        if (! $response->successful()) throw new RuntimeException('Google Sheets API returned HTTP '.$response->status().'.');

        $values = $response->json('values', []);
        if (count($values) < 2) return [];
        $headers = array_map(fn ($value) => $this->header((string) $value), array_shift($values));
        return array_map(fn ($row) => array_combine($headers, array_slice(array_pad($row, count($headers), null), 0, count($headers))), $values);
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

    private function validateUrl(string $url): void
    {
        $parts = parse_url($url);
        $host = strtolower((string) ($parts['host'] ?? ''));
        if (($parts['scheme'] ?? null) !== 'https' || ! in_array($host, ['docs.google.com', 'drive.google.com'], true)) {
            throw new InvalidArgumentException('Use an HTTPS Google Sheets CSV export URL from docs.google.com.');
        }
    }

    private function parseCsv(string $csv): array
    {
        $stream = fopen('php://temp', 'r+');
        fwrite($stream, preg_replace('/^\xEF\xBB\xBF/', '', $csv));
        rewind($stream);
        $headers = array_map(fn ($value) => $this->header((string) $value), fgetcsv($stream) ?: []);
        $rows = [];

        while (($values = fgetcsv($stream)) !== false) {
            if (count(array_filter($values, fn ($value) => trim((string) $value) !== '')) === 0) continue;
            $values = array_pad($values, count($headers), null);
            $rows[] = array_combine($headers, array_slice($values, 0, count($headers)));
        }
        fclose($stream);

        return $rows;
    }

    private function mapRow(array $row, string $source, int $rowNumber, $inquiryDate = null): array
    {
        $pick = fn (array $keys) => collect($keys)->map(fn ($key) => $row[$key] ?? null)->first(fn ($value) => filled($value));
        $clientInformation = trim((string) $pick(['client_information', 'client_info', 'information']));
        $interest = $pick(['interest', 'country_package_interest', 'country', 'package', 'destination', 'travel_destination', 'what_are_you_interested_in']) ?: $this->extractDestination($clientInformation);
        if (! $interest) {
            foreach ($row as $key => $value) {
                if (preg_match('/country|package|interest|destination/', $key) && filled($value)) { $interest = $value; break; }
            }
        }

        $name = $pick(['client_name', 'name', 'full_name', 'customer_name', 'first_name']);
        $phone = $pick(['phone', 'phone_number', 'mobile', 'mobile_number', 'whatsapp_number']) ?: $this->extractPhone($clientInformation);
        $email = $pick(['email', 'email_address']);
        $created = ($this->dates->fromRow($row) ?: $inquiryDate)?->toDateTimeString();
        $external = $pick(['sheet_row_id', 'lead_id', 'meta_lead_id', 'id']);
        $message = $pick(['remarks', 'message', 'comments', 'comment', 'notes', 'question', 'customer_message']) ?: $clientInformation;
        $status = (string) $pick(['status', 'inquiry_status', 'stage']);

        return [
            'sheet_row_id' => $external ?: hash('sha256', implode('|', [$source, preg_replace('/\D+/', '', (string) $phone), $created, $name, hash('sha256', (string) $message)])),
            'name' => $name,
            'phone' => $phone,
            'email' => $email,
            'interest' => $interest,
            'destination' => $interest,
            'message' => $message,
            'notes' => $pick(['remarks', 'notes']),
            'stage' => $status ?: null,
            'inquiry_status' => $status ? $this->normalizeStatus($status) : null,
            'created_at' => $created,
            'lead_received_at' => $created,
            'first_inquiry_at' => $created,
            'source_payload' => $row,
        ];
    }

    private function extractPhone(string $value): ?string
    {
        if (preg_match('/p\s*:\s*([+\d][\d\s().-]{7,})/i', $value, $matches)) {
            return trim($matches[1]);
        }

        return preg_match('/[+\d][\d\s().-]{7,}/', $value, $matches) ? trim($matches[0]) : null;
    }

    private function extractDestination(string $value): ?string
    {
        $beforePhone = trim((preg_split('/,\s*p\s*:/i', $value)[0] ?? ''), " \t\n\r\0\x0B,");

        return $beforePhone !== '' && ! preg_match('/^\+?\d+$/', $beforePhone) ? $beforePhone : null;
    }

    private function normalizeStatus(string $status): string
    {
        return match (strtolower(trim($status))) {
            'not qualified', 'not_qualified', 'invalid' => 'invalid',
            'converted' => 'converted',
            'lost' => 'lost',
            default => 'new',
        };
    }

    private function header(string $header): string
    {
        return trim(preg_replace('/_+/', '_', strtolower(preg_replace('/[^a-zA-Z0-9]+/', '_', trim($header)))), '_');
    }
}
