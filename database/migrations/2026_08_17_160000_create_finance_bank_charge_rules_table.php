<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('finance_bank_charge_rules', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('provider_head_id');
            $table->unsignedBigInteger('charge_head_id');
            $table->string('direction', 16)->default('incoming');
            $table->string('calculation_method', 24)->default('percentage');
            $table->decimal('percentage_rate', 9, 4)->default(0);
            $table->decimal('fixed_fee', 14, 2)->default(0);
            $table->decimal('minimum_fee', 14, 2)->nullable();
            $table->decimal('maximum_fee', 14, 2)->nullable();
            $table->string('currency', 3)->default('GBP');
            $table->string('payment_method', 80)->nullable();
            $table->date('effective_from')->nullable();
            $table->date('effective_to')->nullable();
            $table->unsignedInteger('priority')->default(100);
            $table->boolean('is_active')->default(false);
            $table->text('notes')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->unsignedBigInteger('updated_by')->nullable();
            $table->timestamps();

            $table->index(
                ['provider_head_id', 'is_active', 'currency'],
                'finance_bank_charge_rules_provider_active_currency_idx'
            );
            $table->index(
                ['effective_from', 'effective_to'],
                'finance_bank_charge_rules_effective_dates_idx'
            );
        });

        Schema::create('finance_bank_charge_rule_audits', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('rule_id')->nullable();
            $table->string('action', 40);
            $table->json('before_data')->nullable();
            $table->json('after_data')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->string('ip_address', 45)->nullable();
            $table->text('user_agent')->nullable();
            $table->timestamp('created_at')->useCurrent();

            $table->index('rule_id');
            $table->index(['action', 'created_at']);
        });

        $chargeHeadId = DB::table('finance_transaction_heads')
            ->where('name', 'Bank Charges')
            ->value('id');

        if (! $chargeHeadId) {
            throw new RuntimeException('Bank Charges transaction head was not found.');
        }

        $now = now();
        $templates = [[
            'provider' => 'Stripe',
            'direction' => 'incoming',
            'calculation_method' => 'actual',
            'percentage_rate' => 0,
            'fixed_fee' => 0,
            'is_active' => true,
            'notes' => 'Uses the actual Stripe fee already stored against the paid payment-link request.',
        ]];

        foreach ($templates as $template) {
            $providerHeadId = DB::table('finance_transaction_heads')
                ->where('name', $template['provider'])
                ->value('id');

            if (! $providerHeadId) {
                throw new RuntimeException(
                    $template['provider'].' transaction head was not found.'
                );
            }

            DB::table('finance_bank_charge_rules')->insert([
                'provider_head_id' => $providerHeadId,
                'charge_head_id' => $chargeHeadId,
                'direction' => $template['direction'],
                'calculation_method' => $template['calculation_method'],
                'percentage_rate' => $template['percentage_rate'],
                'fixed_fee' => $template['fixed_fee'],
                'minimum_fee' => null,
                'maximum_fee' => null,
                'currency' => 'GBP',
                'payment_method' => null,
                'effective_from' => null,
                'effective_to' => null,
                'priority' => 100,
                'is_active' => $template['is_active'],
                'notes' => $template['notes'],
                'created_by' => null,
                'updated_by' => null,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('finance_bank_charge_rule_audits');
        Schema::dropIfExists('finance_bank_charge_rules');
    }
};
