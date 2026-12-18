<?php

namespace Tests\Feature;

use App\Mail\AlertMail;
use App\Models\Notification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\Concerns\BuildsShop;
use Tests\TestCase;

class AlertsTest extends TestCase
{
    use RefreshDatabase, BuildsShop;

    protected function setUp(): void
    {
        parent::setUp();
        config(['mail.admin_notification_email' => 'team@example.test']);
        Mail::fake();
    }

    private function assertAdminTold(int $adminId, string $title, bool $email = true): void
    {
        $this->assertTrue(Notification::where('user_id', $adminId)->where('title', $title)->exists(), "no in-app alert: {$title}");
        if ($email) {
            Mail::assertQueued(AlertMail::class, fn ($m) => $m->title === $title && $m->hasTo('team@example.test'));
        }
    }

    public function test_a_new_starter_seller_reaches_the_admin_with_their_phone(): void
    {
        $admin = $this->makeAdmin();

        $this->postJson('/api/register', [
            'name' => 'Stand Visitor', 'email' => 'visitor@example.test', 'password' => 'secret-pass-123',
            'role' => 'seller', 'phone' => '0611111111', 'fill_seconds' => 20,
        ])->assertOk();

        $this->assertAdminTold($admin->id, 'New seller account');
        Mail::assertQueued(AlertMail::class, fn ($m) => in_array('0611111111', $m->details, true));
    }

    public function test_orders_and_cancellations_on_a_self_run_store_reach_the_admin(): void
    {
        $admin = $this->makeAdmin();
        $product = $this->makeProduct($this->makeSeller());
        $buyer = $this->makeCustomer();

        $orders = $this->actingAs($buyer)
            ->postJson('/api/customer/checkout', $this->checkoutPayload([['product_id' => $product->id, 'quantity' => 1]]))
            ->assertCreated()->json();
        $this->assertAdminTold($admin->id, 'New order');

        $this->actingAs($buyer)->putJson("/api/customer/orders/{$orders[0]['id']}/cancel")->assertOk();
        $this->assertAdminTold($admin->id, 'A customer cancelled an order');
    }

    public function test_a_submitted_product_reaches_the_admin_and_the_seller_hears_the_decision(): void
    {
        $admin = $this->makeAdmin();
        $store = $this->makeSeller();
        $category = $this->makeProduct($store)->category_id;

        $id = $this->actingAs($store->user)->postJson('/api/seller/products', [
            'category_id' => $category, 'name' => 'Cedar box', 'description' => 'Hand made.', 'price' => 90, 'stock_quantity' => 2,
        ])->assertCreated()->json('id');
        $this->assertAdminTold($admin->id, 'Product waiting for your approval');

        $this->actingAs($admin)->putJson("/api/admin/products/{$id}/approve")->assertOk();

        $this->assertTrue(Notification::where('user_id', $store->user_id)->where('title', 'Your product is now online')->exists());
        Mail::assertQueued(AlertMail::class, fn ($m) => $m->hasTo($store->user->email));
    }

    public function test_a_missing_admin_inbox_never_breaks_the_action(): void
    {
        config(['mail.admin_notification_email' => null]);
        $this->makeAdmin();
        $store = $this->makeSeller();
        $category = $this->makeProduct($store)->category_id;

        $this->actingAs($store->user)->postJson('/api/seller/products', [
            'category_id' => $category, 'name' => 'Cedar box', 'description' => 'Hand made.', 'price' => 90, 'stock_quantity' => 2,
        ])->assertCreated();
    }
}
