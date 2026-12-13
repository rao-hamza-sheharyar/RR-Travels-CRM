<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Process;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class MonthlySalesAuditController extends Controller
{
    public function download(Request $request): BinaryFileResponse
    {
        $user = $request->user();

        abort_unless($user, 401);

        $role = strtolower(
            trim(
                str_replace(
                    ['-', '_'],
                    ' ',
                    (string) ($user->role ?? '')
                )
            )
        );

        abort_unless(
            in_array(
                $role,
                [
                    'super admin',
                    'admin',
                    'finance',
                    'finance team',
                ],
                true
            ),
            403
        );

        $validated = $request->validate([
            'month' => [
                'required',
                'regex:/^\d{4}-(0[1-9]|1[0-2])$/',
            ],
        ]);

        $month = $validated['month'];

        $script = base_path(
            'scripts/crm_monthly_sales_audit.php'
        );

        abort_unless(
            is_file($script),
            503,
            'Sales audit exporter is unavailable.'
        );

        $result = Process::path(base_path())
            ->timeout(120)
            ->run([
                '/usr/bin/php',
                $script,
                $month,
            ]);

        if ($result->failed()) {
            report(
                new \RuntimeException(
                    'Monthly sales audit failed: '
                    .$result->errorOutput()
                    .$result->output()
                )
            );

            abort(
                500,
                'Sales audit Excel could not be generated.'
            );
        }

        $name =
            'RR_TRAVELS_SALES_AUDIT_'
            .$month
            .'.xlsx';

        $path = storage_path(
            'app/audits/'.$name
        );

        abort_unless(
            is_file($path),
            500,
            'Generated sales audit Excel was not found.'
        );

        return response()->download(
            $path,
            $name,
            [
                'Content-Type' =>
                    'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                'Cache-Control' =>
                    'private, no-store, no-cache, must-revalidate',
            ]
        );
    }
}
