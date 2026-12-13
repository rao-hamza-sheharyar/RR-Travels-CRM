<?php

namespace App\Console\Commands;

use App\Services\CrmGuardianService;
use Illuminate\Console\Command;

class CrmGuardian extends Command
{
    protected $signature =
        'crm:guardian
        {--details : Show evidence rows}
        {--json : Output raw JSON}';

    protected $description =
        'Run the RR Travels CRM read-only integrity guardian';

    public function handle(
        CrmGuardianService $guardian
    ): int {
        $report =
            $guardian->run();

        if ($this->option('json')) {
            $this->line(
                json_encode(
                    $report,
                    JSON_PRETTY_PRINT
                    | JSON_UNESCAPED_SLASHES
                )
            );

            return self::SUCCESS;
        }

        $this->newLine();

        $this->info(
            'CRM GUARDIAN V1 - READ ONLY'
        );

        $this->line(
            'No database record or stored file will be modified.'
        );

        $this->newLine();

        $this->table(
            [
                'Check',
                'Status',
                'Findings',
                'Result',
            ],
            collect(
                $report['checks']
            )
                ->map(
                    fn ($check) => [
                        $check['key'],
                        $check['status'],
                        $check['findings'],
                        $check['message'],
                    ]
                )
                ->all()
        );

        if (
            $this->option('details')
        ) {
            foreach (
                $report['checks']
                as $check
            ) {
                if (
                    empty(
                        $check['samples']
                    )
                ) {
                    continue;
                }

                $this->newLine();

                $this->warn(
                    strtoupper(
                        $check['key']
                    )
                );

                foreach (
                    array_slice(
                        $check['samples'],
                        0,
                        25
                    )
                    as $sample
                ) {
                    $this->line(
                        json_encode(
                            $sample,
                            JSON_UNESCAPED_SLASHES
                        )
                    );
                }
            }
        }

        $this->newLine();

        $summary =
            $report['summary'];

        $this->line(
            'Health: '
            .$report['health']
        );

        $this->line(
            'Critical: '
            .$summary['critical']
            .' | Warnings: '
            .$summary['warnings']
            .' | Passed: '
            .$summary['passed']
            .' | Skipped: '
            .$summary['skipped']
        );

        $this->newLine();

        $this->info(
            'READ ONLY AUDIT COMPLETE'
        );

        return self::SUCCESS;
    }
}
