<?php

use App\Http\Controllers\Auth\AuthController;
use App\Http\Controllers\BranchAdmin\ExpenseController;
use App\Http\Controllers\BranchAdmin\SalesController;
use App\Http\Controllers\Cashier\CashierController;
use App\Http\Controllers\Cashier\SaleController;
use App\Http\Controllers\Customer\InquiryController;
use App\Http\Controllers\Customer\NavigationController;
use App\Http\Controllers\Customer\NewsController;
use App\Http\Controllers\Customer\OrderController;
use App\Http\Controllers\Customer\ProductController;
use App\Http\Controllers\LiveCountsController;
use App\Http\Controllers\CustomerCare\CustomerController;
use App\Http\Controllers\CustomerCare\LoyalCustomerController;
use App\Http\Controllers\GraphicDesigner\BrandsController;
use App\Http\Controllers\ProfileController;
use App\Http\Controllers\Seller\SellerController;
use App\Http\Controllers\StockManager\BottleAccessoriesController;
use App\Http\Controllers\StockManager\NotificationController as StockManagerNotificationController;
use App\Http\Controllers\StockManager\StockManagerController;
use App\Http\Controllers\StockManager\StockTransferController;
use App\Http\Controllers\StockManager\UnitCostController;
use App\Http\Controllers\SuperAdmin\BackupController;
use App\Http\Controllers\SuperAdmin\BranchController;
use App\Http\Controllers\SuperAdmin\CashierApprovalController;
use App\Http\Controllers\SuperAdmin\DashboardController;
use App\Http\Controllers\SuperAdmin\NotificationController;
use App\Http\Controllers\SuperAdmin\ReportController;
use App\Http\Controllers\SuperAdmin\ReturnedStockController;
use App\Http\Controllers\SuperAdmin\SettingsController;
use App\Http\Controllers\SuperAdmin\StaffController;
use App\Services\CustomerService;
use App\Services\SupabaseService;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Illuminate\Support\Facades\Route;

// ========================
// PUBLIC / CUSTOMER ROUTES
// ========================
Route::get('/', function () {
    $categoryImages = [];
    foreach (['male', 'female', 'unisex', 'topwear', 'accessories'] as $cat) {
        $categoryImages[$cat] = collect();
    }
    try {
        $supabase = new SupabaseService;
        // Every active branch is shown. A branch used to be hidden here unless
        // its name contained kinondoni, mikocheni or dodoma, which meant a new
        // branch stayed invisible on the site until that list was edited.
        $branches = collect($supabase->query('branches', [
            'select' => 'id,name,address,latitude,longitude,is_active,profile_picture',
            'is_active' => 'eq.true',
            'order' => 'name.asc',
        ]))->map(fn ($b) => (object) $b)->values();

        $remarks = collect($supabase->query('inquiries', [
            'select' => 'email,subject,message,created_at',
            'is_featured' => 'eq.true',
            'order' => 'created_at.desc',
            'limit' => 6,
        ]))->map(fn ($r) => (object) $r);

        // Featured brands — the first 12 active brands (2 rows of 6)
        $featuredBrands = collect($supabase->query('brands', [
            'select' => 'id,name,logo_url',
            'is_active' => 'eq.true',
            'order' => 'name.asc',
            'limit' => 12,
        ]))->map(fn ($b) => (object) $b);

        // Product images per sex category, for the category-card slideshows
        $categoryProducts = collect($supabase->query('products', [
            'select' => 'category,sex_category,images:product_images(*)',
            'is_active' => 'eq.true',
            'order' => 'created_at.desc',
        ]));
        foreach ($categoryProducts as $p) {
            $cats = array_filter(array_map('trim', explode(',', strtolower((string) ($p['sex_category'] ?? '')))));
            $mainCategory = strtolower(trim((string) ($p['category'] ?? '')));
            if ($mainCategory !== '' && isset($categoryImages[$mainCategory])) {
                $cats[] = $mainCategory;
            }
            foreach (array_unique($cats) as $cat) {
                if (! isset($categoryImages[$cat])) {
                    continue;
                }
                foreach ($p['images'] ?? [] as $img) {
                    if (! empty($img['image_url'])) {
                        $categoryImages[$cat]->push($img['image_url']);
                    }
                }
            }
        }
    } catch (Exception $e) {
        $branches = collect();
        $remarks = collect();
        $featuredBrands = collect();
    }

    return view('home', compact('branches', 'remarks', 'categoryImages', 'featuredBrands'));
})->name('home');
Route::get('/brands', function () {
    $brands = [];
    try {
        $supabase = new SupabaseService;
        $brands = collect($supabase->query('brands', [
            'select' => 'id,name,logo_url',
            'is_active' => 'eq.true',
            'order' => 'name.asc',
        ]))->map(fn ($b) => (object) $b);
    } catch (Exception $e) {
        $brands = collect();
    }

    return view('customer.brands', compact('brands'));
})->name('customer.brands');
Route::get('/products', [ProductController::class, 'index'])->name('customer.products.index');
Route::get('/products/{product}', [ProductController::class, 'show'])->name('customer.products.show');
Route::get('/news', [NewsController::class, 'index'])->name('customer.news');
// One post, read whole — the list links every card here.
Route::get('/news/{post}', [NewsController::class, 'show'])->name('customer.news.show');
Route::post('/contact', [InquiryController::class, 'store'])->name('customer.contact.store');

// Customer Orders
// Customer invoice: only through the short-lived signed link shown on the
// customer's own tracked-order result. No staff session is involved.
Route::get('/invoice/order/{order}', [App\Http\Controllers\InvoiceController::class, 'customerOrder'])
    ->middleware('signed')
    ->name('invoices.public.order');

Route::prefix('orders')->name('customer.orders.')->group(function () {
    Route::get('/create', [OrderController::class, 'create'])->name('create');
    Route::post('/', [OrderController::class, 'store'])->name('store');
    // "Choose more products": park the selection in the cart and go shopping.
    Route::post('/cart', [OrderController::class, 'addToCart'])->name('cart.add');
    Route::post('/cart/remove', [OrderController::class, 'removeFromCart'])->name('cart.remove');
    Route::get('/track', [OrderController::class, 'track'])->name('track');
    Route::post('/track', [OrderController::class, 'trackByPhone'])->name('track-by-phone');
});

// Twende Dukani — Navigate to branch
Route::get('/twende-dukani/{branch}', [NavigationController::class, 'show'])->name('customer.twende-dukani');

// Customer search API (for sales). Customers are found by name or phone;
// a formatted phone query finds the canonical row saved by the create call.
Route::get('/api/customers/search', function (Request $request) {
    $q = trim((string) $request->q);
    if (mb_strlen($q) < 2) {
        return response()->json([]);
    }

    $rows = app(CustomerService::class)->search($q, 10);
    $payments = new \App\Services\Invoices\InvoicePaymentService(app(\App\Services\SupabaseService::class));

    // Each result says whether this customer is a Loyal Customer so the sale
    // form can offer CREATE BILL only for them. The backend re-checks it.
    return response()->json(array_map(function ($row) use ($payments) {
        $row['is_loyal'] = $payments->isLoyalCustomer($row['id'] ?? 0);
        return $row;
    }, is_array($rows) ? $rows : []));
})->name('api.customers.search');

// Create a customer, or return the one already holding this phone number.
// The phone is the identity: a different name never creates a duplicate.
Route::post('/api/customers', function (Request $request) {
    $validated = $request->validate([
        'name' => 'nullable|string|max:255',
        'phone' => 'nullable|string|max:32',
        'email' => 'nullable|email|max:255',
    ]);

    try {
        $result = app(CustomerService::class)->createOrRetrieve(
            $validated['name'] ?? null,
            $validated['phone'] ?? null,
            ['email' => $validated['email'] ?? null]
        );
    } catch (ValidationException $e) {
        return response()->json([
            'message' => collect($e->errors())->flatten()->first(),
            'errors' => $e->errors(),
        ], 422);
    } catch (\Throwable $e) {
        report($e);

        return response()->json([
            'message' => 'Could not save the customer. Please try again.',
        ], 500);
    }

    $payments = new \App\Services\Invoices\InvoicePaymentService(app(\App\Services\SupabaseService::class));
    if (is_array($result['customer'])) {
        $result['customer']['is_loyal'] = $payments->isLoyalCustomer($result['customer']['id'] ?? 0);
    }

    return response()->json([
        'message' => $result['duplicate']
            ? 'This phone number already exists. The existing customer has been retrieved.'
            : 'Customer successfully saved.',
        'duplicate' => $result['duplicate'],
        'customer' => $result['customer'],
    ]);
})->name('api.customers.store');

// ========================
// AUTH ROUTES
// ========================
Route::get('/logout', [AuthController::class, 'logout'])->name('logout');

Route::post('/verify-staff-access', [AuthController::class, 'verifyStaffAccess'])->name('verify-staff-access');

// The sign-in page is gated by the staff secret code inside
// showLoginForm(), not by `guest`. Leaving /login in the guest group meant
// an already-signed-in staff member who reached it was bounced to the
// landing page, and a member who had just re-entered the code could be sent
// away from the form they asked for. The flow the site promises — Staff
// Login → company secret code → the sign-in form, ready to use — now always
// completes.
Route::get('/login', [AuthController::class, 'showLoginForm'])->name('login');
Route::post('/login', [AuthController::class, 'login']);

Route::middleware('guest')->group(function () {
    // Registration — protected by staff access secret code
    Route::middleware('staff.access')->group(function () {
        Route::get('/register/super-admin', [AuthController::class, 'showSuperAdminRegistration'])->name('register.super-admin');
        Route::post('/register/super-admin', [AuthController::class, 'registerSuperAdmin']);
        Route::get('/register/branch-admin', [AuthController::class, 'showBranchAdminRegistration'])->name('register.branch-admin');
        Route::post('/register/branch-admin', [AuthController::class, 'registerBranchAdmin']);
        Route::get('/register/cashier', [AuthController::class, 'showCashierRegistration'])->name('register.cashier');
        Route::post('/register/cashier', [AuthController::class, 'registerCashier']);
        Route::get('/register/stock-manager', [AuthController::class, 'showStockManagerRegistration'])->name('register.stock-manager');
        Route::post('/register/stock-manager', [AuthController::class, 'registerStockManager']);
        Route::get('/register/customer-care', [AuthController::class, 'showCustomerCareRegistration'])->name('register.customer-care');
        Route::post('/register/customer-care', [AuthController::class, 'registerCustomerCare']);
        Route::get('/register/seller', [AuthController::class, 'showSellerRegistration'])->name('register.seller');
        Route::post('/register/seller', [AuthController::class, 'registerSeller']);
        Route::get('/register/graphic-designer', [AuthController::class, 'showGraphicDesignerRegistration'])->name('register.graphic-designer');
        Route::post('/register/graphic-designer', [AuthController::class, 'registerGraphicDesigner']);
    });

    // OTP
    Route::post('/verify-otp', [AuthController::class, 'verifyOtp'])->name('verify-otp');
    Route::post('/resend-otp', [AuthController::class, 'resendOtp'])->name('resend-otp');

    // Forgot / Reset Password
    Route::get('/forgot-password', [AuthController::class, 'showForgotPassword'])->name('password.forgot');
    Route::post('/forgot-password', [AuthController::class, 'sendPasswordResetOtp'])->name('password.email');
    Route::get('/reset-password', [AuthController::class, 'showPasswordResetForm'])->name('password.reset.form');
    Route::post('/reset-password', [AuthController::class, 'resetPassword'])->name('password.reset');
});

// ========================
// PROTECTED ROUTES
// Nightly database backup — every table to seed_<date>.sql, filed in Cloudinary
// next to the constant schema_<date>.sql (see DatabaseBackupService).
//
// It lives outside the auth group because the scheduler and cron services run
// with no session: a super admin may call it directly, and a cron service may
// call it with BACKUP_TRIGGER_TOKEN. With no token configured it is super admin
// only, which is the safe default.
Route::get('/backup/run', [BackupController::class, 'run'])->name('backup.run');

// ========================
Route::middleware(['auth', 'cashier.approved'])->group(function () {

    // Profile (all roles)
    // A member edits their own details here. Email and password are not
    // editable: both are the sign-in credentials the super admin sets on the
    // account, so they live on the staff detail page instead.
    // Invoices — one PDF per sale and per served order. The controller checks
    // the signed-in role against the transaction before anything is rendered.
    Route::get('/invoices/sales/{sale}', [App\Http\Controllers\InvoiceController::class, 'sale'])->name('invoices.sales');
    Route::get('/invoices/orders/{order}', [App\Http\Controllers\InvoiceController::class, 'order'])->name('invoices.orders');

    // PAY INVOICE — record a single or split payment against an invoice.
    Route::get('/invoices/sales/{sale}/pay', [App\Http\Controllers\InvoicePaymentController::class, 'show'])->name('invoices.sales.pay');
    Route::post('/invoices/sales/{sale}/pay', [App\Http\Controllers\InvoicePaymentController::class, 'store'])->name('invoices.sales.pay.store');

    Route::get('/profile', [ProfileController::class, 'edit'])->name('profile.edit');
    Route::put('/profile', [ProfileController::class, 'update'])->name('profile.update');
    Route::post('/profile/branch-location', [ProfileController::class, 'updateBranchLocation'])->name('profile.branch-location');

    // Live sidebar counts for the signed-in role. Polled by live-updates.js;
    // it returns numbers only, never records.
    Route::get('/live/nav-counts', [LiveCountsController::class, 'index'])
        ->middleware('throttle:120,1')
        ->name('live.nav-counts');

    // ========================
    // SUPER ADMIN ROUTES
    // ========================
    Route::prefix('super-admin')->name('super-admin.')->middleware('role:super_admin')->group(function () {
        Route::get('/dashboard', [DashboardController::class, 'index'])->name('dashboard');

        // Daily sales overview across all branches (same as the chief cashier)
        Route::get('/daily-sales-overview', [CashierController::class, 'dailySalesOverview'])->name('daily-sales');

        // Sales module — every sale from every branch, website orders included.
        Route::get('/sales', [App\Http\Controllers\SuperAdmin\SalesController::class, 'index'])->name('sales.index');
        Route::get('/sales/{sale}', [App\Http\Controllers\SuperAdmin\SalesController::class, 'show'])
            ->whereNumber('sale')
            ->name('sales.show');

        // Branches (no model binding - we fetch from Supabase)
        Route::get('/branches', [BranchController::class, 'index'])->name('branches.index');
        Route::get('/branches/create', [BranchController::class, 'create'])->name('branches.create');
        Route::post('/branches', [BranchController::class, 'store'])->name('branches.store');
        Route::get('/branches/{branch}/edit', [BranchController::class, 'edit'])->name('branches.edit');
        Route::put('/branches/{branch}', [BranchController::class, 'update'])->name('branches.update');
        Route::delete('/branches/{branch}', [BranchController::class, 'destroy'])->name('branches.destroy');
        // Permanent delete, offered only once a branch is inactive.
        Route::delete('/branches/{branch}/purge', [BranchController::class, 'purge'])->name('branches.purge');

        // Cashier Approval
        Route::get('/cashiers', [CashierApprovalController::class, 'index'])->name('cashiers.index');
        Route::get('/cashiers/{cashier}', [CashierApprovalController::class, 'show'])->name('cashiers.show');
        Route::post('/cashiers/{cashier}/approve', [CashierApprovalController::class, 'approve'])->name('cashiers.approve');
        Route::post('/cashiers/{cashier}/reject', [CashierApprovalController::class, 'reject'])->name('cashiers.reject');

        // Orders Monitor
        Route::get('/orders', [App\Http\Controllers\SuperAdmin\OrderController::class, 'index'])->name('orders.index');
        Route::get('/orders/{order}', [App\Http\Controllers\SuperAdmin\OrderController::class, 'show'])->name('orders.show');
        Route::post('/orders/{order}/personal-name', [App\Http\Controllers\SuperAdmin\OrderController::class, 'personalName'])->name('orders.personal-name');

        // Emails — the info@ mailbox, the same one Customer Care reads. The
        // controller is the Customer Care one with a different route prefix.
        Route::get('/emails', [App\Http\Controllers\SuperAdmin\InfoMailController::class, 'index'])->name('emails.index');
        Route::get('/emails/{mail}', [App\Http\Controllers\SuperAdmin\InfoMailController::class, 'show'])->name('emails.show');
        Route::post('/emails/{mail}/reply', [App\Http\Controllers\SuperAdmin\InfoMailController::class, 'reply'])->name('emails.reply');
        Route::post('/emails/{mail}/read', [App\Http\Controllers\SuperAdmin\InfoMailController::class, 'toggleRead'])->name('emails.read');
        Route::post('/emails/{mail}/star', [App\Http\Controllers\SuperAdmin\InfoMailController::class, 'star'])->name('emails.star');
        Route::post('/emails/{mail}/status', [App\Http\Controllers\SuperAdmin\InfoMailController::class, 'status'])->name('emails.status');
        Route::get('/emails/{mail}/attachments/{attachment}', [App\Http\Controllers\SuperAdmin\InfoMailController::class, 'attachment'])->name('emails.attachment');
        Route::delete('/emails/{mail}', [App\Http\Controllers\SuperAdmin\InfoMailController::class, 'destroy'])->name('emails.destroy');

        // Reports
        Route::prefix('reports')->name('reports.')->group(function () {
            Route::get('/', [ReportController::class, 'index'])->name('index');
            Route::get('/sales', [ReportController::class, 'sales'])->name('sales');
            Route::get('/sales/generate', [ReportController::class, 'generateSalesReport'])->name('generate-sales-report');
            Route::get('/sales/print', [ReportController::class, 'printSalesReport'])->name('print-sales-report');
            Route::get('/sales/print/pdf', [ReportController::class, 'streamSalesReport'])->name('stream-sales-report');
            Route::get('/expenses', [ReportController::class, 'expenses'])->name('expenses');
            Route::get('/stock', [ReportController::class, 'stock'])->name('stock');
            Route::get('/profit', [ReportController::class, 'profit'])->name('profit');
            Route::get('/staff-performance', [ReportController::class, 'staffPerformance'])->name('staff-performance');
            Route::get('/product-performance', [ReportController::class, 'productPerformance'])->name('product-performance');
        });

        // Notifications
        Route::get('/notifications', [NotificationController::class, 'index'])->name('notifications.index');
        Route::post('/notifications/{notification}/mark-read', [NotificationController::class, 'markRead'])->name('notifications.mark-read');
        Route::post('/notifications/mark-all-read', [NotificationController::class, 'markAllRead'])->name('notifications.mark-all-read');
        Route::get('/notifications/report', [NotificationController::class, 'generateReport'])->name('notifications.generate-report');

        // Returned Stock module (lost / broken reports)
        Route::get('/returned-stock', [ReturnedStockController::class, 'index'])->name('returned-stock.index');
        Route::get('/returned-stock/report', [ReturnedStockController::class, 'printableReport'])->name('returned-stock.report');
        // One rejected item in full. Opening it marks its alerts read, so the
        // Returned Stock badge counts down as soon as the eye is clicked.
        Route::get('/returned-stock/{item}', [ReturnedStockController::class, 'show'])
            ->whereNumber('item')
            ->name('returned-stock.show');

        // Staff Management
        Route::get('/staff/create', [StaffController::class, 'create'])->name('staff.create');
        Route::post('/staff', [StaffController::class, 'store'])->name('staff.store');
        Route::get('/staff', [StaffController::class, 'index'])->name('staff.index');
        Route::get('/staff/{user}', [StaffController::class, 'show'])->name('staff.show');
        Route::post('/staff/{user}/toggle-status', [StaffController::class, 'toggleStatus'])->name('staff.toggle-status');
        Route::post('/staff/{user}/status', [StaffController::class, 'changeStatus'])->name('staff.change-status');
        // Sign-in credentials — only the super admin changes these.
        Route::post('/staff/{user}/email', [StaffController::class, 'updateEmail'])->name('staff.update-email');
        Route::post('/staff/{user}/password', [StaffController::class, 'updatePassword'])->name('staff.update-password');
        Route::delete('/staff/{user}', [StaffController::class, 'destroy'])->name('staff.destroy');

        // Backups — the nightly SQL snapshots filed in Cloudinary. The page
        // lists them by date, downloads either half, and deletes both the files
        // and the record.
        $sbBackups = App\Http\Controllers\SuperAdmin\BackupsController::class;
        Route::get('/backups', [$sbBackups, 'index'])->name('backups.index');
        // Take one immediately, without waiting for midnight.
        Route::post('/backups/induce', [$sbBackups, 'induce'])->name('backups.induce');
        // A backup is addressed by its stamp: a date for the nightly one
        // (2026-10-29) or date plus time for an induced one (2026-10-29_143501).
        Route::get('/backups/{stamp}/download/{file}', [$sbBackups, 'download'])
            ->where(['stamp' => '\d{4}-\d{2}-\d{2}(_\d{6})?', 'file' => 'schema|seed'])
            ->name('backups.download');
        Route::delete('/backups/{stamp}', [$sbBackups, 'destroy'])
            ->where('stamp', '\d{4}-\d{2}-\d{2}(_\d{6})?')
            ->name('backups.destroy');

        Route::get('/settings', [SettingsController::class, 'index'])->name('settings.index');
        Route::post('/settings', [SettingsController::class, 'update'])->name('settings.update');
    });

    // ========================
    // BRANCH ADMIN ROUTES
    // ========================
    Route::prefix('branch-admin')->name('branch-admin.')->middleware('role:branch_admin')->group(function () {
        Route::get('/dashboard', [App\Http\Controllers\BranchAdmin\DashboardController::class, 'index'])->name('dashboard');

        // Sales
        Route::get('/sales', [SalesController::class, 'index'])->name('sales.index');
        Route::get('/sales/create', [SalesController::class, 'create'])->name('sales.create');
        Route::post('/sales/draft', [SalesController::class, 'saveDraft'])->name('sales.draft');
        Route::delete('/sales/draft/{draft}', [SalesController::class, 'deleteDraft'])->name('sales.draft.destroy');
        Route::post('/sales', [SalesController::class, 'store'])->name('sales.store');
        // Same-day correction of a completed sale.
        Route::get('/sales/{sale}/edit', [SalesController::class, 'editSale'])->name('sales.edit');
        Route::put('/sales/{sale}', [SalesController::class, 'updateSale'])->name('sales.update');
        Route::delete('/sales/{sale}', [SalesController::class, 'destroySale'])->name('sales.destroy');
        Route::get('/sales/{sale}', [SalesController::class, 'show'])->name('sales.show');

        // Orders module (Super Admin keeps the separate company-wide view).
        Route::middleware('orders.branch')->group(function () {
            Route::get('/orders', [App\Http\Controllers\BranchAdmin\OrderController::class, 'index'])->name('orders.index');
            Route::get('/orders/{order}', [App\Http\Controllers\BranchAdmin\OrderController::class, 'show'])->name('orders.show');
            Route::post('/orders/{order}/status', [App\Http\Controllers\BranchAdmin\OrderController::class, 'updateStatus'])->name('orders.update-status');
            Route::post('/orders/{order}/personal-name', [App\Http\Controllers\BranchAdmin\OrderController::class, 'personalName'])->name('orders.personal-name');
        });

        // Expenses (view only — cashier commits expenses)
        Route::get('/expenses', [ExpenseController::class, 'index'])->name('expenses.index');
        Route::get('/expenses/{expense}', [ExpenseController::class, 'show'])->name('expenses.show');

        // Reports — sales, expenses, stock, staff, product and profit for this branch
        $baReports = App\Http\Controllers\BranchAdmin\ReportController::class;
        Route::prefix('reports')->name('reports.')->group(function () use ($baReports) {
            Route::get('/', [$baReports, 'index'])->name('index');
            Route::get('/sales', [$baReports, 'sales'])->name('sales');
            Route::get('/sales/generate', [$baReports, 'generateSalesReport'])->name('generate-sales-report');
            Route::get('/sales/print', [$baReports, 'printSalesReport'])->name('print-sales-report');
            Route::get('/sales/print/pdf', [$baReports, 'streamSalesReport'])->name('stream-sales-report');
            Route::get('/expenses', [$baReports, 'expenses'])->name('expenses');
            Route::get('/stock', [$baReports, 'stock'])->name('stock');
            Route::get('/profit', [$baReports, 'profit'])->name('profit');
            Route::get('/product-performance', [$baReports, 'productPerformance'])->name('product-performance');
        });

        // Staff Management (stock managers, sellers, customer care, cashiers)
        $baStaff = App\Http\Controllers\BranchAdmin\StaffController::class;
        Route::get('/staffs/create', [$baStaff, 'create'])->name('staffs.create');
        Route::post('/staffs', [$baStaff, 'store'])->name('staffs.store');
        Route::get('/staffs', [$baStaff, 'index'])->name('staffs.index');
        Route::post('/staffs/{user}/approve', [$baStaff, 'approve'])->name('staffs.approve');
        Route::post('/staffs/{user}/reject', [$baStaff, 'reject'])->name('staffs.reject');

    });

    // ========================
    // CASHIER ROUTES
    // ========================
    Route::prefix('cashier')->name('cashier.')->middleware('role:cashier,super_admin', 'cashier-cross-branch.readonly')->group(function () {
        $cc = CashierController::class;

        // Cross-Branch Monitoring (HQ cashier / Super Admin only)
        Route::middleware('cashier-cross-branch.access')->group(function () use ($cc) {
            Route::get('/cross-branch', [$cc, 'crossBranchDashboard'])->name('cross-branch');
            Route::get('/cross-branch/exit', [$cc, 'exitCrossBranch'])->name('cross-branch.exit');
            Route::get('/cross-branch/{branch}', [$cc, 'enterCrossBranch'])->name('cross-branch.enter');
        });

        Route::get('/dashboard', [App\Http\Controllers\Cashier\DashboardController::class, 'index'])->name('dashboard');

        // Daily sales overview across all branches (chief cashier / super admin)
        Route::get('/daily-sales-overview', [CashierController::class, 'dailySalesOverview'])
            ->middleware('cashier-cross-branch.access')
            ->name('daily-sales-overview');

        // Sales
        Route::get('/sales', [SaleController::class, 'index'])->name('sales.index');
        Route::get('/sales/create', [SaleController::class, 'create'])->name('sales.create');
        Route::post('/sales/draft', [SaleController::class, 'saveDraft'])->name('sales.draft');
        Route::delete('/sales/draft/{draft}', [SaleController::class, 'deleteDraft'])->name('sales.draft.destroy');
        Route::post('/sales', [SaleController::class, 'store'])->name('sales.store');
        // Same-day correction of a completed sale.
        Route::get('/sales/{sale}/edit', [SaleController::class, 'editSale'])->name('sales.edit');
        Route::put('/sales/{sale}', [SaleController::class, 'updateSale'])->name('sales.update');
        Route::delete('/sales/{sale}', [SaleController::class, 'destroySale'])->name('sales.destroy');
        Route::get('/sales/{sale}', [SaleController::class, 'show'])->name('sales.show');

        // Expenses (cashier commits expenses; sees all branch expenses)
        Route::get('/expenses', [App\Http\Controllers\Cashier\ExpenseController::class, 'index'])->name('expenses.index');
        Route::get('/expenses/create', [App\Http\Controllers\Cashier\ExpenseController::class, 'create'])->name('expenses.create');
        Route::get('/expenses/{expense}', [App\Http\Controllers\Cashier\ExpenseController::class, 'show'])->name('expenses.show');
        Route::post('/expenses', [App\Http\Controllers\Cashier\ExpenseController::class, 'store'])->name('expenses.store');
        Route::get('/expenses/{expense}/edit', [App\Http\Controllers\Cashier\ExpenseController::class, 'edit'])->name('expenses.edit');
        Route::put('/expenses/{expense}', [App\Http\Controllers\Cashier\ExpenseController::class, 'update'])->name('expenses.update');
        Route::delete('/expenses/{expense}', [App\Http\Controllers\Cashier\ExpenseController::class, 'destroy'])->name('expenses.destroy');

        // Reports — sales, expenses, stock, staff, product and profit for the active branch
        $cashierReports = App\Http\Controllers\Cashier\ReportController::class;
        Route::prefix('reports')->name('reports.')->group(function () use ($cashierReports) {
            Route::get('/', [$cashierReports, 'index'])->name('index');
            Route::get('/sales', [$cashierReports, 'sales'])->name('sales');
            Route::get('/sales/generate', [$cashierReports, 'generateSalesReport'])->name('generate-sales-report');
            Route::get('/sales/print', [$cashierReports, 'printSalesReport'])->name('print-sales-report');
            Route::get('/sales/print/pdf', [$cashierReports, 'streamSalesReport'])->name('stream-sales-report');
            Route::get('/expenses', [$cashierReports, 'expenses'])->name('expenses');
            Route::get('/stock', [$cashierReports, 'stock'])->name('stock');
            Route::get('/profit', [$cashierReports, 'profit'])->name('profit');
            Route::get('/product-performance', [$cashierReports, 'productPerformance'])->name('product-performance');
        });

        // Orders module (Super Admin keeps the separate company-wide view).
        Route::middleware('orders.branch')->group(function () {
            Route::get('/orders', [App\Http\Controllers\Cashier\OrderController::class, 'index'])->name('orders.index');
            Route::get('/orders/{order}', [App\Http\Controllers\Cashier\OrderController::class, 'show'])->name('orders.show');
            Route::post('/orders/{order}/pick', [App\Http\Controllers\Cashier\OrderController::class, 'pick'])->name('orders.pick');
            Route::post('/orders/{order}/serve', [App\Http\Controllers\Cashier\OrderController::class, 'serve'])->name('orders.serve');
            Route::post('/orders/{order}/personal-name', [App\Http\Controllers\Cashier\OrderController::class, 'personalName'])->name('orders.personal-name');
        });
    });

    // ========================
    // SELLER ROUTES
    // ========================
    Route::prefix('seller')->name('seller.')->middleware('role:seller')->group(function () {
        $selSale = App\Http\Controllers\Seller\SaleController::class;
        $selOrder = App\Http\Controllers\Seller\OrderController::class;
        Route::get('/dashboard', [SellerController::class, 'dashboard'])->name('dashboard');

        // Sales
        Route::get('/sales', [$selSale, 'index'])->name('sales.index');
        Route::get('/sales/create', [$selSale, 'create'])->name('sales.create');
        Route::post('/sales/draft', [$selSale, 'saveDraft'])->name('sales.draft');
        Route::delete('/sales/draft/{draft}', [$selSale, 'deleteDraft'])->name('sales.draft.destroy');
        Route::post('/sales', [$selSale, 'store'])->name('sales.store');
        // Same-day correction of a completed sale.
        Route::get('/sales/{sale}/edit', [$selSale, 'editSale'])->name('sales.edit');
        Route::put('/sales/{sale}', [$selSale, 'updateSale'])->name('sales.update');
        Route::delete('/sales/{sale}', [$selSale, 'destroySale'])->name('sales.destroy');
        Route::get('/sales/{sale}', [$selSale, 'show'])->name('sales.show');

        // Orders module (Super Admin keeps the separate company-wide view).
        Route::middleware('orders.branch')->group(function () use ($selOrder) {
            Route::get('/orders', [$selOrder, 'index'])->name('orders.index');
            Route::get('/orders/{order}', [$selOrder, 'show'])->name('orders.show');
            Route::post('/orders/{order}/status', [$selOrder, 'updateStatus'])->name('orders.update-status');
            Route::post('/orders/{order}/personal-name', [$selOrder, 'personalName'])->name('orders.personal-name');
        });
    });

    // ========================
    // CUSTOMER CARE ROUTES
    // ========================
    Route::prefix('customer-care')->name('customer-care.')->middleware('role:customer_care')->group(function () {
        Route::get('/dashboard', [App\Http\Controllers\CustomerCare\DashboardController::class, 'index'])->name('dashboard');

        // Clients / Customer records
        Route::get('/customers', [CustomerController::class, 'index'])->name('customers.index');
        Route::get('/customers/create', [CustomerController::class, 'create'])->name('customers.create');
        Route::post('/customers', [CustomerController::class, 'store'])->name('customers.store');

        // Loyal Customers — the Clients screen's new tab: the loyal list plus
        // the picker that assigns the flag. Declared before {customer} so
        // "loyal" is never read as a customer id.
        Route::get('/customers/loyal', [LoyalCustomerController::class, 'index'])->name('customers.loyal');
        Route::post('/customers/loyal', [LoyalCustomerController::class, 'store'])->name('customers.loyal.store');
        Route::post('/customers/loyal/{customer}/remove', [LoyalCustomerController::class, 'remove'])->name('customers.loyal.remove');

        Route::get('/customers/{customer}', [CustomerController::class, 'show'])->name('customers.show');

        // Sales
        Route::get('/sales', [App\Http\Controllers\CustomerCare\SalesController::class, 'index'])->name('sales.index');
        Route::get('/sales/create', [App\Http\Controllers\CustomerCare\SalesController::class, 'create'])->name('sales.create');
        // Park the sale being typed as a draft; resuming goes back through
        // /sales/create?draft=<id>, so no extra page is needed.
        Route::post('/sales/draft', [App\Http\Controllers\CustomerCare\SalesController::class, 'saveDraft'])->name('sales.draft');
        Route::delete('/sales/draft/{draft}', [App\Http\Controllers\CustomerCare\SalesController::class, 'deleteDraft'])->name('sales.draft.destroy');
        Route::post('/sales', [App\Http\Controllers\CustomerCare\SalesController::class, 'store'])->name('sales.store');
        // Same-day correction of a completed sale.
        Route::get('/sales/{sale}/edit', [App\Http\Controllers\CustomerCare\SalesController::class, 'editSale'])->name('sales.edit');
        Route::put('/sales/{sale}', [App\Http\Controllers\CustomerCare\SalesController::class, 'updateSale'])->name('sales.update');
        Route::delete('/sales/{sale}', [App\Http\Controllers\CustomerCare\SalesController::class, 'destroySale'])->name('sales.destroy');
        Route::get('/sales/{sale}', [App\Http\Controllers\CustomerCare\SalesController::class, 'show'])->name('sales.show');

        // Orders module (Super Admin keeps the separate company-wide view).
        Route::middleware('orders.branch')->group(function () {
            Route::get('/orders', [App\Http\Controllers\CustomerCare\OrderController::class, 'index'])->name('orders.index');
            Route::get('/orders/{order}', [App\Http\Controllers\CustomerCare\OrderController::class, 'show'])->name('orders.show');
            // Customer care's own decision on a held order: allow it to the branch
            // (pending) or trash it (failed). Branch staff get no such route.
            Route::post('/orders/{order}/decide', [App\Http\Controllers\CustomerCare\OrderController::class, 'decide'])->name('orders.decide');
            Route::post('/orders/{order}/status', [App\Http\Controllers\CustomerCare\OrderController::class, 'updateStatus'])->name('orders.update-status');
            Route::post('/orders/{order}/personal-name', [App\Http\Controllers\CustomerCare\OrderController::class, 'personalName'])->name('orders.personal-name');
        });

        // Inquiries — Head Quarters-Mikocheni customer care only
        Route::middleware('customer-care.hq')->group(function () {
            Route::get('/inquiries', [App\Http\Controllers\CustomerCare\InquiryController::class, 'index'])->name('inquiries.index');
            Route::get('/inquiries/{inquiry}', [App\Http\Controllers\CustomerCare\InquiryController::class, 'show'])->name('inquiries.show');
            Route::post('/inquiries/{inquiry}/read', [App\Http\Controllers\CustomerCare\InquiryController::class, 'markAsRead'])->name('inquiries.mark-read');
            Route::post('/inquiries/{inquiry}/comment', [App\Http\Controllers\CustomerCare\InquiryController::class, 'markAsComment'])->name('inquiries.comment');
            Route::delete('/inquiries/{inquiry}', [App\Http\Controllers\CustomerCare\InquiryController::class, 'destroy'])->name('inquiries.destroy');

            // News moderation — Head Quarters-Mikocheni customer care only
            $ccon = App\Http\Controllers\CustomerCare\NewsController::class;
            Route::get('/news', [$ccon, 'index'])->name('news.index');
            Route::post('/news', [$ccon, 'store'])->name('news.store');
            Route::get('/news/{post}/edit', [$ccon, 'edit'])->name('news.edit');
            Route::put('/news/{post}', [$ccon, 'update'])->name('news.update');
            Route::post('/news/{post}/approve', [$ccon, 'approve'])->name('news.approve');
            Route::post('/news/{post}/reject', [$ccon, 'reject'])->name('news.reject');
            Route::delete('/news/{post}', [$ccon, 'destroy'])->name('news.destroy');

            // Mails — the info@worldchoiceperfume.com inbox. Head Quarters
            // customer care only: info@ is company-wide, not per branch.
            $mcon = App\Http\Controllers\CustomerCare\InfoMailController::class;
            Route::get('/mails', [$mcon, 'index'])->name('mails.index');
            Route::get('/mails/{mail}', [$mcon, 'show'])->name('mails.show');
            Route::get('/mails/{mail}/attachments/{attachment}', [$mcon, 'attachment'])
                ->name('mails.attachment');
            Route::post('/mails/{mail}/reply', [$mcon, 'reply'])->name('mails.reply');
            Route::post('/mails/{mail}/read', [$mcon, 'toggleRead'])->name('mails.read');
            Route::post('/mails/{mail}/star', [$mcon, 'star'])->name('mails.star');
            Route::post('/mails/{mail}/status', [$mcon, 'status'])->name('mails.status');
            Route::delete('/mails/{mail}', [$mcon, 'destroy'])->name('mails.destroy');
        });
    });

    // ========================
    // GRAPHIC DESIGNER ROUTES
    // ========================
    Route::prefix('graphic-designer')->name('graphic-designer.')->middleware('role:graphic_designer')->group(function () {
        $gdn = App\Http\Controllers\GraphicDesigner\NewsController::class;
        $gbc = BrandsController::class;

        // News dashboard
        Route::get('/dashboard', [App\Http\Controllers\GraphicDesigner\DashboardController::class, 'dashboard'])->name('dashboard');

        // News
        Route::get('/news', [$gdn, 'index'])->name('news.index');
        Route::get('/news/create', [$gdn, 'create'])->name('news.create');
        Route::post('/news', [$gdn, 'store'])->name('news.store');
        Route::get('/news/{post}/edit', [$gdn, 'edit'])->name('news.edit');
        Route::put('/news/{post}', [$gdn, 'update'])->name('news.update');
        Route::delete('/news/{post}', [$gdn, 'destroy'])->name('news.destroy');

        // Brands
        Route::get('/brands', [$gbc, 'index'])->name('brands.index');
        Route::get('/brands/create', [$gbc, 'create'])->name('brands.create');
        Route::post('/brands', [$gbc, 'store'])->name('brands.store');
        Route::get('/brands/{brand}/edit', [$gbc, 'edit'])->name('brands.edit');
        Route::put('/brands/{brand}', [$gbc, 'update'])->name('brands.update');
        Route::delete('/brands/{brand}', [$gbc, 'destroy'])->name('brands.destroy');

        // Shop header background video (public shop page)
        $gsv = App\Http\Controllers\GraphicDesigner\ShopVideoController::class;
        Route::get('/shop-video', [$gsv, 'index'])->name('shop-video.index');
        Route::post('/shop-video', [$gsv, 'store'])->name('shop-video.store');
        Route::delete('/shop-video', [$gsv, 'destroy'])->name('shop-video.destroy');

        // QR Code
        Route::get('/qr-code', [App\Http\Controllers\GraphicDesigner\QrCodeController::class, 'qrCode'])->name('qr-code');
    });

    // ========================
    // STOCK MANAGER ROUTES
    // ========================
    Route::prefix('stock-manager')->name('stock-manager.')->middleware('role:stock_manager,super_admin', 'cross-branch.readonly')->group(function () {
        $smc = StockManagerController::class;

        // Cross-Branch Monitoring (Kinondoni branch stock manager only)
        Route::middleware('cross-branch.access')->group(function () use ($smc) {
            Route::get('/cross-branch', [$smc, 'crossBranchDashboard'])->name('cross-branch');
            Route::get('/cross-branch/exit', [$smc, 'exitCrossBranch'])->name('cross-branch.exit');
            Route::get('/cross-branch/{branch}', [$smc, 'enterCrossBranch'])->name('cross-branch.enter');
        });

        Route::get('/dashboard', [$smc, 'dashboard'])->name('dashboard');

        // Stock Administration — Unit Costs. HQ Mikocheni stock management and
        // the Super Administrator only; enforced here as well as in the menu.
        Route::middleware('unit-cost.access')->group(function () {
            $ucc = UnitCostController::class;
            Route::get('/unit-costs', [$ucc, 'index'])->name('unit-costs.index');
            Route::put('/unit-costs/{product}', [$ucc, 'update'])->name('unit-costs.update');
        });

        // Notifications — stock alerts for the manager's current branch.
        $smn = StockManagerNotificationController::class;
        Route::get('/notifications', [$smn, 'index'])->name('notifications.index');
        Route::post('/notifications/mark-all-read', [$smn, 'markAllRead'])->name('notifications.mark-all-read');
        Route::post('/notifications/{notification}/mark-read', [$smn, 'markRead'])->name('notifications.mark-read');
        Route::post('/notifications/{notification}/mark-unread', [$smn, 'markUnread'])->name('notifications.mark-unread');

        // Product Stock
        Route::get('/product-stock', [$smc, 'productStock'])->name('product-stock');
        Route::get('/product-stock/entry', [$smc, 'productStockEntry'])->name('product-stock.entry');
        Route::post('/product-stock/entry', [$smc, 'storeProductStockEntry'])->name('product-stock-entry.store');
        Route::patch('/product-stock/varieties/{variety}', [$smc, 'updateProductStockVariety'])->name('product-stock.variety-update');
        Route::delete('/product-stock/varieties/{variety}', [$smc, 'destroyProductStockVariety'])->name('product-stock.variety-destroy');
        Route::patch('/product-stock/{stock}', [$smc, 'updateProductStock'])->name('product-stock.update');
        Route::delete('/product-stock/{stock}', [$smc, 'destroyProductStock'])->name('product-stock.destroy');
        Route::get('/product-stock/movements', [$smc, 'productStockMovements'])->name('product-stock-movements');
        // Opened from the low-stock line on the dashboard.
        Route::get('/product-stock/low-stock', [$smc, 'lowStockProducts'])->name('product-stock.low-stock');

        // Bottle Stock
        Route::middleware('stock-manager.bottle-access')->group(function () use ($smc) {
            Route::get('/bottle-stock', [$smc, 'bottleStock'])->name('bottle-stock');
            Route::match(['get', 'post'], '/bottle-stock/in', [$smc, 'bottleStockIn'])->name('bottle-stock-in');
            Route::match(['get', 'post'], '/bottle-stock/broken', [$smc, 'bottleBroken'])->name('bottle-broken');
            Route::patch('/bottle-stock/{stock}', [$smc, 'updateBottleStock'])->name('bottle-stock.update');
            Route::get('/bottle-stock/{stock}/edit', [$smc, 'editBottleStock'])->name('bottle-stock.edit');
            Route::delete('/bottle-stock/{stock}', [$smc, 'destroyBottleStock'])->name('bottle-stock.destroy');
            Route::get('/bottle-stock/movements', [$smc, 'bottleMovements'])->name('bottle-movements');

        });

        // Oil Fragrance — full branches only; a products-based branch gets
        // Bottle Stock (10ml) but not this module.
        Route::middleware('stock-manager.oil-access')->group(function () use ($smc) {
            Route::get('/oil-fragrance', [$smc, 'oilFragranceStock'])->name('oil-fragrance');
            Route::match(['get', 'post'], '/oil-fragrance/in', [$smc, 'oilFragranceStockIn'])->name('oil-fragrance-stock-in');
            Route::match(['get', 'post'], '/oil-fragrance/out', [$smc, 'oilFragranceStockOut'])->name('oil-fragrance-stock-out');
            Route::get('/oil-fragrance/{stock}/edit', [$smc, 'editOilFragranceStock'])->name('oil-fragrance.edit');

            Route::patch('/oil-fragrance/{stock}', [$smc, 'updateOilFragranceStock'])->name('oil-fragrance.update');
            Route::delete('/oil-fragrance/{stock}', [$smc, 'destroyOilFragranceStock'])->name('oil-fragrance.destroy');
            Route::get('/oil-fragrance/movements', [$smc, 'oilFragranceMovements'])->name('oil-fragrance-movements');

        });

        // Bottle Accessories — full branches only.
        Route::middleware('stock-manager.accessories-access')->group(function () {
            $bac = BottleAccessoriesController::class;
            Route::get('/bottle-accessories', [$bac, 'index'])->name('bottle-accessories.index');
            Route::get('/bottle-accessories/create', [$bac, 'create'])->name('bottle-accessories.create');
            Route::post('/bottle-accessories', [$bac, 'store'])->name('bottle-accessories.store');
            Route::match(['get', 'post'], '/bottle-accessories/stock-out', [$bac, 'stockOut'])->name('bottle-accessories.stock-out');
            Route::patch('/bottle-accessories/{accessory}', [$bac, 'update'])->name('bottle-accessories.update');
            Route::get('/bottle-accessories/{accessory}/edit', [$bac, 'edit'])->name('bottle-accessories.edit');
            Route::delete('/bottle-accessories/{accessory}', [$bac, 'destroy'])->name('bottle-accessories.destroy');
            Route::get('/bottle-accessories/movements', [$bac, 'movements'])->name('bottle-accessories.movements');
        });

        // Stock Transfers (multi-branch; products-based branches only handle Product Stock)
        $stc = StockTransferController::class;
        Route::get('/stock-transfers', [$stc, 'index'])->name('stock-transfers.index');
        Route::get('/stock-transfers/create', [$stc, 'create'])->name('stock-transfers.create');
        Route::post('/stock-transfers', [$stc, 'store'])->name('stock-transfers.store');
        Route::get('/stock-transfers/incoming', [$stc, 'incoming'])->name('stock-transfers.incoming');
        Route::post('/stock-transfers/items/{item}/receive', [$stc, 'receiveItem'])->name('stock-transfers.receive-item');
        Route::post('/stock-transfers/items/{item}/receive-invalid', [$stc, 'receiveItemInvalid'])->name('stock-transfers.receive-item-invalid');
        Route::get('/stock-transfers/returns', [$stc, 'returns'])->name('stock-transfers.returns');
        Route::post('/stock-transfers/items/{item}/resend', [$stc, 'resendReturned'])->name('stock-transfers.resend-returned');
        Route::post('/stock-transfers/items/{item}/write-off', [$stc, 'writeOffReturned'])->name('stock-transfers.write-off-returned');
        Route::get('/stock-transfers/lost-items', [$stc, 'lostForm'])->name('stock-transfers.lost-form');
        Route::post('/stock-transfers/lost-items', [$stc, 'declareLost'])->name('stock-transfers.declare-lost');
        Route::get('/stock-transfers/{transfer}', [$stc, 'show'])->name('stock-transfers.show');

        // Returned Stock module (Kinondoni branch stock manager only)
        Route::get('/returned-stock', [$stc, 'returnedStockIndex'])->name('returned-stock.index');
        Route::get('/returned-stock/items/{item}/damage-report', [$stc, 'returnedStockReportForm'])->name('returned-stock.damage-report');
        Route::post('/returned-stock/items/{item}/damage-report', [$stc, 'returnedStockReportStore'])->name('returned-stock.damage-report.store');

        // Product Management
        // Sales
        $smSales = App\Http\Controllers\StockManager\SalesController::class;
        Route::get('/sales', [$smSales, 'index'])->name('sales.index');
        Route::get('/sales/create', [$smSales, 'create'])->name('sales.create');
        Route::post('/sales/draft', [$smSales, 'saveDraft'])->name('sales.draft');
        Route::delete('/sales/draft/{draft}', [$smSales, 'deleteDraft'])->name('sales.draft.destroy');
        Route::post('/sales', [$smSales, 'store'])->name('sales.store');
        // Same-day correction of a completed sale.
        Route::get('/sales/{sale}/edit', [$smSales, 'editSale'])->name('sales.edit');
        Route::put('/sales/{sale}', [$smSales, 'updateSale'])->name('sales.update');
        Route::delete('/sales/{sale}', [$smSales, 'destroySale'])->name('sales.destroy');
        Route::get('/sales/{sale}', [$smSales, 'show'])->name('sales.show');

        // Orders module (Super Admin keeps the separate company-wide view).
        $smOrder = App\Http\Controllers\StockManager\OrderController::class;
        Route::middleware('orders.branch')->group(function () use ($smOrder) {
            Route::get('/orders', [$smOrder, 'index'])->name('orders.index');
            Route::get('/orders/{order}', [$smOrder, 'show'])->name('orders.show');
            Route::post('/orders/{order}/status', [$smOrder, 'updateStatus'])->name('orders.update-status');
            Route::post('/orders/{order}/personal-name', [$smOrder, 'personalName'])->name('orders.personal-name');
        });

        $pmc = App\Http\Controllers\StockManager\ProductController::class;
        Route::get('/products', [$pmc, 'index'])->name('products.index');
        Route::get('/products/create', [$pmc, 'create'])->name('products.create');
        Route::post('/products', [$pmc, 'store'])->name('products.store');
        Route::get('/products/{product}/edit', [$pmc, 'edit'])->name('products.edit');
        Route::put('/products/{product}', [$pmc, 'update'])->name('products.update');
        Route::delete('/products/{product}', [$pmc, 'destroy'])->name('products.destroy');
        Route::delete('/product-images/{image}', [$pmc, 'removeImage'])->name('products.remove-image');
    });
});
