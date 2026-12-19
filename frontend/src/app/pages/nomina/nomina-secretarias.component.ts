import { Component, computed, inject, signal } from '@angular/core';
import { DatePipe } from '@angular/common';
import { HttpErrorResponse } from '@angular/common/http';
import { FormsModule } from '@angular/forms';
import { Router, RouterLink } from '@angular/router';

import { erroresDe } from 'src/app/core/api';
import { money } from 'src/app/core/formato';
import { AccionComponent } from 'src/app/shared/accion.component';
import { DialogoService } from 'src/app/shared/dialogo.service';
import { abrirBlob } from '../requisiciones/requisiciones.service';
import { CatalogoNominaSecretarias, DatosGenerar, DepartamentoNomina, NominaSecretariasService, VistaPreviaNomina } from './nomina-secretarias.service';

interface Aviso {
  tipo: 'success' | 'danger' | 'warning';
  texto: string;
  detalle?: string[];
}

/**
 * CLC de nómina por secretaría: Recursos Humanos sube el archivo de partidas (qué concepto va en cada partida),
 * acomoda los departamentos de CONTPAQi en su secretaría y sube la lista de raya. La vista previa muestra una CLC por
 * secretaría con sus partidas y fuentes; al generar queda un trámite de nómina que sigue el flujo normal.
 */
@Component({
  selector: 'app-nomina-secretarias',
  imports: [FormsModule, RouterLink, DatePipe, AccionComponent],
  template: `
    <div class="sieg-encabezado">
      <div class="sieg-encabezado-texto">
        <a routerLink="/nomina" class="sieg-volver">← Nómina</a>
        <h4 class="sieg-titulo">CLC de nómina por secretaría</h4>
        <p class="text-muted small mb-0">
          Sube la lista de raya de CONTPAQi: cada concepto se acomoda en su partida según el archivo de partidas, con su fuente (Fondo IV
          para Seguridad Pública operativa, Participaciones para el resto), y queda una CLC por secretaría.
        </p>
      </div>
    </div>

    @if (aviso(); as a) {
      <div class="alert alert-{{ a.tipo }} small">
        {{ a.texto }}
        @if (a.detalle?.length) {
          <ul class="mb-0 mt-1">
            @for (x of a.detalle; track $index) {
              <li>{{ x }}</li>
            }
          </ul>
        }
      </div>
    }

    <!-- 1. Archivo de partidas -->
    <div class="card">
      <div class="card-header d-flex flex-wrap justify-content-between align-items-center gap-2">
        <h5 class="mb-0">1. Archivo de partidas</h5>
        @if (catalogo(); as c) {
          <span class="small text-muted">
            @if (c.carga) {
              {{ c.conceptos.length }} conceptos en {{ partidas().length }} partidas · {{ c.carga.archivo ?? 'sin nombre' }}
              @if (c.carga.fecha) {
                · {{ c.carga.fecha | date: 'dd/MM/yyyy HH:mm' }}
              }
              @if (c.carga.usuario) {
                · {{ c.carga.usuario }}
              }
            } @else {
              <span class="text-danger">Todavía no se ha subido.</span>
            }
          </span>
        }
      </div>
      <div class="card-body">
        <div class="row g-2 align-items-end">
          <div class="col-md-7">
            <label class="form-label small mb-0" for="partidas">Excel "Para Nuevo Programa" (hoja Percepciones: partida en A, ID del concepto en B y nombre en C)</label>
            <input id="partidas" type="file" class="form-control form-control-sm" accept=".xlsx,.xls" (change)="archivoPartidas = archivoDe($event)" />
          </div>
          <div class="col-md-3">
            <button
              type="button"
              class="btn btn-sm btn-primary w-100"
              [disabled]="ocupado() || !archivoPartidas"
              (click)="subirPartidas()"
              appAccion="Subir archivo de partidas"
              icono="upload"
              [conNombre]="true"
            ></button>
          </div>
          <div class="col-md-2">
            <button type="button" class="btn btn-sm btn-outline-secondary w-100" (click)="verConceptos.set(!verConceptos())">
              {{ verConceptos() ? 'Ocultar' : 'Ver' }} conceptos
            </button>
          </div>
        </div>
        @if (verConceptos() && catalogo(); as c) {
          <div class="table-responsive mt-3" style="max-height: 420px">
            <table class="table table-sm align-middle mb-0">
              <thead>
                <tr>
                  <th>Partida</th>
                  <th>ID</th>
                  <th>Concepto de nómina</th>
                  <th>Fuente</th>
                </tr>
              </thead>
              <tbody>
                @for (x of c.conceptos; track x.id) {
                  <tr>
                    <td class="text-nowrap"><b>{{ x.partida }}</b> <small class="text-muted ms-1">{{ x.partida_nombre }}</small></td>
                    <td class="font-monospace">{{ x.concepto_id }}</td>
                    <td>{{ x.concepto }}</td>
                    <td class="text-nowrap">
                      <span class="badge" [class.bg-light-warning]="x.fondo_iv" [class.text-warning]="x.fondo_iv" [class.bg-light-secondary]="!x.fondo_iv" [class.text-secondary]="!x.fondo_iv">
                        {{ x.fuente }} {{ c.fuentes[x.fuente] ?? '' }}
                      </span>
                    </td>
                  </tr>
                } @empty {
                  <tr>
                    <td colspan="4" class="text-center text-muted py-3">Sin conceptos.</td>
                  </tr>
                }
              </tbody>
            </table>
          </div>
        }
      </div>
    </div>

    <!-- 2. Departamentos → secretaría -->
    <div class="card">
      <div class="card-header d-flex flex-wrap justify-content-between align-items-center gap-2">
        <h5 class="mb-0">2. Departamentos de CONTPAQi y su secretaría</h5>
        <span class="small">
          @if (porRevisar() > 0) {
            <span class="badge bg-light-warning text-warning">{{ porRevisar() }} sugeridos o sin secretaría</span>
          }
          <button type="button" class="btn btn-sm btn-link" (click)="verDeptos.set(!verDeptos())">{{ verDeptos() ? 'Ocultar' : 'Ver' }} ({{ catalogo()?.departamentos?.length ?? 0 }})</button>
        </span>
      </div>
      @if (verDeptos()) {
        <div class="card-body">
          <p class="small text-muted">
            Los departamentos nuevos se dan de alta al subir la lista de raya, con la secretaría sugerida por su número. Revisa los marcados
            como sugeridos: al cambiar la secretaría queda confirmada.
          </p>
          <div class="sieg-filtros row g-2 mb-3">
            <div class="col-md-5">
              <input class="form-control form-control-sm" placeholder="Buscar departamento" [(ngModel)]="buscarDepto" />
            </div>
            <div class="col-auto form-check ms-2 align-self-center">
              <input id="soloRevisar" type="checkbox" class="form-check-input" [(ngModel)]="soloRevisar" />
              <label class="form-check-label small" for="soloRevisar">Solo por revisar</label>
            </div>
          </div>
          <div class="table-responsive" style="max-height: 480px">
            <table class="table table-sm align-middle mb-0">
              <thead>
                <tr>
                  <th>Departamento</th>
                  <th style="width: 45%">Secretaría (unidad administrativa)</th>
                  <th></th>
                </tr>
              </thead>
              <tbody>
                @for (d of deptosFiltrados(); track d.id) {
                  <tr [class.table-warning]="!d.id_cat_egreso_unidad_administrativa">
                    <td><b class="font-monospace">{{ d.clave }}</b> {{ d.nombre }}</td>
                    <td>
                      <select
                        class="form-select form-select-sm"
                        [ngModel]="d.id_cat_egreso_unidad_administrativa"
                        (ngModelChange)="guardarDepto(d, $event)"
                        [attr.aria-label]="'Secretaría del departamento ' + d.clave"
                      >
                        <option [ngValue]="null" disabled>Selecciona…</option>
                        @for (u of catalogo()?.unidades ?? []; track u.id) {
                          <option [ngValue]="u.id">{{ u.clave }} — {{ u.nombre }}</option>
                        }
                      </select>
                    </td>
                    <td class="small text-nowrap">
                      @if (d.confirmado) {
                        <span class="text-success">Confirmado</span>
                      } @else {
                        <span class="text-warning">Sugerido</span>
                      }
                    </td>
                  </tr>
                } @empty {
                  <tr>
                    <td colspan="3" class="text-center text-muted py-3">Sin departamentos: se dan de alta al subir la lista de raya.</td>
                  </tr>
                }
              </tbody>
            </table>
          </div>
        </div>
      }
    </div>

    <!-- 3. Lista de raya -->
    <div class="card">
      <div class="card-header"><h5 class="mb-0">3. Lista de raya de CONTPAQi</h5></div>
      <div class="card-body">
        <div class="row g-2 align-items-end">
          <div class="col-md-7">
            <label class="form-label small mb-0" for="nomina">Excel de la nómina (lista de raya en forma tabular, una hoja por tipo de nómina)</label>
            <input id="nomina" type="file" class="form-control form-control-sm" accept=".xlsx,.xls" (change)="cambiarNomina($event)" />
          </div>
          <div class="col-md-3">
            <button
              type="button"
              class="btn btn-sm btn-primary w-100"
              [disabled]="ocupado() || !archivoNomina"
              (click)="previsualizar()"
              appAccion="Vista previa"
              icono="eye"
              [conNombre]="true"
            ></button>
          </div>
          <div class="col-md-2">
            <button
              type="button"
              class="btn btn-sm btn-outline-success w-100"
              [disabled]="ocupado() || !archivoNomina"
              (click)="descargarDeducciones()"
              appAccion="Deducciones"
              ayuda="Excel con las deducciones por concepto, por secretaría y por empleado"
              icono="file-excel"
              [conNombre]="true"
            ></button>
          </div>
        </div>

        @if (vista(); as v) {
          <hr />
          @for (e of v.errores; track $index) {
            <div class="alert alert-warning small py-2">{{ e }}</div>
          }
          @if (v.sin_partida.length) {
            <div class="alert alert-danger small">
              <b>Percepciones sin partida</b> (agrégalas al archivo de partidas y vuelve a subirlo):
              <ul class="mb-0">
                @for (x of v.sin_partida; track $index) {
                  <li>{{ x.concepto }} ({{ x.hoja }}): {{ money(x.importe) }}</li>
                }
              </ul>
            </div>
          }
          @if (v.sin_unidad.length) {
            <div class="alert alert-danger small">
              <b>Departamentos sin secretaría</b> (asígnala en el paso 2 y vuelve a hacer la vista previa):
              <ul class="mb-0">
                @for (x of v.sin_unidad; track x.clave) {
                  <li>{{ x.clave }} {{ x.nombre }}: {{ money(x.importe) }}</li>
                }
              </ul>
            </div>
          }
          @if (v.cambios_fuente.length) {
            <div class="alert alert-info small">
              <b>Partidas cargadas a otra fuente:</b> no existen en el presupuesto de la secretaría con la fuente del archivo de partidas,
              pero sí con otra; se usa la línea que existe:
              <ul class="mb-0">
                @for (x of v.cambios_fuente; track $index) {
                  <li>
                    {{ x.unidad_clave }} {{ x.unidad }} — partida {{ x.partida }} ({{ x.conceptos }}): fte. {{ x.fuente_concepto }} → fte.
                    {{ x.fuente }}, proy. {{ x.proyecto }}: {{ money(x.importe) }}
                  </li>
                }
              </ul>
            </div>
          }
          @if (v.sin_presupuesto.length) {
            <div class="alert alert-warning small">
              <b>{{ v.sin_presupuesto.length }} partida(s) no existen en el presupuesto de su secretaría.</b> Se generan igual y Control
              Presupuestal las verá sin suficiencia (requieren una modificación presupuestal antes de validar):
              <ul class="mb-0">
                @for (x of v.sin_presupuesto; track $index) {
                  <li>{{ x.unidad_clave }} {{ x.unidad }} — partida {{ x.partida }} {{ x.partida_nombre }}, fte. {{ x.fuente }}, proy. {{ x.proyecto }}: {{ money(x.importe) }}</li>
                }
              </ul>
            </div>
          }

          <h6 class="mt-3">Hojas leídas</h6>
          <div class="table-responsive">
            <table class="table table-sm align-middle">
              <thead>
                <tr>
                  <th>Hoja</th>
                  <th>Periodo</th>
                  <th class="text-end">Empleados</th>
                  <th class="text-end">Deptos.</th>
                  <th class="text-end">Total percepciones</th>
                  <th class="text-end">En CLC</th>
                  <th class="text-end" title="Ajuste al neto e inasistencias, que restan a la partida">Ajustes</th>
                </tr>
              </thead>
              <tbody>
                @for (h of v.hojas; track h.hoja) {
                  <tr>
                    <td class="fw-semibold">{{ h.hoja }}</td>
                    <td class="small text-muted">{{ h.periodo }}</td>
                    <td class="text-end">{{ h.empleados }}</td>
                    <td class="text-end">{{ h.departamentos }}</td>
                    <td class="text-end font-monospace">{{ money(h.total_percepciones) }}</td>
                    <td class="text-end font-monospace">{{ money(h.en_clc) }}</td>
                    <td class="text-end font-monospace text-muted">{{ money(h.en_clc - h.total_percepciones) }}</td>
                  </tr>
                }
              </tbody>
            </table>
          </div>

          <h6 class="mt-3">CLC que se generan: {{ v.secretarias.length }} (una por secretaría)</h6>
          <div class="table-responsive">
            <table class="table table-sm table-hover align-middle">
              <thead>
                <tr>
                  <th>Secretaría</th>
                  @for (f of fuentesVista(); track f) {
                    <th class="text-end">{{ f }} {{ v.fuentes[f] ?? '' }}</th>
                  }
                  <th class="text-end">Total</th>
                </tr>
              </thead>
              <tbody>
                @for (s of v.secretarias; track s.unidad_clave) {
                  <tr role="button" (click)="abierta.set(abierta() === s.unidad_clave ? null : s.unidad_clave)">
                    <td>
                      <span class="text-muted">{{ abierta() === s.unidad_clave ? '▾' : '▸' }}</span>
                      <b class="font-monospace">{{ s.unidad_clave }}</b> {{ s.unidad }}
                      <small class="text-muted">({{ s.renglones }} partidas)</small>
                    </td>
                    @for (f of fuentesVista(); track f) {
                      <td class="text-end font-monospace">{{ s.por_fuente[f] ? money(s.por_fuente[f]) : '' }}</td>
                    }
                    <td class="text-end font-monospace fw-semibold">{{ money(s.total) }}</td>
                  </tr>
                  @if (abierta() === s.unidad_clave) {
                    <tr>
                      <td [attr.colspan]="fuentesVista().length + 2" class="bg-light">
                        <table class="table table-sm mb-0">
                          <thead>
                            <tr>
                              <th>Fuente</th>
                              <th>Proyecto</th>
                              <th>Partida</th>
                              <th>Conceptos</th>
                              <th class="text-end">Importe</th>
                              <th class="text-end">Disponible</th>
                            </tr>
                          </thead>
                          <tbody>
                            @for (r of renglonesDe(s.unidad_clave); track $index) {
                              <tr [class.table-warning]="!r.en_presupuesto || (r.disponible ?? 0) < r.importe">
                                <td>{{ r.fuente }}</td>
                                <td>{{ r.proyecto }}</td>
                                <td><b>{{ r.partida }}</b> <small class="text-muted ms-1">{{ r.partida_nombre }}</small></td>
                                <td class="small text-muted" style="min-width: 220px">{{ conceptosDe(r.concepto) }}</td>
                                <td class="text-end font-monospace text-nowrap">{{ money(r.importe) }}</td>
                                <td class="text-end font-monospace text-nowrap">{{ r.en_presupuesto ? money(r.disponible ?? 0) : 'No existe' }}</td>
                              </tr>
                            }
                          </tbody>
                        </table>
                      </td>
                    </tr>
                  }
                }
              </tbody>
              <tfoot>
                <tr class="fw-semibold">
                  <td>Total</td>
                  @for (f of fuentesVista(); track f) {
                    <td class="text-end font-monospace">{{ money(totalFuente(f)) }}</td>
                  }
                  <td class="text-end font-monospace">{{ money(v.total) }}</td>
                </tr>
              </tfoot>
            </table>
          </div>

          @if (puedeGenerar()) {
            <div class="row g-2 align-items-end mt-2">
              <div class="col-md-4">
                <label class="form-label small mb-0" for="periodo">Periodo</label>
                <input id="periodo" class="form-control form-control-sm" [(ngModel)]="datos.periodo" [class.is-invalid]="errores()['periodo']" />
                <div class="invalid-feedback">{{ errores()['periodo'] }}</div>
              </div>
              <div class="col-md-2">
                <label class="form-label small mb-0" for="fecha_pago">Fecha de pago</label>
                <input id="fecha_pago" type="date" class="form-control form-control-sm" [(ngModel)]="datos.fecha_pago" />
              </div>
              <div class="col-md-4">
                <label class="form-label small mb-0" for="concepto">Concepto</label>
                <input id="concepto" class="form-control form-control-sm" [(ngModel)]="datos.concepto" [class.is-invalid]="errores()['concepto']" />
                <div class="invalid-feedback">{{ errores()['concepto'] }}</div>
              </div>
              <div class="col-md-2">
                <button
                  type="button"
                  class="btn btn-sm btn-success w-100"
                  [disabled]="ocupado() || !datos.periodo || !datos.concepto"
                  (click)="generar()"
                  appAccion="Generar trámite"
                  icono="file-done"
                  [conNombre]="true"
                ></button>
              </div>
            </div>
          }
        }
      </div>
    </div>
  `,
  styles: `
    td,
    th {
      font-size: 13px;
    }
  `
})
export class NominaSecretariasComponent {
  private servicio = inject(NominaSecretariasService);
  private dialogo = inject(DialogoService);
  private router = inject(Router);

  readonly money = money;

  catalogo = signal<CatalogoNominaSecretarias | null>(null);
  vista = signal<VistaPreviaNomina | null>(null);
  aviso = signal<Aviso | null>(null);
  errores = signal<Record<string, string>>({});
  ocupado = signal(false);
  verConceptos = signal(false);
  verDeptos = signal(false);
  abierta = signal<string | null>(null);

  archivoPartidas: File | null = null;
  archivoNomina: File | null = null;
  buscarDepto = '';
  soloRevisar = false;
  datos: DatosGenerar = { periodo: '', fecha_pago: '', concepto: '' };

  partidas = computed(() => [...new Set((this.catalogo()?.conceptos ?? []).map((c) => c.partida))]);
  porRevisar = computed(() => (this.catalogo()?.departamentos ?? []).filter((d) => !d.confirmado || !d.id_cat_egreso_unidad_administrativa).length);
  fuentesVista = computed(() => [...new Set((this.vista()?.renglones ?? []).map((r) => r.fuente))].sort());
  puedeGenerar = computed(() => {
    const v = this.vista();
    return !!v && v.renglones.length > 0 && !v.sin_partida.length && !v.sin_unidad.length;
  });

  constructor() {
    this.cargarCatalogo();
  }

  cargarCatalogo(): void {
    this.servicio.catalogo().subscribe((c) => {
      this.catalogo.set(c);
      if (!c.conceptos.length) this.verConceptos.set(false);
    });
  }

  archivoDe(evento: Event): File | null {
    return (evento.target as HTMLInputElement).files?.[0] ?? null;
  }

  cambiarNomina(evento: Event): void {
    this.archivoNomina = this.archivoDe(evento);
    this.vista.set(null);
  }

  deptosFiltrados(): DepartamentoNomina[] {
    const texto = this.buscarDepto.trim().toUpperCase();
    return (this.catalogo()?.departamentos ?? []).filter(
      (d) =>
        (!this.soloRevisar || !d.confirmado || !d.id_cat_egreso_unidad_administrativa) &&
        (!texto || d.clave.includes(texto) || d.nombre.toUpperCase().includes(texto))
    );
  }

  async subirPartidas(): Promise<void> {
    if (!this.archivoPartidas) return;
    const ok = await this.dialogo.confirmar('El archivo de partidas reemplaza por completo la relación actual de conceptos y partidas.', {
      titulo: 'Subir archivo de partidas',
      aceptar: 'Reemplazar'
    });
    if (!ok) return;
    this.ocupado.set(true);
    this.servicio.subirPartidas(this.archivoPartidas).subscribe({
      next: (r) => {
        this.ocupado.set(false);
        this.aviso.set({ tipo: r.avisos.length ? 'warning' : 'success', texto: r.message, detalle: r.avisos });
        this.vista.set(null);
        this.cargarCatalogo();
      },
      error: (e: HttpErrorResponse) => this.fallo(e)
    });
  }

  guardarDepto(d: DepartamentoNomina, unidad: number): void {
    this.servicio.guardarDepartamento(d.id, unidad).subscribe({
      next: () => {
        this.catalogo.update((c) =>
          c ? { ...c, departamentos: c.departamentos.map((x) => (x.id === d.id ? { ...x, id_cat_egreso_unidad_administrativa: unidad, confirmado: true } : x)) } : c
        );
        // La vista previa ya no corresponde: hay que volver a hacerla.
        if (this.vista()) {
          this.vista.set(null);
          this.aviso.set({ tipo: 'warning', texto: `Departamento ${d.clave} guardado. Vuelve a hacer la vista previa.` });
        }
      },
      error: (e: HttpErrorResponse) => this.fallo(e)
    });
  }

  previsualizar(): void {
    if (!this.archivoNomina) return;
    this.ocupado.set(true);
    this.aviso.set(null);
    this.servicio.previsualizar(this.archivoNomina).subscribe({
      next: (v) => {
        this.ocupado.set(false);
        this.vista.set(v);
        this.abierta.set(null);
        const periodo = (v.periodo ?? '').replace(/^Periodo\s+\S+\s+al\s+\S+\s+/i, '').toUpperCase();
        this.datos = { periodo, fecha_pago: this.datos.fecha_pago, concepto: periodo ? `NÓMINA ${periodo}` : 'NÓMINA' };
        this.cargarCatalogo();
        if (v.sin_unidad.length) this.verDeptos.set(true);
      },
      error: (e: HttpErrorResponse) => this.fallo(e)
    });
  }

  descargarDeducciones(): void {
    if (!this.archivoNomina) return;
    this.ocupado.set(true);
    this.servicio.deducciones(this.archivoNomina).subscribe({
      next: (b) => {
        this.ocupado.set(false);
        abrirBlob(b, 'deducciones_nomina.xlsx', true);
      },
      error: () => {
        this.ocupado.set(false);
        this.aviso.set({ tipo: 'danger', texto: 'No se pudo generar el Excel: revisa que el archivo sea la lista de raya de CONTPAQi.' });
      }
    });
  }

  async generar(): Promise<void> {
    const v = this.vista();
    if (!v || !this.archivoNomina) return;
    const ok = await this.dialogo.confirmar(
      `Se genera un trámite de nómina por ${money(v.total)} con ${v.secretarias.length} secretaría(s). Después revísalo y envíalo a Control Presupuestal: al validarlo se genera una CLC por secretaría.`,
      { titulo: 'Generar trámite de nómina', aceptar: 'Generar' }
    );
    if (!ok) return;
    this.ocupado.set(true);
    this.errores.set({});
    this.servicio.generar(this.archivoNomina, this.datos).subscribe({
      next: (r) => this.router.navigate(['/nomina', r.id], { state: { mensaje: r.message } }),
      error: (e: HttpErrorResponse) => this.fallo(e)
    });
  }

  renglonesDe(clave: string) {
    return (this.vista()?.renglones ?? []).filter((r) => r.unidad_clave === clave);
  }

  conceptosDe(concepto: string): string {
    const i = concepto.indexOf(': ');
    return i >= 0 ? concepto.slice(i + 2) : concepto;
  }

  totalFuente(fuente: string): number {
    return (this.vista()?.renglones ?? []).filter((r) => r.fuente === fuente).reduce((s, r) => s + r.importe, 0);
  }

  private fallo(e: HttpErrorResponse): void {
    this.ocupado.set(false);
    const { campos, mensaje } = erroresDe(e);
    this.errores.set(campos);
    const texto = mensaje || campos['archivo'] || Object.values(campos)[0] || 'No se pudo completar la operación.';
    this.aviso.set({ tipo: 'danger', texto });
  }
}
