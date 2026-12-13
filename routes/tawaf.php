<?php

use App\Http\Controllers\TawafEnquiryWebhookController;
use Illuminate\Support\Facades\Route;

Route::post(
    'webhooks/tawaf/enquiries',
    [TawafEnquiryWebhookController::class, 'store']
)->middleware('throttle:60,1')
  ->name('tawaf.enquiries.webhook');
