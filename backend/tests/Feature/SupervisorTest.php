<?php

namespace Tests\Feature;

use App\Models\Notification;
use App\Models\User;
use App\Support\Permissions;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Route;
use Tests\Concerns\BuildsShop;
use Tests\TestCase;

class SupervisorTest extends TestCase
{
    use RefreshDatabase, BuildsShop;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
    }

    private function supervisor(array $permissions): User
    {
        $user = new User();
        $user->forceFill([
            'name' => 'Helper', 'email' => 'helper' . uniqid() . '@example.test', 'password' => 'secret-pass-123',
            'role' => 'supervisor', 'plan' => 'starter', 'status' => 'active', 'locale' => 'en',
            'permissions' => Permissions::clean($permissions),
        ])->save();

        return $user;
    }

    /** Every admin route, so a new one cannot slip through unnoticed. */
    private function adminRoutes(): array
    {
        $found = [];
        foreach (Route::getRoutes() as $route) {
            if (str_starts_with($route->uri(), 'api/admin/')) {
                foreach (array_diff($route->methods(), ['HEAD']) as $method) {
                    $found[] = [$method, $route->uri()];
                }
            }
        }

        return $found;
    }

    public function test_a_supervisor_with_no_permissions_is_refused_on_every_admin_route(): void
    {
        $nobody = $this->supervisor([]);

        foreach ($this->adminRoutes() as [$method, $uri]) {
            $url = '/' . preg_replace('/\{[^}]+\}/', '1', $uri);
            $status = $this->actingAs($nobody)->json($method, $url)->getStatusCode();
            // Laravel looks up {category} and {review} records before any permission check, so a made-up id is a 404
            $expected = preg_match('/\{(category|review)\}/', $uri) ? [403, 404] : [403];
            $this->assertContains($status, $expected, "{$method} {$uri}");
        }

        $category = $this->makeProduct($this->makeSeller())->category_id;
        $this->actingAs($nobody)->deleteJson("/api/admin/categories/{$category}")->assertStatus(403);
        $this->actingAs($nobody)->getJson("/api/admin/categories/{$category}")->assertStatus(403);
    }

    public function test_every_listed_permission_route_exists(): void
    {
        $real = array_map(fn ($r) => $r[0] . ' ' . substr($r[1], strlen('api/admin/')), $this->adminRoutes());

        foreach (array_keys(Permissions::ROUTES) as $listed) {
            if (!str_starts_with($listed, 'PATCH')) {
                $this->assertContains($listed, $real);
            }
        }
    }

    public function test_even_with_every_permission_a_supervisor_cannot_manage_the_team(): void
    {
        $all = $this->supervisor(Permissions::ALL);
        $other = $this->supervisor(['users.view']);

        $this->actingAs($all)->getJson('/api/admin/team')->assertStatus(403);
        $this->actingAs($all)->postJson('/api/admin/team', [])->assertStatus(403);
        $this->actingAs($all)->putJson("/api/admin/team/{$all->id}", ['permissions' => ['audit.view']])->assertStatus(403);
        $this->actingAs($all)->deleteJson("/api/admin/team/{$other->id}")->assertStatus(403);
        $this->actingAs($all)->putJson("/api/admin/users/{$other->id}/status", ['status' => 'banned'])->assertStatus(403);
    }

    public function test_the_read_only_users_permission_shows_people_but_cannot_touch_them(): void
    {
        $owner = $this->makeAdmin();
        $store = $this->makeSeller();
        $store->update(['bank_name' => 'Bank', 'bank_account_number' => '123456789']);
        $buyer = $this->makeCustomer();
        $helper = $this->supervisor(['users.view']);

        $listed = $this->actingAs($helper)->getJson('/api/admin/users')->assertOk()->json('data');
        $this->assertEqualsCanonicalizing([$store->user_id, $buyer->id], array_column($listed, 'id'));

        $seen = $this->actingAs($helper)->getJson("/api/admin/users/{$store->user_id}")->assertOk();
        $this->assertArrayNotHasKey('bank_account_number', $seen->json('seller'));
        $this->actingAs($helper)->getJson("/api/admin/users/{$owner->id}")->assertStatus(403);
        $this->actingAs($helper)->putJson("/api/admin/users/{$buyer->id}/status", ['status' => 'banned'])->assertStatus(403);
        $this->assertSame('active', $buyer->fresh()->status);

        $this->actingAs($owner)->getJson("/api/admin/users/{$store->user_id}")
            ->assertOk()->assertJsonPath('seller.bank_account_number', '123456789');
    }

    public function test_managed_store_rights_do_not_reach_other_sellers_products(): void
    {
        $managed = $this->makeProduct($this->makeSeller('m@example.test', 'Managed Store', 'managed'));
        $selfRun = $this->makeProduct($this->makeSeller('s@example.test', 'Own Store'));
        $helper = $this->supervisor(['managed.manage']);

        $this->actingAs($helper)->getJson("/api/admin/products/{$managed->id}")->assertOk();
        $this->actingAs($helper)->putJson("/api/admin/products/{$managed->id}", ['price' => 150])->assertOk();
        $this->actingAs($helper)->getJson("/api/admin/products/{$selfRun->id}")->assertStatus(403);
        $this->actingAs($helper)->putJson("/api/admin/products/{$selfRun->id}", ['price' => 1])->assertStatus(403);
        $this->actingAs($helper)->deleteJson("/api/admin/products/{$managed->id}")->assertStatus(403);
    }

    public function test_the_owner_creates_a_supervisor_who_can_sign_in_and_is_limited(): void
    {
        $owner = $this->makeAdmin();

        $id = $this->actingAs($owner)->postJson('/api/admin/team', [
            'name' => 'Sara', 'email' => 'sara@example.test', 'password' => 'long-password-1',
            'permissions' => ['orders.manage', 'categories.manage'],
        ])->assertCreated()->assertJsonPath('permissions', ['orders.view', 'orders.manage', 'categories.view', 'categories.manage'])->json('id');

        $sara = User::find($id);
        $this->actingAs($sara)->getJson('/api/admin/orders')->assertOk();
        $this->actingAs($sara)->getJson('/api/admin/analytics/dashboard')->assertStatus(403);

        $this->actingAs($owner)->putJson("/api/admin/team/{$id}", ['status' => 'suspended'])->assertOk();
        $this->actingAs($sara->fresh())->getJson('/api/admin/orders')->assertStatus(403);

        $this->actingAs($owner)->deleteJson("/api/admin/team/{$id}")->assertOk();
        $this->assertNull(User::find($id));
    }

    public function test_signup_can_never_create_a_supervisor(): void
    {
        $this->postJson('/api/register', [
            'name' => 'Sneaky', 'email' => 'sneaky@example.test', 'password' => 'secret-pass-123',
            'role' => 'supervisor', 'permissions' => Permissions::ALL, 'fill_seconds' => 20,
        ])->assertStatus(422);
    }

    public function test_alerts_reach_only_the_supervisors_who_work_on_that_area(): void
    {
        $orders = $this->supervisor(['orders.view']);
        $support = $this->supervisor(['support.view']);
        $product = $this->makeProduct($this->makeSeller());

        $this->actingAs($this->makeCustomer())
            ->postJson('/api/customer/checkout', $this->checkoutPayload([['product_id' => $product->id, 'quantity' => 1]]))
            ->assertCreated();

        $this->assertTrue(Notification::where('user_id', $orders->id)->exists());
        $this->assertFalse(Notification::where('user_id', $support->id)->exists());
    }
}
