<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Schema;

class MoveCustomerDocumentsToPrivateStorage extends Command
{
    protected $signature = 'documents:move-customer-documents-private {--dry-run : Show what would move without changing files}';

    protected $description = 'Move existing public customer document files into private local storage.';

    public function handle(): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $moved = 0;
        $missing = 0;
        $alreadyPrivate = 0;

        foreach (['customer_documents' => 'id', 'customer_document_versions' => 'id'] as $table => $key) {
            if (! Schema::hasTable($table)) {
                continue;
            }

            DB::table($table)->orderBy($key)->each(function ($row) use ($table, $dryRun, &$moved, &$missing, &$alreadyPrivate): void {
                $path = (string) ($row->file_path ?? '');
                if ($path === '') {
                    $missing++;
                    return;
                }

                if (Storage::disk('local')->exists($path)) {
                    $alreadyPrivate++;
                    return;
                }

                if (! Storage::disk('public')->exists($path)) {
                    $missing++;
                    $this->warn("Missing {$table} #{$row->id}: {$path}");
                    return;
                }

                $this->line(($dryRun ? 'Would move' : 'Moving')." {$table} #{$row->id}: {$path}");
                if (! $dryRun) {
                    Storage::disk('local')->put($path, Storage::disk('public')->get($path));
                    Storage::disk('public')->delete($path);
                }
                $moved++;
            });
        }

        $this->info("moved: {$moved}");
        $this->info("already_private: {$alreadyPrivate}");
        $this->info("missing: {$missing}");

        return self::SUCCESS;
    }
}
