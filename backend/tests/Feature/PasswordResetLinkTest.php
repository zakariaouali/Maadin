<?php

namespace Tests\Feature;

use App\Mail\PasswordResetMail;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\Concerns\BuildsShop;
use Tests\TestCase;

class PasswordResetLinkTest extends TestCase
{
    use RefreshDatabase, BuildsShop;

    public function test_links_use_one_address_when_the_setting_lists_several(): void
    {
        $before = $_SERVER['FRONTEND_URL'] ?? null;
        $_SERVER['FRONTEND_URL'] = 'https://shop.example/,https://www.shop.example';

        $url = (require config_path('app.php'))['frontend_url'];

        if ($before === null) {
            unset($_SERVER['FRONTEND_URL']);
        } else {
            $_SERVER['FRONTEND_URL'] = $before;
        }

        $this->assertSame('https://shop.example', $url);
    }

    public function test_the_emailed_link_opens_the_reset_page_and_its_token_works(): void
    {
        Mail::fake();
        config(['app.frontend_url' => 'https://shop.example']);
        $user = $this->makeCustomer();
        $user->update(['locale' => 'ar']);

        $this->postJson('/api/forgot-password', ['email' => $user->email])->assertOk();

        $link = null;
        Mail::assertQueued(PasswordResetMail::class, function (PasswordResetMail $m) use (&$link) {
            $link = $m->resetUrl;

            return true;
        });
        $this->assertStringStartsWith('https://shop.example/ar/reset-password?token=', $link);

        parse_str(parse_url($link, PHP_URL_QUERY), $query);
        $this->postJson('/api/reset-password', [
            'token' => $query['token'], 'email' => $query['email'],
            'password' => 'brand-new-pass-1', 'password_confirmation' => 'brand-new-pass-1',
        ])->assertOk();
    }
}
