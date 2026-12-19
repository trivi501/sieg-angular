import { inject } from '@angular/core';
import { CanActivateFn, Router } from '@angular/router';

import { AuthService } from './auth.service';

/** Rutas del panel: requiere sesión y, si entró con la contraseña genérica, haberla cambiado. */
export const authGuard: CanActivateFn = (_route, state) => {
  const auth = inject(AuthService);
  const router = inject(Router);
  if (!auth.isAuthenticated()) {
    return router.createUrlTree(['/login'], { queryParams: { volver: state.url } });
  }
  return auth.user()?.debe_cambiar_password ? router.createUrlTree(['/cambiar-contrasena']) : true;
};

/** Cambiar contraseña: solo requiere sesión. */
export const sesionGuard: CanActivateFn = () => inject(AuthService).isAuthenticated() || inject(Router).createUrlTree(['/login']);

/** Login: si ya hay sesión, va al inicio. */
export const guestGuard: CanActivateFn = () => {
  const auth = inject(AuthService);
  return auth.isAuthenticated() ? inject(Router).createUrlTree(['/inicio']) : true;
};

/**
 * Exige el permiso de `data.permission` (uno o varios; basta uno), como el middleware
 * `permission:` de las rutas de SIEG. Sin él, manda a /sin-acceso.
 */
export const permissionGuard: CanActivateFn = (route) => {
  const auth = inject(AuthService);
  const permiso = route.data['permission'] as string | string[] | undefined;
  return !permiso || auth.can(permiso) ? true : inject(Router).createUrlTree(['/sin-acceso']);
};
