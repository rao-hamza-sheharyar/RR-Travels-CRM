<?php

namespace App\Providers;

use App\Http\Controllers\GdprController;
use App\Http\Middleware\EncryptPersonalDataAtRest;
use App\Http\Middleware\PersonalDataAuditMiddleware;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

class GdprServiceProvider extends ServiceProvider
{
    public function boot(Router $router): void
    {
        $router->pushMiddlewareToGroup('web', EncryptPersonalDataAtRest::class);
        $router->pushMiddlewareToGroup('web', PersonalDataAuditMiddleware::class);

        Route::middleware([
            'web',
            'auth',
            'password.changed',
            'throttle:crm-api',
            'portfolio.demo',
        ])->prefix('api/gdpr')->group(function (): void {
            Route::get('consents', [GdprController::class, 'consents'])
                ->middleware('role:Super Admin,Admin,Manager');
            Route::post('consents', [GdprController::class, 'recordConsent'])
                ->middleware('role:Super Admin,Admin,Manager,Agent');
            Route::get('customers/{customerId}/erasure-preview', [GdprController::class, 'erasurePreview'])
                ->middleware('role:Super Admin');
            Route::delete('customers/{customerId}', [GdprController::class, 'eraseCustomer'])
                ->middleware(['role:Super Admin', 'audit.admin']);
        });
    }
}
