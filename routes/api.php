<?php

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\UserInvitationController;
use App\Http\Controllers\ContactController;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\UserController;
use App\Http\Controllers\RoleController;
use App\Http\Controllers\PermissionController;
use App\Http\Controllers\ZoneController;
use App\Http\Controllers\QuoteController;
use App\Http\Controllers\ShipmentController;
use App\Http\Controllers\AlertController;
use App\Http\Controllers\AddressController;
use App\Http\Controllers\SupportController;
use App\Http\Controllers\DriverController;
use App\Http\Controllers\CompanyVehicleController;
use App\Http\Controllers\AccessCodeController;
use App\Http\Controllers\CompartmentController;
use App\Http\Controllers\CustodySessionController;
use App\Http\Controllers\DispatchBoardController;
use App\Http\Controllers\AuditTrailController;
use App\Http\Controllers\PostTripReportController;
use App\Http\Controllers\ShiftReportController;
use App\Http\Controllers\DriverMessageController;
use App\Http\Controllers\SignatureController;
use App\Http\Controllers\VehicleInspectionController;
use App\Http\Controllers\VehicleSafetyHoldController;
use App\Http\Controllers\StationController;
use App\Http\Controllers\BulkImportController;
use App\Http\Controllers\LiveTrackingController;
use App\Http\Controllers\DocumentController;
use App\Http\Controllers\IncidentAdminController;
use App\Http\Controllers\AuditFileController;
use App\Http\Controllers\PricingConfigController;
use App\Http\Controllers\FinanceController;
use App\Http\Controllers\ShipmentRequestController;
use App\Http\Controllers\Api\AuthController as ApiAuthController;
use App\Http\Controllers\Api\QuoteController as ApiQuoteController;
use App\Http\Controllers\Api\Driver\DashboardController;
use App\Http\Controllers\Api\Driver\DeviceTokenController;
use App\Http\Controllers\Api\Driver\DriverAuthController;
use App\Http\Controllers\Api\Driver\IdentityController;
use App\Http\Controllers\Api\Driver\IncidentController;
use App\Http\Controllers\Api\Driver\LocationController;
use App\Http\Controllers\Api\Driver\PayrollController;
use App\Http\Controllers\Api\Driver\RouteController;
use App\Http\Controllers\Api\Driver\ShiftController;
use App\Http\Controllers\Api\Driver\ShipmentController as DriverShipmentController;
use App\Http\Controllers\Api\Driver\StopController;
use App\Http\Controllers\Api\Driver\ManifestController as DriverManifestController;
use App\Http\Controllers\ManifestController;
use App\Http\Controllers\TransferRequestController;
use App\Http\Controllers\Hub\ManifestController as HubManifestController;
use App\Http\Controllers\LegalDocumentController;
use App\Http\Controllers\CompanyController;
use App\Http\Controllers\ContractController;
use App\Http\Controllers\PaymentController;
use App\Http\Controllers\StripeWebhookController;

/*
|--------------------------------------------------------------------------
| API Routes
|--------------------------------------------------------------------------
|
| Here is where you can register API routes for your application. These
| routes are loaded by the RouteServiceProvider and all of them will
| be assigned to the "api" middleware group. Make something great!
|
*/

// Public routes (throttled: credentials, reset and mail-sending endpoints)
Route::post('/register', [AuthController::class, 'register'])->middleware('throttle:10,1');
Route::post('/login', [AuthController::class, 'login'])->middleware('throttle:10,1');
Route::post('/verify-code', [AuthController::class, 'verifyCode'])->middleware('throttle:10,1');
Route::post('/verify-phone', [AuthController::class, 'verifyPhone'])->middleware('throttle:10,1');
Route::post('/forgot-password', [AuthController::class, 'forgotPassword'])->middleware('throttle:5,1');
Route::post('/verify-reset-token', [AuthController::class, 'verifyResetToken'])->middleware('throttle:10,1');
Route::post('/reset-password', [AuthController::class, 'resetPassword'])->middleware('throttle:5,1');

// Public contact form
Route::post('/contact', [ContactController::class, 'store'])->middleware('throttle:5,1');

// Stripe webhook (firma verificada, sin auth)
Route::post('/webhooks/stripe', [StripeWebhookController::class, 'handle']);

// Protected routes
// Webhooks del hardware de lockers (auth por X-Locker-Token, no sanctum).
Route::post('/lockers/webhook', [App\Http\Controllers\LockerWebhookController::class, 'handle']);

Route::middleware('auth:sanctum')->group(function () {
    Route::get('/user', [AuthController::class, 'me']);
    Route::post('/logout', [AuthController::class, 'logout']);
    Route::put('/user/password', [AuthController::class, 'changePassword']);
    Route::get('/alerts', [AlertController::class, 'index'])->middleware('permission:reports.view_ops');
    Route::get('/notifications', [AlertController::class, 'mine']);
    Route::post('/notifications/{id}/read', [AlertController::class, 'markRead']);
    Route::get('/legal-documents/{type}/active', [LegalDocumentController::class, 'active']);
    Route::get('/drivers', [DriverController::class, 'index'])->middleware('permission:drivers.manage');
    Route::post('/drivers', [DriverController::class, 'store'])->middleware('permission:drivers.manage');
    Route::patch('/drivers/{user}', [DriverController::class, 'update'])->middleware('permission:drivers.manage');
    Route::get('/driver-locations/live', [LiveTrackingController::class, 'index'])->middleware('permission:drivers.manage');
    Route::get('/dispatch-board', [DispatchBoardController::class, 'index'])->middleware('permission:drivers.manage');
    Route::get('/vehicle-inspections', [VehicleInspectionController::class, 'opsIndex'])->middleware('permission:drivers.manage');
    Route::get('/post-trip-reports', [PostTripReportController::class, 'opsIndex'])->middleware('permission:drivers.manage');
    Route::get('/custody-sessions', [CustodySessionController::class, 'opsIndex'])->middleware('permission:drivers.manage');
    Route::post('/custody-sessions/{session}/manual-release', [CustodySessionController::class, 'manualRelease'])->middleware('permission:drivers.manage');
    Route::get('/shift-reports', [ShiftReportController::class, 'index'])->middleware('permission:drivers.manage');
    Route::get('/shift-reports/{shiftReport}', [ShiftReportController::class, 'show'])->middleware('permission:drivers.manage');
    Route::get('/shift-reports/{shiftReport}/export', [ShiftReportController::class, 'export'])->middleware('permission:drivers.manage');
    Route::get('/audit-trail', [AuditTrailController::class, 'index'])->middleware('permission:audit.view_limited|drivers.manage');
    Route::get('/driver-messages/threads', [DriverMessageController::class, 'threads'])->middleware('permission:drivers.manage');
    Route::get('/drivers/{user}/messages', [DriverMessageController::class, 'opsThread'])->middleware('permission:drivers.manage');
    Route::post('/drivers/{user}/messages', [DriverMessageController::class, 'opsStore'])->middleware('permission:drivers.manage');
    Route::post('/drivers/{user}/messages/read-all', [DriverMessageController::class, 'opsMarkRead'])->middleware('permission:drivers.manage');
    Route::get('/vehicle-inspections/{inspection}', [VehicleInspectionController::class, 'opsShow'])->middleware('permission:drivers.manage');
    Route::prefix('company-vehicles')->middleware('permission:drivers.manage')->group(function () {
        Route::get('/types', [CompanyVehicleController::class, 'types']);
        Route::get('/', [CompanyVehicleController::class, 'index']);
        Route::post('/', [CompanyVehicleController::class, 'store']);
        Route::put('/{companyVehicle}', [CompanyVehicleController::class, 'update']);
        Route::delete('/{companyVehicle}', [CompanyVehicleController::class, 'destroy']);
    });
    Route::prefix('stations')->middleware('permission:drivers.manage')->group(function () {
        Route::get('/', [StationController::class, 'index']);
        Route::post('/', [StationController::class, 'store']);
        Route::put('/{station}', [StationController::class, 'update']);
        Route::delete('/{station}', [StationController::class, 'destroy']);
        Route::post('/{station}/compartments', [CompartmentController::class, 'store']);
    });
    Route::put('/compartments/{compartment}', [CompartmentController::class, 'update'])->middleware('permission:drivers.manage');
    Route::delete('/compartments/{compartment}', [CompartmentController::class, 'destroy'])->middleware('permission:drivers.manage');
    Route::post('/compartments/{compartment}/access-codes', [AccessCodeController::class, 'store'])->middleware('permission:drivers.manage');
    Route::delete('/compartments/{compartment}/access-codes', [AccessCodeController::class, 'destroy'])->middleware('permission:drivers.manage');
    Route::patch('/vehicles/{vehicle}/safety-hold', [VehicleSafetyHoldController::class, 'update'])->middleware('permission:drivers.manage');
    Route::get('/documents/pending', [DocumentController::class, 'pending'])->middleware('permission:drivers.manage');
    Route::post('/documents/{document}/review', [DocumentController::class, 'review'])->middleware('permission:drivers.manage');
    Route::get('/incidents', [IncidentAdminController::class, 'index'])->middleware('permission:incidents.view');
    Route::post('/incidents', [IncidentAdminController::class, 'store'])->middleware('permission:incidents.edit');
    Route::patch('/incidents/{incident}/status', [IncidentAdminController::class, 'updateStatus'])->middleware('permission:incidents.edit');

    // Audit complementary files
    Route::prefix('audit-files')->middleware('permission:audit.view_limited')->group(function () {
        Route::get('/', [AuditFileController::class, 'index']);
        Route::post('/', [AuditFileController::class, 'store']);
        Route::delete('/{auditFile}', [AuditFileController::class, 'destroy']);
    });

    // Finance portal
    Route::get('/finance/overview', [FinanceController::class, 'overview'])->middleware('permission:finance.view');
    Route::get('/finance/client-payments', [FinanceController::class, 'clientPayments'])->middleware('permission:finance.view');
    Route::post('/finance/shipments/{shipment}/payment', [FinanceController::class, 'reviewPayment'])->middleware('permission:finance.edit');

    // Pricing / calculation config
    Route::get('/pricing-config', [PricingConfigController::class, 'show']);
    Route::post('/pricing-config/quote', [PricingConfigController::class, 'quote']);
    Route::put('/pricing-config', [PricingConfigController::class, 'update'])->middleware('permission:pricing.edit');

    // Address Management Routes
    Route::prefix('addresses')->group(function () {
        Route::get('/', [AddressController::class, 'index']);
        Route::post('/', [AddressController::class, 'store']);
        Route::get('/{address}', [AddressController::class, 'show']);
        Route::put('/{address}', [AddressController::class, 'update']);
        Route::delete('/{address}', [AddressController::class, 'destroy']);
    });

    // Support Tickets Routes
    Route::prefix('support')->group(function () {
        Route::post('/', [SupportController::class, 'store']);
        Route::get('/', [SupportController::class, 'index']);
        Route::get('/{ticket}', [SupportController::class, 'show']);
        Route::put('/{ticket}', [SupportController::class, 'update']);
    });

    // User Management Routes
    Route::prefix('users')->group(function () {
        Route::post('/', [UserController::class, 'store'])->middleware('permission:users.create');
        Route::get('/', [UserController::class, 'index']);
        Route::get('/clients', [UserController::class, 'clients'])->middleware('permission:drivers.manage');
        Route::get('/{id}', [UserController::class, 'show']);
        Route::put('/{id}', [UserController::class, 'update']);
        Route::patch('/{id}/status', [UserController::class, 'updateStatus'])->middleware('permission:users.block');
        Route::delete('/{id}', [UserController::class, 'destroy']);
    });

    // Role Management Routes
    Route::prefix('roles')->group(function () {
        Route::get('/', [RoleController::class, 'index'])->middleware('permission:roles.view');
        Route::get('/{id}', [RoleController::class, 'show'])->middleware('permission:roles.view');
        Route::post('/', [RoleController::class, 'store'])->middleware('permission:roles.create');
        Route::put('/{id}', [RoleController::class, 'update'])->middleware('permission:roles.edit');
        Route::delete('/{id}', [RoleController::class, 'destroy'])->middleware('permission:roles.delete');
        Route::post('/{roleId}/permissions', [RoleController::class, 'addPermission'])->middleware('permission:roles.edit');
        Route::delete('/{roleId}/permissions/{permissionId}', [RoleController::class, 'removePermission'])->middleware('permission:roles.edit');
    });

    // Permission Management Routes
    Route::prefix('permissions')->group(function () {
        Route::get('/', [PermissionController::class, 'index'])->middleware('permission:permissions.view');
        Route::get('/{id}', [PermissionController::class, 'show'])->middleware('permission:permissions.view');
        Route::get('/module/{module}', [PermissionController::class, 'getByModule'])->middleware('permission:permissions.view');
        Route::post('/', [PermissionController::class, 'store'])->middleware('permission:permissions.create');
        Route::put('/{id}', [PermissionController::class, 'update'])->middleware('permission:permissions.edit');
        Route::delete('/{id}', [PermissionController::class, 'destroy'])->middleware('permission:permissions.delete');
    });

    // Zone Management Routes
    Route::prefix('zones')->group(function () {
        Route::get('/', [ZoneController::class, 'index']);
        Route::get('/{id}', [ZoneController::class, 'show']);
        Route::post('/', [ZoneController::class, 'store'])->middleware('permission:zones.manage');
        Route::put('/{id}', [ZoneController::class, 'update'])->middleware('permission:zones.manage');
        Route::delete('/{id}', [ZoneController::class, 'destroy'])->middleware('permission:zones.manage');
    });

    // Quote Management Routes
    Route::prefix('quotes')->group(function () {
        Route::get('/', [QuoteController::class, 'index']);
        Route::get('/mine', [ApiQuoteController::class, 'index']);
        Route::post('/', [QuoteController::class, 'store']);
        Route::get('/pending-count', [QuoteController::class, 'pendingCount']);
        Route::patch('/{quote}/status', [QuoteController::class, 'updateStatus']);
    });

    // Contract companies: admin/finance management
    Route::prefix('contracts')->group(function () {
        Route::get('/', [ContractController::class, 'index'])->middleware('permission:users.view');
        Route::post('/', [ContractController::class, 'store'])->middleware('permission:users.create');
        Route::patch('/{contract}', [ContractController::class, 'update'])->middleware('permission:users.edit');
        Route::post('/{contract}/approve', [ContractController::class, 'approve'])->middleware('permission:users.edit');
        Route::post('/{contract}/reject', [ContractController::class, 'reject'])->middleware('permission:users.edit');
        Route::post('/{contract}/add-quota', [ContractController::class, 'addQuota'])->middleware('permission:users.edit');
    });

    // Carga masiva de envíos (normalización con IA + lotes)
    Route::post('/bulk-import/parse', [BulkImportController::class, 'parse']);
    Route::post('/bulk-imports', [BulkImportController::class, 'store']);
    Route::patch('/bulk-imports/{bulkImport}', [BulkImportController::class, 'update']);
    Route::get('/bulk-imports', [BulkImportController::class, 'index']);
    Route::post('/bulk-imports/{bulkImport}/manifest', [BulkImportController::class, 'manifest'])->middleware('permission:manifests.manage');

    // Pagos con tarjeta (Stripe PaymentIntent)
    Route::post('/payments/intent', [PaymentController::class, 'createIntent']);
    Route::post('/payments/paypal/order', [PaymentController::class, 'createPayPalOrder']);

    // Company self-service: executive contract state/request + team agents
    Route::prefix('company')->group(function () {
        Route::get('/', [CompanyController::class, 'show']);
        Route::post('/contract-request', [CompanyController::class, 'requestContract']);
        Route::post('/team/invite', [CompanyController::class, 'invite']);
        Route::patch('/team/{member}/status', [CompanyController::class, 'setMemberStatus']);
        Route::delete('/team/{member}', [CompanyController::class, 'removeMember']);
        Route::delete('/invitations/{invitation}', [CompanyController::class, 'cancelInvitation']);
    });

    // Shipment Management Routes
    Route::prefix('shipments')->group(function () {
        Route::get('/requests/list', [ShipmentRequestController::class, 'index'])->middleware('permission:dispatch.manage');
        Route::get('/requests/pending-count', [ShipmentRequestController::class, 'pendingCount'])->middleware('permission:dispatch.manage');
        Route::get('/returns/pending-count', [ShipmentController::class, 'returnsPendingCount']);
        Route::get('/unmanifested-count', [ShipmentController::class, 'unmanifestedCount'])->middleware('permission:manifests.view');
        Route::patch('/requests/{shipmentRequest}', [ShipmentRequestController::class, 'updateStatus'])->middleware('permission:dispatch.manage');

        Route::get('/', [ShipmentController::class, 'index']);
        Route::post('/', [ShipmentController::class, 'store']);
        Route::post('/{shipment}/cancel', [ShipmentController::class, 'cancel']);
        Route::post('/{shipment}/return-review', [ShipmentController::class, 'returnReview']);
        Route::post('/{shipment}/return-process', [ShipmentController::class, 'returnProcess']);
        Route::get('/{shipment}/driver-location', [ShipmentController::class, 'driverLocation']);
        Route::get('/{id}', [ShipmentController::class, 'show']);
        Route::put('/{id}', [ShipmentController::class, 'update']);
        Route::patch('/{shipment}/driver', [ShipmentController::class, 'assignDriver']);
        Route::delete('/{id}', [ShipmentController::class, 'destroy']);
    });

    // Proxy de mapas para el panel (mismo fallback Google→OSRM/Nominatim
    // que usa la app del chofer; no requiere key de Maps en el navegador).
    Route::prefix('geo')->group(function () {
        Route::get('/directions', [LocationController::class, 'directions']);
        Route::get('/geocode', [LocationController::class, 'geocode']);
    });

    // Manifest Management Routes (Gestión de Manifiestos)
    Route::prefix('manifests')->group(function () {
        Route::get('/', [ManifestController::class, 'index'])->middleware('permission:manifests.view');
        Route::post('/', [ManifestController::class, 'store'])->middleware('permission:manifests.manage');
        Route::get('/{manifest}', [ManifestController::class, 'show'])->middleware('permission:manifests.view');
        Route::patch('/{manifest}/assignment', [ManifestController::class, 'assign'])->middleware('permission:manifests.manage');
        Route::put('/{manifest}/stops', [ManifestController::class, 'updateStops'])->middleware('permission:manifests.manage');
    });

    // Ajustes/diferencias de manifiesto (operations + finanzas)
    Route::middleware('permission:manifests.view')->group(function () {
        Route::get('/manifest-adjustments', [ManifestController::class, 'adjustments']);
    });

    // Transfer requests (traspasos) — mesa de tráfico
    Route::prefix('transfer-requests')->group(function () {
        Route::get('/', [TransferRequestController::class, 'index'])->middleware('permission:manifests.view');
        Route::post('/{transferRequest}/resolve', [TransferRequestController::class, 'resolve'])->middleware('permission:manifests.manage');
    });

    // DCU-08 Hub y almacén: recepción/despacho contra manifiesto + ajustes
    Route::prefix('hub')->group(function () {
        Route::get('/manifests', [HubManifestController::class, 'index'])->middleware('permission:hub.view');
        Route::get('/manifests/{manifest}', [HubManifestController::class, 'show'])->middleware('permission:hub.view');
        Route::post('/manifests/{manifest}/scan', [HubManifestController::class, 'scan'])->middleware('permission:hub.manage');
        Route::post('/manifests/{manifest}/receive', [HubManifestController::class, 'receive'])->middleware('permission:hub.manage');
        Route::post('/manifests/{manifest}/dispatch', [HubManifestController::class, 'dispatchManifest'])->middleware('permission:hub.manage');
        Route::post('/manifests/{manifest}/deliver-scan', [HubManifestController::class, 'deliverScan'])->middleware('permission:hub.manage');
        Route::post('/manifests/{manifest}/adjustments', [HubManifestController::class, 'storeAdjustment'])->middleware('permission:hub.manage');
        Route::post('/adjustments/{adjustment}/resolve', [HubManifestController::class, 'resolveAdjustment'])->middleware('permission:hub.manage|hub.adjustments.approve');
        Route::get('/my-scans', [HubManifestController::class, 'myScans'])->middleware('permission:hub.view');
    });
});

// User Invitation Routes — verify/accept are public (the invitee has no
// account yet); the management endpoints require users.create so invite
// tokens, pending invites and outbound mail are not publicly reachable.
Route::prefix('invitations')->group(function () {
    Route::post('/verify', [UserInvitationController::class, 'verifyToken'])->middleware('throttle:20,1');
    Route::post('/accept', [UserInvitationController::class, 'acceptInvitation'])->middleware('throttle:10,1');

    Route::middleware('auth:sanctum')->group(function () {
        Route::post('/send', [UserInvitationController::class, 'sendInvitation'])->middleware('permission:users.create');
        Route::post('/bulk', [UserInvitationController::class, 'sendBulkInvitations'])->middleware('permission:users.create');
        Route::get('/pending', [UserInvitationController::class, 'getPendingInvitations'])->middleware('permission:users.create');
        Route::post('/resend', [UserInvitationController::class, 'resendInvitation'])->middleware('permission:users.create');
    });
});

// -----------------------------------------------------------------------
// Flutter App Routes (Api namespace - customer facing)
// -----------------------------------------------------------------------
Route::prefix('app')->group(function () {
    Route::post('/register', [ApiAuthController::class, 'register'])->middleware('throttle:10,1');
    Route::post('/login', [ApiAuthController::class, 'login'])->middleware('throttle:10,1');
    Route::post('/forgot-password', [ApiAuthController::class, 'forgot'])->middleware('throttle:5,1');
    Route::post('/reset-password', [ApiAuthController::class, 'reset'])->middleware('throttle:5,1');

    Route::post('/quotes', [ApiQuoteController::class, 'store'])->middleware('throttle:20,1');
    Route::get('/quotes/track/{tracking_code}', [ApiQuoteController::class, 'track'])->middleware('throttle:60,1');
    // Public tracking: status, receiver name and dates — no photos,
    // signatures or locations.
    Route::get('/shipments/track/{tracking_number}', function ($tracking) {
        $s = \App\Models\Shipment::with('manifestDetail.manifest', 'stop')->where('tracking_number', $tracking)->first();
        if (!$s) {
            return response()->json(['success' => false, 'message' => 'not_found'], 404);
        }
        return response()->json([
            'success' => true,
            'shipment' => [
                'tracking_number' => $s->tracking_number,
                'status' => $s->status,
                'created_at' => $s->created_at,
                'updated_at' => $s->updated_at,
                'delivered_at' => $s->delivered_at ?? $s->manifestDetail?->visited_at,
                'received_by' => $s->stop?->received_by,
                'route_type' => $s->manifestDetail?->manifest?->route_type,
            ],
        ]);
    })->middleware('throttle:60,1');

    Route::middleware('auth:sanctum')->group(function () {
        Route::get('/user', [ApiAuthController::class, 'user']);
        Route::post('/logout', [ApiAuthController::class, 'logout']);

        Route::get('/quotes', [ApiQuoteController::class, 'index']);
        Route::get('/quotes/pending-count', [ApiQuoteController::class, 'pendingCount']);
        Route::get('/quotes/{quote}', [ApiQuoteController::class, 'show']);
        Route::post('/quotes/{quote}/viewed', [ApiQuoteController::class, 'markViewed']);
        Route::patch('/quotes/{quote}/status', [ApiQuoteController::class, 'updateStatus']);
    });
});

// -----------------------------------------------------------------------
// Driver app (tr3slog_driver_app)
// -----------------------------------------------------------------------
Route::prefix('driver')->group(function () {
    Route::post('/register', [DriverAuthController::class, 'register']);
    Route::post('/login', [DriverAuthController::class, 'login']);

    Route::middleware(['auth:sanctum', 'driver'])->group(function () {
        Route::get('/me', [DriverAuthController::class, 'me']);
        Route::post('/logout', [DriverAuthController::class, 'logout']);
        Route::post('/check-in', [ShiftController::class, 'checkIn']);
        Route::post('/check-out', [ShiftController::class, 'checkOut']);
        Route::get('/access-codes/compartments', [AccessCodeController::class, 'compartments']);
        Route::post('/access-codes/verify', [AccessCodeController::class, 'verify']);
        Route::get('/custody-sessions', [CustodySessionController::class, 'index']);
        Route::post('/custody-sessions', [CustodySessionController::class, 'store']);
        Route::post('/custody-sessions/{session}/events', [CustodySessionController::class, 'event']);
        Route::post('/custody-sessions/{session}/return-code', [CustodySessionController::class, 'returnCode']);
        Route::get('/post-trip-reports', [PostTripReportController::class, 'index']);
        Route::post('/post-trip-reports', [PostTripReportController::class, 'store']);
        Route::get('/signatures', [SignatureController::class, 'index']);
        Route::post('/signatures', [SignatureController::class, 'store']);
        Route::get('/inspections', [VehicleInspectionController::class, 'index']);
        Route::get('/messages', [DriverMessageController::class, 'index']);
        Route::post('/messages', [DriverMessageController::class, 'store']);
        Route::post('/messages/read-all', [DriverMessageController::class, 'markRead']);
        Route::get('/inspections/status', [VehicleInspectionController::class, 'status']);
        Route::post('/inspections', [VehicleInspectionController::class, 'store']);
        Route::post('/device-token', [DeviceTokenController::class, 'store']);
        Route::delete('/device-token', [DeviceTokenController::class, 'destroy']);
        Route::post('/location', [LocationController::class, 'store']);
        Route::get('/directions', [LocationController::class, 'directions']);
        Route::get('/geocode', [LocationController::class, 'geocode']);

        Route::get('/identity', [IdentityController::class, 'show']);
        Route::post('/identity', [IdentityController::class, 'store']);

        Route::get('/dashboard', [DashboardController::class, 'index']);

        Route::get('/routes', [RouteController::class, 'index']);
        Route::get('/routes/{route}', [RouteController::class, 'show']);
        Route::post('/routes/{route}/start', [RouteController::class, 'start']);
        Route::post('/routes/{route}/complete', [RouteController::class, 'complete']);

        Route::get('/shipments', [DriverShipmentController::class, 'index']);
        Route::get('/shipments/{shipment}', [DriverShipmentController::class, 'show']);
        Route::post('/shipments/{shipment}/request', [DriverShipmentController::class, 'request']);
        Route::patch('/shipments/{shipment}/status', [DriverShipmentController::class, 'updateStatus']);

        Route::post('/stops/{stop}/confirm', [StopController::class, 'confirm']);
        Route::post('/stops/{stop}/fail', [StopController::class, 'fail']);

        // Manifiestos del chofer (ciclo completo + POD + traspasos)
        Route::get('/manifests', [DriverManifestController::class, 'index']);
        Route::get('/manifests/{manifest}', [DriverManifestController::class, 'show']);
        Route::post('/manifests/{manifest}/assignment-response', [DriverManifestController::class, 'respondAssignment']);
        Route::post('/manifests/{manifest}/start', [DriverManifestController::class, 'start']);
        Route::post('/manifests/{manifest}/deliveries', [DriverManifestController::class, 'deliver']);
        Route::post('/manifests/{manifest}/failures', [DriverManifestController::class, 'fail']);
        Route::post('/manifests/{manifest}/transfer-requests', [DriverManifestController::class, 'requestTransfer']);
        Route::post('/manifests/{manifest}/assistance-resolved', [DriverManifestController::class, 'resolveAssistance']);
        Route::post('/manifests/{manifest}/finalize', [DriverManifestController::class, 'finalize']);
        Route::get('/manifests/{manifest}/handover', [DriverManifestController::class, 'handoverStatus']);
        Route::post('/manifests/{manifest}/handover/scan', [DriverManifestController::class, 'handoverScan']);
        Route::post('/manifests/{manifest}/handover/close', [DriverManifestController::class, 'handoverClose']);
        Route::get('/manifests/{manifest}/load-check', [DriverManifestController::class, 'loadStatus']);
        Route::post('/manifests/{manifest}/load-scan', [DriverManifestController::class, 'loadScan']);

        Route::get('/incidents', [IncidentController::class, 'index']);
        Route::post('/incidents', [IncidentController::class, 'store']);

        Route::get('/payroll', [PayrollController::class, 'index']);
    });
});
