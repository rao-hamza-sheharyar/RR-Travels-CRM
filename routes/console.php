<?php

use App\Console\Commands\CleanupDemoCrmData;
use App\Console\Commands\CreateSubscriptionAccessCode;
use App\Console\Commands\CrmNightLockCommand;
use App\Console\Commands\CreateDemoCrmJourney;
use App\Console\Commands\DashboardOwnerAudit;
use App\Console\Commands\DashboardSourceCountAudit;
use App\Console\Commands\ExpireStripePaymentLinks;
use App\Console\Commands\EnsureDefaultSuppliers;
use App\Console\Commands\CreateFinanceUser;
use App\Console\Commands\FinanceDashboardStats;
use App\Console\Commands\GenerateMissingBookingDocuments;
use App\Console\Commands\StripePaymentLinkAudit;
use App\Console\Commands\StripePaymentLinkReconcile;
use App\Console\Commands\SeedPortfolioDemoInstance;
use App\Console\Commands\ReplaceHarryWithShaunAgent;
use App\Console\Commands\ImportGoogleSheetCsv;
use App\Console\Commands\ImportInquiryLeads;
use App\Console\Commands\ImportMetaAdsSheets;
use App\Console\Commands\MetaAdsDailyReport;
use App\Console\Commands\LeadControlStats;
use App\Console\Commands\LeadDedupeByPhone;
use App\Console\Commands\LeadAssignmentAudit;
use App\Console\Commands\LeadCanonicalAudit;
use App\Console\Commands\LeadSourceDedupe;
use App\Console\Commands\LeadWhatsappLinkAudit;
use App\Console\Commands\AssignWhatsappFromAgentSignature;
use App\Console\Commands\WhatsappAgentSignatureAudit;
use App\Console\Commands\QaCleanupDemoFlow;
use App\Console\Commands\QaCrmHealthCheck;
use App\Console\Commands\QaRunDemoFlow;
use App\Console\Commands\QaSeedDemoFlow;
use App\Console\Commands\BackfillWhatsappLeads;
use App\Console\Commands\BookingAudit;
use App\Console\Commands\CheckInquiryFollowUps;
use App\Console\Commands\RefreshInquiryFollowUps;
use App\Console\Commands\RebuildWhatsappConversationIndex;
use App\Console\Commands\RepairGoogleSheetLeadDates;
use App\Console\Commands\RepairWhatsappReadStates;
use App\Console\Commands\SyncGoogleSheetInquiries;
use App\Console\Commands\SyncWhatsappContactNames;
use App\Console\Commands\SyncWhatsappLeadAssignments;
use App\Console\Commands\SyncWhatsappInquiryLeads;
use App\Console\Commands\WhatsappDashboardStats;
use App\Console\Commands\WhatsappGlobalOrderAudit;
use App\Console\Commands\WhatsappHistoryStats;
use App\Console\Commands\WhatsappInquiryAudit;
use App\Console\Commands\WhatsappConversationRenderAudit;
use App\Console\Commands\WhatsappMessageOrderAudit;
use App\Console\Commands\WhatsappPerformanceAudit;
use App\Models\WhatsappWebhookEvent;
use App\Services\SmbMessageEchoProcessor;
use App\Services\WhatsappConversationIndexRebuilder;
use App\Services\WhatsappHistoryProcessor;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::addCommands([
    CleanupDemoCrmData::class,
    CreateSubscriptionAccessCode::class,
    CrmNightLockCommand::class,
    CreateDemoCrmJourney::class,
    DashboardOwnerAudit::class,
    DashboardSourceCountAudit::class,
    ExpireStripePaymentLinks::class,
    EnsureDefaultSuppliers::class,
    CreateFinanceUser::class,
    FinanceDashboardStats::class,
    GenerateMissingBookingDocuments::class,
    StripePaymentLinkAudit::class,
    StripePaymentLinkReconcile::class,
    SeedPortfolioDemoInstance::class,
    ReplaceHarryWithShaunAgent::class,
    ImportGoogleSheetCsv::class,
    ImportInquiryLeads::class,
    ImportMetaAdsSheets::class,
    MetaAdsDailyReport::class,
    LeadControlStats::class,
    LeadDedupeByPhone::class,
    LeadAssignmentAudit::class,
    LeadCanonicalAudit::class,
    LeadSourceDedupe::class,
    LeadWhatsappLinkAudit::class,
    AssignWhatsappFromAgentSignature::class,
    WhatsappAgentSignatureAudit::class,
    QaCleanupDemoFlow::class,
    QaCrmHealthCheck::class,
    QaRunDemoFlow::class,
    QaSeedDemoFlow::class,
    BackfillWhatsappLeads::class,
    BookingAudit::class,
    CheckInquiryFollowUps::class,
    RefreshInquiryFollowUps::class,
    RebuildWhatsappConversationIndex::class,
    RepairGoogleSheetLeadDates::class,
    RepairWhatsappReadStates::class,
    SyncGoogleSheetInquiries::class,
    SyncWhatsappContactNames::class,
    SyncWhatsappLeadAssignments::class,
    SyncWhatsappInquiryLeads::class,
    WhatsappDashboardStats::class,
    WhatsappGlobalOrderAudit::class,
    WhatsappHistoryStats::class,
    WhatsappInquiryAudit::class,
    WhatsappConversationRenderAudit::class,
    WhatsappMessageOrderAudit::class,
    WhatsappPerformanceAudit::class,
]);

Schedule::command('inquiries:refresh-followups')
    ->everyFiveMinutes()
    ->withoutOverlapping();

Schedule::command('inquiries:import-meta-ads-sheets')
    ->everyFiveMinutes()
    ->withoutOverlapping()
    ->appendOutputTo(storage_path('logs/meta-ads-import.log'))
    ->when(fn (): bool => ! is_file(storage_path('app/meta-ads-import.paused')) && filled(config('meta_ads_sheets.sheet_id')) && config('meta_ads_sheets.tabs') !== []);

Schedule::command('inquiries:import-meta-ads-sheets --tab="LAGOS BNPL NOV 2026"')
    ->everyFiveMinutes()
    ->withoutOverlapping(60)
    ->runInBackground()
    ->appendOutputTo(storage_path('logs/meta-ads-lagos-bnpl.log'))
    ->when(fn (): bool =>
        ! is_file(storage_path('app/meta-ads-lagos.paused'))
        && (string) (config('meta_ads_sheets.tabs')['LAGOS BNPL NOV 2026'] ?? '') === '300308430'
    );

Schedule::command('meta-ads:daily-report')
    ->dailyAt('08:30')
    ->timezone('Europe/London')
    ->withoutOverlapping()
    ->appendOutputTo(storage_path('logs/meta-ads-daily-report.log'));
Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Artisan::command('whatsapp:reprocess-smb-echoes {--limit=500}', function (SmbMessageEchoProcessor $processor): int {
    $limit = max(1, min((int) $this->option('limit'), 5000));
    $events = WhatsappWebhookEvent::query()
        ->where('event_type', 'webhook_post')
        ->where('payload', 'like', '%smb_message_echoes%')
        ->oldest('id')
        ->limit($limit)
        ->get();
    $stored = 0;
    $errors = 0;

    foreach ($events as $event) {
        $result = $processor->processPayload($event->payload ?? [], $event);
        $stored += count($result['messages']);
        $errors += count($result['errors']);
    }

    $this->info("Processed {$events->count()} raw event(s); stored {$stored} missing outbound app message(s); {$errors} parse error(s).");

    return $errors > 0 ? self::FAILURE : self::SUCCESS;
})->purpose('Safely backfill WhatsApp Business App replies from raw smb_message_echoes events');

Artisan::command('whatsapp:reprocess-history {--limit=500} {--history-only} {--from-id=} {--to-id=} {--dry-run}', function (WhatsappHistoryProcessor $processor, WhatsappConversationIndexRebuilder $rebuilder): int {
    $limit = max(1, (int) $this->option('limit'));
    $fromId = filled($this->option('from-id')) ? max(1, (int) $this->option('from-id')) : null;
    $toId = filled($this->option('to-id')) ? max(1, (int) $this->option('to-id')) : null;
    $historyOnly = (bool) $this->option('history-only');
    $dryRun = (bool) $this->option('dry-run');
    $processed = 0;
    $stored = 0;
    $errors = 0;
    $skipped = 0;
    $duplicates = 0;
    $skipBreakdown = [];
    $importBreakdown = [];
    $historyEvents = 0;
    $historyThreads = 0;
    $historyMessages = 0;
    $minScannedId = null;
    $maxScannedId = null;
    $affectedConversationIds = [];

    $query = WhatsappWebhookEvent::query()
        ->where('event_type', 'webhook_post');

    if ($fromId) {
        $query->where('id', '>=', $fromId);
    }

    if ($toId) {
        $query->where('id', '<=', $toId);
    }

    if ($historyOnly) {
        $query->where('payload', 'like', '%history%');
    }

    $query
        ->chunkById(500, function ($events) use ($limit, $processor, $dryRun, &$processed, &$stored, &$errors, &$skipped, &$duplicates, &$skipBreakdown, &$importBreakdown, &$historyEvents, &$historyThreads, &$historyMessages, &$minScannedId, &$maxScannedId, &$affectedConversationIds): bool {
            foreach ($events as $event) {
                if ($processed >= $limit) {
                    return false;
                }

                $processed++;
                $minScannedId = $minScannedId === null ? $event->id : min($minScannedId, $event->id);
                $maxScannedId = $maxScannedId === null ? $event->id : max($maxScannedId, $event->id);
                $payload = is_array($event->payload) ? $event->payload : [];

                foreach (($payload['entry'] ?? []) as $entry) {
                    foreach (($entry['changes'] ?? []) as $change) {
                        $value = (array) ($change['value'] ?? []);

                        foreach (($value['history'] ?? []) as $history) {
                            $historyEvents++;
                            $threads = is_array($history['threads'] ?? null) ? $history['threads'] : [];
                            $historyThreads += count(array_filter($threads, 'is_array'));
                            $result = $processor->process((array) $history, $value, $dryRun);
                            $historyMessages += (int) ($result['messages_found'] ?? 0);
                            $stored += count($result['messages']);
                            foreach ($result['messages'] as $message) {
                                if ($message->conversation_id) {
                                    $affectedConversationIds[] = $message->conversation_id;
                                }
                            }
                            $errors += count($result['errors']);
                            $skipped += count($result['skipped'] ?? []);
                            $duplicates += (int) ($result['duplicates'] ?? 0);

                            foreach ($result['skip_breakdown'] ?? [] as $reason => $count) {
                                $skipBreakdown[$reason] = ($skipBreakdown[$reason] ?? 0) + (int) $count;
                            }

                            foreach ($result['import_breakdown'] ?? [] as $kind => $count) {
                                $importBreakdown[$kind] = ($importBreakdown[$kind] ?? 0) + (int) $count;
                            }
                        }
                    }
                }
            }

            return true;
        });

    $rebuildStats = $dryRun || $affectedConversationIds === []
        ? [
            'conversations_scanned' => 0,
            'summaries_created' => 0,
            'summaries_updated' => 0,
            'conversations_without_messages' => 0,
            'latest_message_fields_updated' => 0,
        ]
        : $rebuilder->rebuild(null, $affectedConversationIds);

    $range = $minScannedId === null ? 'none' : "{$minScannedId}-{$maxScannedId}";
    $this->info("ID range scanned: {$range}");
    $this->info("Raw webhook rows processed: {$processed}");
    $this->info("History events found: {$historyEvents}");
    $this->info("History threads found: {$historyThreads}");
    $this->info("History messages discovered: {$historyMessages}");
    $this->info(($dryRun ? 'Would import missing messages' : 'Imported missing messages').": ".($dryRun ? array_sum($importBreakdown) : $stored));
    $this->info("Duplicate messages skipped: {$duplicates}");
    $this->info("Skipped messages: {$skipped}");
    $this->info('skipped_errors: '.(int) ($skipBreakdown['errors'] ?? 0));
    $this->info('skipped_no_customer_number: '.(int) ($skipBreakdown['no_customer_number'] ?? 0));
    $this->info('skipped_no_body_or_media: '.(int) ($skipBreakdown['no_body_or_media'] ?? 0));
    $this->info('skipped_unsupported_type: '.(int) ($skipBreakdown['unsupported_type'] ?? 0));
    $this->info("skipped_duplicate: {$duplicates}");
    $this->info('imported_text: '.(int) ($importBreakdown['text'] ?? 0));
    $this->info('imported_media_placeholder: '.(int) ($importBreakdown['media_placeholder'] ?? 0));
    $this->info('imported_edit: '.(int) ($importBreakdown['edit'] ?? 0));
    $this->info('conversation_index_rebuilt: '.$rebuildStats['conversations_scanned']);
    $this->info('latest_message_fields_updated: '.$rebuildStats['latest_message_fields_updated']);
    $this->info("Parse errors: {$errors}");

    return $errors > 0 ? self::FAILURE : self::SUCCESS;
})->purpose('Safely import missing WhatsApp messages from stored history webhook payloads');



// PAYMENT_LINK_7_DAY_VALIDITY_V1
Schedule::command('payment-links:expire-short-links')
    ->everyFiveMinutes()
    ->withoutOverlapping();


// TAWAF_ISOLATED_SHEET_SCHEDULE_V1
\Illuminate\Support\Facades\Schedule::command(
    'tawaf:sync-enquiries --limit=5'
)
    ->everyMinute()
    ->withoutOverlapping(30)
    ->runInBackground()
    ->appendOutputTo(
        '/root/tawaf-google-auth/tawaf-sheet-sync.log'
    )
    ->when(fn (): bool =>
        (bool) config('tawaf.enabled')
        && (bool) config('tawaf.sheet_sync_enabled')
    );
