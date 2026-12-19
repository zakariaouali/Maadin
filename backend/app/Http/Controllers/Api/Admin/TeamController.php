<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\AdminAudit;
use App\Support\Permissions;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;

/** Supervisor accounts. Owner only: these routes are not in Permissions::ROUTES. */
class TeamController extends Controller
{
    public function index()
    {
        return response()->json([
            'members' => User::where('role', 'supervisor')->orderBy('name')->get()->map(fn (User $u) => $this->present($u)),
            'permissions' => Permissions::ALL,
        ]);
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'name' => 'required|string|max:255',
            'email' => 'required|string|email|max:255|unique:users',
            'password' => ['required', 'string', Password::min(10)],
            'phone' => 'nullable|string|max:20',
            'locale' => 'nullable|in:en,fr,ar',
            'permissions' => 'required|array|min:1',
            'permissions.*' => ['string', Rule::in(Permissions::ALL)],
        ]);

        $user = new User();
        $user->forceFill([
            'name' => $data['name'],
            'email' => $data['email'],
            'password' => $data['password'], // hashed by the model cast
            'phone' => $data['phone'] ?? null,
            'locale' => $data['locale'] ?? 'ar',
            'role' => 'supervisor',
            'plan' => 'starter',
            'status' => 'active',
            'permissions' => Permissions::clean($data['permissions']),
        ])->save();

        AdminAudit::record($request, 'create_supervisor', 'user', $user->id, ['name' => $user->name]);

        return response()->json($this->present($user), 201);
    }

    public function update(Request $request, string $id)
    {
        $user = User::where('role', 'supervisor')->findOrFail($id);

        $data = $request->validate([
            'name' => 'sometimes|required|string|max:255',
            'phone' => 'nullable|string|max:20',
            'status' => 'sometimes|in:active,suspended',
            'password' => ['nullable', 'string', Password::min(10)],
            'permissions' => 'sometimes|array|min:1',
            'permissions.*' => ['string', Rule::in(Permissions::ALL)],
        ]);

        if (isset($data['permissions'])) {
            $data['permissions'] = Permissions::clean($data['permissions']);
        }
        if (empty($data['password'])) {
            unset($data['password']);
        }

        $user->forceFill($data)->save();

        // A new password or a suspension ends the sessions already open
        if (isset($data['password']) || ($data['status'] ?? null) === 'suspended') {
            $this->endSessions($user);
        }

        AdminAudit::record($request, 'update_supervisor', 'user', $user->id, array_filter([
            'name' => $user->name,
            'status' => $data['status'] ?? null,
            'permissions' => isset($data['permissions']) ? implode(', ', $data['permissions']) : null,
        ]));

        return response()->json($this->present($user));
    }

    public function destroy(Request $request, string $id)
    {
        $user = User::where('role', 'supervisor')->findOrFail($id);
        $name = $user->name;

        $this->endSessions($user);
        // Free the email address for a later account, and keep the row for the activity log
        $user->forceFill(['email' => "removed-{$user->id}-{$user->email}", 'status' => 'suspended', 'permissions' => []])->save();
        $user->delete();

        AdminAudit::record($request, 'delete_supervisor', 'user', (int) $id, ['name' => $name]);

        return response()->json(['ok' => true]);
    }

    private function endSessions(User $user): void
    {
        $user->tokens()->delete();
        if (config('session.driver') === 'database') {
            DB::table(config('session.table', 'sessions'))->where('user_id', $user->id)->delete();
        }
    }

    private function present(User $u): array
    {
        return [
            'id' => $u->id, 'name' => $u->name, 'email' => $u->email, 'phone' => $u->phone,
            'status' => $u->status, 'permissions' => array_values((array) $u->permissions),
            'created_at' => $u->created_at?->toIso8601String(),
            'last_login_at' => $u->last_login_at?->toIso8601String(),
        ];
    }
}
