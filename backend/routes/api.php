<?php

use App\Http\Controllers\Api\Admin\TeamController as AdminTeamController;
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\CategoryController;
use App\Http\Controllers\Api\SearchController;
use App\Http\Controllers\Api\NotificationController;
use App\Http\Controllers\Api\StoreController;
use App\Http\Controllers\Api\ProductController;
use App\Http\Controllers\Api\ReviewController;
use App\Http\Controllers\Api\MessageController;
use App\Http\Controllers\Api\Admin\CategoryController as AdminCategoryController;
use App\Http\Controllers\Api\Admin\UserController as AdminUserController;
use App\Http\Controllers\Api\Admin\SellerController as AdminSellerController;
use App\Http\Controllers\Api\Admin\ProductController as AdminProductController;
use App\Http\Controllers\Api\Admin\AuditLogController as AdminAuditLogController;
use App\Http\Controllers\Api\Admin\OrderController as AdminOrderController;
use App\Http\Controllers\Api\Customer\AddressController as CustomerAddressController;
use App\Http\Controllers\Api\Admin\ConversationController as AdminConversationController;
use App\Http\Controllers\Api\Admin\PenaltyController as AdminPenaltyController;
use App\Http\Controllers\Api\Admin\AnalyticsController as AdminAnalyticsController;
use App\Http\Controllers\Api\Admin\ManagedSellerController as AdminManagedSellerController;
use App\Http\Controllers\Api\Admin\ReviewController as AdminReviewController;
use App\Http\Controllers\Api\Seller\StoreController as SellerStoreController;
use App\Http\Controllers\Api\Seller\ProductController as SellerProductController;
use App\Http\Controllers\Api\Seller\ProductImageController;
use App\Http\Controllers\Api\Seller\OrderController as SellerOrderController;
use App\Http\Controllers\Api\Seller\ReviewController as SellerReviewController;
use App\Http\Controllers\Api\Seller\SubscriptionController as SellerSubscriptionController;
use App\Http\Controllers\Api\Customer\CheckoutController;
use App\Http\Controllers\Api\Customer\OrderController as CustomerOrderController;
use App\Http\Controllers\Api\Customer\ReviewController as CustomerReviewController;
use App\Http\Controllers\Api\Customer\WishlistController;
use App\Http\Controllers\Api\SupportTicketController;
use App\Http\Controllers\Api\Admin\SupportTicketController as AdminSupportTicketController;
use Illuminate\Support\Facades\Route;

// ===== Search (public) =====
// Search fires on every keystroke, so it gets a generous but real limit
Route::middleware('throttle:120,1')->group(function () {
    Route::get('/search', [SearchController::class, 'index']);
    Route::get('/search/suggest', [SearchController::class, 'suggest']);
});

// ===== Auth =====
// Sign-up has its own, much stricter limit and the optional human check (see AppServiceProvider / VerifyTurnstile)
Route::post('/register', [AuthController::class, 'register'])
    ->middleware(['throttle:register', \App\Http\Middleware\VerifyTurnstile::class]);

Route::middleware('throttle:10,1')->group(function () {
    Route::post('/login', [AuthController::class, 'login'])->middleware('throttle:login');
    Route::post('/forgot-password', [AuthController::class, 'forgotPassword'])->middleware('throttle:password-reset');
    Route::post('/reset-password', [AuthController::class, 'resetPassword']);
});

Route::get('/session', [AuthController::class, 'session']);

// ===== Support (public submit, no auth needed) =====
Route::middleware('throttle:10,1')->post('/support', [SupportTicketController::class, 'store']);

// ===== Public =====
Route::get('/categories', [CategoryController::class, 'index']);
Route::get('/stores/{slug}', [StoreController::class, 'show']);
Route::get('/products', [ProductController::class, 'index']);
Route::middleware('throttle:60,1')->post('/cart/status', [ProductController::class, 'cartStatus']);
Route::get('/products/{slug}', [ProductController::class, 'show']);
Route::get('/products/{product}/reviews', [ReviewController::class, 'index']);

// ===== Authenticated =====
Route::middleware(['auth:sanctum', \App\Http\Middleware\EnsureAccountIsActive::class, \App\Http\Middleware\SyncUserLocale::class])->group(function () {
    Route::get('/me', [AuthController::class, 'me']);
    Route::post('/me/profile', [AuthController::class, 'updateProfile']);
    Route::post('/me/password', [AuthController::class, 'changePassword']);
    Route::post('/me/become-seller', [AuthController::class, 'becomeSeller']);
    Route::post('/logout', [AuthController::class, 'logout']);

    // Notifications (unread counts for navbar badges)
    Route::get('/notifications', function (\Illuminate\Http\Request $request) {
        $user = $request->user();
        $unreadMessages = \App\Models\Message::where('receiver_id', $user->id)
            ->where('is_read', false)->count();

        $data = ['unread_messages' => $unreadMessages];

        if (in_array($user->role, ['admin', 'supervisor'], true)) {
            $can = fn (string $p) => \App\Support\Permissions::has($user, $p);
            $data['pending_sellers']  = $can('sellers.view') ? \App\Models\Seller::where('status', 'pending')->count() : 0;
            $data['pending_products'] = $can('products.view') ? \App\Models\Product::where('is_approved', false)->count() : 0;
            $data['support_tickets']  = $can('support.view') ? \App\Models\SupportTicket::where('status', 'open')
                ->whereNull('admin_reply')->count() : 0;
        } else {
            $data['unread_support'] = \App\Models\SupportTicket::where('user_id', $user->id)
                ->whereNotNull('admin_reply')
                ->whereNull('user_read_at')
                ->count();
        }

        return response()->json($data);
    });

    // --- Notifications ---
    Route::get('/notifications/list', [NotificationController::class, 'index']);
    Route::post('/notifications/read-all', [NotificationController::class, 'markAllRead']);
    Route::post('/notifications/{id}/read', [NotificationController::class, 'markRead']);

    // --- Support tickets (authenticated users) ---
    Route::prefix('support')->group(function () {
        Route::get('/unread', [SupportTicketController::class, 'unreadCount']);
        Route::get('/', [SupportTicketController::class, 'index']);
        Route::get('/{id}', [SupportTicketController::class, 'show']);
    });

    // --- Messages ---
    Route::prefix('messages')->group(function () {
        Route::get('/conversations', [MessageController::class, 'conversations']);
        Route::get('/conversations/{id}', [MessageController::class, 'show']);
        // Each message also sends an email, so cap how fast one account can send
        Route::post('/send', [MessageController::class, 'store'])->middleware('throttle:30,1');
    });

    // --- Admin ---
    Route::middleware('admin')->prefix('admin')->group(function () {
        Route::apiResource('categories', AdminCategoryController::class);

        // Supervisor accounts (owner only)
        Route::get('/team', [AdminTeamController::class, 'index']);
        Route::post('/team', [AdminTeamController::class, 'store']);
        Route::put('/team/{id}', [AdminTeamController::class, 'update']);
        Route::delete('/team/{id}', [AdminTeamController::class, 'destroy']);

        Route::get('/users', [AdminUserController::class, 'index']);
        Route::get('/users/{id}', [AdminUserController::class, 'show']);
        Route::put('/users/{id}/status', [AdminUserController::class, 'updateStatus']);

        Route::get('/sellers', [AdminSellerController::class, 'index']);
        Route::get('/sellers/{id}', [AdminSellerController::class, 'show']);
        Route::put('/sellers/{id}/verify', [AdminSellerController::class, 'verify']);
        Route::put('/sellers/{id}/suspend', [AdminSellerController::class, 'suspend']);
        Route::put('/sellers/{id}/reactivate', [AdminSellerController::class, 'reactivate']);

        Route::get('/products', [AdminProductController::class, 'index']);
        Route::get('/products/{id}', [AdminProductController::class, 'show']);
        Route::put('/products/{id}', [AdminProductController::class, 'update']);
        Route::delete('/products/{id}', [AdminProductController::class, 'destroy']);
        Route::put('/products/{id}/approve', [AdminProductController::class, 'approve']);
        Route::put('/products/{id}/reject', [AdminProductController::class, 'reject']);
        Route::put('/products/{id}/toggle-active', [AdminProductController::class, 'toggleActive']);
        Route::post('/products/{id}/images', [AdminProductController::class, 'storeImage']);
        Route::put('/products/{id}/images/{imageId}/primary', [AdminProductController::class, 'setPrimaryImage']);
        Route::delete('/products/{id}/images/{imageId}', [AdminProductController::class, 'destroyImage']);

        Route::get('/audit-logs', [AdminAuditLogController::class, 'index']);
        Route::get('/orders', [AdminOrderController::class, 'index']);
        Route::get('/orders/{id}', [AdminOrderController::class, 'show']);
        Route::put('/orders/{id}/status', [AdminOrderController::class, 'updateStatus']);
        Route::put('/orders/{id}/hold', [AdminOrderController::class, 'hold']);
        Route::post('/orders/{id}/message', [AdminOrderController::class, 'message'])->middleware('throttle:30,1');

        Route::get('/conversations', [AdminConversationController::class, 'index']);
        Route::get('/conversations/{id}', [AdminConversationController::class, 'show']);
        Route::post('/conversations/{id}/reply', [AdminConversationController::class, 'reply'])->middleware('throttle:30,1');
        Route::delete('/conversations/{id}', [AdminConversationController::class, 'destroy']);

        Route::get('/penalties', [AdminPenaltyController::class, 'index']);
        Route::post('/penalties', [AdminPenaltyController::class, 'store']);

        Route::get('/analytics/dashboard', [AdminAnalyticsController::class, 'dashboard']);
        Route::get('/analytics/period', [AdminAnalyticsController::class, 'period']);

        Route::get('/reviews', [AdminReviewController::class, 'index']);
        Route::put('/reviews/{review}/approve', [AdminReviewController::class, 'approve']);
        Route::put('/reviews/{review}/reject', [AdminReviewController::class, 'reject']);
        Route::delete('/reviews/{review}', [AdminReviewController::class, 'destroy']);

        // Managed & Premium seller management
        Route::get('/managed-sellers', [AdminManagedSellerController::class, 'index']);
        Route::get('/managed-sellers/{userId}', [AdminManagedSellerController::class, 'show']);
        Route::post('/managed-sellers/{userId}/store', [AdminManagedSellerController::class, 'createStore']);
        Route::post('/managed-sellers/{userId}/store/update', [AdminManagedSellerController::class, 'updateStore']);
        Route::post('/managed-sellers/{userId}/products', [AdminManagedSellerController::class, 'createProduct']);
        Route::put('/managed-sellers/{userId}/subscription', [AdminManagedSellerController::class, 'updateSubscription']);
        Route::post('/managed-sellers/{userId}/mark-paid', [AdminManagedSellerController::class, 'markPaid']);

        // Upgrade requests
        Route::get('/upgrade-requests', [AdminManagedSellerController::class, 'upgradeRequests']);
        Route::put('/upgrade-requests/{requestId}/approve', [AdminManagedSellerController::class, 'approveUpgrade']);
        Route::put('/upgrade-requests/{requestId}/reject', [AdminManagedSellerController::class, 'rejectUpgrade']);

        // Support tickets
        Route::get('/support', [AdminSupportTicketController::class, 'index']);
        Route::get('/support/stats', [AdminSupportTicketController::class, 'stats']);
        Route::get('/support/{id}', [AdminSupportTicketController::class, 'show']);
        Route::put('/support/{id}', [AdminSupportTicketController::class, 'update']);
    });

    // --- Seller ---
    Route::middleware('seller')->prefix('seller')->group(function () {
        Route::get('/store', [SellerStoreController::class, 'show']);
        Route::post('/store', [SellerStoreController::class, 'store']);
        Route::put('/store', [SellerStoreController::class, 'update']);

        Route::apiResource('products', SellerProductController::class)->except(['index', 'show']);
        Route::get('/products', [SellerProductController::class, 'index']);
        Route::get('/products/{id}', [SellerProductController::class, 'show']);

        Route::post('/products/{product}/images', [ProductImageController::class, 'store']);
        Route::put('/products/{product}/images/{image}/primary', [ProductImageController::class, 'setPrimary']);
        Route::delete('/products/{product}/images/{image}', [ProductImageController::class, 'destroy']);

        Route::get('/reviews', [SellerReviewController::class, 'index']);

        Route::get('/subscription', [SellerSubscriptionController::class, 'status']);
        Route::post('/subscription/upgrade', [SellerSubscriptionController::class, 'requestUpgrade']);

        Route::get('/orders/pending-count', [SellerOrderController::class, 'pending']);
        Route::get('/orders', [SellerOrderController::class, 'index']);
        Route::get('/orders/{id}', [SellerOrderController::class, 'show']);
        Route::put('/orders/{id}/status', [SellerOrderController::class, 'updateStatus']);
    });

    // --- Customer ---
    Route::prefix('customer')->group(function () {
        Route::get('/addresses', [CustomerAddressController::class, 'index']);
        Route::post('/addresses', [CustomerAddressController::class, 'store']);
        Route::put('/addresses/{id}', [CustomerAddressController::class, 'update']);
        Route::delete('/addresses/{id}', [CustomerAddressController::class, 'destroy']);
        Route::post('/checkout', [CheckoutController::class, 'store']);
        Route::get('/orders', [CustomerOrderController::class, 'index']);
        Route::get('/orders/{id}', [CustomerOrderController::class, 'show']);
        Route::put('/orders/{id}/cancel', [CustomerOrderController::class, 'cancel']);

        Route::post('/reviews', [CustomerReviewController::class, 'store']);
        Route::put('/reviews/{id}', [CustomerReviewController::class, 'update']);
        Route::delete('/reviews/{id}', [CustomerReviewController::class, 'destroy']);
        Route::get('/reviews', [CustomerReviewController::class, 'myReviews']);

        Route::get('/wishlist', [WishlistController::class, 'index']);
        Route::post('/wishlist', [WishlistController::class, 'store']);
        Route::delete('/wishlist/{productId}', [WishlistController::class, 'destroy']);
    });
});