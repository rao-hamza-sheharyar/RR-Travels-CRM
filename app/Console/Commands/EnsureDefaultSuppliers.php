<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class EnsureDefaultSuppliers extends Command
{
    protected $signature = 'suppliers:ensure-defaults';
    protected $description = 'Ensure required default flight suppliers are available without creating duplicates.';

    public function handle(): int
    {
        $defaults = ['Akbar Travels', 'Brightsun Travels'];

        if (! Schema::hasTable('suppliers')) {
            $this->info('No suppliers table found. Defaults are provided by the booking supplier dropdown: '.implode(', ', $defaults).'.');
            return self::SUCCESS;
        }

        $nameColumn = Schema::hasColumn('suppliers', 'name') ? 'name' : (Schema::hasColumn('suppliers', 'supplier_name') ? 'supplier_name' : null);
        if (! $nameColumn) {
            $this->warn('suppliers table exists but no name/supplier_name column was found.');
            return self::SUCCESS;
        }

        foreach ($defaults as $name) {
            $exists = DB::table('suppliers')->whereRaw("LOWER({$nameColumn}) = ?", [strtolower($name)])->exists();
            if (! $exists) {
                DB::table('suppliers')->insert([
                    $nameColumn => $name,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
                $this->info("created: {$name}");
            } else {
                $this->line("exists: {$name}");
            }
        }

        return self::SUCCESS;
    }
}
