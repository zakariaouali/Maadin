<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\Order;
use App\Models\Product;
use App\Models\Seller;
use App\Models\User;
use App\Support\Permissions;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class AnalyticsController extends Controller
{
    public function dashboard(Request $request)
    {
        // A supervisor sees names and messages only for the areas they were given
        $can = fn (string $p) => Permissions::has($request->user(), $p);

        $revenueByMonth = Order::where('payment_status', 'received')
            ->selectRaw('DATE_FORMAT(created_at, "%Y-%m") as month, SUM(total_price) as total')
            ->where('created_at', '>=', now()->subMonths(6))
            ->groupBy('month')
            ->orderBy('month')
            ->get();

        $ordersByStatus = Order::selectRaw('status, COUNT(*) as count')
            ->groupBy('status')
            ->get();

        $recentOrders = Order::with(['customer:id,name', 'seller:id,store_name'])
            ->orderBy('created_at', 'desc')
            ->limit(8)
            ->get(['id', 'customer_id', 'seller_id', 'status', 'total_price', 'created_at']);

        $recentConversations = Conversation::with(['buyer:id,name,avatar_path', 'product:id,name'])
            ->withCount(['messages as unread_count' => fn($q) => $q->where('is_read', false)])
            ->orderBy('last_message_at', 'desc')
            ->limit(5)
            ->get();

        $topSellers = Seller::withCount('orders')
            ->withSum(['orders' => fn($q) => $q->where('payment_status', 'received')], 'total_price')
            ->orderByDesc('orders_sum_total_price')
            ->limit(5)
            ->get(['id', 'store_name', 'store_slug', 'status']);

        return response()->json([
            'total_users'       => User::count(),
            'total_customers'   => User::where('role', 'customer')->count(),
            'total_sellers'     => User::where('role', 'seller')->count(),
            'pending_sellers'   => Seller::where('status', 'pending')->count(),
            'verified_sellers'  => Seller::where('status', 'verified')->count(),
            'total_products'    => Product::count(),
            'active_products'   => Product::where('is_active', true)->count(),
            'pending_products'  => Product::where('is_approved', false)->count(),
            'total_orders'      => Order::count(),
            'pending_orders'    => Order::where('status', 'pending')->count(),
            'delivered_orders'  => Order::where('status', 'delivered')->count(),
            'total_revenue'     => Order::where('payment_status', 'received')->sum('total_price'),
            'revenue_by_month'  => $revenueByMonth,
            'orders_by_status'  => $ordersByStatus,
            'recent_orders'          => $can('orders.view') ? $recentOrders : [],
            'top_sellers'            => $topSellers,
            'recent_conversations'   => $can('conversations.view') ? $recentConversations : [],
            'unread_messages'        => Message::where('is_read', false)->count(),
            'processing_orders'      => Order::whereIn('status', ['pending', 'confirmed'])->count(),
        ]);
    }

    /** Sales, new signups and best sellers over the last N days, compared with the N days before. */
    public function period(Request $request)
    {
        $days = in_array($request->integer('days'), [7, 30, 90, 365], true) ? $request->integer('days') : 30;
        $from = now()->subDays($days - 1)->startOfDay();
        $before = $from->copy()->subDays($days);
        // A year is shown month by month, shorter periods day by day
        $format = $days > 90 ? '%Y-%m' : '%Y-%m-%d';

        // Cancelled orders are not sales
        $sales = fn ($start, $end) => Order::where('status', '!=', 'cancelled')->whereBetween('created_at', [$start, $end]);
        // Suspended accounts are mostly bots: they are not real signups
        $people = fn ($start, $end) => User::whereIn('role', ['customer', 'seller'])->where('status', 'active')
            ->whereBetween('created_at', [$start, $end]);

        $orderRows = $sales($from, now())
            ->selectRaw("DATE_FORMAT(created_at, '{$format}') as d, COUNT(*) as orders, SUM(total_price) as value")
            ->groupBy('d')->get()->keyBy('d');
        $signupRows = $people($from, now())
            ->selectRaw("DATE_FORMAT(created_at, '{$format}') as d, SUM(role = 'customer') as customers, SUM(role = 'seller') as sellers")
            ->groupBy('d')->get()->keyBy('d');

        $series = [];
        $step = $days > 90 ? $from->copy()->startOfMonth() : $from->copy();
        for (; $step <= now(); $days > 90 ? $step->addMonth() : $step->addDay()) {
            $key = $step->format($days > 90 ? 'Y-m' : 'Y-m-d');
            $series[] = [
                'date' => $key,
                'orders' => (int) ($orderRows[$key]->orders ?? 0),
                'value' => (float) ($orderRows[$key]->value ?? 0),
                'customers' => (int) ($signupRows[$key]->customers ?? 0),
                'sellers' => (int) ($signupRows[$key]->sellers ?? 0),
            ];
        }

        $best = DB::table('order_items')
            ->join('orders', 'orders.id', '=', 'order_items.order_id')
            ->leftJoin('sellers', 'sellers.id', '=', 'order_items.seller_id')
            ->whereNull('orders.deleted_at')->where('orders.status', '!=', 'cancelled')
            ->where('orders.created_at', '>=', $from)
            ->groupBy('order_items.product_id', 'sellers.store_name')
            ->selectRaw('order_items.product_id, MAX(order_items.product_name) as name, sellers.store_name as store, SUM(order_items.quantity) as units, SUM(order_items.quantity * order_items.price_at_purchase) as value')
            ->orderByDesc('units')->orderByDesc('value')->limit(10)->get()
            ->map(fn ($r) => ['product_id' => $r->product_id, 'name' => $r->name, 'store' => $r->store, 'units' => (int) $r->units, 'value' => (float) $r->value]);

        $orders = $sales($from, now())->count();
        $value = (float) $sales($from, now())->sum('total_price');
        $previousEnd = $from->copy()->subSecond();

        return response()->json([
            'days' => $days,
            'sales' => [
                'orders' => $orders,
                'value' => $value,
                'collected' => (float) $sales($from, now())->where('payment_status', 'received')->sum('total_price'),
                'average' => $orders ? round($value / $orders, 2) : 0,
            ],
            'signups' => [
                'customers' => $people($from, now())->where('role', 'customer')->count(),
                'sellers' => $people($from, now())->where('role', 'seller')->count(),
            ],
            'previous' => [
                'orders' => $sales($before, $previousEnd)->count(),
                'value' => (float) $sales($before, $previousEnd)->sum('total_price'),
                'signups' => $people($before, $previousEnd)->count(),
            ],
            'series' => $series,
            'best_products' => $best,
            // Names and phone numbers only for those allowed to see users
            'latest_signups' => Permissions::has($request->user(), 'users.view')
                ? $people($from, now())->latest('created_at')->latest('id')->limit(10)->get(['id', 'name', 'role', 'phone', 'created_at'])
                : [],
        ]);
    }
}
