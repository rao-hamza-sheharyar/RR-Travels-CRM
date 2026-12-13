<?php

namespace App\Console\Commands;

use App\Services\LeadInquiryService;
use Illuminate\Console\Command;

class ImportInquiryLeads extends Command
{
    protected $signature = 'inquiries:import {file : CSV or JSON file} {--source=google_sheet : google_sheet or meta_lead_form}';
    protected $description = 'Import Google Sheet or Meta lead rows without creating duplicates';

    public function handle(LeadInquiryService $service): int
    {
        $file = (string) $this->argument('file');
        $source = (string) $this->option('source');
        if (! is_file($file) || ! in_array($source, ['google_sheet', 'meta_lead_form'], true)) {
            $this->error('Provide an existing CSV/JSON file and a supported source.');
            return self::FAILURE;
        }
        $rows = str_ends_with(strtolower($file), '.json') ? json_decode(file_get_contents($file), true) : $this->csv($file);
        if (! is_array($rows)) return self::FAILURE;
        $created = $updated = 0;
        foreach ($rows as $row) {
            $result = $service->import((array) $row, $source);
            $result['created'] ? $created++ : $updated++;
        }
        $this->info("Imported {$created} new and updated {$updated} existing inquiry lead(s).");
        return self::SUCCESS;
    }

    private function csv(string $file): array
    {
        $handle = fopen($file, 'r');
        $headers = fgetcsv($handle) ?: [];
        $rows = [];
        while (($values = fgetcsv($handle)) !== false) $rows[] = array_combine($headers, array_pad($values, count($headers), null));
        fclose($handle);
        return $rows;
    }
}
