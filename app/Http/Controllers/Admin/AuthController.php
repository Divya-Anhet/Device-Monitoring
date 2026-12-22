<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\LoginRequest;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\TotpService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class AuthController extends Controller
{
    /**
     * Display the admin login form.
     */
    public function showLoginForm(): View|RedirectResponse
    {
        if (Auth::check()) {
            return redirect()->route('admin.dashboard');
        }

        return view('admin.auth.login');
    }

    /**
     * Handle an admin incoming authentication request.
     */
    public function login(LoginRequest $request): RedirectResponse
    {
        try {
            $request->authenticate();
        } catch (ValidationException $e) {
            AuditLogger::log('admin_login_failed', null, [
                'email' => $request->input('email'),
            ]);
            throw $e;
        }

        $user = Auth::user();
        if ($user && $user->two_factor_enabled && $user->two_factor_secret) {
            Auth::guard('web')->logout();
            $request->session()->put('two_factor_pending_user_id', $user->id);

            return redirect()->route('admin.two-factor.show');
        }

        $request->session()->regenerate();

        AuditLogger::log('admin_login', $user, [
            'email' => $user?->email,
        ]);

        return redirect()->intended(route('admin.dashboard'));
    }

    public function showTwoFactor(Request $request): View|RedirectResponse
    {
        if (! $request->session()->has('two_factor_pending_user_id')) {
            return redirect()->route('admin.login');
        }

        return view('admin.auth.two-factor');
    }

    public function verifyTwoFactor(Request $request): RedirectResponse
    {
        $request->validate(['code' => ['required', 'string', 'regex:/^\d{6}$/']]);
        $userId = $request->session()->get('two_factor_pending_user_id');
        $user = $userId ? User::find($userId) : null;

        if (! $user || ! $user->two_factor_enabled || ! $user->two_factor_secret || ! TotpService::verifyCode($user->two_factor_secret, $request->input('code'))) {
            AuditLogger::log('admin_login_failed', $user, ['reason' => 'invalid_2fa']);

            return back()->withErrors(['code' => 'Invalid two-factor authentication code.']);
        }

        $request->session()->forget('two_factor_pending_user_id');
        Auth::login($user);
        $request->session()->regenerate();

        AuditLogger::log('admin_login', $user, ['email' => $user->email, 'two_factor' => true]);

        return redirect()->intended(route('admin.dashboard'));
    }

    public function enableTwoFactor(Request $request): RedirectResponse
    {
        /** @var User $user */
        $user = Auth::user();
        $secret = TotpService::generateSecret();
        $user->update([
            'two_factor_enabled' => true,
            'two_factor_secret' => $secret,
        ]);

        return back()->with('status', 'Two-factor authentication enabled for your account.');
    }

    public function disableTwoFactor(Request $request): RedirectResponse
    {
        /** @var User $user */
        $user = Auth::user();
        $user->update([
            'two_factor_enabled' => false,
            'two_factor_secret' => null,
        ]);

        return back()->with('status', 'Two-factor authentication disabled.');
    }

    /**
     * Destroy an authenticated session.
     */
    public function logout(Request $request): RedirectResponse
    {
        $user = Auth::guard('web')->user();

        AuditLogger::log('admin_logout', $user, [
            'email' => $user?->email,
        ]);

        Auth::guard('web')->logout();

        $request->session()->invalidate();

        $request->session()->regenerateToken();

        return redirect()->route('admin.login')->with('status', 'You have been successfully logged out.');
    }
}
