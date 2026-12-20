<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\Concerns\BuildsShop;
use Tests\TestCase;

class SoldPerMetreTest extends TestCase
{
    use RefreshDatabase, BuildsShop;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
    }

    public function test_a_seller_can_mark_a_product_as_sold_per_metre_and_the_shop_exposes_it(): void
    {
        $store = $this->makeSeller();
        $product = $this->makeProduct($store, ['price' => 120]);

        $this->actingAs($store->user)->putJson("/api/seller/products/{$product->id}", ['price' => 120, 'sold_per_metre' => true])->assertOk();
        $this->assertTrue($product->fresh()->sold_per_metre);

        $this->getJson('/api/products')->assertOk()->assertJsonPath('data.0.sold_per_metre', true);
        $this->postJson('/api/cart/status', ['product_ids' => [$product->id]])
            ->assertOk()->assertJsonPath('products.0.sold_per_metre', true);
    }

    public function test_a_product_sold_per_metre_is_ordered_in_whole_metres_like_any_quantity(): void
    {
        $product = $this->makeProduct($this->makeSeller(), ['price' => 120, 'stock_quantity' => 10, 'sold_per_metre' => true]);

        $this->actingAs($this->makeCustomer())
            ->postJson('/api/customer/checkout', $this->checkoutPayload([['product_id' => $product->id, 'quantity' => 3]]))
            ->assertSuccessful();
        $this->assertEquals(7, $product->fresh()->stock_quantity);
    }
}
