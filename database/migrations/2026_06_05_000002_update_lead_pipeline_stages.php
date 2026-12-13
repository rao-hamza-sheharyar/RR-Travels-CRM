<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $mapping = [
            'New' => 'New Lead',
            'Contacted' => 'Quoted',
            'Proposal' => 'Negotiation',
            'Won' => 'Completed',
            'Lost' => 'Completed',
        ];

        foreach ($mapping as $old => $new) {
            DB::table('crm_leads')->where('stage', $old)->update(['stage' => $new]);
        }
    }

    public function down(): void
    {
        $mapping = [
            'New Lead' => 'New',
            'Quoted' => 'Contacted',
            'Negotiation' => 'Proposal',
            'Payment Pending' => 'Proposal',
            'Ticket Issued' => 'Won',
            'Completed' => 'Won',
        ];

        foreach ($mapping as $old => $new) {
            DB::table('crm_leads')->where('stage', $old)->update(['stage' => $new]);
        }
    }
};
