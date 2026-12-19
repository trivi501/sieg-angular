import { Component, inject, signal } from '@angular/core';
import { HttpErrorResponse } from '@angular/common/http';
import { FormBuilder, ReactiveFormsModule, Validators } from '@angular/forms';
import { Router, RouterLink } from '@angular/router';
import { IconDirective, IconService } from '@ant-design/icons-angular';
import { EyeInvisibleOutline, EyeOutline, LockOutline } from '@ant-design/icons-angular/icons';

import { erroresDe } from 'src/app/core/api';
import { AuthService } from 'src/app/core/auth/auth.service';

/** Cambio de la propia contraseña; obligatorio al entrar con la genérica (Usuarios → Restablecer contraseña). */
@Component({
  selector: 'app-cambiar-contrasena',
  imports: [ReactiveFormsModule, RouterLink, IconDirective],
  templateUrl: './cambiar-contrasena.component.html',
  styleUrl: '../../demo/pages/authentication/auth-login/auth-login.component.scss'
})
export class CambiarContrasenaComponent {
  protected auth = inject(AuthService);
  private router = inject(Router);

  readonly obligatorio = this.auth.user()?.debe_cambiar_password ?? false;
  readonly campos = [
    { id: 'current_password', etiqueta: 'Contraseña actual', autocompletar: 'current-password' },
    { id: 'password', etiqueta: 'Nueva contraseña', autocompletar: 'new-password' },
    { id: 'password_confirmation', etiqueta: 'Confirma la nueva contraseña', autocompletar: 'new-password' }
  ];

  form = inject(FormBuilder).nonNullable.group({
    current_password: ['', Validators.required],
    password: ['', Validators.required],
    password_confirmation: ['', Validators.required]
  });

  ver = signal(false);
  enviando = signal(false);
  error = signal('');
  errores = signal<Record<string, string>>({});

  constructor() {
    inject(IconService).addIcon(EyeInvisibleOutline, EyeOutline, LockOutline);
  }

  /** Error del campo: el del servidor o, si está vacío, que es obligatorio. */
  errorDe(id: string): string {
    const control = this.form.get(id);
    return this.errores()[id] ?? (control?.touched && control.invalid ? 'Este dato es obligatorio.' : '');
  }

  guardar(): void {
    if (this.form.invalid) {
      this.form.markAllAsTouched();
      return;
    }

    this.enviando.set(true);
    this.error.set('');
    this.errores.set({});
    this.auth.cambiarContrasena(this.form.getRawValue()).subscribe({
      next: () => this.router.navigateByUrl('/inicio'),
      error: (e: HttpErrorResponse) => {
        const { campos, mensaje } = erroresDe(e);
        this.errores.set(campos);
        this.error.set(mensaje);
        this.enviando.set(false);
      }
    });
  }
}
