<?php

namespace App\Http\Controllers\Api\Seller;

use App\Support\Alerts;
use App\Http\Controllers\Controller;
use App\Mail\NewSellerRegisteredMail;
use App\Models\Seller;
use App\Services\ImageService;
use App\Support\AdminNotifier;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;

class StoreController extends Controller
{
    public function __construct(private ImageService $images) {}

    public function show(Request $request)
    {
        $seller = $request->user()->seller;

        if (!$seller) {
            return response()->json(['message' => __('No store found for this account.')], 404);
        }

        return response()->json($seller);
    }

    public function store(Request $request)
    {
        $user = $request->user();

        if (in_array($user->plan, ['managed', 'premium'])) {
            return response()->json(['message' => __('Your store is created and managed by our team. Please contact us.')], 403);
        }

        if ($user->seller) {
            return response()->json(['message' => __('Store already exists for this account.')], 422);
        }

        $validated = $request->validate([
            'store_name'          => 'required|string|min:3|max:100',
            'store_description'   => 'nullable|string',
            'seller_bio'          => 'nullable|string|max:1000',
            'phone_number'        => 'required|string|max:20',
            'bank_account_number' => 'nullable|string',
            'bank_name'           => 'nullable|string',
            'logo_url'            => ['nullable', 'string', 'max:1000', new \App\Rules\CloudinaryUrl],
            'banner_url'          => ['nullable', 'string', 'max:1000', new \App\Rules\CloudinaryUrl],
            'shop_photo_url'      => ['nullable', 'string', 'max:1000', new \App\Rules\CloudinaryUrl],
            'portfolio_urls'      => 'nullable|array|max:4',
            'portfolio_urls.*'    => ['string', 'max:1000', new \App\Rules\CloudinaryUrl],
            'logo'                => 'nullable|file|mimetypes:image/jpeg,image/png,image/webp|max:2048',
            'banner'              => 'nullable|file|mimetypes:image/jpeg,image/png,image/webp|max:5120',
            'shop_photo'          => 'nullable|file|mimetypes:image/jpeg,image/png,image/webp|max:5120',
            'portfolio'           => 'nullable|array|max:4',
            'portfolio.*'         => 'file|mimetypes:image/jpeg,image/png,image/webp|max:5120',
        ]);

        $data = [
            'user_id'             => $user->id,
            'store_name'          => $validated['store_name'],
            'store_description'   => $validated['store_description'] ?? null,
            'seller_bio'          => $validated['seller_bio'] ?? null,
            'phone_number'        => $validated['phone_number'],
            'bank_account_number' => $validated['bank_account_number'] ?? null,
            'bank_name'           => $validated['bank_name'] ?? null,
            'store_slug'          => $this->generateUniqueSlug($validated['store_name']),
        ];

        if ($request->filled('logo_url'))       $data['logo_path']       = $validated['logo_url'];
        elseif ($request->hasFile('logo'))       $data['logo_path']       = $this->images->upload($request->file('logo'), 'stores/logos');

        if ($request->filled('banner_url'))      $data['banner_path']     = $validated['banner_url'];
        elseif ($request->hasFile('banner'))     $data['banner_path']     = $this->images->upload($request->file('banner'), 'stores/banners');

        if ($request->filled('shop_photo_url'))  $data['shop_photo_path'] = $validated['shop_photo_url'];
        elseif ($request->hasFile('shop_photo')) $data['shop_photo_path'] = $this->images->upload($request->file('shop_photo'), 'stores/shop_photos');

        if (!empty($validated['portfolio_urls'])) {
            $data['portfolio_paths'] = $validated['portfolio_urls'];
        } elseif ($request->hasFile('portfolio')) {
            $data['portfolio_paths'] = collect($request->file('portfolio'))
                ->map(fn ($f) => $this->images->upload($f, 'stores/portfolio'))
                ->values()->toArray();
        }

        $seller = Seller::create($data);

        Mail::to(AdminNotifier::email())
            ->send(new NewSellerRegisteredMail($seller->store_name, $user->name, $user->email));
        Alerts::admins('store_created', [$seller->store_name, $user->name, $seller->phone_number], '/admin/sellers', email: false);

        return response()->json($seller, 201);
    }

    public function update(Request $request)
    {
        $seller = $request->user()->seller;

        if (!$seller) {
            return response()->json(['message' => __('No store found for this account.')], 404);
        }

        $validated = $request->validate([
            'store_name'          => 'sometimes|required|string|min:3|max:100',
            'store_description'   => 'nullable|string',
            'seller_bio'          => 'nullable|string|max:1000',
            'phone_number'        => 'sometimes|required|string|max:20',
            'bank_account_number' => 'nullable|string',
            'bank_name'           => 'nullable|string',
            'logo_url'            => ['nullable', 'string', 'max:1000', new \App\Rules\CloudinaryUrl],
            'banner_url'          => ['nullable', 'string', 'max:1000', new \App\Rules\CloudinaryUrl],
            'shop_photo_url'      => ['nullable', 'string', 'max:1000', new \App\Rules\CloudinaryUrl],
            'portfolio_urls'      => 'nullable|array|max:4',
            'portfolio_urls.*'    => ['string', 'max:1000', new \App\Rules\CloudinaryUrl],
            'logo'                => 'nullable|file|mimetypes:image/jpeg,image/png,image/webp|max:2048',
            'banner'              => 'nullable|file|mimetypes:image/jpeg,image/png,image/webp|max:5120',
            'shop_photo'          => 'nullable|file|mimetypes:image/jpeg,image/png,image/webp|max:5120',
            'portfolio'           => 'nullable|array|max:4',
            'portfolio.*'         => 'file|mimetypes:image/jpeg,image/png,image/webp|max:5120',
        ]);

        $data = collect($validated)->except(['logo', 'banner', 'shop_photo', 'portfolio', 'logo_url', 'banner_url', 'shop_photo_url', 'portfolio_urls'])->toArray();

        if (isset($data['store_name']) && $data['store_name'] !== $seller->store_name) {
            $data['store_slug'] = $this->generateUniqueSlug($data['store_name'], $seller->id);
        }

        if ($request->filled('logo_url'))       $data['logo_path']       = $validated['logo_url'];
        elseif ($request->hasFile('logo'))       { $this->images->delete($seller->logo_path); $data['logo_path'] = $this->images->upload($request->file('logo'), 'stores/logos'); }

        if ($request->filled('banner_url'))      $data['banner_path']     = $validated['banner_url'];
        elseif ($request->hasFile('banner'))     { $this->images->delete($seller->banner_path); $data['banner_path'] = $this->images->upload($request->file('banner'), 'stores/banners'); }

        if ($request->filled('shop_photo_url'))  $data['shop_photo_path'] = $validated['shop_photo_url'];
        elseif ($request->hasFile('shop_photo')) { $this->images->delete($seller->shop_photo_path); $data['shop_photo_path'] = $this->images->upload($request->file('shop_photo'), 'stores/shop_photos'); }

        if (!empty($validated['portfolio_urls'])) {
            $data['portfolio_paths'] = $validated['portfolio_urls'];
        } elseif ($request->hasFile('portfolio')) {
            foreach ((array) ($seller->portfolio_paths ?? []) as $old) { $this->images->delete($old); }
            $data['portfolio_paths'] = collect($request->file('portfolio'))
                ->map(fn ($f) => $this->images->upload($f, 'stores/portfolio'))
                ->values()->toArray();
        }

        $seller->update($data);

        if ($seller->wasChanged()) {
            // Field names only: bank numbers must not travel by email
            $changed = array_values(array_diff(array_keys($seller->getChanges()), ['updated_at', 'store_slug']));
            Alerts::admins('store_updated', [$seller->store_name, implode(', ', $changed)], '/admin/sellers');
        }

        return response()->json($seller);
    }

    private function generateUniqueSlug(string $name, ?int $ignoreId = null): string
    {
        $slug     = Str::slug($name);
        $original = $slug;
        $i        = 1;

        while (
            Seller::where('store_slug', $slug)
                ->when($ignoreId, fn ($q) => $q->where('id', '!=', $ignoreId))
                ->exists()
        ) {
            $slug = "{$original}-{$i}";
            $i++;
        }

        return $slug;
    }
}
