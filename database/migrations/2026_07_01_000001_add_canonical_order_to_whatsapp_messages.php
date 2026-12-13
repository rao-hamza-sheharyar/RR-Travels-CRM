<?php

use App\Services\WhatsappMessageOrdering;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('whatsapp_messages', function (Blueprint $table): void {
            if (! Schema::hasColumn('whatsapp_messages', 'canonical_order_at')) {
                $table->timestamp('canonical_order_at')->nullable()->index()->after('sent_at');
            }
            if (! Schema::hasColumn('whatsapp_messages', 'canonical_order_sequence')) {
                $table->unsignedBigInteger('canonical_order_sequence')->nullable()->index()->after('canonical_order_at');
            }
        });

        $this->addCanonicalIndex();

        if (Schema::hasColumn('whatsapp_messages', 'canonical_order_at')) {
            DB::table('whatsapp_messages')
                ->whereNull('canonical_order_at')
                ->orderBy('id')
                ->chunkById(500, function ($messages): void {
                    foreach ($messages as $message) {
                        DB::table('whatsapp_messages')
                            ->where('id', $message->id)
                            ->update([
                                'canonical_order_at' => WhatsappMessageOrdering::calculatedAt($message)?->toDateTimeString(),
                                'canonical_order_sequence' => $message->id,
                            ]);
                    }
                });
        }
    }

    public function down(): void
    {
        $this->dropCanonicalIndex();

        Schema::table('whatsapp_messages', function (Blueprint $table): void {
            if (Schema::hasColumn('whatsapp_messages', 'canonical_order_sequence')) {
                $table->dropColumn('canonical_order_sequence');
            }
            if (Schema::hasColumn('whatsapp_messages', 'canonical_order_at')) {
                $table->dropColumn('canonical_order_at');
            }
        });
    }

    private function addCanonicalIndex(): void
    {
        try {
            if (! Schema::hasColumn('whatsapp_messages', 'conversation_id')
                || ! Schema::hasColumn('whatsapp_messages', 'canonical_order_at')
                || ! Schema::hasColumn('whatsapp_messages', 'canonical_order_sequence')) {
                return;
            }

            Schema::table('whatsapp_messages', function (Blueprint $table): void {
                $table->index(['conversation_id', 'canonical_order_at', 'canonical_order_sequence', 'id'], 'wa_messages_conv_canonical_idx');
            });
        } catch (Throwable) {
            // Older installs may already have an equivalent index.
        }
    }

    private function dropCanonicalIndex(): void
    {
        try {
            Schema::table('whatsapp_messages', function (Blueprint $table): void {
                $table->dropIndex('wa_messages_conv_canonical_idx');
            });
        } catch (Throwable) {
            //
        }
    }
};