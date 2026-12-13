<?php

use App\Http\Middleware\EnsureRole;
use App\Http\Middleware\EnsurePermission;
use App\Http\Middleware\AuditAdminAction;
use App\Http\Middleware\EnsurePasswordChanged;
use App\Http\Middleware\InjectBookingAirlineCatalog;
use App\Http\Middleware\InjectBookingFilesPanel;
use App\Http\Middleware\InjectFinanceInvoiceNavigationFix;
use App\Http\Middleware\InjectTelnyxGlobalPhone;
use App\Http\Middleware\InjectWhatsappWebLayout;
use App\Http\Middleware\MaskPortfolioDemoData;
use App\Http\Middleware\NormalizeInvoicePassengerRows;
use App\Http\Middleware\NormalizeLeadWorkspaceProviderStatus;
use App\Http\Middleware\RefreshBookingDocumentsAfterUpdate;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
        then: function (): void {
            Route::middleware('web')->group(base_path('routes/telnyx.php'));
            Route::middleware('api')->prefix('api')->group(base_path('routes/tawaf.php'));
        },
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->alias([
            'role' => EnsureRole::class,
            'permission' => EnsurePermission::class,
            'audit.admin' => AuditAdminAction::class,
            'password.changed' => EnsurePasswordChanged::class,
            'portfolio.demo' => MaskPortfolioDemoData::class,
        ]);

        $middleware->append(NormalizeLeadWorkspaceProviderStatus::class);

        $middleware->web(append: [
            \App\Http\Middleware\FinanceTemporaryMaintenance::class,
            InjectBookingAirlineCatalog::class,
            InjectWhatsappWebLayout::class,
            InjectBookingFilesPanel::class,
            InjectFinanceInvoiceNavigationFix::class,
            NormalizeInvoicePassengerRows::class,
            RefreshBookingDocumentsAfterUpdate::class,
            InjectTelnyxGlobalPhone::class,
        ]);

        $middleware->validateCsrfTokens(except: [
            'webhooks/telnyx/messaging',
            'webhooks/telnyx/voice',
            'webhooks/telnyx/recordings',
            'webhooks/stripe',
            'webhooks/docusign',
            'webhooks/sendgrid/events',
        ]);
    })
    ->withSchedule(function (Schedule $schedule): void {
        $schedule->command('telnyx:purge-call-recordings --limit=500')
            ->dailyAt('02:30')
            ->withoutOverlapping()
            ->appendOutputTo(storage_path('logs/telnyx-recording-retention.log'));
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->render(function (AuthenticationException $exception, Request $request) {
            if ($request->is('api/*') || $request->expectsJson()) {
                return response()->json(['message' => 'Unauthenticated.'], 401);
            }

            return null;
        });

        $exceptions->report(function (Throwable $exception): void {
            try {
                $request = request();

                DB::table('crm_error_logs')->insert([
                    'user_id' => $request->user()?->id,
                    'source' => 'backend',
                    'level' => 'error',
                    'exception_class' => $exception::class,
                    'message' => substr($exception->getMessage() ?: 'Unhandled backend exception', 0, 5000),
                    'method' => $request->method(),
                    'route' => optional($request->route())->uri(),
                    'url' => substr($request->fullUrl(), 0, 500),
                    'status_code' => $exception instanceof HttpExceptionInterface ? $exception->getStatusCode() : 500,
                    'ip_address' => $request->ip(),
                    'browser' => substr((string) $request->userAgent(), 0, 255),
                    'stack_trace' => substr($exception->getTraceAsString(), 0, 20000),
                    'context' => json_encode([
                        'file' => $exception->getFile(),
                        'line' => $exception->getLine(),
                    ]),
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            } catch (Throwable) {
                //
            }
        });
    })->create();
