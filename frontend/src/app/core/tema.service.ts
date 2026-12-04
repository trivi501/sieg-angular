import { Injectable, signal } from '@angular/core';

export type IdTema = 'institucional' | 'blanco' | 'oscuro' | 'contraste' | 'lectura' | 'daltonismo';

export interface Tema {
  id: IdTema;
  nombre: string;
  /** Para quién es: se muestra bajo el nombre en el selector. */
  descripcion: string;
  /** Icono de @ant-design/icons-angular (registrado en nav-right). */
  icono: string;
}

/** Temas de la interfaz. Los estilos de cada uno están en src/scss/temas.scss ([data-sieg-tema]). */
export const TEMAS: Tema[] = [
  { id: 'institucional', nombre: 'Institucional', descripcion: 'Colores del Ayuntamiento, fondo claro.', icono: 'bank' },
  { id: 'blanco', nombre: 'Blanco', descripcion: 'Todo claro: menú blanco con detalles guinda.', icono: 'layout' },
  { id: 'oscuro', nombre: 'Oscuro', descripcion: 'Para poca luz o muchas horas frente a la pantalla.', icono: 'moon' },
  { id: 'contraste', nombre: 'Alto contraste', descripcion: 'Texto y bordes más marcados, para baja visión.', icono: 'eye' },
  { id: 'lectura', nombre: 'Lectura cómoda', descripcion: 'Letra más grande y más espacio entre renglones.', icono: 'font-size' },
  { id: 'daltonismo', nombre: 'Daltonismo', descripcion: 'Estados con colores que se distinguen sin rojo ni verde.', icono: 'bg-colors' }
];

/** Clave en localStorage (también la lee el script de index.html para aplicar el tema antes de arrancar). */
const CLAVE = 'sieg_tema';

/** Tema elegido por el usuario: se guarda en este navegador y se aplica en <html data-sieg-tema>. */
@Injectable({ providedIn: 'root' })
export class TemaService {
  readonly temas = TEMAS;
  readonly actual = signal<IdTema>(this.leer());

  constructor() {
    this.aplicar(this.actual());
  }

  cambiar(id: IdTema): void {
    this.actual.set(id);
    try {
      localStorage.setItem(CLAVE, id);
    } catch {
      // Sin almacenamiento (modo privado): el tema dura hasta recargar.
    }
    this.aplicar(id);
  }

  private leer(): IdTema {
    try {
      const guardado = localStorage.getItem(CLAVE) as IdTema | null;
      return TEMAS.some((t) => t.id === guardado) ? guardado! : 'institucional';
    } catch {
      return 'institucional';
    }
  }

  private aplicar(id: IdTema): void {
    const html = document.documentElement;
    html.setAttribute('data-sieg-tema', id);
    // El oscuro usa también el modo oscuro de Bootstrap (formularios, selects, botones de cerrar).
    if (id === 'oscuro') {
      html.setAttribute('data-bs-theme', 'dark');
    } else {
      html.removeAttribute('data-bs-theme');
    }
  }
}
