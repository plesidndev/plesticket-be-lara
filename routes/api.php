<?php

use App\Http\Controllers\Api\AdminCatalogController;
use App\Http\Controllers\Api\AdminCatalogRevenueController;
use App\Http\Controllers\Api\AdminCatalogSupportController;
use App\Http\Controllers\Api\AdminCatalogWithdrawalController;
use App\Http\Controllers\Api\AdminOperationsController;
use App\Http\Controllers\Api\AdminOrderController;
use App\Http\Controllers\Api\AdminSummaryController;
use App\Http\Controllers\Api\AdminTransferController;
use App\Http\Controllers\Api\AgentEventController;
use App\Http\Controllers\Api\AgentOrderController;
use App\Http\Controllers\Api\AgentSummaryController;
use App\Http\Controllers\Api\AuditLogController;
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\BankController;
use App\Http\Controllers\Api\CatalogController;
use App\Http\Controllers\Api\CatalogEarningsController;
use App\Http\Controllers\Api\CatalogMasterDataController;
use App\Http\Controllers\Api\CatalogSupportController;
use App\Http\Controllers\Api\CatalogWithdrawalController;
use App\Http\Controllers\Api\CategoryController;
use App\Http\Controllers\Api\CityController;
use App\Http\Controllers\Api\EoAccountController;
use App\Http\Controllers\Api\EoAgentController;
use App\Http\Controllers\Api\EventController;
use App\Http\Controllers\Api\EventTalentController;
use App\Http\Controllers\Api\MeSummaryController;
use App\Http\Controllers\Api\OrderController;
use App\Http\Controllers\Api\OrganizerAuthController;
use App\Http\Controllers\Api\OrganizerMemberController;
use App\Http\Controllers\Api\PaymentController;
use App\Http\Controllers\Api\PayoutAccountController;
use App\Http\Controllers\Api\PayoutController;
use App\Http\Controllers\Api\PlesConnectAuthController;
use App\Http\Controllers\Api\ProfileController;
use App\Http\Controllers\Api\ProvinceController;
use App\Http\Controllers\Api\TalentCategoryController;
use App\Http\Controllers\Api\TalentController;
use App\Http\Controllers\Api\TicketController;
use App\Http\Controllers\Api\TicketTypeController;
use App\Http\Controllers\Api\UserController;
use App\Http\Controllers\Api\UserPermissionController;
use App\Http\Controllers\Api\Webhook\BriWebhookController;
use App\Http\Controllers\Api\Webhook\XenditWebhookController;
use App\Http\Middleware\EnsureCatalogAccess;
use Illuminate\Support\Facades\Route;

Route::get('/health', fn () => response()->json(['status' => 'ok']));

// Platform auth
Route::prefix('auth')->group(function () {
    Route::post('/register', [AuthController::class, 'register']);
    Route::post('/login', [AuthController::class, 'login']);
    // Public on purpose: the token being exchanged may already have expired. JWT checks its signature and refresh window.
    Route::post('/refresh', [AuthController::class, 'refresh'])->middleware('throttle:30,1');

    Route::middleware('auth:api')->group(function () {
        Route::get('/me', [AuthController::class, 'me']);
        Route::post('/logout', [AuthController::class, 'logout']);
    });
});

// Passwordless identity for PlesConnect. Organizer/artist capabilities are
// granted separately from authentication and can coexist on one account.
Route::prefix('plesconnect-auth')->group(function () {
    Route::post('/otp/request', [PlesConnectAuthController::class, 'requestOtp'])->middleware('throttle:5,1');
    Route::post('/otp/verify', [PlesConnectAuthController::class, 'verifyOtp'])->middleware('throttle:10,1');
    Route::get('/google/redirect', [PlesConnectAuthController::class, 'googleRedirect'])->middleware('throttle:20,1');
    Route::get('/google/callback', [PlesConnectAuthController::class, 'googleCallback'])->middleware('throttle:20,1');
    Route::post('/google/exchange', [PlesConnectAuthController::class, 'googleExchange'])->middleware('throttle:10,1');
});

// Signed-in creator workspace counts
Route::middleware('auth:api')->get('/me/summary', MeSummaryController::class);

// Authenticated user profile
Route::middleware('auth:api')->prefix('profile')->group(function () {
    Route::post('/', [ProfileController::class, 'update']);
    Route::post('/photo', [ProfileController::class, 'uploadPhoto']);
});

// Becoming an event organizer. Only auth:api — the caller is by definition not
// an EO yet. Returns a replacement token carrying the updated claim.
Route::middleware('auth:api')->post('/eo/activate', [EoAccountController::class, 'activate']);

// Organizer member auth (EO_STAFF, GATE_OFFICER, etc.)
Route::prefix('organizer-auth')->group(function () {
    Route::post('/login', [OrganizerAuthController::class, 'login']);

    Route::middleware('auth:organizer')->group(function () {
        Route::get('/me', [OrganizerAuthController::class, 'me'])->middleware('organizer.active');
        // Logout stays reachable while deactivated so the crew app can still
        // invalidate its token server-side instead of leaving it live.
        Route::post('/logout', [OrganizerAuthController::class, 'logout']);
    });
});

Route::get('/provinces', [ProvinceController::class, 'index']);
Route::get('/cities', [CityController::class, 'index']);
Route::get('/banks', [BankController::class, 'index']);
Route::get('/categories', [CategoryController::class, 'index']);
Route::get('/payment-methods', [PaymentController::class, 'methods']);

// Admin console — gated per capability, not per role. A SUPER_ADMIN passes everything.
Route::middleware(['auth:api', 'permission:console.access'])->prefix('admin')->group(function () {
    Route::get('/summary', AdminSummaryController::class)->middleware('permission:summary.view');
    Route::get('/payouts', [PayoutController::class, 'index'])->middleware('permission:payouts.view');
    Route::post('/payouts/preview', [PayoutController::class, 'preview'])->middleware('permission:payouts.manage');
    Route::post('/payouts', [PayoutController::class, 'store'])->middleware('permission:payouts.manage');
    Route::post('/payouts/cancel', [PayoutController::class, 'cancel'])->middleware('permission:payouts.manage');
    Route::get('/payouts/{id}', [PayoutController::class, 'show'])->middleware('permission:payouts.view');
    Route::post('/payouts/{id}/approve', [PayoutController::class, 'approve'])->middleware('permission:payouts.manage');
    Route::post('/payouts/{id}/pay', [PayoutController::class, 'markPaid'])->middleware('permission:payouts.manage');
    Route::get('/audit-logs', [AuditLogController::class, 'index'])->middleware('permission:audit.view');
    Route::get('/audit-logs/actions', [AuditLogController::class, 'actions'])->middleware('permission:audit.view');
    Route::get('/operations/refunds', [AdminOperationsController::class, 'refunds'])->middleware('permission:operations.view');
    Route::get('/operations/webhooks', [AdminOperationsController::class, 'webhooks'])->middleware('permission:operations.view');
    Route::get('/operations/webhook-log', [AdminOperationsController::class, 'webhookLog'])->middleware('permission:operations.view');
    Route::post('/operations/webhook-log/{id}/replay', [AdminOperationsController::class, 'replayWebhook'])->middleware('permission:operations.manage');
    Route::get('/orders', [AdminOrderController::class, 'index'])->middleware('permission:orders.view');
    Route::get('/orders/{orderNumber}', [AdminOrderController::class, 'show'])->middleware('permission:orders.view');
    Route::post('/orders/{orderNumber}/cancel', [AdminOrderController::class, 'cancel'])->middleware('permission:orders.manage');
    Route::post('/orders/{orderNumber}/settle-refund', [AdminOrderController::class, 'settleRefund'])->middleware('permission:orders.manage');
    Route::get('/transfers', [AdminTransferController::class, 'index'])->middleware('permission:transfers.verify');
    Route::get('/transfers/{id}', [AdminTransferController::class, 'show'])->middleware('permission:transfers.verify')->whereUuid('id');
    Route::get('/transfers/{id}/proof', [AdminTransferController::class, 'proof'])->middleware('permission:transfers.verify')->whereUuid('id');
    Route::post('/transfers/{id}/approve', [AdminTransferController::class, 'approve'])->middleware('permission:transfers.verify')->whereUuid('id');
    Route::post('/transfers/{id}/reject', [AdminTransferController::class, 'reject'])->middleware('permission:transfers.verify')->whereUuid('id');
    Route::get('/categories', [CategoryController::class, 'adminIndex'])->middleware('permission:categories.view');
    Route::post('/categories', [CategoryController::class, 'store'])->middleware('permission:categories.manage');
    Route::put('/categories/{id}', [CategoryController::class, 'update'])->middleware('permission:categories.manage');
    Route::delete('/categories/{id}', [CategoryController::class, 'destroy'])->middleware('permission:categories.manage');
});

// Reading the directory needs users.view; whether staff accounts are included is a second
// grant (users.view_staff), enforced in the controller so a hand-written ?role= cannot widen it.
Route::middleware(['auth:api', 'permission:organizers.view'])->get('/organizers', [UserController::class, 'organizers']);

Route::middleware(['auth:api', 'permission:users.view'])->prefix('users')->group(function () {
    Route::get('/', [UserController::class, 'index']);
    Route::get('/{uid}', [UserController::class, 'show']);
});

// Writes need users.manage. Granting it is what lets an account edit roles and permissions,
// so it is the one to withhold from anybody who should not be able to escalate themselves.
Route::middleware(['auth:api', 'permission:users.manage'])->prefix('users')->group(function () {
    Route::post('/', [UserController::class, 'store']);
    Route::put('/{uid}', [UserController::class, 'update']);
    Route::delete('/{uid}', [UserController::class, 'destroy']);
    Route::get('/{uid}/permissions', [UserPermissionController::class, 'show']);
    Route::put('/{uid}/permissions', [UserPermissionController::class, 'update']);
});

// Events — public
Route::get('/events', [EventController::class, 'index']);

// Events — organizer only (must be before /{slug} to avoid conflict)
Route::middleware(['auth:api', 'eo'])->group(function () {
    Route::get('/events/my', [EventController::class, 'myEvents']);
    Route::post('/events', [EventController::class, 'store']);
    Route::post('/events/{id}', [EventController::class, 'update']);
    Route::put('/events/{id}', [EventController::class, 'update']);
    Route::post('/events/{id}/banner', [EventController::class, 'uploadBanner']);
    Route::patch('/events/{id}/toggle', [EventController::class, 'toggleActive']);
    Route::get('/events/{id}/performance', [EventController::class, 'myPerformance']);
    Route::get('/payouts/mine', [PayoutController::class, 'mine']);
    Route::get('/payouts/balance', [PayoutController::class, 'balance']);
    Route::post('/payouts/request', [PayoutController::class, 'requestWithdrawal']);
    Route::get('/payout-account', [PayoutAccountController::class, 'show']);
    Route::put('/payout-account', [PayoutAccountController::class, 'update']);
});

// Public event by slug (after /my to avoid swallowing it)
Route::get('/events/{slug}', [EventController::class, 'showBySlug']);

// Events — admin moderation
Route::middleware(['auth:api', 'permission:console.access'])->prefix('admin')->group(function () {
    Route::get('/events', [EventController::class, 'adminIndex'])->middleware('permission:events.view');
    Route::get('/events/{id}', [EventController::class, 'adminShow'])->middleware('permission:events.view');
    Route::get('/events/{id}/performance', [EventController::class, 'adminPerformance'])->middleware('permission:events.view');
    Route::post('/events/{id}/verify', [EventController::class, 'verify'])->middleware('permission:events.moderate');
    Route::post('/events/{id}/reject', [EventController::class, 'reject'])->middleware('permission:events.moderate');
    Route::post('/events/{id}/suspend', [EventController::class, 'suspend'])->middleware('permission:events.moderate');
});

// Organizer member management — scoped per event, owner only
Route::middleware(['auth:api', 'eo'])->prefix('events/{eventId}/members')->group(function () {
    Route::get('/', [OrganizerMemberController::class, 'index']);
    Route::post('/', [OrganizerMemberController::class, 'store']);
    Route::put('/{memberId}', [OrganizerMemberController::class, 'update']);
    Route::delete('/{memberId}', [OrganizerMemberController::class, 'destroy']);
});

// Ticket types — scoped per event, owner only. Unlike PUT /events/{id} this stays open on a
// verified event, so a tier can be added to something already on sale without a re-review.
Route::middleware(['auth:api', 'eo'])->prefix('events/{eventId}/ticket-types')->group(function () {
    Route::post('/', [TicketTypeController::class, 'store']);
    Route::put('/{ticketTypeId}', [TicketTypeController::class, 'update']);
    Route::delete('/{ticketTypeId}', [TicketTypeController::class, 'destroy']);
});

// EO agent sales tracking — scoped per event, owner only
Route::middleware(['auth:api', 'eo'])->prefix('events/{eventId}/agents')->group(function () {
    Route::get('/orders', [EoAgentController::class, 'orders']);
    Route::get('/summary', [EoAgentController::class, 'summary']);
    Route::get('/{agentId}/orders', [EoAgentController::class, 'agentOrders']);
    Route::get('/{agentId}/summary', [EoAgentController::class, 'agentSummary']);
});

// Orders — authenticated buyer
Route::middleware('auth:api')->prefix('orders')->group(function () {
    Route::get('/', [OrderController::class, 'index']);
    Route::post('/', [OrderController::class, 'store']);
    Route::get('/{orderNumber}', [OrderController::class, 'show']);
    Route::post('/{orderNumber}/pay', [OrderController::class, 'pay']);
    Route::post('/{orderNumber}/cancel', [OrderController::class, 'cancel']);

    // Gateway checkout: create the charge, then poll it while the buyer pays.
    Route::post('/{orderNumber}/payments', [PaymentController::class, 'store']);
    // Manual bank transfer: multipart { proof, sender_name?, sender_bank? }.
    Route::post('/{orderNumber}/payments/proof', [PaymentController::class, 'uploadProof']);
    Route::get('/{orderNumber}/payments', [PaymentController::class, 'show']);
});

// Payment gateway callbacks — no auth: verified by provider callback token.
Route::post('/webhooks/xendit', XenditWebhookController::class);

// Register these full public URLs with BRI; the signature includes /api.
Route::prefix('webhooks/bri')->group(function () {
    Route::post('/snap/v1.0/access-token/b2b', [BriWebhookController::class, 'token'])->middleware('throttle:60,1');
    Route::post('/snap/v1.0/transfer-va/notify-payment-intrabank', [BriWebhookController::class, 'briva']);
    Route::post('/v1.0/qr-dynamic/qr-mpm-notify', [BriWebhookController::class, 'qris']);
});

// Talent categories — public master data backing the talent category field
Route::get('/talent-categories', [TalentCategoryController::class, 'index']);

// Talents — public directory
Route::get('/talents', [TalentController::class, 'index']);

// Must be declared before /talents/{id} — Laravel matches in registration
// order, so otherwise "mine" is swallowed as an id and TalentController::show()
// throws a TypeError on its int $id parameter.
Route::get('/talents/mine', [TalentController::class, 'mine'])
    ->middleware(['auth:api', 'eo']);

Route::get('/talents/{id}', [TalentController::class, 'show']);

// Talents — authenticated EO can submit/update/delete own
Route::middleware(['auth:api', 'eo'])->group(function () {
    Route::post('/talents', [TalentController::class, 'store']);
    Route::put('/talents/{id}', [TalentController::class, 'update']);
    Route::delete('/talents/{id}', [TalentController::class, 'destroy']);
});

// Talents — admin management
Route::middleware(['auth:api', 'permission:console.access'])->prefix('admin')->group(function () {
    Route::get('/talents', [TalentController::class, 'adminIndex'])->middleware('permission:talents.view');
    Route::post('/talents/{id}/verify', [TalentController::class, 'verify'])->middleware('permission:talents.moderate');
    // TalentService::update() already honours an admin caller, but the only route reaching it sits
    // behind `eo`, which turns away any staff account that is not itself an event organizer. Admins
    // get their own path rather than loosening that gate for every EO route it also protects.
    Route::put('/talents/{id}', [TalentController::class, 'update'])->middleware('permission:talents.moderate');
    Route::get('/talent-categories', [TalentCategoryController::class, 'adminIndex'])->middleware('permission:talents.view');
    Route::post('/talent-categories', [TalentCategoryController::class, 'store'])->middleware('permission:talents.moderate');
    Route::patch('/talent-categories/{code}', [TalentCategoryController::class, 'update'])->where('code', '[a-z0-9_-]+')->middleware('permission:talents.moderate');
});

// Event lineup (talents per event) — authenticated EO manages, public can read
Route::get('/events/{eventId}/talents', [EventTalentController::class, 'index']);
Route::middleware(['auth:api', 'eo'])->prefix('events/{eventId}/talents')->group(function () {
    Route::post('/', [EventTalentController::class, 'store']);
    Route::put('/{id}', [EventTalentController::class, 'update']);
    Route::delete('/{id}', [EventTalentController::class, 'destroy']);
});

// Tickets — lookup open to any auth (buyer or organizer). Scanning marks a
// ticket used, so it is limited to gate staff: BAND/MEDIA/SPONSOR are access
// credentials and MITRA_TICKET_BOX sells through the agent portal below.
Route::get('/tickets/{code}', [TicketController::class, 'show'])->middleware('auth:api');
Route::post('/tickets/{code}/scan', [TicketController::class, 'scan'])
    ->middleware(['auth:organizer', 'organizer.active', 'role:GATE_OFFICER']);

// Agent (Mitra Ticket Box) portal
Route::middleware(['auth:organizer', 'organizer.active', 'role:MITRA_TICKET_BOX'])->prefix('agent')->group(function () {
    Route::get('/event', [AgentEventController::class, 'show']);
    Route::get('/event/ticket-types', [AgentEventController::class, 'ticketTypes']);
    Route::get('/orders', [AgentOrderController::class, 'index']);
    Route::post('/orders', [AgentOrderController::class, 'store']);
    Route::get('/orders/{orderNumber}', [AgentOrderController::class, 'show']);
    Route::get('/summary', AgentSummaryController::class);
});

// Catalog identity is independent of event organizer capabilities.
Route::middleware(['auth:api', EnsureCatalogAccess::class])->prefix('catalog')->group(function () {
    Route::get('/options', [CatalogController::class, 'options']);
    Route::prefix('tickets')->group(function () {
        Route::get('/', [CatalogSupportController::class, 'index']);
        Route::post('/', [CatalogSupportController::class, 'store'])->middleware('throttle:10,1,support-open');
        Route::get('/{ticket}', [CatalogSupportController::class, 'show'])->where('ticket', '[0-9]{1,18}');
        Route::post('/{ticket}/replies', [CatalogSupportController::class, 'reply'])->where('ticket', '[0-9]{1,18}')->middleware('throttle:30,1,support-reply');
    });
    Route::prefix('earnings')->group(function () {
        Route::get('/balance', [CatalogEarningsController::class, 'balance']);
        Route::get('/ledger', [CatalogEarningsController::class, 'ledger']);
        Route::get('/monthly', [CatalogEarningsController::class, 'monthly']);
        Route::get('/stats', [CatalogEarningsController::class, 'stats']);
        Route::get('/withdrawals/context', [CatalogWithdrawalController::class, 'context']);
        Route::put('/payout-method', [CatalogWithdrawalController::class, 'savePayoutMethod'])->middleware('throttle:10,1');
        Route::get('/withdrawals', [CatalogWithdrawalController::class, 'index']);
        Route::post('/withdrawals', [CatalogWithdrawalController::class, 'store'])->middleware('throttle:10,1');
        Route::get('/withdrawals/{withdrawal}/proof', [CatalogWithdrawalController::class, 'proof'])->whereUuid('withdrawal');
    });
    Route::get('/{masterType}', [CatalogMasterDataController::class, 'index'])->where('masterType', 'genres|secondary_genres|instruments|labels|languages|territories|timezones|dsps');
    Route::get('/releases', [CatalogController::class, 'index']);
    Route::post('/releases', [CatalogController::class, 'store'])->middleware('throttle:catalog-create');
    Route::prefix('releases/{release}')->whereUuid('release')->group(function () {
        Route::get('/', [CatalogController::class, 'show']);
        Route::patch('/', [CatalogController::class, 'update']);
        Route::delete('/', [CatalogController::class, 'destroy']);
        Route::post('/assets', [CatalogController::class, 'upload'])->middleware('throttle:catalog-upload');
        Route::get('/assets/{asset}', [CatalogController::class, 'download'])->whereUuid('asset');
        Route::delete('/assets/{asset}', [CatalogController::class, 'removeAsset'])->whereUuid('asset');
        Route::post('/submit', [CatalogController::class, 'submit'])->middleware('throttle:catalog-submit');
        Route::post('/change-requests', [CatalogController::class, 'requestChange'])->middleware('throttle:catalog-change-request');
        Route::get('/submissions/{version}', [CatalogController::class, 'submission'])->whereNumber('version');
    });
});

Route::middleware(['auth:api', 'permission:catalog.view', EnsureCatalogAccess::class.':admin'])->prefix('admin/catalog/releases')->group(function () {
    Route::get('/', [AdminCatalogController::class, 'index']);
    Route::prefix('{release}')->whereUuid('release')->group(function () {
        Route::get('/', [AdminCatalogController::class, 'show']);
        Route::post('/status', [AdminCatalogController::class, 'transition'])->middleware('permission:catalog.manage');
        Route::post('/claim', [AdminCatalogController::class, 'claim'])->middleware('permission:catalog.manage');
        Route::patch('/assignment', [AdminCatalogController::class, 'assign'])->middleware('permission:catalog.manage');
        Route::post('/notes', [AdminCatalogController::class, 'note'])->middleware('permission:catalog.manage');
        Route::put('/distribution', [AdminCatalogController::class, 'distribution'])->middleware('permission:catalog.manage');
        Route::post('/stores/live', [AdminCatalogController::class, 'deliverAll'])->middleware('permission:catalog.manage');
        Route::put('/stores/{store}', [AdminCatalogController::class, 'delivery'])->middleware('permission:catalog.manage');
        Route::get('/assets/{asset}', [AdminCatalogController::class, 'download'])->whereUuid('asset');
        Route::get('/submissions/{version}', [AdminCatalogController::class, 'submission'])->whereNumber('version');
        Route::get('/submissions/{version}/export', [AdminCatalogController::class, 'export'])->whereNumber('version')->middleware('throttle:catalog-export');
    });
});

// Creator support tickets.
Route::middleware(['auth:api', 'permission:support.view', EnsureCatalogAccess::class.':admin'])->prefix('admin/catalog/tickets')->group(function () {
    Route::get('/', [AdminCatalogSupportController::class, 'index']);
    Route::get('/{ticket}', [AdminCatalogSupportController::class, 'show'])->where('ticket', '[0-9]{1,18}');
    Route::middleware('permission:support.manage')->group(function () {
        Route::post('/{ticket}/replies', [AdminCatalogSupportController::class, 'reply'])->where('ticket', '[0-9]{1,18}');
        Route::put('/{ticket}/status', [AdminCatalogSupportController::class, 'status'])->where('ticket', '[0-9]{1,18}');
    });
});

// Creator withdrawals have their own permissions, apart from organizer payouts.
Route::middleware(['auth:api', 'permission:withdrawals.view', EnsureCatalogAccess::class.':admin'])->prefix('admin/catalog/withdrawals')->group(function () {
    Route::get('/', [AdminCatalogWithdrawalController::class, 'index']);
    Route::get('/settings', [AdminCatalogWithdrawalController::class, 'settings']);
    Route::put('/settings', [AdminCatalogWithdrawalController::class, 'updateSettings'])->middleware('permission:withdrawals.manage');
    Route::prefix('{withdrawal}')->whereUuid('withdrawal')->group(function () {
        Route::get('/', [AdminCatalogWithdrawalController::class, 'show']);
        Route::get('/proof', [AdminCatalogWithdrawalController::class, 'proof']);
        Route::middleware('permission:withdrawals.manage')->group(function () {
            Route::post('/process', [AdminCatalogWithdrawalController::class, 'process']);
            Route::post('/reject', [AdminCatalogWithdrawalController::class, 'reject']);
            Route::post('/paid', [AdminCatalogWithdrawalController::class, 'paid']);
        });
    });
});

// Revenue reports, ledger posting and artist shares. Reading needs catalog.view; every change needs catalog.manage.
Route::middleware(['auth:api', 'permission:catalog.view', EnsureCatalogAccess::class.':admin'])->prefix('admin/catalog/revenue')->group(function () {
    Route::get('/imports', [AdminCatalogRevenueController::class, 'index']);
    Route::get('/imports/{import}', [AdminCatalogRevenueController::class, 'show'])->whereUuid('import');
    Route::get('/imports/{import}/lines', [AdminCatalogRevenueController::class, 'lines'])->whereUuid('import');
    Route::get('/shares', [AdminCatalogRevenueController::class, 'shares']);
    Route::middleware('permission:catalog.manage')->group(function () {
        Route::post('/imports', [AdminCatalogRevenueController::class, 'upload']);
        Route::patch('/imports/{import}', [AdminCatalogRevenueController::class, 'update'])->whereUuid('import');
        Route::delete('/imports/{import}', [AdminCatalogRevenueController::class, 'destroy'])->whereUuid('import');
        Route::patch('/imports/{import}/lines/{line}', [AdminCatalogRevenueController::class, 'mapLine'])->whereUuid('import')->whereNumber('line');
        Route::post('/imports/{import}/post', [AdminCatalogRevenueController::class, 'post'])->whereUuid('import');
        Route::get('/accounts', [AdminCatalogRevenueController::class, 'accounts']);
        Route::put('/shares/default', [AdminCatalogRevenueController::class, 'setDefaultShare']);
        Route::put('/shares/accounts/{owner}', [AdminCatalogRevenueController::class, 'setAccountShare'])->whereNumber('owner');
        Route::delete('/shares/accounts/{owner}', [AdminCatalogRevenueController::class, 'clearAccountShare'])->whereNumber('owner');
        Route::put('/shares/releases/{release}', [AdminCatalogRevenueController::class, 'setReleaseShare'])->whereUuid('release');
        Route::delete('/shares/releases/{release}', [AdminCatalogRevenueController::class, 'clearReleaseShare'])->whereUuid('release');
    });
});

Route::middleware(['auth:api', 'permission:catalog.view', EnsureCatalogAccess::class.':admin'])->prefix('admin/catalog')->group(function () {
    Route::get('/{masterType}', [CatalogMasterDataController::class, 'adminIndex'])->where('masterType', 'genres|secondary_genres|instruments|labels|languages|territories|timezones|dsps');
    Route::post('/dsps/{code}/logo', [CatalogMasterDataController::class, 'uploadDspLogo'])->where('code', '[a-z0-9_-]+')->middleware('permission:catalog_masters.manage');
    Route::post('/{masterType}', [CatalogMasterDataController::class, 'store'])->where('masterType', 'genres|secondary_genres|instruments|labels|languages|territories|timezones|dsps')->middleware('permission:catalog_masters.manage');
    Route::patch('/{masterType}/{code}', [CatalogMasterDataController::class, 'update'])->where('masterType', 'genres|secondary_genres|instruments|labels|languages|territories|timezones|dsps')->where('code', '.+')->middleware('permission:catalog_masters.manage');
});
