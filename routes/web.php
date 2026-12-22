<?php

use Illuminate\Support\Facades\Route;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\UserController;
use App\Http\Controllers\RoleController;
use App\Http\Controllers\PermissionController;
use App\Http\Controllers\DepartmentController;
use App\Http\Controllers\ApprovalWorkflowController;
use App\Http\Controllers\ApprovalRequestController;
use App\Http\Controllers\MasterItemController;
use App\Http\Controllers\ItemTypeController;
use App\Http\Controllers\ItemCategoryController;
use App\Http\Controllers\CommodityController;
use App\Http\Controllers\UnitController;
use App\Http\Controllers\ItemLookupController;
use App\Http\Controllers\SubmissionTypeController;
use App\Http\Controllers\ReportController;
use App\Http\Controllers\PurchasingProcessController;
use App\Http\Controllers\SupplierController;
use App\Http\Controllers\SupplierLookupController;
use App\Http\Controllers\SettingController;
use App\Http\Controllers\PurchasingItemController;
use App\Http\Controllers\ApprovalRequestItemController;
use App\Http\Controllers\ImportController;
use App\Http\Controllers\UserImportController;
use App\Http\Controllers\ReleaseRequestController;
use App\Http\Controllers\TechnicalSupportController;

/*
|--------------------------------------------------------------------------
| Web Routes
|--------------------------------------------------------------------------
|
| Here is where you can register web routes for your application. These
| routes are loaded by the RouteServiceProvider and all of them will be
| assigned to the "web" middleware group. Make something great!
|
*/

Route::get('/', function () {
    return redirect('/login');
});

    // Static print view for Identifikasi Kebutuhan form
    Route::get('approval-requests/formstatis', function () {
        return view('approval-requests.formstatis');
    })->name('approval-requests.formstatis');

    // Minimal input view for Identifikasi Kebutuhan form
    Route::get('approval-requests/formstatis-input', function () {
        return view('approval-requests.formstatis_input');
    })->name('approval-requests.formstatis-input');


// Authentication routes
Route::middleware('guest')->group(function () {
    Route::get('/login', [AuthController::class, 'showLogin'])->name('login');
    Route::post('/login', [AuthController::class, 'login']);
    Route::get('/register', [AuthController::class, 'showRegister'])->name('register');
    Route::post('/register', [AuthController::class, 'register']);
});

// SSO Routes
Route::get('/auth/sso/redirect', function (\Illuminate\Http\Request $request) {
    $state = \Illuminate\Support\Str::random(40);
    $request->session()->put('sso_state', $state);

    $query = http_build_query([
        'client_id' => config('services.sso.client_id'),
        'redirect_uri' => config('services.sso.redirect_uri'),
        'response_type' => 'code',
        'scope' => '',
        'state' => $state,
    ]);

    return redirect(rtrim((string) config('services.sso.base_url'), '/') . '/oauth/authorize?' . $query);
})->middleware('web')->name('auth.sso.redirect');

$ssoCallback = function (\Illuminate\Http\Request $request) {
    $expected = $request->session()->pull('sso_state');
    if ($request->filled('state') && $expected) {
        abort_unless(hash_equals($expected, (string) $request->state), 419, 'Invalid SSO state.');
    }

    $base = rtrim((string) config('services.sso.base_url'), '/');

    $tokenResponse = \Illuminate\Support\Facades\Http::asForm()
        ->acceptJson()
        ->post($base . '/oauth/token', [
            'grant_type' => 'authorization_code',
            'client_id' => config('services.sso.client_id'),
            'client_secret' => config('services.sso.client_secret'),
            'redirect_uri' => config('services.sso.redirect_uri'),
            'code' => $request->code,
        ]);

    if (! $tokenResponse->successful()) {
        $body = $tokenResponse->json();
        $errDetail = $body['error_description'] ?? $body['error'] ?? $body['message'] ?? ('HTTP ' . $tokenResponse->status());
        \Illuminate\Support\Facades\Log::error('SSO token exchange failed', ['status' => $tokenResponse->status(), 'body' => $body]);

        return redirect('/login')->withErrors(['sso' => 'Gagal mendapatkan token dari SSO: ' . $errDetail]);
    }

    $accessToken = $tokenResponse->json('access_token');

    try {
        $ssoUserResponse = \Illuminate\Support\Facades\Http::withToken($accessToken)
            ->acceptJson()
            ->get($base . '/api/user');
        $ssoUser = $ssoUserResponse->json('data') ?? $ssoUserResponse->json();
    } catch (\Throwable $e) {
        \Illuminate\Support\Facades\Log::error('SSO User Fetch Exception', ['message' => $e->getMessage()]);

        return redirect('/login')->withErrors(['sso' => 'Koneksi ke SSO gagal: ' . $e->getMessage()]);
    }

    if (empty($ssoUser['nik'])) {
        return redirect('/login')->withErrors(['sso' => 'Akun SSO belum memiliki NIK.']);
    }

    // Cocokkan user lokal: sso_id -> nik -> email
    $localUser = ! empty($ssoUser['id'])
        ? \App\Models\User::withTrashed()->where('sso_id', $ssoUser['id'])->first()
        : null;
    $localUser ??= \App\Models\User::withTrashed()->where('nik', $ssoUser['nik'])->first();
    $localUser ??= ! empty($ssoUser['email'])
        ? \App\Models\User::withTrashed()->where('email', $ssoUser['email'])->first()
        : null;

    $attributes = [
        'sso_id' => $ssoUser['id'] ?? $localUser?->sso_id,
        'sso_sync_version' => $ssoUser['sync_version'] ?? $localUser?->sso_sync_version,
        'sso_synced_at' => now(),
        'nik' => $ssoUser['nik'],
        'name' => $ssoUser['name'],
        'email' => $ssoUser['email'] ?: ($localUser->email ?? (\Illuminate\Support\Str::slug($ssoUser['nik']) . '@sso.local')),
        'username' => $ssoUser['username'] ?: ($localUser->username ?? $ssoUser['nik']),
    ];

    $ssoPassword = $ssoUser['password'] ?? null;
    if (is_string($ssoPassword) && $ssoPassword !== '') {
        $attributes['password'] = $ssoPassword;
    }

    if ($localUser) {
        if (method_exists($localUser, 'trashed') && $localUser->trashed()) {
            $localUser->restore();
        }
        $localUser->fill($attributes)->save();
    } else {
        // Role TIDAK diambil dari SSO: user baru mendapat role default lokal (SSO_DEFAULT_ROLE).
        $defaultRoleName = config('services.sso.default_role');
        if (is_string($defaultRoleName) && trim($defaultRoleName) !== '') {
            $defaultRole = \App\Models\Role::whereRaw('LOWER(name) = ?', [strtolower(trim($defaultRoleName))])->first()
                ?? \App\Models\Role::whereRaw('LOWER(display_name) = ?', [strtolower(trim($defaultRoleName))])->first();
            if ($defaultRole) {
                $attributes['role_id'] = $defaultRole->id;
            }
        }
        $attributes['password'] = $attributes['password'] ?? bcrypt(\Illuminate\Support\Str::random(32));
        $localUser = \App\Models\User::create($attributes);
    }

    // User lama tanpa role: beri role default lokal. Role user lama tidak pernah diubah (K1).
    if (empty($localUser->role_id)) {
        $defaultRoleName = config('services.sso.default_role');
        if (is_string($defaultRoleName) && trim($defaultRoleName) !== '') {
            $defaultRole = \App\Models\Role::whereRaw('LOWER(name) = ?', [strtolower(trim($defaultRoleName))])->first()
                ?? \App\Models\Role::whereRaw('LOWER(display_name) = ?', [strtolower(trim($defaultRoleName))])->first();
            if ($defaultRole) {
                $localUser->forceFill(['role_id' => $defaultRole->id])->saveQuietly();
            }
        }
    }

    \Illuminate\Support\Facades\Auth::login($localUser, remember: true);
    $request->session()->regenerate();

    return redirect()->intended('/dashboard');
};

// Kompatibel dengan redirect URI lama (/auth/sso/callback) dan default main-sso (/auth/sso-callback)
Route::get('/auth/sso/callback', $ssoCallback)->middleware('web')->name('auth.sso.callback');
Route::get('/auth/sso-callback', $ssoCallback)->middleware('web');

// Protected routes
Route::middleware('auth')->group(function () {
    Route::get('/dashboard', [DashboardController::class, 'index'])->name('dashboard');
    Route::get('/profile', [\App\Http\Controllers\ProfileController::class, 'index'])->name('profile');
    Route::put('/profile/password', [\App\Http\Controllers\ProfileController::class, 'updatePassword'])->name('profile.password.update');
    Route::post('/logout', [AuthController::class, 'logout'])->name('logout');
    
    // User Management routes
    Route::middleware('permission:manage_users')->group(function () {
        Route::resource('users', UserController::class);
        Route::post('users/{user}/reset-password', [UserController::class, 'resetPassword'])
            ->name('users.password.reset');
        // User Import routes
        Route::get('users-import', [UserImportController::class, 'showImportForm'])->name('users.import');
        Route::post('users-import', [UserImportController::class, 'import'])->name('users.import.process');
        Route::get('users-import/template', [UserImportController::class, 'downloadTemplate'])->name('users.import.template');
    });

    // Role Management routes
    Route::middleware('permission:manage_roles')->group(function () {
        Route::resource('roles', RoleController::class);
    });

    // Permission Management routes
    Route::middleware('permission:manage_permissions')->group(function () {
        Route::resource('permissions', PermissionController::class);
    });

    // Department Management routes
    Route::middleware('permission:manage_departments')->group(function () {
        Route::resource('departments', DepartmentController::class);
        Route::post('departments/{department}/assign-user', [DepartmentController::class, 'assignUser'])->name('departments.assign-user');
        Route::delete('departments/{department}/remove-user/{user}', [DepartmentController::class, 'removeUser'])->name('departments.remove-user');
    });

    // Approval Workflow Management routes
    Route::middleware('permission:manage_workflows')->group(function () {
        Route::resource('approval-workflows', ApprovalWorkflowController::class);
        Route::patch('approval-workflows/{approvalWorkflow}/toggle-status', [ApprovalWorkflowController::class, 'toggleStatus'])->name('approval-workflows.toggle-status');
    });

    // Approval Request routes with specific permissions
    Route::middleware('permission:view_all_approvals')->group(function () {
        Route::get('approval-requests', [ApprovalRequestController::class, 'index'])->name('approval-requests.index');
    });
    
    // Create request: all authenticated users (no permission gate).
    // Ownership checks for edit/update/destroy are enforced in ApprovalRequestController.
    Route::get('approval-requests/create', [ApprovalRequestController::class, 'create'])->name('approval-requests.create');
    Route::post('approval-requests', [ApprovalRequestController::class, 'store'])->name('approval-requests.store');

// Edit/update/delete: keep permission gate (plus controller ownership checks).
    Route::middleware('permission:manage_approvals|view_my_approvals')->group(function () {
        Route::get('approval-requests/{approvalRequest}/edit', [ApprovalRequestController::class, 'edit'])->name('approval-requests.edit');
        Route::put('approval-requests/{approvalRequest}', [ApprovalRequestController::class, 'update'])->name('approval-requests.update');
        Route::delete('approval-requests/{approvalRequest}', [ApprovalRequestController::class, 'destroy'])->name('approval-requests.destroy');
    });
    
    // Per-item approval actions (NEW)
    Route::middleware('permission:approval')->group(function () {
        Route::post('approval-requests/{approvalRequest}/items/{item}/approve', [\App\Http\Controllers\ApprovalItemApprovalController::class, 'approve'])->name('approval.items.approve');
        Route::post('approval-requests/{approvalRequest}/items/{item}/reject', [\App\Http\Controllers\ApprovalItemApprovalController::class, 'reject'])->name('approval.items.reject');
        Route::post('approval-requests/{approvalRequest}/items/{item}/set-pending', [\App\Http\Controllers\ApprovalItemApprovalController::class, 'setPending'])->name('approval.items.setPending');
        
        // Dynamic step insertion (NEW)
        Route::post('approval-items/{item}/insert-step', [\App\Http\Controllers\ApprovalItemStepController::class, 'insertStep'])->name('approval-items.insert-step');
        Route::post('approval-items/{item}/quick-insert-step', [\App\Http\Controllers\ApprovalItemStepController::class, 'quickInsertStep'])->name('approval-items.quick-insert-step');
        Route::delete('approval-steps/{step}/delete', [\App\Http\Controllers\ApprovalItemStepController::class, 'deleteStep'])->name('approval-steps.delete');
        
        // Simplified approval action (single endpoint for approve/reject)
        Route::post('approval-requests/approve-item', [ApprovalRequestController::class, 'approveItem'])->name('approval-requests.approve-item');
    });
    
    // Cancel request (keep at request level)
    Route::middleware('permission:manage_approvals|view_my_approvals')->group(function () {
        Route::post('approval-requests/{approvalRequest}/cancel', [ApprovalRequestController::class, 'cancel'])->name('approval-requests.cancel');
    });
    
    // Show approval request item (NEW per-item details)
    Route::get('approval-items/{approvalItem}', [ApprovalRequestItemController::class, 'show'])->name('approval-items.show');

    // User-specific approval routes
    Route::middleware('permission:view_my_approvals')->group(function () {
        Route::get('my-requests', [ApprovalRequestController::class, 'myRequests'])->name('approval-requests.my-requests');
    });
    
    Route::middleware('permission:approval')->group(function () {
        Route::get('pending-approvals', [ApprovalRequestController::class, 'pendingApprovals'])->name('approval-requests.pending-approvals');
    });

    // Master Items Management routes
    Route::middleware('permission:manage_items')->group(function () {
        Route::resource('master-items', MasterItemController::class);
        Route::resource('item-types', ItemTypeController::class);
        Route::resource('item-categories', ItemCategoryController::class);
        Route::resource('commodities', CommodityController::class);
        Route::resource('units', UnitController::class);
    });

    Route::middleware('permission:manage_submission_types')->group(function () {
        Route::resource('submission-types', SubmissionTypeController::class)->except(['show', 'create', 'edit']);
    });

    // Suppliers Management routes
    Route::middleware('permission:manage_suppliers')->group(function () {
        Route::resource('suppliers', SupplierController::class);
    });



    // Release Requests routes (for viewing items in release phase)
    // Release Requests routes (for viewing items in release phase)
    Route::middleware('permission:view_release_requests')->group(function () {
        Route::get('release-requests', [ReleaseRequestController::class, 'index'])->name('release-requests.index');
    });
    
    Route::middleware('permission:view_pending_release')->group(function () {
        Route::get('release-requests/my-pending', [ReleaseRequestController::class, 'myPendingReleases'])->name('release-requests.my-pending');
        Route::post('release-requests/{item}/approve', [ReleaseRequestController::class, 'approve'])->name('release-requests.approve');
        Route::post('release-requests/{item}/reject', [ReleaseRequestController::class, 'reject'])->name('release-requests.reject');
    });

    // Technical Support Categories
    Route::middleware('permission:manage_settings')->group(function () {
        Route::resource('ts-categories', \App\Http\Controllers\TsCategoryController::class);
    });

    // Technical Support routes
    Route::middleware('permission:access_technical_support')->prefix('technical-support')->name('technical-support.')->group(function () {
        Route::get('/', [TechnicalSupportController::class, 'index'])->name('index');
        Route::get('/{item}', [TechnicalSupportController::class, 'show'])->name('show');
        Route::put('/{item}', [TechnicalSupportController::class, 'update'])->name('update');
    });


    
    // Reports (Process Purchasing)
    // Reports (Process Purchasing)
    Route::middleware('permission:view_process_purchasing')->group(function () {
        Route::get('reports/approval-requests', [ReportController::class, 'approvalRequests'])->name('reports.approval-requests');
    });

    Route::middleware('permission:process_purchasing_item|manage_vendor')->group(function () {
        // Report Purchasing process page (server-rendered)
        Route::get('reports/approval-requests/process-purchasing', [PurchasingProcessController::class, 'processPurchasing'])
            ->name('reports.approval-requests.process-purchasing');
        // Set received date for approval request (tanggal diterima)
        Route::post('approval-requests/{approvalRequest}/received-date', [\App\Http\Controllers\ApprovalRequestController::class, 'setReceivedDate'])
            ->name('approval-requests.set-received-date');
        
        // Purchasing API endpoints
        Route::post('purchasing/items/{purchasingItem}/receive-doc-benchmark', [PurchasingProcessController::class, 'receiveDocAndBenchmarking'])
            ->name('purchasing.items.receive-doc-benchmark');
        Route::post('purchasing/items/{purchasingItem}/trial', [PurchasingProcessController::class, 'saveTrial'])
            ->name('purchasing.items.trial');
        Route::post('purchasing/items/{purchasingItem}/invoice-grn-done', [PurchasingProcessController::class, 'invoiceGrnDone'])
            ->name('purchasing.items.invoice-grn-done');
        Route::post('purchasing/items/{purchasingItem}/po', [PurchasingProcessController::class, 'issuePO'])
            ->name('purchasing.items.po');
        Route::post('purchasing/items/{purchasingItem}/grn', [PurchasingProcessController::class, 'receiveGRN'])
            ->name('purchasing.items.grn');
        Route::post('purchasing/items/{purchasingItem}/done', [PurchasingProcessController::class, 'markDone'])
            ->name('purchasing.items.done');
        Route::post('purchasing/items/{purchasingItem}/invoice', [PurchasingProcessController::class, 'saveInvoice'])
            ->name('purchasing.items.invoice');
        Route::delete('purchasing/items/{purchasingItem}', [PurchasingProcessController::class, 'deletePurchasingItem'])
            ->name('purchasing.items.delete');
    });
    
    // Standalone vendor form page + vendor actions (permission checked in controller to allow OR logic)
    Route::post('purchasing/items/{purchasingItem}/benchmarking', [PurchasingProcessController::class, 'saveBenchmarking'])
        ->name('purchasing.items.benchmarking');
    Route::post('purchasing/items/{purchasingItem}/preferred', [PurchasingProcessController::class, 'selectPreferred'])
        ->name('purchasing.items.preferred');
    Route::get('purchasing/items/{purchasingItem}/vendor', [PurchasingProcessController::class, 'vendorForm'])
        ->name('purchasing.items.vendor');
    
    // Export route for reports
    Route::middleware('permission:view_process_purchasing')->group(function () {
        Route::get('reports/approval-requests/export', [\App\Http\Controllers\ReportController::class, 'exportApprovalRequests'])
            ->name('reports.approval-requests.export');
    });

    // (Removed) item-centric routes to avoid introducing new indexes/views per request

    // API routes for AJAX requests
    Route::get('ajax/workflows/{workflow}/steps', [ApprovalWorkflowController::class, 'getSteps'])->name('api.workflows.steps');
    Route::get('ajax/master-items/by-type/{typeId}', [MasterItemController::class, 'getByType'])->name('api.master-items.by-type');
    Route::get('ajax/master-items/by-category/{categoryId}', [MasterItemController::class, 'getByCategory'])->name('api.master-items.by-category');
    Route::get('ajax/master-items/search', [MasterItemController::class, 'search'])->name('api.master-items.search');
    Route::get('ajax/approval-requests/master-items', [ApprovalRequestController::class, 'getMasterItems'])->name('api.approval-requests.master-items');
    Route::get('ajax/approval-requests/workflow-for-item-type/{itemTypeId}', [ApprovalRequestController::class, 'getWorkflowForItemType'])->name('api.approval-requests.workflow-for-item-type');
    // Generic item lookup endpoints (suggest and resolve/create)
    Route::get('ajax/items/suggest', [ItemLookupController::class, 'suggest'])->name('api.items.suggest');
    Route::post('ajax/items/resolve', [ItemLookupController::class, 'resolve'])->name('api.items.resolve');

    // Supplier lookup endpoints (web-session authenticated, used by blade forms)
    Route::get('ajax/suppliers/suggest', [SupplierLookupController::class, 'suggest'])->name('api.suppliers.suggest');
    Route::post('ajax/suppliers/resolve', [SupplierLookupController::class, 'resolve'])->name('api.suppliers.resolve');

    // Purchasing item lookup endpoints
    Route::get('ajax/purchasing/items/{purchasingItem}', [PurchasingProcessController::class, 'showPurchasingItemJson'])
        ->name('api.purchasing.items.show');
    Route::post('ajax/purchasing/items/resolve', [PurchasingProcessController::class, 'resolvePurchasingItemByRequestAndItem'])
        ->name('api.purchasing.items.resolve');
    // Filter options AJAX for reports page (lazy-load dropdowns)
    Route::get('ajax/reports/filter-options/{type}', [\App\Http\Controllers\ReportController::class, 'filterOptions'])
        ->name('api.reports.filter-options');
    // Purchasing Status details (JSON)
    Route::get('ajax/purchasing/status/{approvalRequest}', [PurchasingItemController::class, 'statusDetailsByRequest'])
        ->name('api.purchasing.status');
    
    // Approval step status details (JSON)
    Route::get('ajax/approval-requests/{approvalRequest}/step-status/{stepNumber}', [ApprovalRequestController::class, 'getStepStatus'])
        ->name('api.approval-requests.step-status');
    
    // File download routes
    Route::get('approval-items/{approvalItem}/attachments/{attachment}/download', [ApprovalRequestController::class, 'downloadAttachment'])->name('approval-requests.download-attachment');
    Route::get('approval-items/{approvalItem}/attachments/{attachment}/view', [ApprovalRequestController::class, 'viewAttachment'])->name('approval-requests.view-attachment');

    // FS Document routes (Flattened to match standard attachments)
    Route::get('approval-request-items/{item}/view-fs', [ApprovalRequestController::class, 'viewFsDocument'])->name('approval-requests.view-fs');
    Route::get('approval-request-items/{item}/download-fs', [ApprovalRequestController::class, 'downloadFsDocument'])->name('approval-requests.download-fs');

    // Step Attachment routes (lampiran yang diunggah saat approval step)
    Route::get('step-attachments/{attachment}/view', [ApprovalRequestController::class, 'viewStepAttachment'])->name('approval-requests.step-attachment.view');
    Route::get('step-attachments/{attachment}/download', [ApprovalRequestController::class, 'downloadStepAttachment'])->name('approval-requests.step-attachment.download');


    // -----------------------------------------------------------------------
    // Import Engine Routes
    // -----------------------------------------------------------------------
    Route::middleware('permission:manage_import')->prefix('import')->name('import.')->group(function () {
        Route::get('/',             [ImportController::class, 'index'])->name('index');
        Route::post('/upload',      [ImportController::class, 'upload'])->name('upload');
        Route::get('/mapping',      [ImportController::class, 'mapping'])->name('mapping');
        Route::post('/mapping',     [ImportController::class, 'saveMapping'])->name('save-mapping');
        Route::get('/preview',      [ImportController::class, 'preview'])->name('preview');
        Route::post('/run',         [ImportController::class, 'run'])->name('run');
        Route::get('/logs/{history}',    [ImportController::class, 'logs'])->name('logs');
        Route::get('/progress/{history}',[ImportController::class, 'progress'])->name('progress');
    });

    // -----------------------------------------------------------------------
    // CapEx Import Routes (Admin all-units + per-unit)
    // Shared mapping/preview/run accessible to both admin and unit users
    // MUST BE DEFINED BEFORE CapEx Admin Routes to prevent '{capex}' wildcard from catching 'import'
    // -----------------------------------------------------------------------
    Route::prefix('capex/import')->name('capex.import.')->group(function () {
        // Admin: import for all units
        Route::middleware('permission:manage_capex')->group(function () {
            Route::get('/',        [\App\Http\Controllers\CapexImportController::class, 'uploadFormAll'])->name('upload-form-all');
            Route::post('/upload', [\App\Http\Controllers\CapexImportController::class, 'uploadAll'])->name('upload-all');
        });

        // Per-unit import (admin or unit managers)
        Route::get('/unit/{capex}',        [\App\Http\Controllers\CapexImportController::class, 'uploadForm'])->name('upload-unit');
        Route::post('/unit/{capex}/upload', [\App\Http\Controllers\CapexImportController::class, 'upload'])->name('upload');

        // Shared steps (mapping, preview, run)
        Route::get('/mapping',    [\App\Http\Controllers\CapexImportController::class, 'mapping'])->name('mapping');
        Route::post('/mapping',   [\App\Http\Controllers\CapexImportController::class, 'saveMapping'])->name('save-mapping');
        Route::get('/preview',    [\App\Http\Controllers\CapexImportController::class, 'preview'])->name('preview');
        Route::post('/run',       [\App\Http\Controllers\CapexImportController::class, 'run'])->name('run');
    });

    // -----------------------------------------------------------------------
    // CapEx Admin Routes
    // -----------------------------------------------------------------------
    Route::middleware('permission:manage_capex')->prefix('capex')->name('capex.')->group(function () {
        Route::get('/',                    [\App\Http\Controllers\CapexController::class, 'index'])->name('index');
        Route::get('/create',              [\App\Http\Controllers\CapexController::class, 'create'])->name('create');
        Route::post('/',                   [\App\Http\Controllers\CapexController::class, 'store'])->name('store');
        Route::get('/{capex}',             [\App\Http\Controllers\CapexController::class, 'show'])->name('show');
        Route::get('/{capex}/edit',        [\App\Http\Controllers\CapexController::class, 'edit'])->name('edit');
        Route::patch('/{capex}',           [\App\Http\Controllers\CapexController::class, 'update'])->name('update');
        Route::delete('/{capex}',          [\App\Http\Controllers\CapexController::class, 'destroy'])->name('destroy');
        Route::post('/{capex}/items',      [\App\Http\Controllers\CapexController::class, 'storeItem'])->name('items.store');
        Route::patch('/items/{item}',      [\App\Http\Controllers\CapexController::class, 'updateItem'])->name('items.update');
        Route::delete('/items/{item}',     [\App\Http\Controllers\CapexController::class, 'destroyItem'])->name('items.destroy');
    });

    // Shared capex helper API (used by approval UI).
    // Must be available for both full capex admins and unit-level capex users.
    Route::middleware('permission:manage_capex_unit|manage_capex')
        ->prefix('capex')
        ->name('capex.')
        ->group(function () {
            Route::get('/api/available-items', [\App\Http\Controllers\CapexController::class, 'getAvailableItems'])
                ->name('api.available-items');
        });

    // -----------------------------------------------------------------------
    // CapEx Unit-Level CRUD (for department/unit users)
    // -----------------------------------------------------------------------
    Route::middleware('permission:manage_capex_unit|manage_capex')->prefix('unit/capex')->name('unit.capex.')->group(function () {
        Route::get('/',                  [\App\Http\Controllers\CapexUnitController::class, 'index'])->name('index');
        Route::get('/create',            [\App\Http\Controllers\CapexUnitController::class, 'create'])->name('create');
        Route::post('/',                 [\App\Http\Controllers\CapexUnitController::class, 'store'])->name('store');
        Route::get('/{item}/edit',       [\App\Http\Controllers\CapexUnitController::class, 'edit'])->name('edit');
        Route::patch('/{item}',          [\App\Http\Controllers\CapexUnitController::class, 'update'])->name('update');
        Route::delete('/{item}',         [\App\Http\Controllers\CapexUnitController::class, 'destroy'])->name('destroy');
    });
});

