import { Component, computed, inject, signal } from '@angular/core';
import { DatePipe } from '@angular/common';
import { HttpClient, HttpErrorResponse } from '@angular/common/http';
import { FormsModule } from '@angular/forms';
import { ActivatedRoute, RouterLink } from '@angular/router';
import { Observable } from 'rxjs';

import { environment } from 'src/environments/environment';
import { erroresDe } from 'src/app/core/api';
import { money } from 'src/app/core/formato';
import { AccionComponent } from 'src/app/shared/accion.component';
import { DialogoService } from 'src/app/shared/dialogo.service';
import { abrirBlob } from '../requisiciones/requisiciones.service';
import { AuthService } from 'src/app/core/auth/auth.service';

interface Concepto {
  cantidad: number | string;
  descripcion: string;
  marca: string | null;
  presentacion: string | null;
  garantia: string | null;
}

interface Expediente {
  id: number;
  folio: string;
  folio_ucymv: string | null;
  estado: 'solicitado' | 'aprobado' | 'en_taller' | 'entregado' | 'cancelado' | 'no_procede';
  estado_texto: string;
  fecha_solicitud: string | null;
  fecha_programada: string | null;
  fecha_programada_texto: string | null;
  no_procede: { motivo: string; fecha: string | null } | null;
  revision: { resultado: 'sin_hallazgos' | 'con_hallazgo' | null; resultado_texto: string | null; hallazgo: string | null; fecha: string | null } | null;
  fotos: Foto[];
  tipos_foto: Record<string, string>;
  fecha_recepcion: string | null;
  fecha_entrega: string | null;
  kilometraje: number | null;
  tipo: string;
  tipo_texto: string;
  descripcion: string | null;
  vehiculo: {
    id: number; texto: string; numero_economico: string; placas: string | null; marca: string | null; linea: string | null;
    modelo: number | null; tipo: string | null; serie: string | null; inventario: string | null; resguardante: string | null;
  };
  secretaria: string | null;
  departamento: string | null;
  solicitud: { subdireccion: string | null; resguardante: string | null; solicitante: string | null; autoriza: string | null; enlace_administrativo: string | null };
  diagnostico: { fecha: string | null; diagnostico: string | null; necesario: string | null; diagnostica: string | null };
  bitacora: { forma_pago: string | null; observaciones: string | null };
  acta: { fecha: string | null; recibe: string | null; entrega: string | null; conceptos: Concepto[] };
  cotizaciones: { id: number; proveedor: string; importe: number; archivo: string; elegida: boolean }[];
  requisicion: { id: number; folio: string; estado: string | null; total: number; cancelada: boolean } | null;
  orden: { id: number; folio: string; fecha: string | null; importe: number; proveedor: string | null; cfdi: string | null; clc: string | null } | null;
  costo: number;
  situacion: string;
  monto_acta: number;
  requiere_acta: boolean;
  pasos: Record<'solicitud' | 'aprobado' | 'recibido' | 'fotos' | 'revision' | 'diagnostico' | 'cotizaciones' | 'requisicion' | 'orden' | 'clc' | 'bitacora' | 'acta', boolean>;
  puede_editar: boolean;
  puede_recibir: boolean;
  /** Solicitud aprobada, vehículo en el taller o entregado: ya se diagnostica y cotiza. */
  en_tramite: boolean;
  puede_requisicion: boolean;
  puede_revision: boolean;
  puede_avisar: boolean;
}

interface Foto {
  id: number;
  tipo: string;
  tipo_texto: string;
  momento: string;
  nombre: string;
  fecha: string | null;
}

type Formato = 'solicitud' | 'fotos' | 'diagnostico' | 'bitacora' | 'acta' | 'completo';

/**
 * Expediente de reparación del taller (Unidad de Control y Mantenimiento Vehicular): los 7 pasos de un
 * mantenimiento con sus formatos en PDF. Ruta: /vehiculos/mantenimientos/:id/expediente.
 */
@Component({
  selector: 'app-expediente-taller',
  imports: [FormsModule, RouterLink, DatePipe, AccionComponent],
  templateUrl: './expediente-taller.component.html',
  styles: `
    .paso-num {
      display: inline-flex;
      align-items: center;
      justify-content: center;
      width: 26px;
      height: 26px;
      border-radius: 50%;
      font-size: 13px;
      font-weight: 600;
      margin-right: 8px;
      border: 1px solid var(--bs-border-color);
    }
    .paso-num.hecho {
      background: var(--bs-success);
      border-color: var(--bs-success);
      color: #fff;
    }
    .pasos .list-group-item {
      font-size: 13px;
    }
    td,
    th {
      font-size: 13px;
    }
    .dato small {
      display: block;
      color: var(--bs-secondary-color);
      font-size: 12px;
    }
  `
})
export class ExpedienteTallerComponent {
  private http = inject(HttpClient);
  private dialogo = inject(DialogoService);
  private auth = inject(AuthService);

  /** El taller vuelve a Mantenimiento; el área, a sus solicitudes. */
  readonly volver = this.auth.can('vehiculos-mantenimiento')
    ? { ruta: '/vehiculos/mantenimientos', texto: 'Mantenimiento' }
    : { ruta: '/vehiculos/solicitudes', texto: 'Solicitudes de reparación' };

  /** :id del mantenimiento (ruta /vehiculos/mantenimientos/:id/expediente). */
  readonly id = signal(inject(ActivatedRoute).snapshot.paramMap.get('id') ?? '');

  readonly money = money;
  readonly hoy = new Date().toLocaleDateString('en-CA', { timeZone: 'America/Mexico_City' });

  datos = signal<Expediente | null>(null);
  mensaje = signal<{ tipo: 'success' | 'danger'; texto: string } | null>(null);
  errores = signal<Record<string, string>>({});
  /** Paso al que pertenecen los errores (fecha existe en el diagnóstico y en el acta). */
  erroresDe = signal<string | null>(null);
  ocupado = signal<string | null>(null);

  solicitud = { subdireccion: '', resguardante: '', solicitante: '', autoriza: '', enlace_administrativo: '' };
  diagnostico = { fecha: '', diagnostico: '', necesario: '', diagnostica: '' };
  bitacora = { forma_pago: '', observaciones: '' };
  acta: { fecha: string; recibe: string; entrega: string; conceptos: Concepto[] } = { fecha: '', recibe: '', entrega: '', conceptos: [] };
  cotizacion: { proveedor: string; importe: number | null; archivo: File | null } = { proveedor: '', importe: null, archivo: null };
  revision: { resultado: string; hallazgo: string } = { resultado: '', hallazgo: '' };
  nuevaFoto: { tipo: string; archivos: File[] } = { tipo: 'placa', archivos: [] };
  /** Miniaturas de las fotos (se piden con el token: no van en un <img src> directo a la API). */
  miniaturas = signal<Record<number, string>>({});

  pasos = computed(() => {
    const d = this.datos();
    if (!d) {
      return [];
    }
    const p = d.pasos;
    return [
      { n: 1, nombre: 'Solicitud del área', hecho: p.solicitud, ancla: 'paso-solicitud' },
      { n: 0, nombre: 'Aprobada y agendada', hecho: p.aprobado, ancla: 'paso-solicitud' },
      { n: 0, nombre: 'Recibido en el taller', hecho: p.recibido, ancla: 'paso-solicitud' },
      { n: 0, nombre: 'Fotos (placa y daño)', hecho: p.fotos, ancla: 'paso-fotos' },
      ...(d.revision ? [{ n: 0, nombre: 'Resultado de la revisión', hecho: p.revision, ancla: 'paso-revision' }] : []),
      { n: 2, nombre: 'Diagnóstico', hecho: p.diagnostico, ancla: 'paso-diagnostico' },
      { n: 3, nombre: 'Cotizaciones', hecho: p.cotizaciones, ancla: 'paso-cotizaciones' },
      { n: 4, nombre: 'Requisición', hecho: p.requisicion, ancla: 'paso-compra' },
      { n: 5, nombre: 'Orden de compra', hecho: p.orden, ancla: 'paso-compra' },
      { n: 6, nombre: 'CLC', hecho: p.clc, ancla: 'paso-compra' },
      { n: 7, nombre: 'Bitácora (vehículo entregado)', hecho: p.bitacora, ancla: 'paso-bitacora' },
      ...(d.requiere_acta ? [{ n: 8, nombre: 'Acta de entrega-recepción', hecho: p.acta, ancla: 'paso-acta' }] : [])
    ];
  });

  completos = computed(() => this.pasos().filter((p) => p.hecho).length);

  private get api(): string {
    return `${environment.apiUrl}/vehiculos/mantenimientos/${this.id()}/expediente`;
  }

  constructor() {
    this.cargar();
  }

  cargar(): void {
    this.http.get<Expediente>(this.api).subscribe({
      next: (d) => {
        this.datos.set(d);
        this.solicitud = {
          subdireccion: d.solicitud.subdireccion ?? '',
          resguardante: d.solicitud.resguardante ?? '',
          solicitante: d.solicitud.solicitante ?? '',
          autoriza: d.solicitud.autoriza ?? '',
          enlace_administrativo: d.solicitud.enlace_administrativo ?? ''
        };
        this.diagnostico = {
          fecha: d.diagnostico.fecha ?? this.hoy,
          diagnostico: d.diagnostico.diagnostico ?? '',
          necesario: d.diagnostico.necesario ?? '',
          diagnostica: d.diagnostico.diagnostica ?? ''
        };
        this.bitacora = { forma_pago: d.bitacora.forma_pago ?? '', observaciones: d.bitacora.observaciones ?? '' };
        this.revision = { resultado: d.revision?.resultado ?? '', hallazgo: d.revision?.hallazgo ?? '' };
        this.cargarMiniaturas(d.fotos);
        this.acta = {
          fecha: d.acta.fecha ?? '',
          recibe: d.acta.recibe ?? '',
          entrega: d.acta.entrega ?? d.orden?.proveedor ?? '',
          conceptos: d.acta.conceptos.map((c) => ({ ...c }))
        };
      },
      error: (e: HttpErrorResponse) => this.mensaje.set({ tipo: 'danger', texto: erroresDe(e).mensaje || 'No se pudo abrir el expediente.' })
    });
  }

  guardar(paso: 'solicitud' | 'diagnostico' | 'bitacora' | 'acta'): void {
    const cuerpo = { solicitud: this.solicitud, diagnostico: this.diagnostico, bitacora: this.bitacora, acta: this.acta }[paso];
    this.enviar(paso, this.http.put<{ message: string }>(`${this.api}/${paso}`, cuerpo));
  }

  private cargarMiniaturas(fotos: Foto[]): void {
    const actuales = this.miniaturas();
    const vigentes: Record<number, string> = {};
    for (const f of fotos) {
      if (actuales[f.id]) {
        vigentes[f.id] = actuales[f.id];
      } else {
        this.http.get(`${this.api}/fotos/${f.id}`, { responseType: 'blob' }).subscribe((b) =>
          this.miniaturas.update((m) => ({ ...m, [f.id]: URL.createObjectURL(b) }))
        );
      }
    }
    Object.entries(actuales).forEach(([id, url]) => !vigentes[+id] && URL.revokeObjectURL(url));
    this.miniaturas.set(vigentes);
  }

  tiposFoto(d: Expediente): { clave: string; texto: string }[] {
    return Object.entries(d.tipos_foto).map(([clave, texto]) => ({ clave, texto }));
  }

  elegirFotos(evento: Event): void {
    this.nuevaFoto.archivos = Array.from((evento.target as HTMLInputElement).files ?? []);
  }

  subirFotos(input: HTMLInputElement): void {
    const datos = new FormData();
    datos.append('tipo', this.nuevaFoto.tipo);
    this.nuevaFoto.archivos.forEach((a) => datos.append('fotos[]', a));
    this.enviar('fotos', this.http.post<{ message: string }>(`${this.api}/fotos`, datos), () => {
      this.nuevaFoto = { tipo: this.nuevaFoto.tipo, archivos: [] };
      input.value = '';
    });
  }

  verFoto(f: Foto): void {
    this.http.get(`${this.api}/fotos/${f.id}`, { responseType: 'blob' }).subscribe((b) => abrirBlob(b, f.nombre));
  }

  async borrarFoto(f: Foto): Promise<void> {
    if (await this.dialogo.confirmar(`¿Eliminar la foto "${f.tipo_texto}" (${f.nombre})?`, { peligro: true })) {
      this.enviar('fotos', this.http.delete<{ message: string }>(`${this.api}/fotos/${f.id}`));
    }
  }

  guardarRevision(): void {
    this.enviar('revision', this.http.put<{ message: string }>(`${this.api}/revision`, this.revision));
  }

  async avisar(): Promise<void> {
    if (await this.dialogo.confirmar('¿Avisar al área cómo va la reparación? Recibe el problema o diagnóstico y los folios de requisición, orden de compra y CLC.')) {
      this.enviar('avisar', this.http.post<{ message: string }>(`${this.api}/avisar`, {}));
    }
  }

  elegirArchivo(evento: Event): void {
    this.cotizacion.archivo = (evento.target as HTMLInputElement).files?.[0] ?? null;
  }

  subirCotizacion(input: HTMLInputElement): void {
    const datos = new FormData();
    datos.append('proveedor', this.cotizacion.proveedor);
    datos.append('importe', String(this.cotizacion.importe ?? ''));
    if (this.cotizacion.archivo) {
      datos.append('archivo', this.cotizacion.archivo);
    }
    this.enviar('cotizacion', this.http.post<{ message: string }>(`${this.api}/cotizaciones`, datos), () => {
      this.cotizacion = { proveedor: '', importe: null, archivo: null };
      input.value = '';
    });
  }

  elegir(c: Expediente['cotizaciones'][number]): void {
    this.enviar('cotizacion', this.http.post<{ message: string }>(`${this.api}/cotizaciones/${c.id}/elegir`, {}));
  }

  async borrar(c: Expediente['cotizaciones'][number]): Promise<void> {
    if (await this.dialogo.confirmar(`¿Eliminar la cotización de ${c.proveedor} (${money(c.importe)})?`, { peligro: true })) {
      this.enviar('cotizacion', this.http.delete<{ message: string }>(`${this.api}/cotizaciones/${c.id}`));
    }
  }

  verCotizacion(c: Expediente['cotizaciones'][number]): void {
    this.http.get(`${this.api}/cotizaciones/${c.id}/archivo`, { responseType: 'blob' }).subscribe((b) => abrirBlob(b, c.archivo));
  }

  pdf(formato: Formato): void {
    this.ocupado.set(`pdf-${formato}`);
    this.http.get(`${this.api}/pdf/${formato}`, { responseType: 'blob' }).subscribe({
      next: (b) => {
        this.ocupado.set(null);
        abrirBlob(b, `${formato}-${this.datos()?.folio}.pdf`);
      },
      error: () => {
        this.ocupado.set(null);
        this.mensaje.set({ tipo: 'danger', texto: 'No se pudo generar el PDF.' });
      }
    });
  }

  /** PDF que ya genera el sistema: requisición, orden de compra o CLC. */
  pdfSistema(tipo: 'requisicion' | 'orden' | 'clc'): void {
    const d = this.datos()!;
    const url =
      tipo === 'requisicion'
        ? `${environment.apiUrl}/requisiciones/${d.requisicion!.id}/pdf`
        : `${environment.apiUrl}/ordenes-compra/${d.orden!.id}/${tipo === 'orden' ? 'pdf' : 'clc'}`;
    this.http.get(url, { responseType: 'blob' }).subscribe({
      next: (b) => abrirBlob(b, `${tipo}.pdf`),
      error: () => this.mensaje.set({ tipo: 'danger', texto: 'Ese documento todavía no se puede imprimir.' })
    });
  }

  /** Error de validación de un campo de un paso. */
  err(paso: string, campo: string): string | undefined {
    return this.erroresDe() === paso ? this.errores()[campo] : undefined;
  }

  irA(ancla: string): void {
    document.getElementById(ancla)?.scrollIntoView({ behavior: 'smooth', block: 'start' });
  }

  private enviar(clave: string, peticion: Observable<{ message: string }>, alTerminar?: () => void): void {
    this.ocupado.set(clave);
    this.errores.set({});
    peticion.subscribe({
      next: (r) => {
        this.ocupado.set(null);
        this.mensaje.set({ tipo: 'success', texto: r.message });
        alTerminar?.();
        this.cargar();
      },
      error: (e: HttpErrorResponse) => {
        this.ocupado.set(null);
        const { campos, mensaje } = erroresDe(e);
        this.errores.set(mensaje ? { _general: mensaje, ...campos } : campos);
        this.erroresDe.set(clave);
        this.mensaje.set({ tipo: 'danger', texto: mensaje || 'Revisa los datos marcados.' });
      }
    });
  }
}
