<?php

use App\Http\Controllers\AccountAccessController;
use App\Http\Controllers\ActivityFeedController;
use App\Http\Controllers\AiTravelAssistantController;
use App\Http\Controllers\AuditLogController;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\BookingReceiptController;
use App\Http\Controllers\CrmContactBookController;
use App\Http\Controllers\CrmController;
use App\Http\Controllers\CustomerDocumentController;
use App\Http\Controllers\DraftController;
use App\Http\Controllers\ErrorLogController;
use App\Http\Controllers\EsignController;
use App\Http\Controllers\FinanceController;
use App\Http\Controllers\FollowUpController;
use App\Http\Controllers\GlobalSearchController;
use App\Http\Controllers\InquiryController;
use App\Http\Controllers\LeadWorkspaceController;
use App\Http\Controllers\NotificationController;
use App\Http\Controllers\OmnichannelController;
use App\Http\Controllers\PaymentLinkRequestController;
use App\Http\Controllers\LegacyBookingArchiveController;
use App\Http\Controllers\PresenceController;
use App\Http\Controllers\RbacController;
use App\Http\Controllers\SimplifiedAgentActivityController;
use App\Http\Controllers\TeamController;
use App\Http\Controllers\TeamPerformanceController;
use App\Http\Controllers\TimelineController;
use App\Http\Controllers\WhatsappController;
use App\Http\Controllers\LegacyBookingController;
use Illuminate\Support\Facades\Route;

// Redirect the old refund booking URL to the existing Finance page.
Route::get('/finance/bookings/refund', static function (\Illuminate\Http\Request $request) {
    $params = $request->query();
    $params['status'] = 'refund';

    return redirect('/finance/bookings?' . http_build_query($params));
});

Route::view('privacy-policy', 'legal.privacy-policy');
Route::view('terms', 'legal.terms');
Route::view('data-deletion', 'legal.data-deletion');
Route::view('case-study', 'portfolio.case-study');

$crmSpa = function () {
    $manifestPath = public_path('build/manifest.json');
    $manifest = file_exists($manifestPath)
        ? json_decode(file_get_contents($manifestPath), true)
        : [];

    $entry = $manifest['resources/js/app.jsx'] ?? null;
    $css = $entry['css'][0] ?? ($manifest['resources/css/app.css']['file'] ?? null);
    $script = $entry['file'] ?? null;

    if ($css && $script) {
        $assets = '<link rel="stylesheet" href="/build/'.$css.'"><script type="module" src="/build/'.$script.'"></script>';
    } elseif (app()->environment('testing')) {
        $assets = '';
    } else {
        $assets = '@vite(["resources/css/app.css", "resources/js/app.jsx"])';
    }

    $authUser = auth()->user();
    $authBootstrap = '<script>window.__CRM_AUTH_USER='.json_encode($authUser).';window.__PORTFOLIO_DEMO_MODE='.(config('portfolio.demo_mode') ? 'true' : 'false').';</script>';

    return response('<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="'.csrf_token().'">
    <title>RR Travels CRM</title>
    '.$authBootstrap.'
    '.$assets.'
</head>
<body>
    <div id="root"></div>
</body>
</html>');
};

$canAccessFinancePanel = static function ($user): bool {
    $role = strtolower(str_replace(['-', ' '], '_', trim((string) ($user?->role ?? ''))));

    return in_array($role, ['super_admin', 'admin', 'finance', 'finance_team'], true);
};

$financeSpa = function () use ($crmSpa, $canAccessFinancePanel) {
    $user = auth()->user();

    if ($user && ! $canAccessFinancePanel($user)) {
        return response('<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>403 Access Restricted - RR Travels CRM</title>
    <style>
        body{margin:0;min-height:100vh;display:grid;place-items:center;background:#0f172a;color:#f8fafc;font-family:Inter,Arial,sans-serif}
        main{width:min(520px,calc(100% - 32px));border:1px solid rgba(148,163,184,.35);border-radius:18px;background:rgba(15,23,42,.88);box-shadow:0 24px 80px rgba(0,0,0,.35);padding:34px}
        h1{margin:0 0 12px;font-size:34px;line-height:1.1}
        p{margin:0;color:#cbd5e1;font-size:16px;line-height:1.6}
    </style>
</head>
<body>
    <main>
        <h1>403 Access Restricted</h1>
        <p>Finance panel is only available to Finance Team, Admin, and Super Admin.</p>
    </main>
</body>
</html>', 403);
    }

    return $crmSpa();
};

// LEGACY_BOOKING_AGENT_WORKSPACE_V1_20261007
$canAccessLegacyBookings = static function ($user): bool {
    if (! $user) {
        return false;
    }

    $role = strtolower(
        str_replace(
            ['-', ' '],
            '_',
            trim(
                (string) (
                    $user->role
                    ?? ''
                )
            )
        )
    );

    $email = strtolower(
        trim(
            (string) (
                $user->email
                ?? ''
            )
        )
    );

    $awaisExcluded =
        (int) (
            $user->id
            ?? 0
        ) === 17
        || $email ===
            'mawaisk308@gmail.com';

    return ! $awaisExcluded
        && in_array(
            $role,
            [
                'super_admin',
                'admin',
                'manager',
                'team_lead',
                'agent',
            ],
            true
        );
};

$legacySpa = function () use (
    $crmSpa,
    $canAccessLegacyBookings
) {
    $user = auth()->user();

    if (! $user) {
        return redirect(
            '/login?scope=agent'
        );
    }

    abort_unless(
        $canAccessLegacyBookings(
            $user
        ),
        403,
        'Legacy booking access denied.'
    );

    return $crmSpa();
};


$canAccessMarketingPanel = static function ($user): bool {
    $email = strtolower(trim((string) ($user?->email ?? '')));

    return $email === 'shehroz@rrtravels.co.uk'
        || (
            (int) ($user?->id ?? 0) === 18
            && $email === 'devilalone930@gmail.com'
            && strtolower(trim((string) ($user?->role ?? '')))
                === 'manager'
        );
};

$marketingSpa = function () use (
    $crmSpa,
    $canAccessMarketingPanel
) {
    $user = auth()->user();

    if (! $user) {
        return redirect(
            '/login?scope=marketing'
        );
    }

    if (! $canAccessMarketingPanel($user)) {
        return response('<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>403 Access Restricted - RR Travels CRM</title>
    <style>
        body{margin:0;min-height:100vh;display:grid;place-items:center;background:#0f172a;color:#f8fafc;font-family:Inter,Arial,sans-serif}
        main{width:min(520px,calc(100% - 32px));border:1px solid rgba(148,163,184,.35);border-radius:18px;background:rgba(15,23,42,.88);box-shadow:0 24px 80px rgba(0,0,0,.35);padding:34px}
        h1{margin:0 0 12px;font-size:34px;line-height:1.1}
        p{margin:0;color:#cbd5e1;font-size:16px;line-height:1.6}
    </style>
</head>
<body>
    <main>
        <h1>403 Access Restricted</h1>
        <p>Marketing & Technology workspace is assigned to the authorised Marketing Team Manager account.</p>
    </main>
</body>
</html>', 403);
    }

    return $crmSpa();
};

// MARKETING_TECHNOLOGY_SPA_V2

Route::get('/', $crmSpa);
Route::get('login', $crmSpa)->name('login');

// LEGACY_BOOKING_AGENT_SPA_ROUTE_V1_20261007
Route::get(
    'legacy-bookings',
    $legacySpa
)->name(
    'legacy-bookings.workspace'
);

Route::redirect('finance/login', '/login?scope=finance');

Route::redirect(
    'marketing/login',
    '/login?scope=marketing'
);

Route::get(
    'marketing/{path?}',
    $marketingSpa
)->where(
    'path',
    '.*'
);

Route::post('finance/auth/change-password', [AuthController::class, 'changePassword'])->middleware(['auth', 'throttle:5,1']);
Route::get('finance/dashboard', $financeSpa);
Route::get('finance/pending-tasks', $financeSpa);
Route::get('finance/bookings', $financeSpa);

// LEGACY_BOOKINGS_ARCHIVE_UI_V1_1
// LEGACY_BOOKING_FINANCE_ROUTE_BLOCK_V1_20261007
Route::redirect(
    'finance/records/legacy-bookings',
    '/finance/dashboard'
);
Route::get('finance/bookings/pending', $financeSpa);
Route::get('finance/bookings/issued', $financeSpa);
Route::get('finance/bookings/cancelled', $financeSpa);
Route::get('finance/bookings/hold', $financeSpa);
Route::get('finance/bookings/search', $financeSpa);
Route::get('finance/bookings/all', $financeSpa);
Route::get('finance/transactions', $financeSpa); // FINANCE_BOOKING_TRANSACTIONS_SPA_V2
Route::get('finance/bank-statements', $financeSpa); // FINANCE_BANK_STATEMENTS_SPA_V1
Route::get('finance/journal/new', $financeSpa);
Route::get('finance/suspense-account', $financeSpa);
Route::get('finance/bank-book', $financeSpa); // FINANCE_BANK_BOOK_V1B // FINANCE_JOURNAL_SPA_ROUTES_V3
Route::get('finance/transaction-heads', $financeSpa); // FINANCE_JOURNAL_SPA_ROUTES_V3
// FINANCE_INQUIRY_ACCESS_V1
Route::get('finance/inquiries', $financeSpa);
Route::get('finance/inquiries/new', $financeSpa);
Route::get('finance/inquiries/picked', $financeSpa);
Route::get('finance/inquiries/closed', $financeSpa);
Route::redirect('finance/leads', '/finance/dashboard');
Route::get('finance/leads/{path?}', fn () => redirect('/finance/dashboard'))->where('path', '.*');
Route::get('finance/accounts', $financeSpa);
Route::get('finance/reports', $financeSpa);
Route::get('finance/suppliers', $financeSpa);
Route::get('finance/{path?}', $financeSpa)->where('path', '.*');

Route::prefix('auth')->group(function (): void {
    Route::get('csrf', [AuthController::class, 'csrf']);

    Route::post(
        'agent-attendance/verify',
        [
            \App\Http\Controllers\AgentAttendanceController::class,
            'verify',
        ]
    )->middleware([
        'guest',
        'throttle:30,1',
    ]);

    Route::post(
        'attendance/card-visual/enroll',
        [
            \App\Http\Controllers\AttendanceSecurityController::class,
            'enrollVisual',
        ]
    )->middleware([
        'guest',
        'throttle:10,1',
    ]);

    Route::post(
        'attendance/card-visual/match',
        [
            \App\Http\Controllers\AttendanceSecurityController::class,
            'matchVisual',
        ]
    )->middleware([
        'guest',
        'throttle:30,1',
    ]);

    Route::get(
        'attendance/passkey/register/options',
        [
            \App\Http\Controllers\AttendanceSecurityController::class,
            'registrationOptions',
        ]
    )->middleware([
        'guest',
        'throttle:15,1',
    ]);

    Route::post(
        'attendance/passkey/register',
        [
            \App\Http\Controllers\AttendanceSecurityController::class,
            'registerPasskey',
        ]
    )->middleware([
        'guest',
        'throttle:10,1',
    ]);

    Route::get(
        'attendance/passkey/verify/options',
        [
            \App\Http\Controllers\AttendanceSecurityController::class,
            'verificationOptions',
        ]
    )->middleware([
        'guest',
        'throttle:20,1',
    ]);

    Route::post(
        'attendance/passkey/verify',
        [
            \App\Http\Controllers\AttendanceSecurityController::class,
            'verifyPasskey',
        ]
    )->middleware([
        'guest',
        'throttle:15,1',
    ]);

    Route::post(
        'attendance/password-fallback',
        [
            \App\Http\Controllers\AttendanceSecurityController::class,
            'passwordFallback',
        ]
    )->middleware([
        'guest',
        'throttle:10,1',
    ]);

    Route::get('me', [AuthController::class, 'me'])->middleware('auth');
    Route::get('login-events', [AuthController::class, 'loginEvents'])->middleware(['auth', 'permission:staff-monitoring,read']);
    Route::get('sessions', [AuthController::class, 'sessions'])->middleware(['auth', 'permission:staff-monitoring,read']);
    Route::delete('sessions/{id}', [AuthController::class, 'destroySession'])->middleware(['auth', 'permission:staff-monitoring,delete', 'audit.admin']);
    Route::delete('sessions', [AuthController::class, 'destroyOtherSessions'])->middleware(['auth', 'permission:staff-monitoring,delete', 'audit.admin']);
    // TASK_74J: Email OTP endpoints
    Route::post('login/otp/start',
        [\App\Http\Controllers\LoginOtpController::class, 'start'])
        ->middleware(['guest', 'throttle:login']);

    Route::post('login/otp/verify',
        [\App\Http\Controllers\LoginOtpController::class, 'verify'])
        ->middleware(['guest', 'throttle:10,1']);

    Route::post('login/otp/resend',
        [\App\Http\Controllers\LoginOtpController::class, 'resend'])
        ->middleware(['guest', 'throttle:3,1']);

    Route::post('login', [AuthController::class, 'login'])->middleware(['guest', 'throttle:login']);
    Route::post('register', [AuthController::class, 'register'])->middleware(['guest', 'throttle:register']);
    Route::post('logout', [AuthController::class, 'logout'])->middleware('auth');
    Route::post('change-password', [AuthController::class, 'changePassword'])->middleware(['auth', 'throttle:5,1']);
});

Route::get('webhooks/whatsapp', [WhatsappController::class, 'verifyWebhook'])->middleware('throttle:webhooks');
Route::post('webhooks/whatsapp', [WhatsappController::class, 'receiveWebhook'])->middleware('throttle:webhooks');
Route::post('webhooks/whatsapp/360dialog', [WhatsappController::class, 'receive360DialogWebhook'])->middleware('throttle:webhooks');
Route::post('webhooks/docusign', [EsignController::class, 'webhook'])->middleware('throttle:webhooks');
Route::post('webhooks/stripe', [PaymentLinkRequestController::class, 'webhook'])->middleware('throttle:webhooks');
Route::post('webhooks/twilio/messaging', [OmnichannelController::class, 'twilioMessagingWebhook'])->middleware('throttle:webhooks');
Route::post('webhooks/twilio/voice', [OmnichannelController::class, 'twilioVoiceWebhook'])->middleware('throttle:webhooks');
Route::post('webhooks/sendgrid/events', [OmnichannelController::class, 'sendgridEvents'])->middleware('throttle:webhooks');
Route::get(
    'legacy-bookings/{legacyNo}/documents/{document}/preview',
    [LegacyBookingController::class, 'previewDocument']
)
    ->middleware([
        'auth',
        'password.changed',
        'permission:bookings,read',
        'role:Super Admin,Admin,Manager,Team Lead,Agent',
    ])
    ->name('legacy-bookings.documents.preview');

Route::get(
    'legacy-bookings/{legacyNo}/documents/{document}/download',
    [LegacyBookingController::class, 'downloadDocument']
)
    ->middleware([
        'auth',
        'password.changed',
        'permission:bookings,read',
        'role:Super Admin,Admin,Manager,Team Lead,Agent',
    ])
    ->name('legacy-bookings.documents.download');

Route::get('legacy-bookings/{legacyNo}/detail', [LegacyBookingController::class, 'showLegacyNumber'])
    ->middleware([
        'auth',
        'password.changed',
        'permission:bookings,read',
        'role:Super Admin,Admin,Manager,Team Lead,Agent',
    ])
    ->name('legacy-bookings.detail');

Route::post(
    'legacy-bookings/{legacyNo}/duplicate',
    [LegacyBookingController::class, 'duplicate']
)
    ->middleware([
        'auth',
        'password.changed',
        'permission:bookings,create',
        'role:Super Admin,Admin,Manager,Team Lead,Agent',
    ])
    ->name('legacy-bookings.duplicate');

// BOOKING_FILE_DELETE_API_ROUTE_V1_20261007
Route::delete(
    'api/booking-files/{fileId}',
    [
        \App\Http\Controllers\BookingFileController::class,
        'destroy',
    ]
)->middleware([
    'auth',
    'password.changed',
    'throttle:crm-api',
    'portfolio.demo',
]);

Route::get('sign/{token}', [EsignController::class, 'publicSign'])->name('esign.public.sign');
Route::post('sign/{token}', [EsignController::class, 'publicSubmit'])->name('esign.public.submit')->middleware('throttle:crm-api');
Route::get('sign/{token}/source', [EsignController::class, 'publicSource'])->name('esign.public.source');
Route::get('sign/{token}/download', [EsignController::class, 'publicDownload'])->name('esign.public.download');
Route::get('sign/{token}/attachments/{attachment}', [EsignController::class, 'publicAttachment'])->name('esign.public.attachment');

Route::middleware([
    'auth',
    'password.changed',
    'throttle:crm-api',
    'portfolio.demo',
])->prefix('api/attendance')->group(function (): void {
    Route::get(
        'cards/{card}',
        [
            \App\Http\Controllers\AgentAttendanceController::class,
            'showCard',
        ]
    );


    Route::get(
        'my-card',
        [
            \App\Http\Controllers\AgentAttendanceController::class,
            'myCard',
        ]
    );

    Route::post(
        'my-photo',
        [
            \App\Http\Controllers\AgentAttendanceController::class,
            'uploadMyPhoto',
        ]
    );

    Route::get(
        'photos/{user}/image',
        [
            \App\Http\Controllers\AgentAttendanceController::class,
            'photoImage',
        ]
    );

    Route::post(
        'photos/{user}',
        [
            \App\Http\Controllers\AgentAttendanceController::class,
            'adminUploadPhoto',
        ]
    );

    Route::patch(
        'photos/{user}/approve',
        [
            \App\Http\Controllers\AgentAttendanceController::class,
            'approvePhoto',
        ]
    );

    Route::patch(
        'photos/{user}/reject',
        [
            \App\Http\Controllers\AgentAttendanceController::class,
            'rejectPhoto',
        ]
    );


    Route::get(
        'agents',
        [
            \App\Http\Controllers\AgentAttendanceController::class,
            'agents',
        ]
    );

    Route::get(
        'records',
        [
            \App\Http\Controllers\AgentAttendanceController::class,
            'records',
        ]
    );


    // ATTENDANCE_MONTHLY_REPORT_ROUTES_V1
    Route::get(
        'monthly',
        [
            \App\Http\Controllers\AttendanceLedgerController::class,
            'monthly',
        ]
    );

    Route::get(
        'monthly/export',
        [
            \App\Http\Controllers\AttendanceLedgerController::class,
            'export',
        ]
    );

    Route::post(
        'leave',
        [
            \App\Http\Controllers\AttendanceLedgerController::class,
            'markLeave',
        ]
    );

    Route::delete(
        'leave/{user}/{date}',
        [
            \App\Http\Controllers\AttendanceLedgerController::class,
            'clearLeave',
        ]
    );

    Route::post(
        'cards/{user}/issue',
        [
            \App\Http\Controllers\AgentAttendanceController::class,
            'issueCard',
        ]
    );

    Route::patch(
        'cards/{card}/revoke',
        [
            \App\Http\Controllers\AgentAttendanceController::class,
            'revokeCard',
        ]
    );
});

Route::middleware(['auth', 'password.changed', 'portfolio.demo'])->prefix('api')->group(function (): void {
    Route::post('error-logs/client', [ErrorLogController::class, 'storeClientError'])->middleware('role:Admin,Manager,Agent');

    Route::get('whatsapp/status', [WhatsappController::class, 'status'])->middleware('role:Admin,Agent');
    Route::get('whatsapp/dashboard-stats', [WhatsappController::class, 'dashboardStats'])->middleware('role:Admin,Agent');
    Route::get('whatsapp/conversations', [WhatsappController::class, 'conversations'])->middleware('role:Admin,Agent');
    Route::get('whatsapp/conversations/{id}/messages', [WhatsappController::class, 'messages'])->middleware('role:Admin,Agent');
    Route::post('whatsapp/conversations/{id}/read', [WhatsappController::class, 'markConversationRead'])->middleware('role:Admin,Agent');
});

Route::middleware(['auth', 'password.changed', 'throttle:crm-api', 'portfolio.demo'])->prefix('api/crm')->group(function (): void {
    Route::get('overview', [CrmController::class, 'overview'])->middleware('permission:dashboard,read');

    // BOOKING_EDITOR_EXACT_RECORD_ROUTE_V1_20261008
    Route::get(
        'bookings/{bookingId}/editor-record',
        [
            CrmController::class,
            'bookingEditorRecord',
        ]
    );

    Route::get('{resource}', [CrmController::class, 'index']);
    Route::post('{resource}', [CrmController::class, 'store']);
    Route::patch('{resource}/{id}', [CrmController::class, 'update']);
    Route::delete('{resource}/{id}', [CrmController::class, 'destroy']);
});

Route::middleware(['auth', 'password.changed', 'throttle:crm-api', 'portfolio.demo'])->prefix('api')->group(function (): void {
    Route::post('account/unlock', [AccountAccessController::class, 'unlock'])->middleware('throttle:5,1');
    Route::post('presence/heartbeat', [PresenceController::class, 'heartbeat']);
    Route::get('presence/agents', [PresenceController::class, 'agents'])->middleware('role:Super Admin');

    Route::get('agent-activity/summary', [SimplifiedAgentActivityController::class, 'summary'])->middleware('role:Super Admin');
    Route::get('agent-activity/agents/{agent}', [SimplifiedAgentActivityController::class, 'agent'])->middleware('role:Super Admin');
    Route::get('agent-activity/leads/{lead}/timeline', [SimplifiedAgentActivityController::class, 'timeline'])->middleware('role:Super Admin');

    Route::get('agent-leads/workspace', [LeadWorkspaceController::class, 'index'])->middleware('role:Admin,Manager,Agent');
    Route::post('leads/{lead}/send-sms', [OmnichannelController::class, 'sendSms'])->middleware('role:Admin,Manager,Agent');
    Route::post('leads/{lead}/send-whatsapp', [OmnichannelController::class, 'sendWhatsapp'])->middleware('role:Admin,Manager,Agent');
    Route::post('leads/{lead}/call', [OmnichannelController::class, 'call'])->middleware('role:Admin,Manager,Agent');
    Route::post('leads/{lead}/send-email', [OmnichannelController::class, 'sendEmail'])->middleware('role:Admin,Manager,Agent');
    Route::get('leads/{lead}/timeline', [OmnichannelController::class, 'timeline'])->middleware('role:Admin,Manager,Agent,Finance,Finance Team');
    Route::get('agents/{agent}/kpis', [OmnichannelController::class, 'kpis'])->middleware('role:Admin,Manager,Agent');

    // TAWAF_ISOLATED_ENQUIRY_API_V1
    Route::get(
        'tawaf/enquiries',
        [\App\Http\Controllers\TawafEnquiryController::class, 'index']
    )->middleware([
        'auth',
        'permission:inquiries,read',
        'throttle:crm-api',
    ])->name('tawaf.enquiries.index');

    // TAWAF_ISOLATED_LEAD_WORKFLOW_V2
    Route::get(
        'tawaf/workflow/agents',
        [\App\Http\Controllers\TawafLeadWorkflowController::class, 'agents']
    )->middleware('permission:inquiries,read');

    Route::get(
        'tawaf/enquiries/{enquiry}/activity',
        [\App\Http\Controllers\TawafLeadWorkflowController::class, 'activity']
    )->middleware('permission:inquiries,read');

    Route::post(
        'tawaf/enquiries/{enquiry}/action',
        [\App\Http\Controllers\TawafLeadWorkflowController::class, 'action']
    )->middleware('permission:inquiries,update');


    Route::get('inquiries', [InquiryController::class, 'index'])->middleware('permission:inquiries,read');
    Route::get('inquiries/follow-ups', [InquiryController::class, 'followUps'])->middleware('permission:inquiries,read');
    // TODAY_JOHN_ONE_CLICK_V1_20261014
    Route::get(
        'inquiries/today-john/preview',
        [
            InquiryController::class,
            'todayJohnPreview',
        ]
    )->middleware(
        'permission:inquiries,update'
    );

    Route::post(
        'inquiries/today-john/assign',
        [
            InquiryController::class,
            'assignTodayToJohn',
        ]
    )->middleware(
        'permission:inquiries,update'
    );

    Route::patch('inquiries/{lead}', [InquiryController::class, 'update'])->middleware('permission:inquiries,update');
    Route::post('inquiries/{lead}/notes', [InquiryController::class, 'note'])->middleware('permission:inquiries,update');
    Route::post('inquiries/{lead}/close', [InquiryController::class, 'close'])->middleware('permission:inquiries,update');
    Route::post('inquiries/{lead}/follow-up', [InquiryController::class, 'followUp'])->middleware('permission:inquiries,update');
    Route::post('inquiries/{lead}/convert', [InquiryController::class, 'convert'])->middleware('permission:inquiries,update');
    Route::post('inquiries/import', [InquiryController::class, 'import'])->middleware('permission:inquiries,create');

    Route::get('bookings', [CrmController::class, 'bookingsManager'])->middleware('permission:bookings,read');

    // NORMAL_BOOKING_DUPLICATE_ROUTE_V1
    Route::post(
        'bookings/{booking}/duplicate',
        [CrmController::class, 'duplicateBooking']
    )->middleware('permission:bookings,create');

    // LEGACY_BOOKINGS_ARCHIVE_UI_V1_1
    Route::get(
        'legacy-bookings',
        [LegacyBookingArchiveController::class, 'index']
    )->middleware([
        'permission:bookings,read',
        'role:Super Admin,Admin,Manager,Team Lead,Agent',
    ]);

    Route::get(
        'legacy-bookings/{source}/{bookingNo}',
        [LegacyBookingArchiveController::class, 'show']
    )->middleware([
        'permission:bookings,read',
        'role:Super Admin,Admin,Manager,Team Lead,Agent',
    ]);
    Route::get('payment-link-requests', [PaymentLinkRequestController::class, 'index'])->middleware('permission:payment-link-requests,read');
    // PAYMENT_LINK_BOOKING_LOG_V3_20260813
    Route::get(
        'payment-link-requests/booking/{bookingId}/events',
        [PaymentLinkRequestController::class, 'bookingEvents']
    )->middleware('permission:payment-link-requests,read');
    Route::get('payment-link-requests/export', [PaymentLinkRequestController::class, 'export'])->middleware('permission:payment-link-requests,read');
    Route::post('payment-link-requests', [PaymentLinkRequestController::class, 'store'])->middleware('permission:payment-link-requests,create');
    Route::post('payment-link-requests/{id}/generate', [PaymentLinkRequestController::class, 'generate'])->middleware('permission:payment-link-requests,update');
    Route::patch('payment-link-requests/{id}/amount', [PaymentLinkRequestController::class, 'updateAmount'])->middleware('permission:payment-link-requests,update');
    Route::post('payment-link-requests/{id}/reject', [PaymentLinkRequestController::class, 'reject'])->middleware('permission:payment-link-requests,update');
    Route::post('payment-link-requests/{id}/cancel', [PaymentLinkRequestController::class, 'cancel'])->middleware('permission:payment-link-requests,update');
    Route::post('payment-link-requests/{id}/resync', [PaymentLinkRequestController::class, 'resync'])->middleware('permission:payment-link-requests,update');
    Route::get('payment-link-requests/{id}/invoice', [PaymentLinkRequestController::class, 'downloadInvoice'])->middleware('permission:payment-link-requests,read');

    Route::get('booking-receipts', [BookingReceiptController::class, 'index']);
    Route::get('booking-receipts/{receipt}/view', [BookingReceiptController::class, 'view'])->name('booking-receipts.view');
    Route::get('booking-receipts/{receipt}/download', [BookingReceiptController::class, 'download'])->name('booking-receipts.download');
    Route::post('booking-receipts/{receipt}/regenerate', [BookingReceiptController::class, 'regenerate'])->middleware('audit.admin');

    Route::get('search', GlobalSearchController::class)->middleware('role:Admin,Manager,Agent,Finance,Finance Team,Visa Officer');
    Route::get('rbac/matrix', [RbacController::class, 'matrix'])->middleware('permission:api-settings,read');
    Route::get('activity-feed', [ActivityFeedController::class, 'index'])->middleware('role:Admin,Manager,Agent,Finance,Finance Team,Visa Officer');
    Route::get('documents', [CustomerDocumentController::class, 'vault'])->middleware('role:Admin,Manager,Agent,Finance Team,Visa Officer');
    Route::post('documents', [CustomerDocumentController::class, 'centralStore'])->middleware('role:Admin,Manager,Agent,Finance Team,Visa Officer');
    Route::post('documents/{documentId}/versions', [CustomerDocumentController::class, 'replace'])->middleware('role:Admin,Manager,Finance Team,Visa Officer');
    Route::get('documents/{documentId}/versions', [CustomerDocumentController::class, 'versions'])->middleware('role:Admin,Manager,Agent,Finance Team,Visa Officer');
    Route::get('documents/{documentId}/preview', [CustomerDocumentController::class, 'preview'])->name('documents.preview')->middleware('role:Admin,Manager,Agent,Finance Team,Visa Officer');
    Route::get('documents/{documentId}/download', [CustomerDocumentController::class, 'download'])->name('documents.download')->middleware('role:Admin,Manager,Agent,Finance Team,Visa Officer');
    Route::get('documents/versions/{versionId}/preview', [CustomerDocumentController::class, 'previewVersion'])->name('documents.versions.preview')->middleware('role:Admin,Manager,Agent,Finance Team,Visa Officer');
    Route::get('documents/versions/{versionId}/download', [CustomerDocumentController::class, 'downloadVersion'])->name('documents.versions.download')->middleware('role:Admin,Manager,Agent,Finance Team,Visa Officer');

    Route::get('team', [TeamController::class, 'index'])->middleware('permission:staff-monitoring,read');
    Route::post('team', [TeamController::class, 'store'])->middleware(['permission:staff-monitoring,create', 'audit.admin']);
    Route::patch('team/{id}', [TeamController::class, 'update'])->middleware(['permission:staff-monitoring,update', 'audit.admin']);
    Route::get('team-performance', [TeamPerformanceController::class, 'index'])->middleware('role:Admin,Manager');

    Route::get('timeline', [TimelineController::class, 'index'])->middleware('role:Admin,Manager,Agent,Visa Officer');
    Route::post('timeline', [TimelineController::class, 'store'])->middleware('role:Admin,Manager,Agent,Visa Officer');
    Route::get('customers/{id}/journey', [TimelineController::class, 'journey'])->middleware('role:Admin,Manager,Agent,Visa Officer');
    Route::post('customers/{id}/follow-ups', [FollowUpController::class, 'store'])->middleware('role:Admin,Manager,Agent,Visa Officer');
    Route::get('customers/{id}/documents', [CustomerDocumentController::class, 'index'])->middleware('role:Admin,Manager,Agent,Finance Team,Visa Officer');
    Route::post('customers/{id}/documents', [CustomerDocumentController::class, 'store'])->middleware('role:Admin,Manager,Agent,Finance Team,Visa Officer');
    Route::delete('customers/{id}/documents/{documentId}', [CustomerDocumentController::class, 'destroy'])->middleware(['role:Super Admin', 'audit.admin']);

    Route::get('audit-logs', [AuditLogController::class, 'index'])->middleware('permission:system-logs,read');
    Route::get('error-logs', [ErrorLogController::class, 'index'])->middleware('permission:system-logs,read');
    Route::patch('error-logs/{id}/resolve', [ErrorLogController::class, 'resolve'])->middleware(['permission:system-logs,update', 'audit.admin']);

    Route::get('notifications', [NotificationController::class, 'index'])->middleware('role:Admin,Manager,Agent,Finance,Finance Team,Visa Officer');
    Route::post('notifications', [NotificationController::class, 'store'])->middleware('role:Admin,Manager');
    Route::patch('notifications/{id}/read', [NotificationController::class, 'markRead'])->middleware('role:Admin,Manager,Agent,Finance,Visa Officer');

    Route::get('whatsapp/diagnostics', [WhatsappController::class, 'connectionDiagnostics'])->middleware('permission:webhook-diagnostics,read');
    Route::post('whatsapp/connections/diagnostics', [WhatsappController::class, 'storeConnectionDiagnostic'])->middleware(['permission:webhook-diagnostics,create', 'audit.admin']);
    Route::get('whatsapp/embedded-signup/config', [WhatsappController::class, 'embeddedSignupConfig'])->middleware('permission:api-settings,read');
    Route::post('whatsapp/embedded-signup/callback', [WhatsappController::class, 'embeddedSignupCallback'])->middleware(['permission:api-settings,update', 'audit.admin']);
    Route::post('whatsapp/conversations', [WhatsappController::class, 'storeConversation'])->middleware('role:Admin,Agent');
    Route::patch('whatsapp/conversations/{id}', [WhatsappController::class, 'updateConversation'])->middleware('role:Admin,Agent');
    Route::patch('whatsapp/conversations/{id}/assign', [WhatsappController::class, 'assignConversation'])->middleware('role:Admin');
    Route::get('whatsapp/conversations/{id}/archive', [CrmContactBookController::class, 'archive'])->middleware('role:Admin,Agent');
    Route::get('whatsapp/conversations/{id}/context', [WhatsappController::class, 'context'])->middleware('role:Admin,Agent');
    Route::get('whatsapp/messages/{id}/media', [WhatsappController::class, 'media'])->middleware('role:Admin,Agent');
    Route::post('whatsapp/conversations/{id}/messages', [WhatsappController::class, 'sendMessage'])->middleware('role:Admin,Agent');
    Route::post('whatsapp/archive-imports', [CrmContactBookController::class, 'importArchive'])->middleware(['role:Admin', 'audit.admin']);
    Route::get('whatsapp/conversations/{id}/summaries', [WhatsappController::class, 'summaries'])->middleware('role:Admin,Agent');

    Route::get('contact-book', [CrmContactBookController::class, 'index'])->middleware('role:Admin');
    Route::post('contact-book/import', [CrmContactBookController::class, 'import'])->middleware(['role:Admin', 'audit.admin']);

    Route::get('esign/documents', [EsignController::class, 'index'])->middleware('permission:esign,read');
    Route::get('esign/settings', [EsignController::class, 'settings'])->middleware('role:Super Admin');
    Route::get('esign/bookings', [EsignController::class, 'bookings'])->middleware('permission:esign,create');
    Route::get('esign/documents/preview', [EsignController::class, 'preview'])->middleware('permission:esign,create');
    Route::post('esign/documents/send', [EsignController::class, 'send'])->middleware('permission:esign,create');
    Route::post('esign/documents/{document}/email', [EsignController::class, 'email'])->middleware('permission:esign,create');
    Route::post('esign/documents/{document}/void', [EsignController::class, 'void'])->middleware('permission:esign,update');
    Route::delete('esign/documents/{document}', [EsignController::class, 'destroy'])->middleware('permission:esign,update');
    Route::get('esign/documents/{document}/download', [EsignController::class, 'download'])->middleware('permission:esign,read');
    Route::get('esign/documents/{document}/attachments/{attachment}', [EsignController::class, 'attachment'])->middleware('permission:esign,read');
    Route::delete('esign/documents/{document}/attachments/{attachment}', [EsignController::class, 'deleteAttachment'])->middleware('permission:esign,update');

    Route::prefix('finance')->middleware('role:Super Admin,Admin,Finance Team,Finance')->group(function (): void {
        Route::get('dashboard', [FinanceController::class, 'dashboard'])->middleware('permission:finance.view,read');
        Route::get('pending-tasks', [FinanceController::class, 'pendingTasks'])->middleware('permission:finance.view,read');
        Route::get('bookings', [FinanceController::class, 'bookings'])->middleware('permission:booking.finance.view,read');
        Route::get('accounts', [FinanceController::class, 'accounts'])->middleware('permission:finance.reports,read');
        Route::get('suppliers', [FinanceController::class, 'suppliers'])->middleware('permission:finance.suppliers,read');
    });

    Route::get('ai/travel-assistant/conversations/{id}/summary', [AiTravelAssistantController::class, 'show'])->middleware('role:Admin,Agent');
    Route::post('ai/travel-assistant/conversations/{id}/summary', [AiTravelAssistantController::class, 'summarize'])->middleware('role:Admin,Agent');

    Route::get('drafts', [DraftController::class, 'index']);
    Route::post('drafts/{draft}/restore', [DraftController::class, 'restore'])->middleware('audit.admin');
    Route::post('drafts/{resource}/{id}', [DraftController::class, 'store']);
    Route::delete('drafts/{draft}', [DraftController::class, 'destroy'])->middleware('audit.admin');
});
