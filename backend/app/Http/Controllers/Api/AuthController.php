<?php

namespace App\Http\Controllers\Api;

use App\Support\Alerts;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\ImageService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use App\Mail\NewCustomerRegisteredMail;
use App\Mail\PasswordResetMail;
use App\Mail\SellerPlanRequestMail;
use App\Mail\WelcomeEmail;
use App\Support\AdminNotifier;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;

class AuthController extends Controller
{
    public function __construct(private ImageService $images) {}
    // REGISTER
    public function register(Request $request)
    {
        // Bot traps, checked first so a bot costs us nothing: `website` is a hidden field real people never
        // see or fill, and the form measures how long the person took (people need more than 3 seconds).
        if ($request->filled('website') || (int) $request->input('fill_seconds', 0) < 3) {
            return response()->json(['message' => __('Please try again in a moment.')], 422);
        }

        $request->validate([
            'name'     => 'required|string|max:255',
            'email'    => 'required|string|email|unique:users',
            'password' => ['required', 'string', Password::min(8)],
            'phone'    => 'nullable|string|max:20',
            'role'     => 'nullable|in:customer,seller',
            'plan'     => 'nullable|in:starter,managed,premium',
        ]);

        $role = $request->role ?? 'customer';

        $locale = $request->header('X-Locale');
        $locale = in_array($locale, ['en', 'fr', 'ar']) ? $locale : 'en';

        $user = User::create([
            'name'     => $request->name,
            'email'    => $request->email,
            'password' => Hash::make($request->password),
            'phone'    => $request->phone,
            'role'     => $role,
            'plan'     => $role === 'seller' ? ($request->plan ?? 'starter') : 'starter',
            'status'   => 'active',
            'locale'   => $locale,
        ]);

        // Only the website (which sends its Origin) gets a session. A request without one, such as a script
        // calling the API directly, used to crash here with a 500; now it just is not signed in.
        if ($request->hasSession()) {
            Auth::login($user);
            $request->session()->regenerate();
        }

        Mail::to($user->email)->send(new WelcomeEmail($user->name, $role, $locale));

        // Every signup reaches the team. The two cases below that have their own email only add the in-app alert.
        Alerts::admins(
            $role === 'seller' ? 'seller_signup' : 'customer_signup',
            [$user->name, $user->email, $user->phone, $role === 'seller' ? $user->plan : null],
            '/admin/users/' . $user->id,
            email: $role === 'seller' && $user->plan === 'starter',
        );

        if ($role === 'customer') {
            Mail::to(AdminNotifier::email())
                ->send(new NewCustomerRegisteredMail($user->name, $user->email));
        } elseif (in_array($user->plan, ['managed', 'premium'])) {
            // Our team creates these stores, so nothing else would alert us
            Mail::to(AdminNotifier::email())
                ->send(new SellerPlanRequestMail($user->name, $user->email, $user->plan));
        }

        return response()->json(['user' => $user]);
    }

    // BECOME A SELLER — an existing customer switches their own account to
    // seller in place (orders, wishlist, reviews and messages are kept).
    // The store itself is created afterwards through POST /seller/store, or by
    // the team for managed/premium plans.
    public function becomeSeller(Request $request)
    {
        $user = $request->user();

        $validated = $request->validate([
            'plan' => 'nullable|in:starter,managed,premium',
        ]);

        if ($user->role !== 'customer') {
            return response()->json(['message' => __('Only customer accounts can become sellers.')], 422);
        }

        $user->update([
            'role' => 'seller',
            'plan' => $validated['plan'] ?? 'starter',
        ]);

        $locale = in_array($user->locale, ['en', 'fr', 'ar']) ? $user->locale : 'en';
        Mail::to($user->email)->send(new WelcomeEmail($user->name, 'seller', $locale));
        Alerts::admins('seller_signup', [$user->name, $user->email, $user->phone, $user->plan], '/admin/users/' . $user->id, email: $user->plan === 'starter');

        if (in_array($user->plan, ['managed', 'premium'])) {
            Mail::to(AdminNotifier::email())
                ->send(new SellerPlanRequestMail($user->name, $user->email, $user->plan));
        }

        return response()->json(['user' => $user->fresh()]);
    }

    // LOGIN
    public function login(Request $request)
    {
        $request->validate([
            'email' => 'required|email',
            'password' => 'required',
        ]);

        if (!Auth::attempt($request->only('email', 'password'))) {
            return response()->json([
                'message' => __('Invalid credentials')
            ], 401);
        }

        $user = Auth::user();

        if ($user->status === 'banned') {
            Auth::logout();
            return response()->json(['message' => __('Account has been banned')], 403);
        }

        if ($user->status === 'suspended') {
            Auth::logout();
            return response()->json(['message' => __('Account has been suspended')], 403);
        }

        $request->session()->regenerate();
        $updateData = ['last_login_at' => now()];
        $locale = $request->header('X-Locale') ?? $request->input('locale');
        if ($locale && in_array($locale, ['en', 'fr', 'ar'])) {
            $updateData['locale'] = $locale;
        }
        $user->update($updateData);

        return response()->json(['user' => $user]);
    }

    // SESSION — what the site asks on every page load. A logged-out visitor is
    // a normal, expected case, so it answers 200 {user: null} instead of the
    // 401 error /me gives (which showed up as a red error in every visitor's
    // browser console on every page).
    public function session(Request $request)
    {
        $user = $request->user('sanctum');

        if (!$user || $user->status !== 'active') {
            return response()->json(['user' => null]);
        }

        return response()->json([
            'user' => $user->fresh()->load('seller:id,user_id,store_name,status'),
        ]);
    }

    // ME
    public function me(Request $request)
    {
        // `seller` lets the UI tell "seller without a store yet" from "seller with a store"
        return response()->json($request->user()->fresh()->load('seller:id,user_id,store_name,status'));
    }

    // UPDATE PROFILE (name, phone, avatar)
    public function updateProfile(Request $request)
    {
        $user = $request->user();

        $validated = $request->validate([
            'name'       => 'sometimes|required|string|max:255',
            'phone'      => 'nullable|string|max:20',
            'avatar_url' => ['nullable', 'string', 'max:1000', new \App\Rules\CloudinaryUrl],
            'avatar'     => 'sometimes|nullable|file|mimetypes:image/jpeg,image/png,image/webp,image/gif|max:2048',
        ]);

        $data = collect($validated)->except(['avatar', 'avatar_url'])->toArray();

        if ($request->filled('avatar_url')) {
            $data['avatar_path'] = $validated['avatar_url'];
        } elseif ($request->hasFile('avatar')) {
            if ($user->avatar_path) {
                $this->images->delete($user->avatar_path);
            }
            $data['avatar_path'] = $this->images->upload($request->file('avatar'), 'avatars');
        }

        $user->update($data);

        return response()->json($user->fresh());
    }

    // CHANGE PASSWORD
    public function changePassword(Request $request)
    {
        $user = $request->user();

        $request->validate([
            'current_password'      => 'required|string',
            'password'              => 'required|string|min:8|confirmed',
        ]);

        if (!\Hash::check($request->current_password, $user->password)) {
            return response()->json(['errors' => ['current_password' => ['Current password is incorrect.']]], 422);
        }

        $user->update(['password' => \Hash::make($request->password)]);

        return response()->json(['message' => __('Password updated.')]);
    }

    // FORGOT PASSWORD — sends reset link via email
    public function forgotPassword(Request $request)
    {
        $request->validate(['email' => 'required|email']);

        $user = User::where('email', $request->email)->first();

        if (!$user) {
            return response()->json(['message' => __('No account found with this email address.')], 404);
        }

        $token = Str::random(64);
        DB::table('password_reset_tokens')->upsert(
            ['email' => $user->email, 'token' => Hash::make($token), 'created_at' => now()],
            ['email'],
            ['token', 'created_at']
        );

        $resetUrl = config('app.frontend_url', env('FRONTEND_URL', 'http://localhost:3000'))
            . '/' . (in_array($user->locale, ['en', 'fr', 'ar'], true) ? $user->locale : 'en')
            . '/reset-password?token=' . $token . '&email=' . urlencode($user->email);

        Mail::to($user->email)->send(new PasswordResetMail($user->name, $resetUrl, $user->locale ?? 'en'));

        return response()->json(['message' => __('If an account exists, a reset link has been sent.')]);
    }

    // RESET PASSWORD
    public function resetPassword(Request $request)
    {
        $request->validate([
            'token'                 => 'required|string',
            'email'                 => 'required|email',
            'password'              => ['required', 'string', Password::min(8), 'confirmed'],
        ]);

        $record = DB::table('password_reset_tokens')
            ->where('email', $request->email)
            ->first();

        if (!$record || !Hash::check($request->token, $record->token)) {
            return response()->json(['message' => __('Invalid or expired reset token.')], 422);
        }

        if (\Illuminate\Support\Carbon::parse($record->created_at)->addMinutes(60)->isPast()) {
            DB::table('password_reset_tokens')->where('email', $request->email)->delete();
            return response()->json(['message' => __('Reset token has expired.')], 422);
        }

        $user = User::where('email', $request->email)->first();
        if (!$user) {
            return response()->json(['message' => __('User not found.')], 404);
        }

        $user->update(['password' => Hash::make($request->password)]);
        DB::table('password_reset_tokens')->where('email', $request->email)->delete();

        return response()->json(['message' => __('Password reset successfully.')]);
    }

    // LOGOUT
    public function logout(Request $request)
    {
        Auth::guard('web')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return response()->json(['message' => __('Logged out')]);
    }
}