<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Models\Conversation;
use App\Models\Notification;
use App\Models\Order;
use App\Models\PlanUpgradeRequest;
use App\Models\Product;
use App\Models\ProductImage;
use App\Models\Seller;
use App\Models\User;
use App\Services\ImageService;
use App\Support\AdminAudit;
use App\Support\NotificationMessages;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

class ManagedSellerController extends Controller
{
    public function __construct(protected ImageService $images) {}

    // ── List (sidebar data — lightweight) ────────────────────────────────────
    public function index()
    {
        $users = User::where('role', 'seller')
            ->whereIn('plan', ['managed', 'premium'])
            ->with(['seller:id,user_id,store_name,store_slug,logo_path,status'])
            ->orderBy('created_at', 'desc')
            ->get(['id', 'name', 'email', 'plan', 'subscription_expires_at', 'monthly_fee']);

        return response()->json($users);
    }

    // ── Full account detail ──────────────────────────────────────────────────
    public function show(string $userId)
    {
        $user = User::where('role', 'seller')
            ->whereIn('plan', ['managed', 'premium'])
            ->findOrFail($userId);

        $seller = $user->seller;

        $data = [
            'user'   => $user,
            'seller' => $seller ? $seller->loadCount(['products', 'orders']) : null,
        ];

        if ($seller) {
            $data['orders'] = Order::where('seller_id', $seller->id)
                ->with('customer:id,name')
                ->orderByDesc('created_at')
                ->get(['id', 'customer_id', 'status', 'total_price', 'created_at']);

            $data['products'] = Product::where('seller_id', $seller->id)
                ->with('primaryImage')
                ->orderByDesc('created_at')
                ->get(['id', 'name', 'price', 'price_max', 'price_is_from', 'is_active', 'is_approved', 'stock_quantity', 'is_made_to_order', 'sold_per_metre', 'created_at']);

            $data['conversations'] = Conversation::where('seller_id', $seller->id)
                ->with(['buyer:id,name,avatar_path', 'product:id,name'])
                ->withCount(['messages as unread_count' => fn($q) => $q->where('is_read', false)])
                ->orderByDesc('last_message_at')
                ->get();
        }

        return response()->json($data);
    }

    // ── Update subscription ──────────────────────────────────────────────────
    public function updateSubscription(Request $request, string $userId)
    {
        $user = User::findOrFail($userId);

        $validated = $request->validate([
            'subscription_expires_at' => 'required|date|after:today',
            'monthly_fee'             => 'nullable|numeric|min:0',
        ]);

        $user->update($validated);
        AdminAudit::record($request, 'update_subscription', 'user', $user->id, $validated);

        // Reactivate store if it was suspended due to expired subscription
        if ($user->seller && $user->seller->status === 'suspended_subscription') {
            $user->seller->update(['status' => 'verified']);
        }

        return response()->json($user->fresh());
    }

    // ── Mark seller as paid (move expiry +1 month) ───────────────────────────
    public function markPaid(Request $request, string $userId)
    {
        $user = User::where('role', 'seller')->whereIn('plan', ['managed', 'premium'])->findOrFail($userId);

        $current = $user->subscription_expires_at ? \Carbon\Carbon::parse($user->subscription_expires_at) : now();
        $newExpiry = ($current->isPast() ? now() : $current)->addMonth();

        $user->update(['subscription_expires_at' => $newExpiry->toDateString()]);
        AdminAudit::record($request, 'mark_subscription_paid', 'user', $user->id, ['new_expiry' => $newExpiry->toDateString()]);

        // Reactivate store if suspended
        if ($user->seller && $user->seller->status === 'suspended_subscription') {
            $user->seller->update(['status' => 'verified']);
        }

        // Notify seller
        $locale = $user->locale ?? 'en';
        [$title, $body] = NotificationMessages::get('subscription.renewed', $locale, [
            'plan' => ucfirst($user->plan),
            'date' => $newExpiry->format('Y-m-d'),
        ]);
        Notification::create([
            'user_id' => $user->id,
            'type'    => 'system',
            'title'   => $title,
            'body'    => $body,
            'link'    => '/seller/subscription',
        ]);

        return response()->json($user->fresh());
    }

    // ── List pending upgrade requests ─────────────────────────────────────────
    public function upgradeRequests()
    {
        $requests = PlanUpgradeRequest::with(['user:id,name,email,plan'])
            ->where('status', 'pending')
            ->orderByDesc('created_at')
            ->get();

        return response()->json($requests);
    }

    // ── Approve upgrade request ───────────────────────────────────────────────
    public function approveUpgrade(Request $request, string $requestId)
    {
        $req = PlanUpgradeRequest::findOrFail($requestId);
        $user = $req->user;

        $req->update(['status' => 'approved', 'admin_notes' => $request->input('notes')]);
        $user->update(['plan' => $req->to_plan]);
        AdminAudit::record($request, 'approve_plan_upgrade', 'user', $user->id, ['to_plan' => $req->to_plan]);

        // Reactivate store if it was paused for upgrade
        if ($user->seller && $user->seller->status === 'upgrade_pending') {
            $user->seller->update(['status' => 'verified']);
        }

        $locale = $user->locale ?? 'en';
        [$title, $body] = NotificationMessages::get('plan.upgrade_approved', $locale, [
            'to' => ucfirst($req->to_plan),
        ]);
        Notification::create(['user_id' => $user->id, 'type' => 'system', 'title' => $title, 'body' => $body, 'link' => '/seller/subscription']);

        return response()->json($req->fresh());
    }

    // ── Reject upgrade request ────────────────────────────────────────────────
    public function rejectUpgrade(Request $request, string $requestId)
    {
        $req = PlanUpgradeRequest::findOrFail($requestId);
        $user = $req->user;

        $req->update(['status' => 'rejected', 'admin_notes' => $request->input('notes')]);
        AdminAudit::record($request, 'reject_plan_upgrade', 'user', (int) $req->user_id, ['to_plan' => $req->to_plan]);

        // Reactivate if paused
        if ($user->seller && $user->seller->status === 'upgrade_pending') {
            $user->seller->update(['status' => 'verified']);
        }

        $locale = $user->locale ?? 'en';
        [$title, $body] = NotificationMessages::get('plan.upgrade_rejected', $locale, [
            'to' => ucfirst($req->to_plan),
        ]);
        Notification::create(['user_id' => $user->id, 'type' => 'system', 'title' => $title, 'body' => $body, 'link' => '/seller/subscription']);

        return response()->json($req->fresh());
    }

    // ── Admin creates store for managed/premium seller ───────────────────────
    public function createStore(Request $request, string $userId)
    {
        $user = User::where('role', 'seller')->whereIn('plan', ['managed', 'premium'])->findOrFail($userId);

        if ($user->seller) {
            return response()->json(['message' => __('This seller already has a store.')], 422);
        }

        $validated = $request->validate([
            'store_name'          => 'required|string|max:255|unique:sellers,store_name',
            'store_description'   => 'nullable|string|max:2000',
            'phone_number'        => 'nullable|string|max:30',
            'bank_name'           => 'nullable|string|max:255',
            'bank_account_number' => 'nullable|string|max:100',
            'logo'                => 'nullable|image|max:4096',
            'banner'              => 'nullable|image|max:6144',
        ]);

        $logoPath = $bannerPath = null;
        if ($request->hasFile('logo'))   $logoPath   = $this->images->upload($request->file('logo'),   'stores/logos');
        if ($request->hasFile('banner')) $bannerPath = $this->images->upload($request->file('banner'), 'stores/banners');

        $seller = Seller::create([
            'user_id'             => $user->id,
            'store_name'          => $validated['store_name'],
            'store_slug'          => $this->uniqueSlug($validated['store_name']),
            'store_description'   => $validated['store_description'] ?? null,
            'phone_number'        => $validated['phone_number'] ?? null,
            'bank_name'           => $validated['bank_name'] ?? null,
            'bank_account_number' => $validated['bank_account_number'] ?? null,
            'logo_path'           => $logoPath,
            'banner_path'         => $bannerPath,
            'status'              => 'verified',
        ]);
        AdminAudit::record($request, 'create_managed_store', 'seller', $seller->id, ['store_name' => $seller->store_name]);

        return response()->json($seller, 201);
    }

    // ── Admin updates managed/premium seller's store ─────────────────────────
    public function updateStore(Request $request, string $userId)
    {
        $user   = User::findOrFail($userId);
        $seller = $user->seller ?? abort(404, 'No store found.');

        $validated = $request->validate([
            'store_name'          => 'sometimes|required|string|max:255|unique:sellers,store_name,' . $seller->id,
            'store_description'   => 'nullable|string|max:2000',
            'phone_number'        => 'nullable|string|max:30',
            'bank_name'           => 'nullable|string|max:255',
            'bank_account_number' => 'nullable|string|max:100',
            'logo'                => 'nullable|image|max:4096',
            'banner'              => 'nullable|image|max:6144',
        ]);

        if ($request->hasFile('logo')) {
            if ($seller->logo_path) $this->images->delete($seller->logo_path);
            $validated['logo_path'] = $this->images->upload($request->file('logo'), 'stores/logos');
        }
        if ($request->hasFile('banner')) {
            if ($seller->banner_path) $this->images->delete($seller->banner_path);
            $validated['banner_path'] = $this->images->upload($request->file('banner'), 'stores/banners');
        }
        if (isset($validated['store_name'])) {
            $validated['store_slug'] = $this->uniqueSlug($validated['store_name'], $seller->id);
        }

        unset($validated['logo'], $validated['banner']);
        $seller->update($validated);
        AdminAudit::record($request, 'update_managed_store', 'seller', $seller->id, ['fields' => array_keys($validated)]);

        return response()->json($seller->fresh());
    }

    // ── Admin adds a product to a managed/premium seller's store ─────────────
    // (Premium: the team lists everything. Managed: sellers add their own, but
    // the team can also list on their behalf, e.g. our own Martisana store.)
    public function createProduct(Request $request, string $userId)
    {
        $user   = User::findOrFail($userId);
        $seller = $user->seller ?? abort(404, 'Create a store first.');

        if (!in_array($user->plan, ['managed', 'premium'])) {
            return response()->json(['message' => __('Only managed or premium stores can have products added by admin.')], 403);
        }

        $validated = $request->validate([
            'category_id'       => 'required|exists:categories,id',
            'name'              => 'required|string|max:255',
            'short_description' => 'nullable|string|max:500',
            'description'       => 'required|string',
            'price'          => 'required|numeric|min:0.01|max:99999.99',
            'price_max' => Product::priceMaxRules($request->input('price')),
            'stock_quantity' => 'required|integer|min:0',
            'is_made_to_order' => 'sometimes|boolean',
            'sold_per_metre' => 'sometimes|boolean',
            'price_is_from' => 'sometimes|boolean',
            'sku'            => 'nullable|string|max:100|unique:products,sku',
            'images'         => 'nullable|array|max:5',
            'images.*'       => 'file|mimetypes:image/jpeg,image/png,image/webp|max:5120',
        ]);

        $validated['seller_id']   = $seller->id;
        $validated['slug']        = $this->uniqueProductSlug($validated['name']);
        $validated['is_approved'] = true;
        $validated['is_active']   = true;

        $product = Product::create($validated);
        AdminAudit::record($request, 'create_managed_product', 'product', $product->id, ['name' => $product->name]);

        if ($request->hasFile('images')) {
            foreach ($request->file('images') as $i => $file) {
                $url = $this->images->upload($file, 'products');
                ProductImage::create(['product_id' => $product->id, 'image_path' => $url, 'display_order' => $i, 'is_primary' => $i === 0]);
            }
        }

        return response()->json($product->load('images'), 201);
    }

    // ── Helpers ───────────────────────────────────────────────────────────────
    private function uniqueSlug(string $name, ?int $ignoreId = null): string
    {
        $slug = Str::slug($name); $orig = $slug; $i = 1;
        while (Seller::where('store_slug', $slug)->when($ignoreId, fn($q) => $q->where('id', '!=', $ignoreId))->exists()) {
            $slug = "{$orig}-{$i}"; $i++;
        }
        return $slug;
    }

    private function uniqueProductSlug(string $name, ?int $ignoreId = null): string
    {
        $slug = Str::slug($name) ?: 'product'; $orig = $slug; $i = 1;
        while (Product::where('slug', $slug)->when($ignoreId, fn($q) => $q->where('id', '!=', $ignoreId))->exists()) {
            $slug = "{$orig}-{$i}"; $i++;
        }
        return $slug;
    }
}
