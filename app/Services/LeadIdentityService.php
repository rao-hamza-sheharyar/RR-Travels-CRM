<?php

namespace App\Services;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

class LeadIdentityService
{
    public function identityExpression(string $table = 'crm_leads'): string
    {
        $prefix = $table !== '' ? $table.'.' : '';
        $fallback = DB::connection()->getDriverName() === 'sqlite'
            ? "('lead:' || {$prefix}id)"
            : "CONCAT('lead:', {$prefix}id)";

        $phone = "LOWER(COALESCE({$prefix}phone, ''))";
        foreach (["'p:'", "'+'", "' '", "'-'", "'('", "')'", "'.'", "':'"] as $needle) {
            $phone = "REPLACE({$phone}, {$needle}, '')";
        }

        $legacy = "COALESCE(NULLIF({$prefix}normalized_phone, ''), NULLIF({$phone}, ''), NULLIF(LOWER({$prefix}email), ''), {$fallback})";
        $meta = DB::connection()->getDriverName() === 'sqlite'
            ? "('meta:' || {$prefix}source_record_id)"
            : "CONCAT('meta:', {$prefix}source_record_id)";
        return "CASE WHEN {$prefix}source_record_id LIKE 'meta_ads:%' THEN {$meta} WHEN {$prefix}source = 'meta_ads' AND NULLIF({$prefix}source_record_id, '') IS NOT NULL THEN {$meta} ELSE {$legacy} END";
    }

    public function countUnique(Builder $query): int
    {
        $wrapped = DB::query()->fromSub(
            (clone $query)
                ->selectRaw($this->identityExpression().' as lead_identity')
                ->groupBy('lead_identity'),
            'canonical_leads'
        );

        return (int) $wrapped->count();
    }

    public function duplicatePhoneGroups(?string $date = null, int $limit = 10)
    {
        $query = DB::table('crm_leads')
            ->whereNotNull('normalized_phone')
            ->where('normalized_phone', '!=', '');

        if ($date) {
            $query->whereDate(DB::raw("CASE WHEN source IN ('google_sheet','meta_lead_form') THEN COALESCE(first_inquiry_at, created_at) ELSE COALESCE(first_inquiry_at, created_at) END"), $date);
        }

        $sourceList = DB::connection()->getDriverName() === 'sqlite'
            ? 'GROUP_CONCAT(DISTINCT source) as sources'
            : "GROUP_CONCAT(DISTINCT source ORDER BY source SEPARATOR ', ') as sources";

        return $query
            ->select('normalized_phone', DB::raw('count(*) as raw_rows'), DB::raw($sourceList))
            ->groupBy('normalized_phone')
            ->having('raw_rows', '>', 1)
            ->orderByDesc('raw_rows')
            ->limit($limit)
            ->get();
    }
}

