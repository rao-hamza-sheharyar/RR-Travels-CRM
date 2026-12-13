<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class NormalizeInvoicePassengerRows
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        if (! $request->isMethod('GET') || ! $request->is('api/crm/payments') || ! $response->isSuccessful()) {
            return $response;
        }

        $contentType = strtolower((string) $response->headers->get('Content-Type'));
        $content = $response->getContent();

        if (! str_contains($contentType, 'application/json') || ! is_string($content) || $content === '') {
            return $response;
        }

        $payload = json_decode($content, true);
        if (! is_array($payload)) {
            return $response;
        }

        $rows =& $payload;
        if (! array_is_list($payload) && isset($payload['data']) && is_array($payload['data'])) {
            $rows =& $payload['data'];
        }

        foreach ($rows as $index => $row) {
            if (! is_array($row)) {
                continue;
            }

            $rows[$index]['passenger_rows'] = $this->invoicePassengerRows(
                $row['passenger_rows'] ?? null,
                (string) ($row['customer_name'] ?? 'Passenger'),
                (float) ($row['amount'] ?? 0),
            );
        }

        $response->setContent(json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        $response->headers->remove('Content-Length');
        $response->headers->remove('Content-Encoding');

        return $response;
    }

    private function invoicePassengerRows(mixed $value, string $fallbackName, float $fallbackAmount): string
    {
        $fallbackName = $this->cleanName($fallbackName) ?: 'Passenger';
        $rows = $this->decodedRows($value);

        if ($rows !== null) {
            $lines = [];
            $rowCount = count($rows);

            foreach ($rows as $row) {
                if (is_object($row)) {
                    $row = (array) $row;
                }

                if (! is_array($row)) {
                    continue;
                }

                $name = $this->passengerName($row) ?: $fallbackName;
                $amount = $this->passengerAmount($row);
                if ($amount <= 0 && $rowCount === 1) {
                    $amount = $fallbackAmount;
                }

                $lines[] = $name.'|'.number_format(max(0, $amount), 2, '.', '');
            }

            if ($lines !== []) {
                return implode("\n", $lines);
            }
        }

        if (is_string($value)) {
            $legacyLines = collect(preg_split('/\R+/', trim($value)) ?: [])
                ->map(function (string $line): ?string {
                    $line = trim($line);
                    if ($line === '' || ! str_contains($line, '|') || str_starts_with($line, '[') || str_starts_with($line, '{')) {
                        return null;
                    }

                    [$name, $amount] = array_pad(explode('|', $line, 2), 2, '0');
                    $name = $this->cleanName($name);
                    if ($name === '') {
                        return null;
                    }

                    return $name.'|'.number_format(max(0, (float) $amount), 2, '.', '');
                })
                ->filter()
                ->values()
                ->all();

            if ($legacyLines !== []) {
                return implode("\n", $legacyLines);
            }
        }

        return $fallbackName.'|'.number_format(max(0, $fallbackAmount), 2, '.', '');
    }

    private function decodedRows(mixed $value): ?array
    {
        if (is_array($value)) {
            return $this->unwrapRows($value);
        }

        if (is_object($value)) {
            return $this->unwrapRows((array) $value);
        }

        if (! is_string($value)) {
            return null;
        }

        $text = trim($value);
        if ($text === '' || (! str_starts_with($text, '[') && ! str_starts_with($text, '{'))) {
            return null;
        }

        $decoded = json_decode($text, true);
        if (! is_array($decoded)) {
            return null;
        }

        return $this->unwrapRows($decoded);
    }

    private function unwrapRows(array $rows): array
    {
        foreach (['passengers', 'passenger_rows', 'data'] as $key) {
            if (isset($rows[$key]) && is_array($rows[$key])) {
                return array_values($rows[$key]);
            }
        }

        return array_is_list($rows) ? $rows : [$rows];
    }

    private function passengerName(array $row): string
    {
        foreach (['full_name', 'passenger_name', 'name'] as $key) {
            $name = $this->cleanName($row[$key] ?? null);
            if ($name !== '') {
                return $name;
            }
        }

        $title = $this->cleanName($row['title'] ?? $row['passenger_title'] ?? null);
        if (strcasecmp($title, 'Title') === 0) {
            $title = '';
        }

        return $this->cleanName(implode(' ', array_filter([
            $title,
            $row['first_name'] ?? $row['passenger_first_name'] ?? null,
            $row['middle_name'] ?? $row['passenger_middle_name'] ?? null,
            $row['surname'] ?? $row['passenger_surname'] ?? null,
        ])));
    }

    private function passengerAmount(array $row): float
    {
        foreach (['total', 'total_amount', 'passenger_total'] as $key) {
            $amount = (float) ($row[$key] ?? 0);
            if ($amount > 0) {
                return $amount;
            }
        }

        return (float) collect(['flight_amount', 'hotel_amount', 'cab_amount', 'fee_amount'])
            ->sum(fn (string $key): float => (float) ($row[$key] ?? 0));
    }

    private function cleanName(mixed $value): string
    {
        $name = trim(preg_replace('/\s+/', ' ', (string) ($value ?? '')) ?? '');

        if ($name === '' || str_starts_with($name, '[') || str_starts_with($name, '{')) {
            return '';
        }

        return mb_substr($name, 0, 240);
    }
}
