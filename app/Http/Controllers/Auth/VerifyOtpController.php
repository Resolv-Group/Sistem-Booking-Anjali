<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\PasswordOtp;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules;

class VerifyOtpController extends Controller
{
    // Menampilkan halaman input OTP & Password baru
    public function create(Request $request)
    {
        $phone = session('phone') ?? $request->phone;

        if (! $phone) {
            return redirect()->route('view.auth.forgot-password')->withErrors(['phone' => 'Sesi habis, silakan masukkan nomor kembali.']);
        }

        return view('pages.auth.verification', compact('phone'));
    }

    // Memproses verifikasi OTP dan update password
    public function store(Request $request)
    {
        $request->validate([
            'phone' => ['required', 'string', 'max:20'],
            'otp' => ['required', 'string', 'size:6'],
            'password' => ['required', 'confirmed', Rules\Password::defaults()],
        ]);

        // Rate limit OTP verification attempts to prevent brute-force
        $throttleKey = 'otp-verify|' . Str::lower($request->phone) . '|' . $request->ip();
        if (RateLimiter::tooManyAttempts($throttleKey, 5)) {
            $seconds = RateLimiter::availableIn($throttleKey);
            return back()->withErrors([
                'otp' => "Terlalu banyak percobaan OTP. Silakan coba lagi dalam {$seconds} detik.",
            ])->withInput();
        }

        // Cek apakah OTP cocok dan belum expired
        $otpData = PasswordOtp::where('phone', $request->phone)
            ->where('otp', $request->otp)
            ->where('expires_at', '>', now())
            ->first();

        if (! $otpData) {
            RateLimiter::hit($throttleKey, 300);
            return back()->withErrors(['otp' => 'Kode OTP salah atau telah kadaluwarsa.'])->withInput();
        }

        $user = User::where('phone', $request->phone)->first();
        if (! $user) {
            RateLimiter::hit($throttleKey, 300);
            return back()->withErrors(['otp' => 'Kode OTP salah atau telah kadaluwarsa.'])->withInput();
        }

        // OTP Valid, update password user
        $user->forceFill([
            'password' => Hash::make($request->password),
        ])->save();

        // Hapus OTP agar tidak bisa digunakan lagi & reset throttle
        PasswordOtp::where('phone', $request->phone)->delete();
        RateLimiter::clear($throttleKey);

        return redirect('/login')->with('success', 'Kata sandi berhasil diperbarui. Silakan masuk.');
    }
}
