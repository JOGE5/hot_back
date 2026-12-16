<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;

class RecuperacionPasswordController extends Controller
{
    public function solicitar(Request $request)
    {
        $request->merge(['email' => Str::lower(trim((string) $request->input('email')))]);
        $data = $request->validate(['email' => ['required', 'email', 'max:255']]);
        $user = User::query()->where('email', $data['email'])->where('estado', true)
            ->whereHas('role', fn ($q) => $q->where('nombre', 'HUESPED'))->first();

        if ($user) {
            try {
                Password::broker()->sendResetLink(['email' => $user->email], function (User $account, string $token) {
                    $account->notify(new \Illuminate\Auth\Notifications\ResetPassword($token));
                });
            } catch (\Throwable $e) {
                // Do not expose account existence, mail credentials or tokens.
                logger()->warning('No se pudo enviar una solicitud de recuperación de huésped.');
            }
        }

        return response()->json(['message' => 'Si la cuenta está habilitada, recibirás instrucciones por correo.']);
    }

    public function formulario(Request $request, string $token)
    {
        return response()->view('auth.recuperar-huesped', ['token' => $token, 'email' => $request->query('email', '')])
            ->header('Referrer-Policy', 'no-referrer')->header('Cache-Control', 'no-store');
    }

    public function restablecer(Request $request)
    {
        $request->merge(['email' => Str::lower(trim((string) $request->input('email')))]);
        $data = $request->validate([
            'email' => ['required', 'email', 'max:255'],
            'token' => ['required', 'string', 'max:255'],
            'password' => ['required', 'string', 'min:8', 'max:72', 'confirmed'],
        ]);
        $status = DB::transaction(function () use ($data) {
            $user = User::query()->where('email', $data['email'])->where('estado', true)
                ->whereHas('role', fn ($q) => $q->where('nombre', 'HUESPED'))->lockForUpdate()->first();
            if (! $user) {
                return Password::INVALID_TOKEN;
            }

            return Password::broker()->reset($data, function (User $account, string $password) {
                $account->forceFill([
                    'password' => Hash::make($password),
                    'remember_token' => Str::random(60),
                ])->save();
                $account->tokens()->delete();
                Cache::forget('huesped_login_code:'.Str::lower($account->email));
                event(new PasswordReset($account));
            });
        });

        if ($status !== Password::PASSWORD_RESET) {
            if ($request->expectsJson()) {
                return response()->json(['message' => 'El enlace no es válido o ha expirado.'], 422);
            }
            return back()->withErrors(['email' => 'El enlace no es válido o ha expirado.']);
        }

        $message = 'Contraseña actualizada. Ya puedes iniciar sesión.';
        return $request->expectsJson() ? response()->json(['message' => $message]) : response($message);
    }
}
