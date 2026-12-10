<?php

namespace App\Http\Controllers;

use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;

class AuthController extends Controller
{
    public function showLogin(): Response
    {
        return Inertia::render('Auth/Login');
    }

    public function login(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'login' => ['required', 'string', 'max:120'],
            'password' => ['required', 'string', 'max:120'],
            'remember' => ['boolean'],
        ], [
            'login.required' => 'Email atau username wajib diisi.',
            'password.required' => 'Kata sandi wajib diisi.',
        ]);

        $throttleKey = $this->throttleKey($data['login'], (string) $request->ip());
        $maxAttempts = (int) config('netwatch.login_max_attempts', 5);
        $decaySeconds = (int) config('netwatch.login_decay_minutes', 15) * 60;

        if (RateLimiter::tooManyAttempts($throttleKey, $maxAttempts)) {
            $minutes = (int) ceil(RateLimiter::availableIn($throttleKey) / 60);

            return back()
                ->withErrors(['login' => "Terlalu banyak percobaan gagal. Akun diblokir sementara selama {$minutes} menit."])
                ->onlyInput('login');
        }

        $identifier = trim($data['login']);
        $user = User::query()
            ->where('email', $identifier)
            ->orWhere('username', $identifier)
            ->first();

        if (! $user || ! Hash::check($data['password'], $user->password)) {
            RateLimiter::hit($throttleKey, $decaySeconds);
            $remaining = max(0, $maxAttempts - RateLimiter::attempts($throttleKey));
            $msg = $remaining > 0
                ? "Email/username atau kata sandi salah. Sisa percobaan: {$remaining}x."
                : 'Akun diblokir selama 15 menit karena 5x gagal login.';

            return back()
                ->withErrors(['login' => $msg])
                ->onlyInput('login');
        }

        if (! $user->is_active) {
            return back()
                ->withErrors(['login' => 'Akun Anda dinonaktifkan. Hubungi Administrator.'])
                ->onlyInput('login');
        }

        RateLimiter::clear($throttleKey);
        Auth::login($user, (bool) ($data['remember'] ?? false));
        $request->session()->regenerate();

        $user->forceFill(['last_login_at' => now()])->save();

        return redirect()->intended(route('dashboard'));
    }

    public function logout(Request $request): RedirectResponse
    {
        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('login');
    }

    private function throttleKey(string $login, string $ip): string
    {
        return 'netwatch-login:'.Str::transliterate(Str::lower(trim($login))).'|'.$ip;
    }
}
