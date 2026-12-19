<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Auditoria;
use App\Models\User;
use App\Support\Inactividad;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Login con token de Sanctum (Bearer). Equivale a Fortify en SIEG: login por correo en minúsculas,
 * 5 intentos por minuto por correo e IP (y 20 por IP en la ruta), y cada acceso queda en la bitácora de auditoría.
 * La sesión se cierra tras 30 minutos sin actividad (App\Support\Inactividad).
 */
class AuthController extends Controller
{
    public function login(Request $request): JsonResponse
    {
        $datos = $request->validate([
            'email' => 'required|email',
            'password' => 'required|string',
        ]);

        $email = Str::lower($datos['email']);
        $clave = Str::transliterate($email.'|'.$request->ip());

        if (RateLimiter::tooManyAttempts($clave, 5)) {
            throw ValidationException::withMessages([
                'email' => 'Demasiados intentos. Intenta de nuevo en '.RateLimiter::availableIn($clave).' segundos.',
            ]);
        }

        $user = User::where('email', $email)->first();

        if (! $user || ! Hash::check($datos['password'], $user->password)) {
            RateLimiter::hit($clave);
            Auditoria::acceso('acceso fallido', $user, 'Correo: '.$email);

            throw ValidationException::withMessages(['email' => 'Correo o contraseña incorrectos.']);
        }

        RateLimiter::clear($clave);
        Auditoria::acceso('inicio de sesión', $user);

        // Sus sesiones anteriores ya vencidas por inactividad se borran; la nueva empieza con actividad.
        $user->tokens()->get()->filter(fn ($t) => Inactividad::vencido($t))->each->delete();
        $nuevo = $user->createToken('angular');
        $nuevo->accessToken->forceFill(['actividad_at' => now()])->save();

        return response()->json([
            'token' => $nuevo->plainTextToken,
            'user' => $this->perfil($user),
        ]);
    }

    public function me(Request $request): JsonResponse
    {
        return response()->json($this->perfil($request->user()));
    }

    public function logout(Request $request): JsonResponse
    {
        Auditoria::acceso('cierre de sesión', $request->user());
        $request->user()->currentAccessToken()->delete();

        return response()->json(['message' => 'Sesión cerrada.']);
    }

    /** El usuario cambia su contraseña: por gusto o porque entró con la genérica. Sus otras sesiones se cierran. */
    public function cambiarPassword(Request $request): JsonResponse
    {
        $user = $request->user();
        $request->validate([
            'current_password' => ['required', 'string', fn ($campo, $valor, $falla) => Hash::check($valor, $user->password) ?: $falla('La contraseña actual no es correcta.')],
            'password' => ['required', 'string', 'confirmed', 'different:current_password', 'not_in:'.config('usuarios.password_generica'), UserController::reglaContrasena()],
        ], [
            'password.different' => 'La nueva contraseña debe ser distinta de la actual.',
            'password.not_in' => 'Elige una contraseña distinta de la genérica.',
            'password.confirmed' => 'La confirmación no coincide con la nueva contraseña.',
        ]);

        $user->forceFill(['password' => Hash::make($request->password), 'debe_cambiar_password' => false])->save();
        $user->tokens()->whereKeyNot($user->currentAccessToken()->id)->delete();

        return response()->json(['message' => 'Contraseña actualizada.', 'user' => $this->perfil($user)]);
    }

    /** Lo que Angular necesita para menú, guards y encabezado (en SIEG eran props compartidos de Inertia). */
    private function perfil(User $user): array
    {
        $user->load('roles', 'unidadAdministrativa');

        return [
            'id' => $user->id,
            'name' => $user->nombreConTitulo(),
            'email' => $user->email,
            'cargo' => $user->cargo,
            'debe_cambiar_password' => (bool) $user->debe_cambiar_password,
            'unidad' => $user->unidadAdministrativa?->nombre,
            'roles' => $user->roles->pluck('name'),
            'permissions' => $user->getAllPermissions()->pluck('name')->values(),
            // Minutos sin actividad tras los que se cierra la sesión (Angular avisa antes).
            'inactividad_minutos' => Inactividad::minutos(),
        ];
    }
}
