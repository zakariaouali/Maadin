<?php

namespace Tests\Feature;

use App\Models\Order;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\Concerns\BuildsShop;
use Tests\TestCase;

class AnalyticsTest extends TestCase
{
    use RefreshDatabase, BuildsShop;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
    }

    private function buy(User $buyer, int $productId, int $quantity): int
    {
        return $this->actingAs($buyer)
            ->postJson('/api/customer/checkout', $this->checkoutPayload([['product_id' => $productId, 'quantity' => $quantity]]))
            ->assertCreated()->json('0.id');
    }

    public function test_sales_signups_and_best_sellers_leave_out_cancelled_orders_and_suspended_accounts(): void
    {
        $owner = $this->makeAdmin();
        $store = $this->makeSeller();
        $popular = $this->makeProduct($store, ['name' => 'Popular', 'price' => 100, 'stock_quantity' => 50]);
        $other = $this->makeProduct($store, ['name' => 'Other', 'price' => 50, 'stock_quantity' => 50]);
        $buyer = $this->makeCustomer();
        $this->makeCustomer('bot@example.test')->update(['status' => 'suspended']);

        $this->buy($buyer, $popular->id, 3);
        $this->buy($buyer, $other->id, 1);
        Order::findOrFail($this->buy($buyer, $other->id, 5))->update(['status' => 'cancelled']);

        $data = $this->actingAs($owner)->getJson('/api/admin/analytics/period?days=7')->assertOk()->json();

        $this->assertSame(2, $data['sales']['orders']);
        $this->assertEquals(350, $data['sales']['value']);
        $this->assertSame(['Popular', 'Other'], array_column($data['best_products'], 'name'));
        $this->assertSame([3, 1], array_column($data['best_products'], 'units'));
        $this->assertSame(['customers' => 1, 'sellers' => 1], $data['signups']);
        $this->assertCount(7, $data['series']);
        $this->assertSame(2, array_sum(array_column($data['series'], 'orders')));
    }

    public function test_an_analytics_only_supervisor_sees_no_names_or_messages(): void
    {
        $this->makeCustomer();
        $helper = new User();
        $helper->forceFill(['name' => 'H', 'email' => 'h@example.test', 'password' => 'secret-pass-123', 'role' => 'supervisor', 'plan' => 'starter', 'status' => 'active', 'locale' => 'en', 'permissions' => ['analytics.view']])->save();

        $this->actingAs($helper)->getJson('/api/admin/analytics/period')->assertOk()->assertJsonPath('latest_signups', []);
        $this->actingAs($helper)->getJson('/api/admin/analytics/dashboard')->assertOk()
            ->assertJsonPath('recent_orders', [])->assertJsonPath('recent_conversations', []);
    }

    public function test_our_own_store_comes_first_under_most_popular(): void
    {
        $other = $this->makeSeller();
        $ours = $this->makeSeller('ours@example.test', 'Our Store');
        config(['shop.featured_stores' => [$ours->store_slug]]);
        $this->makeProduct($other, ['name' => 'Theirs'])->forceFill(['total_sales' => 99])->save();
        $this->makeProduct($ours, ['name' => 'Ours']);

        $this->getJson('/api/products')->assertOk()->assertJsonPath('data.0.name', 'Ours');
        $this->getJson('/api/products?sort=popular')->assertOk()->assertJsonPath('data.0.name', 'Ours');
    }

    public function test_products_show_the_most_sold_first_by_default(): void
    {
        $store = $this->makeSeller();
        $sold = $this->makeProduct($store, ['name' => 'Sold', 'created_at' => now()->subDay()]);
        $sold->forceFill(['total_sales' => 9])->save();
        $this->makeProduct($store, ['name' => 'Brand new']);

        $this->getJson('/api/products')->assertOk()->assertJsonPath('data.0.name', 'Sold');
        $this->getJson('/api/products?sort=newest')->assertOk()->assertJsonPath('data.0.name', 'Brand new');
    }
}
