<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

class WhatsappCustomerMatcher
{
    public function match(string $phone): ?object
    {
        $needle = $this->digits($phone);

        if ($needle === '') {
            return null;
        }

        $suffix = substr($needle, -8);

        return DB::table('crm_customers')
            ->whereNotNull('phone')
            ->where('phone', 'like', '%'.$suffix.'%')
            ->limit(25)
            ->get()
            ->first(function ($customer) use ($needle): bool {
                $candidate = $this->digits((string) $customer->phone);

                return $candidate !== '' && (
                    $candidate === $needle
                    || str_ends_with($candidate, $needle)
                    || str_ends_with($needle, $candidate)
                );
            });
    }

    public function normalize(string $phone): string
    {
        $digits = $this->digits($phone);

        return $digits === '' ? trim($phone) : '+'.$digits;
    }

    private function digits(string $phone): string
    {
        $phone = preg_replace('/^\s*[pPlL]\s*[:+]?\s*/', '', trim($phone)) ?? $phone;

        return preg_replace('/\D+/', '', $phone) ?? '';
    }
}
