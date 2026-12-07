<?php

namespace App\Http\Controllers\Mobile;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class MobileAuthController extends Controller
{
    public function login(Request $request)
    {
        $credentials = $request->validate([
            'username' => ['required', 'string', 'max:255'],
            'password' => ['required', 'string'],
        ]);

        $user = User::query()
            ->where('username', $credentials['username'])
            ->orWhere('email', $credentials['username'])
            ->first();

        $isSlaughterCollector = $user
            && strtolower((string) $user->role) === 'slaughter_collector';
        $isCollector = $user
            && in_array($user->role, ['collector', 'incharge_collector', 'main_collector'], true);

        if (
            ! $user ||
            (! $isCollector && ! $isSlaughterCollector) ||
            ! Hash::check($credentials['password'], $user->password)
        ) {
            return response()->json([
                'message' => 'The username or password is incorrect.',
            ], 401);
        }

        $token = $user->createToken('mobile')->plainTextToken;

        return response()->json([
            'message' => 'Signed in successfully.',
            'token' => $token,
            'user' => [
                'id' => $user->id,
                'username' => $user->username,
                'email' => $user->email,
                'role' => $user->role,
            ],
        ]);
    }

    public function logout(Request $request)
    {
        $request->user()->currentAccessToken()->delete();

        return response()->json([
            'message' => 'Signed out successfully.',
        ]);
    }

    public function profile(Request $request)
    {
        $user = $request->user();

        return response()->json([
            'user' => [
                'id' => $user->id,
                'username' => $user->username,
                'email' => $user->email,
                'role' => $user->role,
            ],
        ]);
    }

    public function updateProfile(Request $request)
    {
        $user = $request->user();
        abort_unless(
            in_array(strtolower((string) $user->role), [
                'collector',
                'incharge_collector',
                'main_collector',
                'slaughter_collector',
            ], true),
            403,
            'Mobile collector access is required.'
        );

        $validated = $request->validate([
            'username' => [
                'sometimes',
                'required',
                'string',
                'min:3',
                'max:20',
                Rule::unique('users', 'username')->ignore($user->id),
            ],
            'current_password' => ['required_with:new_password', 'string'],
            'new_password' => ['sometimes', 'required', 'string', 'min:8'],
        ]);

        if (
            isset($validated['new_password'])
            && ! Hash::check($validated['current_password'], $user->password)
        ) {
            throw ValidationException::withMessages([
                'current_password' => ['The current password is incorrect.'],
            ]);
        }

        if (array_key_exists('username', $validated)) {
            $user->username = $validated['username'];
        }
        if (isset($validated['new_password'])) {
            $user->password = Hash::make($validated['new_password']);
        }
        $user->save();

        return response()->json([
            'user' => [
                'id' => $user->id,
                'username' => $user->username,
                'email' => $user->email,
                'role' => $user->role,
            ],
        ]);
    }
}
