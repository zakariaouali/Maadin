<?php

namespace App\Http\Controllers\Api\Customer;

use App\Support\Permissions;
use App\Support\Alerts;
use App\Http\Controllers\Controller;
use App\Mail\OrderPlacedMail;
use App\Mail\OrderReceivedMail;
use App\Models\IdempotencyKey;
use App\Models\Notification;
use App\Support\NotificationMessages;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\Seller;
use App\Models\User;
use App\Support\AdminNotifier;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\ValidationException;

class CheckoutController extends Controller
{
    public function store(Request $request)
    {
        $validated = $request->validate([
            'idempotency_key' => 'required|string|max:100',
            'items' => 'required|array|min:1',
            'items.*.product_id' => 'required|exists:products,id',
            'items.*.quantity' => 'required|integer|min:1',
            'shipping_address' => 'required|string|max:255',
            'shipping_city' => 'required|string|max:100',
            'shipping_phone' => 'required|string|max:20',
            'shipping_postal_code' => 'nullable|string|max:10',
            'notes' => 'nullable|string',
        ]);

        $userId = $request->user()->id;
        $key = $validated['idempotency_key'];

        // If we've already processed this exact key, return the cached result
        $existing = IdempotencyKey::where('key', $key)->where('user_id', $userId)->first();
        if ($existing) {
            return response()->json($existing->response, 201);
        }

        // The same product can appear on several lines: merge them so the stock
        // check below sees the real total instead of each line on its own.
        $cartItems = collect($validated['items'])
            ->groupBy('product_id')
            ->map(fn ($lines, $productId) => [
                'product_id' => (int) $productId,
                'quantity' => $lines->sum('quantity'),
            ])
            ->values()
            ->all();

        $orders = DB::transaction(function () use ($validated, $cartItems, $request, $key, $userId) {
            $createdOrders = [];
            $itemsBySeller = [];

            foreach ($cartItems as $cartItem) {
                $product = Product::where('id', $cartItem['product_id'])
                    ->lockForUpdate()
                    ->first();

                // Same rule as the public shop: active AND approved by an admin
                if (!$product || !$product->is_active || !$product->is_approved) {
                    throw ValidationException::withMessages([
                        'items' => __('A product in your cart is no longer available.'),
                    ]);
                }

                if ($product->seller->status !== 'verified') {
                    throw ValidationException::withMessages([
                        'items' => __('":name" is no longer available.', ['name' => $product->name]),
                    ]);
                }

                // No buying from your own store (fake orders, self-reviews)
                if ($product->seller->user_id === $userId) {
                    throw ValidationException::withMessages([
                        'items' => __("You can't order your own product (\":name\").",['name' => $product->name]),
                    ]);
                }

                // A price range has no single amount to charge: the price is agreed with the seller
                if ($product->price_max !== null) {
                    throw ValidationException::withMessages([
                        'items' => __('The price of ":name" is agreed with the seller. Remove it from your cart and message the seller.', ['name' => $product->name]),
                    ]);
                }
                // "Sur commande" products are made after the order: no stock to run out of
                if (!$product->is_made_to_order && $product->stock_quantity < $cartItem['quantity']) {
                    throw ValidationException::withMessages([
                        'items' => __('Only :count left of ":name".', ['count' => $product->stock_quantity, 'name' => $product->name]),
                    ]);
                }

                $itemsBySeller[$product->seller_id][] = [
                    'product' => $product,
                    'quantity' => $cartItem['quantity'],
                ];
            }

            foreach ($itemsBySeller as $sellerId => $items) {
                $total = collect($items)->sum(fn($i) => $i['product']->price * $i['quantity']);

                $order = Order::create([
                    'customer_id' => $userId,
                    'seller_id' => $sellerId,
                    // Temporary unique value; replaced right below with a number built
                    // from the row's own id. Building it from "highest id + 1" collided
                    // with soft-deleted orders (the max query ignores them but the
                    // unique index does not) and made every checkout fail with a 500.
                    'order_number' => 'TMP-' . (string) \Illuminate\Support\Str::uuid(),
                    'status' => 'pending',
                    'total_price' => $total,
                    'shipping_address' => $validated['shipping_address'],
                    'shipping_city' => $validated['shipping_city'],
                    'shipping_phone' => $validated['shipping_phone'],
                    'shipping_postal_code' => $validated['shipping_postal_code'] ?? null,
                    'payment_method' => 'cash',
                    'payment_status' => 'pending',
                    'notes' => $validated['notes'] ?? null,
                ]);

                $order->update([
                    'order_number' => 'ORD-' . now()->format('Y') . '-' . str_pad((string) $order->id, 6, '0', STR_PAD_LEFT),
                ]);

                foreach ($items as $item) {
                    OrderItem::create([
                        'order_id' => $order->id,
                        'product_id' => $item['product']->id,
                        'seller_id' => $sellerId,
                        'quantity' => $item['quantity'],
                        'price_at_purchase' => $item['product']->price,
                        'product_name' => $item['product']->name,
                    ]);

                    if (!$item['product']->is_made_to_order) {
                        $item['product']->decrement('stock_quantity', $item['quantity']);
                    }
                    $item['product']->increment('total_sales', $item['quantity']);
                }

                $order->load('items');
                $createdOrders[] = $order;

                // Notify the seller about the new order
                $store = Seller::with('user')->find($sellerId);
                if ($store) {
                    $locale = $store->user->locale ?? 'en';
                    [$title, $body] = NotificationMessages::get('order.placed', $locale, [
                        'number' => $order->order_number,
                        'amount' => number_format($total, 2),
                    ]);
                    Notification::send($store->user_id, 'order', $title, $body, '/seller/orders/' . $order->id, ['order_id' => $order->id]);
                    Mail::to($store->user->email)->send(new OrderReceivedMail($order, $locale));
                }

                // Confirmation email to the customer — one per seller order, matching the cart split
                Mail::to($request->user()->email)->send(new OrderPlacedMail($order, $request->user()->locale ?? 'en'));

                // The team processes orders for managed/premium stores, so they get their own alert
                // (the store account's inbox may be one nobody reads). It must never break a checkout.
                if ($store && in_array($store->user?->plan, ['managed', 'premium'], true)) {
                    $this->alertAdmins($order, $store->store_name, $total);
                } else {
                    // Orders on self-run stores: the seller handles them, the team is told
                    Alerts::admins('order_new', [$order->order_number, $store?->store_name, number_format((float) $total, 2) . ' MAD', $request->user()->name, $order->shipping_city], '/admin/orders');
                }
            }

            // Record the idempotency key with the response, inside the same transaction
            IdempotencyKey::create([
                'key' => $key,
                'user_id' => $userId,
                'response' => $createdOrders,
            ]);

            return $createdOrders;
        });

        return response()->json($orders, 201);
    }

    private function alertAdmins(Order $order, string $storeName, float|int|string $total): void
    {
        try {
            foreach (Permissions::team('orders.view') as $admin) {
                [$title, $body] = NotificationMessages::get('order.managed_new', $admin->locale ?? 'ar', [
                    'number' => $order->order_number,
                    'store' => $storeName,
                    'amount' => number_format((float) $total, 2),
                ]);
                Notification::send($admin->id, 'order', $title, $body, '/admin/orders', ['order_id' => $order->id]);
            }
            Mail::to(AdminNotifier::email())->send(new OrderReceivedMail($order, 'ar'));
        } catch (\Throwable $e) {
            report($e);
        }
    }
}