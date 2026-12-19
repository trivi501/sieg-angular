import { Component, computed, inject, signal } from '@angular/core';
import { toSignal } from '@angular/core/rxjs-interop';
import { HttpErrorResponse } from '@angular/common/http';
import { FormBuilder, ReactiveFormsModule, Validators } from '@angular/forms';
import { Router, RouterLink } from '@angular/router';
import { IconDirective, IconService } from '@ant-design/icons-angular';
import { CheckCircleOutline, CloseCircleOutline, EyeInvisibleOutline, EyeOutline, LockOutline } from '@ant-design/icons-angular/icons';

import { erroresDe } from 'src/app/core/api';
import { AuthService } from 'src/app/core/auth/auth.service';

/** Palabras y secuencias que se adivinan fácil, aunque la contraseña cumpla los requisitos. */
const FACILES = ['guadalupe', 'zacatecas', 'sieg', 'admin', 'password', 'contrase', 'qwerty', '1234', '4321', '0000', '1111'];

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

  private nueva = toSignal(this.form.controls.password.valueChanges, { initialValue: '' });

  /** Lo que exige el servidor (UserController::reglaContrasena). */
  requisitos = computed(() => {
    const c = this.nueva();
    return [
      { texto: 'Al menos 10 caracteres', cumple: c.length >= 10 },
      { texto: 'Una mayúscula', cumple: /\p{Lu}/u.test(c) },
      { texto: 'Una minúscula', cumple: /\p{Ll}/u.test(c) },
      { texto: 'Un número', cumple: /\p{N}/u.test(c) }
    ];
  });

  /** Qué tan segura es la nueva contraseña; null mientras no se escribe. */
  seguridad = computed(() => {
    const c = this.nueva();
    if (!c) {
      return null;
    }
    if (this.requisitos().some((r) => !r.cumple)) {
      return { color: 'danger', avance: 33, texto: 'No es segura: le faltan requisitos.' };
    }
    const minusculas = c.toLowerCase();
    const propias = [this.auth.user()?.email.split('@')[0] ?? '', ...(this.auth.user()?.name ?? '').split(/\s+/)]
      .map((p) => p.toLowerCase())
      .filter((p) => p.length >= 4);
    if ([...FACILES, ...propias].some((p) => minusculas.includes(p))) {
      return { color: 'warning', avance: 50, texto: 'Fácil de adivinar: evita tu nombre, tu correo y palabras o números comunes.' };
    }
    if (c.length >= 14 || (c.length >= 12 && /[^\p{L}\p{N}]/u.test(c))) {
      return { color: 'success', avance: 100, texto: 'Contraseña segura.' };
    }
    return { color: 'warning', avance: 66, texto: 'Aceptable: más larga o con un símbolo (# $ % !) será segura.' };
  });

  ver = signal(false);
  enviando = signal(false);
  error = signal('');
  errores = signal<Record<string, string>>({});

  constructor() {
    inject(IconService).addIcon(CheckCircleOutline, CloseCircleOutline, EyeInvisibleOutline, EyeOutline, LockOutline);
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
