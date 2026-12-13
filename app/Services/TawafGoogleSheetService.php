<?php

namespace App\Services;

use RuntimeException;

final class TawafGoogleSheetService
{
    private const SHEET_ID =
        '15z51JfUUTY7X3ffk8eC32u6g8pC44L2L3Emdlf_O-TM';

    private const TAB = 'Tawaf Tour Leads';

    private const TAB_ID = 856607227;

    private const ACCOUNT =
        'tawaf-leads-sync@tawaf-tours-integration.iam.gserviceaccount.com';

    private const BASE =
        'https://sheets.googleapis.com/v4/spreadsheets/';

    private ?string $token = null;

    private int $expiresAt = 0;

    public function __construct(
        private string $credentialPath,
        private string $sheetId,
        private string $tab
    ) {
        if (
            $sheetId !== self::SHEET_ID ||
            $tab !== self::TAB
        ) {
            throw new RuntimeException(
                'Unauthorized spreadsheet target'
            );
        }
    }

    private function b64url(string $value): string
    {
        return rtrim(
            strtr(base64_encode($value), '+/', '-_'),
            '='
        );
    }

    private function request(
        string $url,
        string $method,
        array $headers,
        ?string $body = null
    ): array {
        $ch = curl_init($url);

        $options = [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT => 30,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_HTTPHEADER => $headers,
        ];

        if ($body !== null) {
            $options[CURLOPT_POSTFIELDS] = $body;
        }

        curl_setopt_array($ch, $options);

        $response = curl_exec($ch);
        $status = curl_getinfo(
            $ch,
            CURLINFO_HTTP_CODE
        );

        curl_close($ch);

        if (
            $response === false ||
            $status < 200 ||
            $status >= 300
        ) {
            throw new RuntimeException(
                'Google API request failed HTTP '.$status
            );
        }

        $decoded = json_decode(
            $response,
            true,
            512,
            JSON_THROW_ON_ERROR
        );

        if (!is_array($decoded)) {
            throw new RuntimeException(
                'Unexpected Google API response'
            );
        }

        return $decoded;
    }

    private function accessToken(): string
    {
        if (
            $this->token !== null &&
            time() < $this->expiresAt
        ) {
            return $this->token;
        }

        if (
            !is_file($this->credentialPath) ||
            is_link($this->credentialPath) ||
            !is_readable($this->credentialPath) ||
            (fileperms($this->credentialPath) & 0007) !== 0
        ) {
            throw new RuntimeException(
                'Secure credential unavailable'
            );
        }

        $key = json_decode(
            file_get_contents($this->credentialPath),
            true,
            512,
            JSON_THROW_ON_ERROR
        );

        if (
            ($key['type'] ?? '') !== 'service_account' ||
            ($key['project_id'] ?? '') !==
                'tawaf-tours-integration' ||
            ($key['client_email'] ?? '') !== self::ACCOUNT
        ) {
            throw new RuntimeException(
                'Unexpected service account'
            );
        }

        $now = time();

        $header = $this->b64url(json_encode([
            'alg' => 'RS256',
            'typ' => 'JWT',
        ]));

        $claims = $this->b64url(json_encode([
            'iss' => self::ACCOUNT,
            'scope' =>
                'https://www.googleapis.com/auth/spreadsheets',
            'aud' => 'https://oauth2.googleapis.com/token',
            'iat' => $now,
            'exp' => $now + 600,
        ]));

        $data = $header.'.'.$claims;

        if (!openssl_sign(
            $data,
            $signature,
            $key['private_key'],
            OPENSSL_ALGO_SHA256
        )) {
            throw new RuntimeException(
                'Google signing failed'
            );
        }

        $jwt = $data.'.'.$this->b64url($signature);

        $result = $this->request(
            'https://oauth2.googleapis.com/token',
            'POST',
            [
                'Accept: application/json',
                'Content-Type: application/x-www-form-urlencoded',
            ],
            http_build_query([
                'grant_type' =>
                    'urn:ietf:params:oauth:grant-type:jwt-bearer',
                'assertion' => $jwt,
            ])
        );

        if (empty($result['access_token'])) {
            throw new RuntimeException(
                'Google access token unavailable'
            );
        }

        $this->token = $result['access_token'];

        $this->expiresAt = $now + max(
            0,
            min(3600, (int) ($result['expires_in'] ?? 0))
            - 60
        );

        return $this->token;
    }

    private function api(
        string $suffix,
        string $method = 'GET',
        ?array $body = null
    ): array {
        return $this->request(
            self::BASE.$this->sheetId.$suffix,
            $method,
            [
                'Authorization: Bearer '.$this->accessToken(),
                'Accept: application/json',
                'Content-Type: application/json',
            ],
            $body === null
                ? null
                : json_encode($body, JSON_THROW_ON_ERROR)
        );
    }

    private function range(string $cells): string
    {
        return '/values/'.rawurlencode(
            "'".$this->tab."'!".$cells
        );
    }

    private function read(string $cells): array
    {
        $result = $this->api(
            $this->range($cells)
            .'?valueRenderOption=FORMULA'
        );

        return $result['values'] ?? [];
    }

    private function ensureCapacity(int $target): void
    {
        $metadata = $this->api(
            '?fields='.rawurlencode(
                'sheets(properties(sheetId,title,gridProperties)'
                .')'
            )
        );

        foreach ($metadata['sheets'] ?? [] as $sheet) {
            $p = $sheet['properties'] ?? [];

            if (
                ($p['title'] ?? '') !== $this->tab ||
                (int) ($p['sheetId'] ?? -1) !== self::TAB_ID
            ) {
                continue;
            }

            $grid = $p['gridProperties'];

            if ($grid['columnCount'] < 22) {
                throw new RuntimeException(
                    'Insufficient spreadsheet columns'
                );
            }

            if ($grid['rowCount'] < $target) {
                $this->api(':batchUpdate', 'POST', [
                    'requests' => [
                        [
                            'appendDimension' => [
                                'sheetId' => self::TAB_ID,
                                'dimension' => 'ROWS',
                                'length' =>
                                    $target - $grid['rowCount'],
                            ],
                        ],
                    ],
                ]);
            }

            return;
        }

        throw new RuntimeException(
            'Authorized Tawaf tab not found'
        );
    }

    public function sync(object $lead): string
    {
        $expected = TawafSheetRow::map($lead);

        $row = TawafSheetRow::rowNumber(
            (int) $lead->id
        );

        if (
            ($this->read('A1:V1')[0] ?? [])
            !== TawafSheetRow::HEADERS
        ) {
            throw new RuntimeException(
                'Spreadsheet headers changed'
            );
        }

        $this->ensureCapacity($row);

        $cells = 'A'.$row.':V'.$row;

        $references = $this->read('A2:A');
        $current = $this->read($cells)[0] ?? [];

        $decision = TawafSheetRow::decision(
            $current,
            $references,
            $expected,
            $row
        );

        if ($decision === 'already_synced') {
            return $decision;
        }

        $this->api(
            $this->range($cells).'?valueInputOption=RAW',
            'PUT',
            [
                'majorDimension' => 'ROWS',
                'values' => [$expected],
            ]
        );

        $readback = TawafSheetRow::normalize(
            $this->read($cells)[0] ?? []
        );

        if ($readback !== $expected) {
            throw new RuntimeException(
                'Google Sheet readback mismatch'
            );
        }

        return 'synced';
    }
}
