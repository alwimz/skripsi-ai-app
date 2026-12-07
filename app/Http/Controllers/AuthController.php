<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\BillingService;
use App\Services\MetaConversionsService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

class AuthController extends Controller
{
    public function __construct(
        private BillingService $billing,
        private MetaConversionsService $metaCapi
    ) {
    }

    public function loginForm(Request $request)
    {
        $this->capturePendingOnboardingParams($request);

        return view('auth.login');
    }

    public function authenticate(Request $request)
    {
        $credentials = $request->validate([
            'email' => 'required|email',
            'password' => 'required',
        ]);

        if (Auth::attempt($credentials)) {
            $request->session()->regenerate();
            return redirect()->route('app.create');
        }

        return back()->withErrors(['email' => 'Email atau password salah.']);
    }

    private function capturePendingOnboardingParams(Request $request): void
    {
        $ref = trim((string) $request->query('ref', ''));
        if ($ref !== '') {
            session(['pending_referral_code' => strtoupper($ref)]);
        }

        $prefillJudul = trim((string) $request->query('prefill_judul', ''));
        if ($prefillJudul !== '') {
            session([
                'pending_prefill_project' => [
                    'judul' => mb_substr($prefillJudul, 0, 300),
                    'prodi' => mb_substr(trim((string) $request->query('prefill_prodi', '')), 0, 120),
                    'metode' => mb_substr(trim((string) $request->query('prefill_metode', '')), 0, 120),
                ],
            ]);
        }
    }

    public function registerForm(Request $request)
    {
        $this->capturePendingOnboardingParams($request);

        return view('auth.register');
    }

    public function register(Request $request)
    {
        $this->billing->ensureSchema();

        $request->validate([
            'name' => 'required|string|max:255',
            'email' => 'required|email|unique:users,email',
            'password' => 'required|min:6|confirmed',
            'referral_code' => 'nullable|string|max:50',
        ]);

        $rawEmail = strtolower(trim((string) $request->input('email')));
        if ($this->billing->isDisposableEmail($rawEmail)) {
            return back()->withInput($request->except('password', 'password_confirmation'))
                ->withErrors(['email' => 'Email sementara (temp-mail) tidak diizinkan. Gunakan email pribadi atau email kampus yang aktif.']);
        }

        $canonical = $this->billing->canonicalizeEmail($rawEmail);
        if (User::where('canonical_email', $canonical)->orWhereRaw('LOWER(email) = ?', [$canonical])->exists()) {
            return back()->withInput($request->except('password', 'password_confirmation'))
                ->withErrors(['email' => 'Alamat email utama atau alias Gmail ini sudah terdaftar. Silakan masuk menggunakan akun yang sudah ada.']);
        }

        $ip = (string) ($request->ip() ?? '');
        if ($ip !== '' && !in_array($ip, ['127.0.0.1', '::1'], true)) {
            $recentIpCount = User::where('signup_ip', $ip)
                ->where('created_at', '>=', now()->subDay())
                ->count();
            if ($recentIpCount >= 3) {
                return back()->withInput($request->except('password', 'password_confirmation'))
                    ->withErrors(['email' => 'Batas pendaftaran akun baru dari jaringan ini telah tercapai untuk hari ini. Silakan login atau coba lagi besok.']);
            }
        }

        $refInput = trim((string) ($request->input('referral_code') ?: session('pending_referral_code', '')));
        $referrer = $this->billing->resolveReferrer($refInput, $rawEmail);

        $user = User::create([
            'name' => trim((string) $request->input('name')),
            'email' => $rawEmail,
            'password' => Hash::make((string) $request->input('password')),
        ]);

        $user->canonical_email = $canonical;
        $user->signup_ip = $ip !== '' ? $ip : null;
        $user->plan_code = 'free';
        $user->referred_by_user_id = $referrer?->id;
        $user->save();
        $this->billing->ensureUserReferralCode($user);
        if ($referrer) {
            $this->billing->grantReferralSignupBonus($referrer, $user, $ip);
        }

        session()->forget('pending_referral_code');
        Auth::login($user);

        $eventId = 'reg_' . $user->id;
        $regParams = [
            'content_name' => 'SkripsiLab AI Account',
            'method' => 'email',
            'status' => true,
        ];
        $this->metaCapi->sendEvent('CompleteRegistration', $user, $regParams, $eventId, $request, route('register'));

        return redirect()->route('app.create')->with('meta_pixel_event', [
            'name' => 'CompleteRegistration',
            'params' => $regParams,
            'event_id' => $eventId,
        ]);
    }

    public function quickGoogleLogin(Request $request)
    {
        return redirect()->route('login')->withErrors([
            'email' => 'Login cepat tanpa verifikasi dinonaktifkan demi keamanan kuota akun. Gunakan tombol Masuk dengan Google resmi atau formulir login.',
        ]);
    }

    public function redirectToGoogle(Request $request)
    {
        $this->capturePendingOnboardingParams($request);

        $clientId = config('services.google.client_id') ?: env('GOOGLE_CLIENT_ID');
        if (empty($clientId)) {
            return redirect()->route('login')->withErrors([
                'email' => 'Login Google OAuth belum dikonfigurasi di server. Silakan masuk atau daftar menggunakan email & kata sandi.',
            ]);
        }

        $redirectUri = config('services.google.redirect') ?: (env('GOOGLE_REDIRECT_URI') ?: route('auth.google.callback'));
        $state = Str::random(40);
        session(['google_oauth_state' => $state]);

        $url = 'https://accounts.google.com/o/oauth2/v2/auth?' . http_build_query([
            'client_id' => $clientId,
            'redirect_uri' => $redirectUri,
            'response_type' => 'code',
            'scope' => 'openid profile email',
            'access_type' => 'offline',
            'prompt' => 'select_account',
            'state' => $state,
        ]);

        return redirect()->away($url);
    }

    public function handleGoogleCallback(Request $request)
    {
        $this->billing->ensureSchema();
        $expectedState = (string) session()->pull('google_oauth_state', '');
        $incomingState = (string) $request->input('state', '');
        if ($expectedState !== '' && ($incomingState === '' || !hash_equals($expectedState, $incomingState))) {
            return redirect()->route('login')->withErrors(['email' => 'Sesi otorisasi Google tidak valid atau telah kedaluwarsa. Silakan coba lagi.']);
        }

        $code = $request->input('code');
        if (empty($code)) {
            return redirect()->route('login')->withErrors(['email' => 'Gagal mendapatkan otorisasi dari Google.']);
        }

        try {
            $clientId = config('services.google.client_id') ?: env('GOOGLE_CLIENT_ID');
            $clientSecret = config('services.google.client_secret') ?: env('GOOGLE_CLIENT_SECRET');
            $redirectUri = config('services.google.redirect') ?: (env('GOOGLE_REDIRECT_URI') ?: route('auth.google.callback'));

            $tokenResponse = Http::asForm()->post('https://oauth2.googleapis.com/token', [
                'code' => $code,
                'client_id' => $clientId,
                'client_secret' => $clientSecret,
                'redirect_uri' => $redirectUri,
                'grant_type' => 'authorization_code',
            ]);

            if (!$tokenResponse->successful()) {
                $errDetail = $tokenResponse->json()['error_description'] ?? $tokenResponse->body();
                return redirect()->route('login')->withErrors(['email' => 'Gagal verifikasi token dari Google: ' . $errDetail]);
            }

            $accessToken = $tokenResponse->json()['access_token'] ?? null;
            if (!$accessToken) {
                return redirect()->route('login')->withErrors(['email' => 'Token Google tidak valid.']);
            }

            $userProfile = Http::withToken($accessToken)->get('https://www.googleapis.com/oauth2/v3/userinfo')->json();
            $email = strtolower(trim((string) ($userProfile['email'] ?? '')));
            $emailVerified = $userProfile['email_verified'] ?? true;
            $name = trim((string) ($userProfile['name'] ?? 'Mahasiswa'));

            if ($email === '' || $emailVerified === false || $emailVerified === 'false') {
                return redirect()->route('login')->withErrors(['email' => 'Email Google tidak ditemukan atau belum terverifikasi.']);
            }

            if ($this->billing->isDisposableEmail($email)) {
                return redirect()->route('login')->withErrors(['email' => 'Domain email ini tidak diizinkan.']);
            }

            $canonical = $this->billing->canonicalizeEmail($email);
            $user = User::where('email', $email)
                ->orWhere('canonical_email', $canonical)
                ->first();
            $isNewUser = !$user;

            if (!$user) {
                $refCode = trim((string) session('pending_referral_code', ''));
                $referrer = $this->billing->resolveReferrer($refCode, $email);
                $user = User::create([
                    'name' => $name ?: 'Mahasiswa',
                    'email' => $email,
                    'password' => Hash::make(Str::random(24)),
                ]);
                $user->canonical_email = $canonical;
                $user->signup_ip = (string) ($request->ip() ?? '');
                $user->plan_code = 'free';
                $user->referred_by_user_id = $referrer?->id;
                $user->email_verified_at = now();
                $user->save();
                if ($referrer) {
                    $this->billing->grantReferralSignupBonus($referrer, $user, (string) ($request->ip() ?? ''));
                }
            } else {
                if (empty($user->canonical_email)) {
                    $user->canonical_email = $canonical;
                }
                if (empty($user->email_verified_at)) {
                    // Cegah pre-account takeover: putuskan kata sandi pendaftar awal yang belum pernah verifikasi email
                    $user->password = Hash::make(Str::random(32));
                    $user->email_verified_at = now();
                }
                $user->save();
            }

            $this->billing->ensureUserReferralCode($user);
            session()->forget('pending_referral_code');

            Auth::login($user, true);
            $redirect = redirect()->route('app.create')->with('info', "Selamat datang, {$user->name}! Masuk via Google berhasil.");
            if ($isNewUser) {
                $eventId = 'reg_' . $user->id;
                $regParams = [
                    'content_name' => 'SkripsiLab AI Account',
                    'method' => 'google',
                    'status' => true,
                ];
                $this->metaCapi->sendEvent('CompleteRegistration', $user, $regParams, $eventId, $request, route('auth.google.callback'));
                $redirect->with('meta_pixel_event', [
                    'name' => 'CompleteRegistration',
                    'params' => $regParams,
                    'event_id' => $eventId,
                ]);
            }
            return $redirect;
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('Google OAuth callback error: ' . $e->getMessage());
            return redirect()->route('login')->withErrors(['email' => 'Gagal masuk melalui Google sementara waktu. Silakan coba lagi atau gunakan email & kata sandi.']);
        }
    }

    public function logout(Request $request)
    {
        if (Auth::check()) {
            Auth::logout();
        }
        if ($request->hasSession()) {
            $request->session()->invalidate();
            $request->session()->regenerateToken();
        }
        return redirect('/');
    }
}
