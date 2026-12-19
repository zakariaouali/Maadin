<?php

namespace App\Http\Controllers\Api\Admin;

use App\Models\SupportTicket;
use App\Http\Controllers\Controller;
use App\Models\AdminAuditLog;
use App\Models\Order;
use App\Models\Product;
use App\Models\User;
use Illuminate\Http\Request;

class UserController extends Controller
{
    public function index(Request $request)
    {
        $query = User::query();

        // Team accounts are the owner's business
        if ($request->user()->role !== 'admin') {
            $query->whereIn('role', ['customer', 'seller']);
        }

        if ($request->filled('role')) {
            $query->where('role', $request->role);
        }
        if ($request->filled('status')) {
            $query->where('status', $request->status);
        }
        if ($request->filled('search')) {
            $query->where(function ($q) use ($request) {
                $q->where('name', 'like', "%{$request->search}%")
                  ->orWhere('email', 'like', "%{$request->search}%");
            });
        }

        $users = $query->orderBy('created_at', 'desc')->paginate(20);

        return response()->json($users);
    }

    public function show(Request $request, string $id)
    {
        $isOwner = $request->user()->role === 'admin';
        $user = User::with('seller')->findOrFail($id);
        abort_if(!$isOwner && !in_array($user->role, ['customer', 'seller'], true), 403);
        $seller = $user->seller;
        // Bank details are for the owner, who pays the sellers
        if (!$isOwner) {
            $seller?->makeHidden(['bank_account_number', 'bank_name']);
        }

        $data = $user->toArray();
        $data['stats'] = [
            'orders_count' => $user->orders()->count(),
            'delivered_total' => (float) $user->orders()->where('status', 'delivered')->sum('total_price'),
            'reviews_count' => $user->reviews()->count(),
            'addresses_count' => $user->addresses()->count(),
            'products_count' => $seller ? Product::where('seller_id', $seller->id)->count() : 0,
            'store_orders_count' => $seller ? Order::where('seller_id', $seller->id)->count() : 0,
        ];
        $data['stats']['wishlist_count'] = $user->wishlists()->count();
        $data['recent_orders'] = $user->orders()->latest('id')->limit(50)
            ->get(['id', 'order_number', 'status', 'on_hold', 'total_price', 'shipping_city', 'created_at']);
        $data['addresses'] = $user->addresses()->orderByDesc('id')->get();
        $data['reviews'] = $user->reviews()->with('product:id,name,slug')->latest('id')->limit(20)
            ->get(['id', 'product_id', 'rating', 'content', 'created_at']);
        $data['tickets'] = SupportTicket::where('user_id', $user->id)->latest('id')->limit(20)
            ->get(['id', 'subject', 'status', 'created_at']);
        // What the team did to this account (suspensions, plan changes...)
        $data['history'] = AdminAuditLog::with('admin:id,name')
            ->where('subject_type', 'user')->where('subject_id', $user->id)
            ->orderByDesc('id')->limit(20)->get()
            ->map(fn (AdminAuditLog $l) => [
                'id' => $l->id, 'action' => $l->action, 'admin' => $l->admin?->name,
                'changes' => $l->changes, 'at' => $l->created_at?->toIso8601String(),
            ]);

        return response()->json($data);
    }

    public function updateStatus(Request $request, string $id)
    {
        $user = User::findOrFail($id);

        $validated = $request->validate([
            'status' => 'required|in:active,suspended,banned',
        ]);

        if (in_array($user->role, ['admin', 'supervisor'], true)) {
            return response()->json(['message' => __('Cannot change status of another admin.')], 403);
        }

        $user->update(['status' => $validated['status']]);

        // A suspended/banned seller's store must stop selling too. Coming back
        // to "active" does NOT reopen the store: an admin does that explicitly
        // with "reactivate seller", so a store suspended for its own reasons
        // is never reopened by accident.
        if ($validated['status'] !== 'active' && $user->seller && $user->seller->status !== 'suspended') {
            $user->seller->update(['status' => 'suspended']);
        }

        $this->logAction($request, 'update_user_status', 'user', $user->id, ['status' => $validated['status']]);

        return response()->json($user);
    }

    private function logAction(Request $request, string $action, string $subjectType, int $subjectId, array $changes): void
    {
        \App\Models\AdminAuditLog::create([
            'admin_id' => $request->user()->id,
            'action' => $action,
            'subject_type' => $subjectType,
            'subject_id' => $subjectId,
            'changes' => $changes,
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent(),
        ]);
    }
}