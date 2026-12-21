<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\Concerns\BuildsShop;
use Tests\TestCase;

class PriceRangeTest extends TestCase
{
    use RefreshDatabase, BuildsShop;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
    }

    public function test_a_seller_can_set_and_remove_an_upper_price_but_not_below_the_price(): void
    {
        $store = $this->makeSeller();
        $product = $this->makeProduct($store, ['price' => 100]);
        $url = "/api/seller/products/{$product->id}";

        $this->actingAs($store->user)->putJson($url, ['price' => 100, 'price_max' => 90])->assertStatus(422)->assertJsonValidationErrors('price_max');
        $this->actingAs($store->user)->putJson($url, ['price' => 100, 'price_max' => 180])->assertOk();
        $this->assertEquals(180, $product->fresh()->price_max);
        $this->actingAs($store->user)->putJson($url, ['price' => 100, 'price_max' => null])->assertOk();
        $this->assertNull($product->fresh()->price_max);
    }

    public function test_a_price_range_cannot_be_ordered_from_the_cart(): void
    {
        $product = $this->makeProduct($this->makeSeller(), ['price' => 100, 'price_max' => 180]);

        $this->actingAs($this->makeCustomer())
            ->postJson('/api/customer/checkout', $this->checkoutPayload([['product_id' => $product->id, 'quantity' => 1]]))
            ->assertStatus(422)->assertJsonValidationErrors('items');
        $this->postJson('/api/cart/status', ['product_ids' => [$product->id]])
            ->assertOk()->assertJsonPath('products.0.available', false);
    }

    public function test_the_price_filter_matches_any_overlap_with_the_range(): void
    {
        $store = $this->makeSeller();
        $this->makeProduct($store, ['name' => 'Fixed', 'price' => 50]);
        $this->makeProduct($store, ['name' => 'Ranged', 'price' => 100, 'price_max' => 300]);

        $names = fn (string $query) => collect($this->getJson("/api/products?{$query}")->assertOk()->json('data'))->pluck('name')->sort()->values()->all();

        $this->assertSame(['Ranged'], $names('min_price=200'));
        $this->assertSame(['Fixed'], $names('max_price=60'));
        $this->assertSame(['Fixed', 'Ranged'], $names('min_price=40&max_price=120'));
    }

    public function test_a_starting_price_drops_the_upper_price_and_cannot_be_ordered(): void
    {
        $store = $this->makeSeller();
        $product = $this->makeProduct($store, ['price' => 100, 'price_max' => 180]);

        $this->actingAs($store->user)->putJson("/api/seller/products/{$product->id}", ['price' => 100, 'price_is_from' => true])->assertOk();
        $this->assertTrue($product->fresh()->price_is_from);
        $this->assertNull($product->fresh()->price_max);

        $this->actingAs($this->makeCustomer())
            ->postJson('/api/customer/checkout', $this->checkoutPayload([['product_id' => $product->id, 'quantity' => 1]]))
            ->assertStatus(422)->assertJsonValidationErrors('items');
        $this->postJson('/api/cart/status', ['product_ids' => [$product->id]])
            ->assertOk()->assertJsonPath('products.0.available', false);
        // no upper limit, so a minimum above the starting price still finds it
        $this->getJson('/api/products?min_price=500')->assertOk()->assertJsonPath('data.0.price_is_from', true);
    }
}
