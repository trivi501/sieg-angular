import { Component, computed, inject, signal } from '@angular/core';
import { DatePipe, KeyValuePipe } from '@angular/common';
import { HttpErrorResponse } from '@angular/common/http';
import { FormsModule } from '@angular/forms';
import { ActivatedRoute, Router, RouterLink } from '@angular/router';

import { erroresDe } from 'src/app/core/api';
import { centavos, money } from 'src/app/core/formato';
import { LineaModificacion, ModificacionesService, OpcionesModificacion } from './modificaciones.service';
import { SelectBusquedaDirective } from 'src/app/shared/select-busqueda.directive';

type Tipo = 'traspaso' | 'reduccion' | 'ampliacion';

/**
 * Solicitud de modificación presupuestal (SIEG: Create.tsx): línea emisora y receptora con su periodo,
 * importe y justificación. De cada lado se ve la fuente, el disponible del periodo y cómo queda; si el
 * emisor no alcanza, no deja registrar (el servidor lo vuelve a validar).
 */
@Component({
  selector: 'app-modificacion-form',
  imports: [SelectBusquedaDirective, FormsModule, RouterLink, KeyValuePipe, DatePipe],
  templateUrl: './modificacion-form.component.html'
})
export class ModificacionFormComponent {
  private servicio = inject(ModificacionesService);
  private router = inject(Router);

  readonly money = money;
  readonly sinOrden = () => 0;
  readonly camposNueva = [
    { campo: 'unidad', catalogo: 'unidades', etiqueta: 'Secretaría o dirección' },
    { campo: 'fuente', catalogo: 'fuentes', etiqueta: 'Fuente de financiamiento' },
    { campo: 'proyecto', catalogo: 'proyectos', etiqueta: 'Proyecto' },
    { campo: 'partida', catalogo: 'partidas', etiqueta: 'Partida' }
  ] as const;
  private readonly requisicionId = Number(inject(ActivatedRoute).snapshot.queryParamMap.get('requisicion')) || undefined;

  op = signal<OpcionesModificacion | null>(null);
  tipo = signal<Tipo>('traspaso');
  origen = signal<string>('');
  destino = signal<string>('');
  origenMes = signal<number | null>(null);
  destinoMes = signal<number | null>(null);
  importe = signal<number | null>(null);
  justificacion = signal('');
  /** El receptor todavía no existe en el presupuesto (p. ej. una fuente nueva): se arma con los catálogos. */
  destinoNuevo = signal(false);
  nueva = signal({ unidad: '', fuente: '', proyecto: '', partida: '' });

  errores = signal<Record<string, string>>({});
  error = signal('');
  guardando = signal(false);

  usaOrigen = computed(() => this.tipo() !== 'ampliacion');
  usaDestino = computed(() => this.tipo() !== 'reduccion');

  private porClave = computed(() => new Map((this.op()?.lineas ?? []).map((l) => [l.clave, l])));
  lineaOrigen = computed(() => this.porClave().get(this.origen()));
  lineaDestino = computed(() => this.porClave().get(this.destino()));

  constructor() {
    this.servicio.opciones(this.requisicionId).subscribe((o) => {
      this.op.set(o);
      this.origenMes.set(o.mesActual);
      this.destinoMes.set(o.mesActual);
      if (o.catalogos.unidades.length === 1) {
        this.cambiarNueva('unidad', o.catalogos.unidades[0].clave);
      }
      // Desde una requisición sin suficiencia: la línea que falta como receptora y el faltante como importe.
      if (o.destinoSugerido) {
        this.destino.set(o.destinoSugerido);
        this.importe.set(o.importeSugerido);
        this.justificacion.set(`Suficiencia de la requisición ${o.requisicion?.folio}.`);
      }
    });
  }

  /** Todas las líneas que puede ver (la lista trae su propio buscador). El receptor de un traspaso, solo de la fuente del emisor. */
  opcionesOrigen = computed(() => this.op()?.lineas ?? []);
  opcionesDestino = computed(() => {
    const fuente = this.tipo() === 'traspaso' ? this.lineaOrigen()?.fuente : undefined;
    return this.opcionesOrigen().filter((l) => (!fuente || l.fuente === fuente) && (this.tipo() === 'ampliacion' || l.clave !== this.origen()));
  });

  etiqueta(l: LineaModificacion): string {
    return `${l.unidad_clave} ${l.unidad} · Fte ${l.fuente} · Proy ${l.proyecto} · ${l.partida} ${l.nombre_partida}`;
  }

  /** En un traspaso la línea nueva es de la misma fuente que el emisor. */
  fuenteNueva = computed(() => (this.tipo() === 'traspaso' ? (this.lineaOrigen()?.fuente ?? '') : this.nueva().fuente));

  claveNueva = computed(() => {
    const n = this.nueva();
    const partes = [n.unidad, this.fuenteNueva(), n.proyecto, n.partida];
    return partes.every(Boolean) ? partes.join('|') : '';
  });

  /** La combinación capturada como nueva ya está en el presupuesto: se usa tal cual. */
  yaExiste = computed(() => this.porClave().get(this.claveNueva()));

  cambiarNueva(campo: 'unidad' | 'fuente' | 'proyecto' | 'partida', valor: string): void {
    this.nueva.update((n) => ({ ...n, [campo]: valor }));
  }

  disponibleMes(clave: string | undefined, mes: number | null): number | null {
    return clave && mes ? (this.op()?.disponiblesMes[clave]?.[mes] ?? 0) : null;
  }

  /** Lo que le falta al emisor para cubrir el importe (anual o del mes), en pesos; 0 si alcanza. */
  faltante = computed(() => {
    const l = this.lineaOrigen();
    if (!this.usaOrigen() || !l || !this.importe()) {
      return 0;
    }
    const importe = centavos(this.importe());
    const delMes = centavos(this.disponibleMes(l.clave, this.origenMes()) ?? 0);
    return Math.max(0, importe - centavos(l.disponible), importe - delMes) / 100;
  });

  traspasoOtraFuente = computed(() => this.tipo() === 'traspaso' && !this.destinoNuevo() && !!this.lineaOrigen() && !!this.lineaDestino() && this.lineaOrigen()!.fuente !== this.lineaDestino()!.fuente);

  cambiarTipo(t: Tipo): void {
    this.tipo.set(t);
    this.errores.set({});
  }

  elegirOrigen(clave: string): void {
    this.origen.set(clave);
    // En un traspaso, si el receptor ya no es de la misma fuente, se quita.
    if (this.tipo() === 'traspaso' && this.lineaDestino() && this.lineaDestino()!.fuente !== this.lineaOrigen()?.fuente) {
      this.destino.set('');
    }
  }

  private claveDestino(): string | null {
    return (this.destinoNuevo() ? this.claveNueva() : this.destino()) || null;
  }

  guardar(): void {
    this.guardando.set(true);
    this.errores.set({});
    this.error.set('');
    this.servicio
      .guardar({
        tipo: this.tipo(),
        origen: this.usaOrigen() ? this.origen() || null : null,
        destino: this.usaDestino() ? this.claveDestino() : null,
        destino_nueva: this.usaDestino() && this.destinoNuevo(),
        origen_mes: this.usaOrigen() ? this.origenMes() : null,
        destino_mes: this.usaDestino() ? this.destinoMes() : null,
        importe: this.importe(),
        justificacion: this.justificacion(),
        id_tb_egreso_requisicion: this.op()?.requisicion?.id ?? null
      })
      .subscribe({
        next: (r) => this.router.navigate(['/modificaciones', r.id], { state: { mensaje: r.message } }),
        error: (e: HttpErrorResponse) => {
          const { campos, mensaje } = erroresDe(e);
          this.errores.set(campos);
          this.error.set(mensaje || (campos['tipo'] ?? ''));
          this.guardando.set(false);
        }
      });
  }
}
