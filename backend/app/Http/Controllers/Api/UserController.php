<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Auditoria;
use App\Models\EgresoUnidadAdministrativa;
use App\Models\Regidor;
use App\Models\User;
use App\Support\ProteccionAdministradores;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;
use Spatie\Permission\Models\Role;

/** Usuarios (SIEG: Settings\UserController), respondiendo JSON en vez de páginas Inertia. */
class UserController extends Controller
{
    /** Unidad del presupuesto a la que quedan los enlaces de los regidores. */
    private const CLAVE_CABILDO = '140';

    public function index(Request $request): JsonResponse
    {
        $users = User::with('roles', 'unidadAdministrativa', 'regidor')
            ->when($request->filled('q'), fn ($q) => $q->where(fn ($w) => $w
                ->where('name', 'like', '%'.$request->q.'%')
                ->orWhere('email', 'like', '%'.$request->q.'%')))
            ->orderBy('name')
            ->paginate(15)
            ->through(fn ($user) => [
                'id' => $user->id,
                'name' => $user->nombreConTitulo(),
                'cargo' => $user->cargo,
                'regidor' => $user->regidor ? "{$user->regidor->cargo} {$user->regidor->nombreConTitulo()}" : null,
                'email' => $user->email,
                'unidad' => $user->unidadAdministrativa?->nombre,
                'roles' => $user->roles->pluck('name'),
                'debe_cambiar_password' => (bool) $user->debe_cambiar_password,
                'created_at' => $user->created_at?->toIso8601String(),
            ]);

        return response()->json($users);
    }

    /** Catálogos del formulario de alta y edición. */
    public function opciones(Request $request): JsonResponse
    {
        $user = $request->filled('user') ? User::find($request->integer('user')) : null;

        return response()->json([
            'roles' => Role::orderBy('name')->get(['id', 'name']),
            'unidades' => $this->unidades($user?->id_cat_egreso_unidad_administrativa),
            'regidores' => $this->regidores($user?->regidor_id),
        ]);
    }

    public function show(User $user): JsonResponse
    {
        $user->load('roles');

        return response()->json([
            'id' => $user->id,
            'name' => $user->name,
            'titulo' => $user->titulo,
            'cargo' => $user->cargo,
            'email' => $user->email,
            'pertenece' => $user->regidor_id ? 'regidor' : 'secretaria',
            'id_cat_egreso_unidad_administrativa' => $user->id_cat_egreso_unidad_administrativa,
            'regidor_id' => $user->regidor_id,
            'roles' => $user->roles->pluck('id'),
        ]);
    }

    /** Contraseñas: al menos 10 caracteres, con mayúsculas, minúsculas y números. */
    public static function reglaContrasena(): Password
    {
        return Password::min(10)->mixedCase()->numbers();
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'email' => 'required|email|max:255|unique:users,email',
            'roles' => 'nullable|array',
            'roles.*' => 'exists:roles,id',
            ...$this->reglasAdscripcion(),
        ], $this->mensajesAdscripcion());

        if ($impedimento = ProteccionAdministradores::impedimentoUsuario($request->user(), new User, $validated['roles'] ?? [])) {
            return response()->json(['message' => $impedimento], 403);
        }

        $user = User::create([
            'name' => $validated['name'],
            'email' => mb_strtolower($validated['email']),
            'password' => Hash::make(config('usuarios.password_generica')),
            ...$this->adscripcion($validated),
        ]);
        // Se crea con la contraseña genérica y debe cambiarla al iniciar sesión.
        $user->forceFill(['email_verified_at' => now(), 'debe_cambiar_password' => true])->save();

        if (! empty($validated['roles'])) {
            $this->sincronizarRoles($user, $validated['roles']);
        }

        return response()->json([
            'message' => "Usuario {$user->name} creado con la contraseña ".config('usuarios.password_generica').'. Deberá cambiarla al iniciar sesión.',
            'id' => $user->id,
        ], 201);
    }

    public function update(Request $request, User $user): JsonResponse
    {
        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'email' => ['required', 'email', 'max:255', Rule::unique('users')->ignore($user->id)],
            'roles' => 'nullable|array',
            'roles.*' => 'exists:roles,id',
            ...$this->reglasAdscripcion(),
        ], $this->mensajesAdscripcion());

        $roles = $validated['roles'] ?? $user->roles()->pluck('id')->all();
        if ($impedimento = ProteccionAdministradores::impedimentoUsuario($request->user(), $user, $roles)) {
            return response()->json(['message' => $impedimento], 403);
        }

        $user->update([
            'name' => $validated['name'],
            'email' => mb_strtolower($validated['email']),
            ...$this->adscripcion($validated),
        ]);

        if (isset($validated['roles'])) {
            $this->sincronizarRoles($user, $validated['roles']);
        }

        return response()->json(['message' => 'Usuario actualizado.']);
    }

    /**
     * Regresa la contraseña del usuario a la genérica (config usuarios.password_generica), lo obliga a
     * cambiarla al iniciar sesión y cierra sus sesiones abiertas.
     */
    public function restablecerPassword(Request $request, User $user): JsonResponse
    {
        if ($user->is($request->user())) {
            return response()->json(['message' => 'Para tu propia cuenta usa "Cambiar contraseña" en tu menú de usuario.'], 422);
        }
        if ($impedimento = ProteccionAdministradores::impedimentoUsuario($request->user(), $user, $user->roles()->pluck('id')->all())) {
            return response()->json(['message' => $impedimento], 403);
        }

        $generica = config('usuarios.password_generica');
        $user->forceFill(['password' => Hash::make($generica), 'debe_cambiar_password' => true, 'remember_token' => null])->save();
        $user->tokens()->delete();

        return response()->json([
            'message' => "Contraseña de {$user->name} restablecida: {$generica}. Deberá cambiarla al iniciar sesión.",
        ]);
    }

    public function destroy(Request $request, User $user): JsonResponse
    {
        if ($user->id === $request->user()->id) {
            return response()->json(['message' => 'No puedes eliminar tu propio usuario.'], 422);
        }
        if ($impedimento = ProteccionAdministradores::impedimentoUsuario($request->user(), $user, $user->roles()->pluck('id')->all())) {
            return response()->json(['message' => $impedimento], 403);
        }

        $user->tokens()->delete();
        $user->delete();

        return response()->json(['message' => 'Usuario eliminado.']);
    }

    /** Regidores activos (y el del usuario aunque esté inactivo) para "Pertenece a: regidor". */
    private function regidores(?int $actual = null): array
    {
        if (! Schema::hasTable('regidores')) {
            return [];
        }

        return Regidor::where(fn ($q) => $q->where('activo', true)->orWhere('id', $actual))
            ->orderBy('nombre')->get()
            ->map(fn (Regidor $r) => ['id' => $r->id, 'nombre' => "{$r->nombreConTitulo()} ({$r->cargo})"])
            ->all();
    }

    /** Reglas comunes del alta y la edición: título, cargo y a quién pertenece (secretaría o regidor). */
    private function reglasAdscripcion(): array
    {
        return [
            'titulo' => 'nullable|string|max:30',
            'cargo' => 'nullable|string|max:150',
            // Sin secretaría es válido (p. ej. Sindicatura o Egresos, que ven las CLC de todas).
            'pertenece' => 'nullable|in:secretaria,regidor',
            'id_cat_egreso_unidad_administrativa' => $this->reglaUnidad(),
            'regidor_id' => ['nullable', 'required_if:pertenece,regidor', 'integer', Rule::exists('regidores', 'id')],
        ];
    }

    /**
     * Datos de adscripción a guardar: con regidor, la secretaría es Cabildo (clave 140, para su
     * presupuesto y requisiciones); con secretaría, sin regidor.
     */
    private function adscripcion(array $validated): array
    {
        $datos = [
            'titulo' => filled($validated['titulo'] ?? null) ? mb_strtoupper(trim($validated['titulo'])) : null,
            'cargo' => filled($validated['cargo'] ?? null) ? mb_strtoupper(trim($validated['cargo'])) : null,
        ];

        if (($validated['pertenece'] ?? null) === 'regidor') {
            $cabildo = EgresoUnidadAdministrativa::where('clave', self::CLAVE_CABILDO)->where('activo', true)
                ->orderByDesc('año')->value('id_cat_egreso_unidad_administrativa');

            return $datos + [
                'regidor_id' => $validated['regidor_id'],
                'id_cat_egreso_unidad_administrativa' => $cabildo ?? ($validated['id_cat_egreso_unidad_administrativa'] ?? null),
            ];
        }

        return $datos + ['regidor_id' => null, 'id_cat_egreso_unidad_administrativa' => $validated['id_cat_egreso_unidad_administrativa'] ?? null];
    }

    /**
     * Secretarías y direcciones para asignar al usuario: una por clave (la del año más reciente),
     * solo activas. La que ya tiene el usuario siempre aparece, para no perderla al guardar.
     */
    private function unidades(?int $actual = null): array
    {
        return EgresoUnidadAdministrativa::where(fn ($q) => $q->where('activo', true)->orWhere('id_cat_egreso_unidad_administrativa', $actual))
            ->orderByRaw('id_cat_egreso_unidad_administrativa = ? desc', [$actual ?? 0])
            ->orderByDesc('año')
            ->get(['id_cat_egreso_unidad_administrativa', 'clave', 'nombre'])
            ->unique('clave')
            ->sortBy('clave')
            ->map(fn ($u) => ['id' => $u->id_cat_egreso_unidad_administrativa, 'nombre' => "{$u->clave} — {$u->nombre}"])
            ->values()
            ->all();
    }

    private function reglaUnidad(): array
    {
        return ['nullable', 'integer', Rule::exists('cat_egreso_unidad_administrativa', 'id_cat_egreso_unidad_administrativa')];
    }

    private function mensajesAdscripcion(): array
    {
        return [
            'regidor_id.required_if' => 'Selecciona el regidor al que pertenece.',
        ];
    }

    /** El cambio de roles de un usuario queda en la bitácora de auditoría (por nombre de rol). */
    private function sincronizarRoles(User $user, array $roles): void
    {
        $antes = $user->roles()->pluck('name')->all();
        $user->roles()->sync($roles);
        $user->forgetCachedPermissions();

        Auditoria::relacion($user, 'roles', $antes, $user->roles()->pluck('name')->all());
    }
}
