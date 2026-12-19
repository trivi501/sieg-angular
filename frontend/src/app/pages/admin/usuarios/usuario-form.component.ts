import { Component, inject, signal } from '@angular/core';
import { HttpErrorResponse } from '@angular/common/http';
import { FormBuilder, ReactiveFormsModule, Validators } from '@angular/forms';
import { ActivatedRoute, Router, RouterLink } from '@angular/router';

import { erroresDe } from 'src/app/core/api';
import { AdminService, OpcionesUsuario, UsuarioDetalle } from '../admin.service';
import { AuthService } from 'src/app/core/auth/auth.service';
import { AccionComponent } from 'src/app/shared/accion.component';
import { DialogoService } from 'src/app/shared/dialogo.service';
import { SelectBusquedaDirective } from 'src/app/shared/select-busqueda.directive';

/** Alta y edición de usuario (SIEG: settings/users/create y edit). */
@Component({
  selector: 'app-usuario-form',
  imports: [AccionComponent, SelectBusquedaDirective, ReactiveFormsModule, RouterLink],
  templateUrl: './usuario-form.component.html'
})
export class UsuarioFormComponent {
  private admin = inject(AdminService);
  private router = inject(Router);
  private dialogo = inject(DialogoService);
  protected auth = inject(AuthService);

  readonly id = Number(inject(ActivatedRoute).snapshot.paramMap.get('id')) || undefined;

  form = inject(FormBuilder).group({
    name: ['', Validators.required],
    titulo: [''],
    cargo: [''],
    email: ['', [Validators.required, Validators.email]],
    pertenece: ['secretaria' as 'secretaria' | 'regidor'],
    id_cat_egreso_unidad_administrativa: [null as number | null],
    regidor_id: [null as number | null],
    roles: [[] as number[]]
  });

  opciones = signal<OpcionesUsuario>({ roles: [], unidades: [], regidores: [] });
  errores = signal<Record<string, string>>({});
  error = signal('');
  guardando = signal(false);
  /** Contraseña restablecida. */
  aviso = signal('');

  constructor() {
    this.admin.opcionesUsuario(this.id).subscribe((o) => this.opciones.set(o));
    if (this.id) {
      this.admin.usuario(this.id).subscribe((u) => this.form.patchValue(u));
    }
  }

  tieneRol(id: number): boolean {
    return this.form.controls.roles.value?.includes(id) ?? false;
  }

  alternarRol(id: number, marcado: boolean): void {
    const actuales = this.form.controls.roles.value ?? [];
    this.form.controls.roles.setValue(marcado ? [...actuales, id] : actuales.filter((r) => r !== id));
  }

  async restablecer(): Promise<void> {
    const acepta = await this.dialogo.confirmar(
      `La contraseña de ${this.form.controls.name.value} regresará a la genérica y se cerrarán sus sesiones. Al entrar tendrá que cambiarla.`,
      { titulo: 'Restablecer contraseña', aceptar: 'Restablecer' }
    );
    if (!acepta || !this.id) {
      return;
    }
    this.aviso.set('');
    this.error.set('');
    this.admin.restablecerContrasena(this.id).subscribe({
      next: (r) => this.aviso.set(r.message),
      error: (e: HttpErrorResponse) => this.error.set(erroresDe(e).mensaje)
    });
  }

  guardar(): void {
    if (this.form.invalid) {
      this.form.markAllAsTouched();
      return;
    }

    this.guardando.set(true);
    this.errores.set({});
    this.error.set('');

    this.admin.guardarUsuario(this.form.getRawValue() as UsuarioDetalle, this.id).subscribe({
      // En el alta, la lista muestra el mensaje con la contraseña genérica.
      next: (r) => this.router.navigate(['/usuarios'], { state: { mensaje: r.message } }),
      error: (e: HttpErrorResponse) => {
        const { campos, mensaje } = erroresDe(e);
        this.errores.set(campos);
        this.error.set(mensaje);
        this.guardando.set(false);
      }
    });
  }
}
