<?php

namespace App\Http\Controllers\Api\Customer;

use App\Support\Alerts;
use App\Http\Controllers\Controller;
use App\Mail\NewReviewMail;
use App\Models\Notification;
use App\Models\Order;
use App\Models\Review;
use App\Models\Seller;
use App\Support\NotificationMessages;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Mail;

class ReviewController extends Controller
{
    public function store(Request $request)
    {
        $validated = $request->validate([
            'order_id' => 'required|exists:orders,id',
            'product_id' => 'required|exists:products,id',
            'rating' => 'required|integer|min:1|max:5',
            'title' => 'nullable|string|max:255',
            'content' => 'required|string|min:10',
        ]);

        $order = $request->user()->orders()->findOrFail($validated['order_id']);

        if ($order->status !== 'delivered') {
            return response()->json([
                'message' => __('You can only review products from delivered orders.'),
            ], 422);
        }

        $itemExists = $order->items()->where('product_id', $validated['product_id'])->exists();

        if (!$itemExists) {
            return response()->json([
                'message' => __('This product was not part of that order.'),
            ], 422);
        }

        // Includes reviews an admin removed: the database allows one review per customer and
        // product even for soft-deleted rows, so inserting another would crash with a 500.
        $alreadyReviewed = Review::withTrashed()->where('product_id', $validated['product_id'])
            ->where('customer_id', $request->user()->id)
            ->exists();

        if ($alreadyReviewed) {
            return response()->json([
                'message' => __('You have already reviewed this product.'),
            ], 422);
        }

        $review = Review::create([
            'product_id' => $validated['product_id'],
            'order_id' => $order->id,
            'customer_id' => $request->user()->id,
            'seller_id' => $order->seller_id,
            'rating' => $validated['rating'],
            'title' => $validated['title'] ?? null,
            'content' => $validated['content'],
            'is_verified_purchase' => true,
            'status' => 'approved', // auto-approve for MVP; admin moderation can flag later
        ]);

        $this->recalculateProductRating($validated['product_id']);
        $this->recalculateSellerRating($order->seller_id);

        Alerts::admins('review_new', [$review->product->name ?? null, $validated['rating'] . '/5', mb_substr($validated['content'], 0, 200), $request->user()->name], '/admin/reviews');

        // Notify the seller in their preferred language
        $seller = Seller::with('user')->find($order->seller_id);
        if ($seller) {
            $locale = $seller->user->locale ?? 'en';
            $productName = $review->product->name ?? 'product';
            [$title, $body] = NotificationMessages::get('review.received', $locale, [
                'product' => $productName,
                'rating'  => $validated['rating'],
            ]);
            Notification::send($seller->user_id, 'product', $title, $body, '/seller/products', ['review_id' => $review->id]);
            Mail::to($seller->user->email)->send(new NewReviewMail($productName, $validated['rating'], $locale));
        }

        return response()->json($review, 201);
    }

    public function update(Request $request, string $id)
    {
        $review = Review::where('customer_id', $request->user()->id)->findOrFail($id);

        $validated = $request->validate([
            'rating' => 'sometimes|required|integer|min:1|max:5',
            'title' => 'nullable|string|max:255',
            'content' => 'sometimes|required|string|min:10',
        ]);

        $review->update($validated);

        $this->recalculateProductRating($review->product_id);
        $this->recalculateSellerRating($review->seller_id);

        return response()->json($review);
    }

    public function destroy(Request $request, string $id)
    {
        $review = Review::where('customer_id', $request->user()->id)->findOrFail($id);
        $productId = $review->product_id;
        $sellerId = $review->seller_id;

        // The customer removing their own review is permanent, so they can write a new one later
        // (a soft delete would keep blocking them through the unique index).
        $review->forceDelete();

        $this->recalculateProductRating($productId);
        $this->recalculateSellerRating($sellerId);

        return response()->json(['message' => __('Review deleted')]);
    }

    public function myReviews(Request $request)
    {
        $reviews = Review::where('customer_id', $request->user()->id)
            ->with('product:id,name,slug')
            ->orderBy('created_at', 'desc')
            ->get();

        return response()->json($reviews);
    }

    private function recalculateProductRating(int $productId): void
    {
        $stats = Review::where('product_id', $productId)
            ->where('status', 'approved')
            ->selectRaw('AVG(rating) as avg_rating, COUNT(*) as total')
            ->first();

        \App\Models\Product::where('id', $productId)->update([
            'rating' => round($stats->avg_rating ?? 0, 2),
            'total_reviews' => $stats->total ?? 0,
        ]);
    }

    private function recalculateSellerRating(int $sellerId): void
    {
        $stats = Review::where('seller_id', $sellerId)
            ->where('status', 'approved')
            ->selectRaw('AVG(rating) as avg_rating, COUNT(*) as total')
            ->first();

        \App\Models\Seller::where('id', $sellerId)->update([
            'rating' => round($stats->avg_rating ?? 0, 2),
            'total_reviews' => $stats->total ?? 0,
        ]);
    }
}