<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;

class AuthController extends Controller
{
    public function login(Request $request)
    {
        // validate the request data
        $loginData = $request->validate([
            'email' => ['required', 'email'],
            'password' => ['required', 'string'],
        ]);

        // Check email, password, and account status
        $isLoggedIn = Auth::attempt([
            'email' => $loginData['email'],
            'password' => $loginData['password'],
            'status' => 'active',
        ]);

        if (! $isLoggedIn) {
            throw ValidationException::withMessages([
                'email' => ['Invalid email, password, or inactive account.'],
            ]);
        }

        // Generate a new session ID after login
        $request->session()->regenerate();

        return response()->json([
            'message' => 'Logged in successfully',
            'user' => $request->user(),
        ]);
    }

    public function me(Request $request)
    {
        $user = $request->user();

        return response()->json([
            'id' => $user->id,
            'name' => $user->name,
            'email' => $user->email,
            'role' => $user->role,
            'status' => $user->status,
            'organization_id' => $user->organization_id,
        ]);
    }

    public function logout(Request $request)
    {

        // Logout the current user
        Auth::guard('web')->logout();

        // Delete the current session
        $request->session()->invalidate();

        // Generate a new CRSF token
        $request->session()->regenerateToken();

        return response()->json([
            'message' => 'Logged out successfully',
        ]);
    }
}
