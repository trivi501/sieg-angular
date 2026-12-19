import { HttpClient } from '@angular/common/http';
import { Injectable, computed, inject, signal } from '@angular/core';

import { environment } from 'src/environments/environment';

export interface Ejercicio {
  anio: number;
  cerrado: boolean;
}

const CLAVE = 'sieg_ejercicio';

/** Ejercicio elegido en este navegador, o null si se trabaja en el año en curso. Lo manda auth.interceptor.ts. */
export function ejercicioGuardado(): number | null {
  const año = Number(localStorage.getItem(CLAVE));
  return año >= 2000 && año <= 2100 ? año : null;
}

/**
 * Ejercicio fiscal que se consulta (selector de la barra superior). Va en el encabezado X-Ejercicio de cada petición y
 * el servidor filtra con él el presupuesto, las requisiciones, las órdenes, los trámites, la nómina y las
 * modificaciones. Lo que se captura siempre es del año en curso.
 */
@Injectable({ providedIn: 'root' })
export class EjercicioService {
  private http = inject(HttpClient);

  readonly ejercicios = signal<Ejercicio[]>([]);
  readonly actual = signal(new Date().getFullYear());
  readonly elegido = computed(() => this.guardado() ?? this.actual());
  readonly esOtro = computed(() => this.elegido() !== this.actual());
  private guardado = signal(ejercicioGuardado());

  cargar(): void {
    this.http.get<{ actual: number; ejercicios: Ejercicio[] }>(`${environment.apiUrl}/ejercicios`).subscribe({
      next: (r) => {
        this.actual.set(r.actual);
        this.ejercicios.set(r.ejercicios);
        // El ejercicio guardado ya no se ofrece (se dio de baja): se vuelve al año en curso.
        if (this.esOtro() && !r.ejercicios.some((e) => e.anio === this.elegido())) {
          this.cambiar(r.actual);
        }
      },
      error: () => undefined
    });
  }

  /** Cambia de ejercicio y recarga la página, para que todo lo que está en pantalla sea del ejercicio elegido. */
  cambiar(año: number): void {
    if (año === this.actual()) {
      localStorage.removeItem(CLAVE);
    } else {
      localStorage.setItem(CLAVE, String(año));
    }
    window.location.reload();
  }
}
