<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class Product extends Model
{
    use HasFactory, SoftDeletes;

    protected $fillable = [
        'seller_id', 'category_id', 'name', 'slug', 'description',
        'short_description', 'price', 'price_max', 'price_is_from', 'cost', 'stock_quantity', 'is_made_to_order', 'sold_per_metre', 'sku',
        'rating', 'total_reviews', 'total_sales', 'is_active', 'is_approved',
    ];

    protected $casts = [
        'price' => 'decimal:2',
        'price_max' => 'decimal:2',
        'cost' => 'decimal:2',
        'rating' => 'decimal:2',
        'is_active' => 'boolean',
        'is_approved' => 'boolean',
        'is_made_to_order' => 'boolean',
        'sold_per_metre' => 'boolean',
        'price_is_from' => 'boolean',
    ];

    public function seller()
    {
        return $this->belongsTo(Seller::class);
    }

    public function category()
    {
        return $this->belongsTo(Category::class);
    }

    public function images()
    {
        return $this->hasMany(ProductImage::class);
    }

    public function reviews()
    {
        return $this->hasMany(Review::class);
    }

    public function orderItems()
    {
        return $this->hasMany(OrderItem::class);
    }

    public function wishlists()
    {
        return $this->hasMany(Wishlist::class);
    }

    public function primaryImage()
    {
        return $this->hasOne(ProductImage::class)->where('is_primary', true);
    }

    /** Rules for the optional upper price: it has to be above the starting price. */
    /** A range or a "from" price: agreed with the seller, not bought from the cart. */
    public function priceIsAgreed(): bool
    {
        return $this->price_max !== null || (bool) $this->price_is_from;
    }

    protected static function booted(): void
    {
        // "from 500" has no upper price
        static::saving(function (Product $product) {
            if ($product->price_is_from) {
                $product->price_max = null;
            }
        });
    }

    public static function priceMaxRules($price): array
    {
        return ['nullable', 'numeric', 'max:99999.99', function (string $attribute, $value, \Closure $fail) use ($price) {
            if (is_numeric($price) && is_numeric($value) && (float) $value <= (float) $price) {
                $fail(__('The highest price must be more than the starting price.'));
            }
        }];
    }

    /** "Most popular": our own stores first, then the most sold, then the newest. */
    public function scopePopular($query)
    {
        $featured = Seller::whereIn('store_slug', config('shop.featured_stores'))->pluck('id')->all();
        if ($featured) {
            $marks = implode(',', array_fill(0, count($featured), '?'));
            $query->orderByRaw("CASE WHEN seller_id IN ({$marks}) THEN 0 ELSE 1 END", $featured);
        }

        return $query->orderBy('total_sales', 'desc')->orderBy('created_at', 'desc');
    }

    public function scopeActive($query)
    {
        return $query->where('is_active', true)->where('is_approved', true);
    }

    public function scopeInStock($query)
    {
        return $query->where(fn ($q) => $q->where('stock_quantity', '>', 0)->orWhere('is_made_to_order', true));
    }
}