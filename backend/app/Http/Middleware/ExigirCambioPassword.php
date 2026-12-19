<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Mientras el usuario tenga la contraseña genérica solo puede ver su perfil, cambiarla o cerrar sesión. */
class ExigirCambioPassword
{
    private const PERMITIDAS = ['api/me', 'api/logout', 'api/cambiar-password'];

    public function handle(Request $request, Closure $next): Response
    {
        if ($request->user()?->debe_cambiar_password && ! $request->is(...self::PERMITIDAS)) {
            return response()->json(['message' => 'Debes cambiar tu contraseña antes de continuar.'], 403);
        }

        return $next($request);
    }
}
