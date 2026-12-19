<?php

namespace App\Support;

use App\Models\Product;
use App\Models\User;
use Illuminate\Support\Collection;

/**
 * What a supervisor account may do.
 *
 * The owner (role "admin") can do everything. A supervisor can use an admin route only if
 * it is listed in ROUTES and they hold one of its permissions: anything not listed, such as
 * a route added later or the team screens, is for the owner only.
 */
class Permissions
{
    public const ALL = [
        'analytics.view',
        'users.view', 'users.manage',
        'orders.view', 'orders.manage',
        'support.view', 'support.manage',
        'categories.view', 'categories.manage', 'categories.delete',
        'managed.view', 'managed.manage', 'managed.billing',
        'sellers.view', 'sellers.manage',
        'products.view', 'products.manage',
        'reviews.manage',
        'conversations.view', 'conversations.reply',
        'penalties.manage',
        'audit.view',
    ];

    /** Holding the key also grants the listed ones: nobody can act on a screen they cannot open. */
    private const IMPLIES = [
        'users.manage' => ['users.view'],
        'orders.manage' => ['orders.view'],
        'support.manage' => ['support.view'],
        'categories.manage' => ['categories.view'],
        'categories.delete' => ['categories.view'],
        'managed.manage' => ['managed.view'],
        'managed.billing' => ['managed.view'],
        'sellers.manage' => ['sellers.view'],
        'products.manage' => ['products.view'],
        'conversations.reply' => ['conversations.view'],
    ];

    /** "METHOD uri-after-api/admin/" => any one of these permissions */
    public const ROUTES = [
        'GET analytics/dashboard' => ['analytics.view'],
        'GET analytics/period' => ['analytics.view'],

        'GET users' => ['users.view'],
        'GET users/{id}' => ['users.view'],
        'PUT users/{id}/status' => ['users.manage'],

        'GET orders' => ['orders.view'],
        'GET orders/{id}' => ['orders.view'],
        'PUT orders/{id}/status' => ['orders.manage'],
        'PUT orders/{id}/hold' => ['orders.manage'],
        'POST orders/{id}/message' => ['orders.manage'],

        'GET support' => ['support.view'],
        'GET support/stats' => ['support.view'],
        'GET support/{id}' => ['support.view'],
        'PUT support/{id}' => ['support.manage'],

        'GET categories' => ['categories.view'],
        'GET categories/{category}' => ['categories.view'],
        'POST categories' => ['categories.manage'],
        'PUT categories/{category}' => ['categories.manage'],
        'PATCH categories/{category}' => ['categories.manage'],
        'DELETE categories/{category}' => ['categories.delete'],

        'GET managed-sellers' => ['managed.view'],
        'GET managed-sellers/{userId}' => ['managed.view'],
        'GET upgrade-requests' => ['managed.view'],
        'POST managed-sellers/{userId}/store' => ['managed.manage'],
        'POST managed-sellers/{userId}/store/update' => ['managed.manage'],
        'POST managed-sellers/{userId}/products' => ['managed.manage'],
        // Money and plans
        'PUT managed-sellers/{userId}/subscription' => ['managed.billing'],
        'POST managed-sellers/{userId}/mark-paid' => ['managed.billing'],
        'PUT upgrade-requests/{requestId}/approve' => ['managed.billing'],
        'PUT upgrade-requests/{requestId}/reject' => ['managed.billing'],

        'GET sellers' => ['sellers.view', 'penalties.manage'],
        'GET sellers/{id}' => ['sellers.view'],
        'PUT sellers/{id}/verify' => ['sellers.manage'],
        'PUT sellers/{id}/suspend' => ['sellers.manage'],
        'PUT sellers/{id}/reactivate' => ['sellers.manage'],

        // managed.manage also opens these, but only for managed stores (see allows())
        'GET products' => ['products.view'],
        'GET products/{id}' => ['products.view'],
        'PUT products/{id}' => ['products.manage'],
        'DELETE products/{id}' => ['products.manage'],
        'PUT products/{id}/approve' => ['products.manage'],
        'PUT products/{id}/reject' => ['products.manage'],
        'PUT products/{id}/toggle-active' => ['products.manage'],
        'POST products/{id}/images' => ['products.manage'],
        'PUT products/{id}/images/{imageId}/primary' => ['products.manage'],
        'DELETE products/{id}/images/{imageId}' => ['products.manage'],

        'GET reviews' => ['reviews.manage'],
        'PUT reviews/{review}/approve' => ['reviews.manage'],
        'PUT reviews/{review}/reject' => ['reviews.manage'],
        'DELETE reviews/{review}' => ['reviews.manage'],

        'GET conversations' => ['conversations.view'],
        'GET conversations/{id}' => ['conversations.view'],
        'POST conversations/{id}/reply' => ['conversations.reply'],

        'GET penalties' => ['penalties.manage'],
        'POST penalties' => ['penalties.manage'],

        'GET audit-logs' => ['audit.view'],
    ];

    /** The routes used to edit one product from a managed store's screen. */
    private const MANAGED_PRODUCT_ROUTES = [
        'GET products/{id}', 'PUT products/{id}', 'POST products/{id}/images',
        'PUT products/{id}/images/{imageId}/primary', 'DELETE products/{id}/images/{imageId}',
    ];

    /** Known permissions only, plus the ones they imply. */
    public static function clean(array $chosen): array
    {
        $all = array_values(array_intersect(self::ALL, $chosen));
        foreach ($all as $permission) {
            $all = array_merge($all, self::IMPLIES[$permission] ?? []);
        }

        return array_values(array_intersect(self::ALL, $all));
    }

    public static function has(?User $user, string $permission): bool
    {
        if (!$user) {
            return false;
        }
        if ($user->role === 'admin') {
            return true;
        }

        return $user->role === 'supervisor' && in_array($permission, (array) $user->permissions, true);
    }

    /** May this account call this admin route? $route is "METHOD uri-after-api/admin/". */
    public static function allows(User $user, string $route, ?string $productId = null): bool
    {
        if ($user->role === 'admin') {
            return true;
        }
        if ($user->role !== 'supervisor') {
            return false;
        }

        foreach (self::ROUTES[$route] ?? [] as $permission) {
            if (self::has($user, $permission)) {
                return true;
            }
        }

        if (in_array($route, self::MANAGED_PRODUCT_ROUTES, true)) {
            $needed = str_starts_with($route, 'GET') ? 'managed.view' : 'managed.manage';
            $plan = Product::find($productId)?->seller?->user?->plan;

            return self::has($user, $needed) && in_array($plan, ['managed', 'premium'], true);
        }

        return false;
    }

    /** Active accounts that should hear about something needing $permission: the owner, and supervisors who hold it. */
    public static function team(string $permission): Collection
    {
        return User::whereIn('role', ['admin', 'supervisor'])->where('status', 'active')->get()
            ->filter(fn (User $u) => self::has($u, $permission))
            ->values();
    }
}
