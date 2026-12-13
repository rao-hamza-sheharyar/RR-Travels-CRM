<?php

namespace App\Services;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class CurrentTelnyxLeadScope
{
    public static function apply(
        Builder $query,
        string $leadAlias = 'crm_leads'
    ): Builder {
        return $query->whereExists(
            function (Builder $liveLead) use ($leadAlias): void {
                $liveLead
                    ->selectRaw('1')
                    ->from(
                        'whatsapp_conversations as current_telnyx_conversations'
                    )
                    ->join(
                        'whatsapp_messages as current_telnyx_messages',
                        'current_telnyx_messages.conversation_id',
                        '=',
                        'current_telnyx_conversations.id'
                    )
                    ->where(function (Builder $link) use ($leadAlias): void {
                        $link
                            ->whereColumn(
                                'current_telnyx_conversations.lead_id',
                                $leadAlias.'.id'
                            )
                            ->orWhereColumn(
                                'current_telnyx_conversations.id',
                                $leadAlias.'.whatsapp_conversation_id'
                            );
                    })
                    ->where(
                        'current_telnyx_messages.message_type',
                        'whatsapp'
                    )
                    ->whereRaw(
                        "JSON_UNQUOTE(
                            JSON_EXTRACT(
                                current_telnyx_messages.payload,
                                '$.provider'
                            )
                        ) = ?",
                        ['telnyx']
                    );
            }
        );
    }

    public static function ids(): Collection
    {
        $query = DB::table('crm_leads')
            ->select('crm_leads.id');

        self::apply($query);

        return $query
            ->distinct()
            ->pluck('crm_leads.id')
            ->map(fn ($id): int => (int) $id)
            ->values();
    }
}
