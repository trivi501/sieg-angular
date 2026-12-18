import { Component, HostListener, TemplateRef, inject, signal, viewChild } from '@angular/core';
import { DatePipe, KeyValuePipe } from '@angular/common';
import { HttpClient, HttpErrorResponse, HttpParams } from '@angular/common/http';
import { FormsModule } from '@angular/forms';
import { Router, RouterLink } from '@angular/router';
import { IconDirective, IconService } from '@ant-design/icons-angular';
import { NgbModal, NgbModalRef } from '@ng-bootstrap/ng-bootstrap';
import { forkJoin } from 'rxjs';

import { environment } from 'src/environments/environment';
import { Paginado, erroresDe } from 'src/app/core/api';
import { money } from 'src/app/core/formato';
import { PaginacionComponent } from '../admin/paginacion.component';
import { AccionComponent, ICONOS_ACCION } from 'src/app/shared/accion.component';
import { DialogoService } from 'src/app/shared/dialogo.service';
import { abrirBlob } from '../requisiciones/requisiciones.service';

interface Solicitud {
  id: number;
  folio: string;
  folio_ucymv: string | null;
  vehiculo_id: number;
  vehiculo: string;
  secretaria: string | null;
  fecha_solicitud: string | null;
  fecha_recepcion: string | null;
  fecha_entrega: string | null;
  kilometraje: number | null;
  tipo: string;
  tipo_texto: string;
  descripcion: string | null;
  subdireccion: string | null;
  resguardante: string | null;
  solicitante: string | null;
  autoriza: string | null;
  enlace_administrativo: string | null;
  estado: 'solicitado' | 'aprobado' | 'en_taller' | 'entregado' | 'cancelado' | 'no_procede';
  estado_texto: string;
  fecha_programada: string | null;
  fecha_programada_texto: string | null;
  no_procede_motivo: string | null;
  fotos: number;
  costo: number;
  diagnosticado: boolean;
}

interface Respuesta extends Paginado<Solicitud> {
  vehiculos: { id: number; texto: string; resguardante: string | null; autoriza: string | null }[];
  tipos: Record<string, string>;
  estados: Record<string, string>;
  tiposFoto: Record<string, string>;
  solicitante: string;
}

interface Captura {
  vehiculo_id: number | null;
  fecha_solicitud: string;
  kilometraje: number | null;
  tipo: string;
  descripcion: string;
  subdireccion: string;
  resguardante: string;
  solicitante: string;
  autoriza: string;
  enlace_administrativo: string;
}

/** Opción del menú contextual; "grupo" separa las secciones. */
interface Opcion {
  texto: string;
  icono: string;
  grupo: 'ver' | 'documentos' | 'solicitud';
  peligro?: boolean;
  hacer: () => void;
}

const CLASES: Record<Solicitud['estado'], string> = {
  solicitado: 'bg-light-warning text-warning',
  aprobado: 'bg-light-info text-info',
  en_taller: 'bg-light-primary text-primary',
  entregado: 'bg-light-success text-success',
  cancelado: 'bg-light-secondary text-secondary',
  no_procede: 'bg-light-danger text-danger'
};

/**
 * Solicitud de reparación de unidad motriz que hace cada área para los vehículos que tiene en resguardo.
 * El taller la recibe en Vehículos › Mantenimiento; aquí el área ve en qué va su expediente.
 */
@Component({
  selector: 'app-solicitudes-reparacion',
  imports: [FormsModule, RouterLink, DatePipe, KeyValuePipe, PaginacionComponent, AccionComponent, IconDirective],
  templateUrl: './solicitudes-reparacion.component.html',
  styles: `
    td,
    th {
      font-size: 13px;
    }
    .fila-menu {
      cursor: context-menu;
    }
    .menu-contextual {
      position: fixed;
      z-index: 1080;
      min-width: 240px;
      max-height: 80vh;
      overflow-y: auto;
      font-size: 13px;
    }
  `
})
export class SolicitudesReparacionComponent {
  private http = inject(HttpClient);
  private modal = inject(NgbModal);
  private dialogo = inject(DialogoService);
  private router = inject(Router);
  private api = `${environment.apiUrl}/vehiculos/solicitudes`;
  private tplCaptura = viewChild.required<TemplateRef<unknown>>('capturaTpl');
  private tplFotos = viewChild.required<TemplateRef<unknown>>('fotosTpl');

  readonly money = money;
  readonly clases = CLASES;
  readonly sinOrden = () => 0;
  readonly hoy = new Date().toLocaleDateString('en-CA', { timeZone: 'America/Mexico_City' });

  datos = signal<Respuesta | null>(null);
  buscar = '';
  estado = '';
  mensaje = signal<{ tipo: 'success' | 'danger'; texto: string } | null>(null);
  errores = signal<Record<string, string>>({});
  ocupado = signal(false);

  /** Solicitud que se corrige (null = nueva). */
  editando = signal<Solicitud | null>(null);
  captura: Captura = this.vacia();
  /** Fotos opcionales de la unidad al solicitar (placa visible y daño); el taller las pide al recibir si faltan. */
  fotosCaptura: Record<'placa' | 'dano' | 'otra', File[]> = { placa: [], dano: [], otra: [] };
  /** Agregar fotos a una solicitud que espera respuesta. */
  conFotos = signal<Solicitud | null>(null);
  nuevaFoto: { tipo: string; archivos: File[] } = { tipo: 'placa', archivos: [] };

  /** Menú contextual (clic derecho) de una fila. */
  menu = signal<{ s: Solicitud; x: number; y: number; opciones: Opcion[] } | null>(null);

  constructor() {
    inject(IconService).addIcon(...ICONOS_ACCION);
    this.cargar(1);
  }

  abrirMenu(evento: MouseEvent, s: Solicitud): void {
    evento.preventDefault();
    // Que no se salga de la pantalla.
    const x = Math.min(evento.clientX, window.innerWidth - 260);
    const opciones = this.opciones(s);
    const y = Math.max(8, Math.min(evento.clientY, window.innerHeight - 70 - 50 * opciones.length));
    this.menu.set({ s, x, y, opciones });
  }

  @HostListener('document:click')
  @HostListener('document:keydown.escape')
  @HostListener('window:scroll')
  @HostListener('window:resize')
  cerrarMenu(): void {
    this.menu.set(null);
  }

  elegir(o: Opcion): void {
    this.cerrarMenu();
    o.hacer();
  }

  /** Lo que el área puede hacer con la solicitud según su estado. */
  private opciones(s: Solicitud): Opcion[] {
    const expediente = ['/vehiculos/mantenimientos', s.id, 'expediente'];
    const vigente = s.estado !== 'cancelado' && s.estado !== 'no_procede';
    const porRecibir = s.estado === 'solicitado' || s.estado === 'aprobado';
    const recibida = s.estado === 'en_taller' || s.estado === 'entregado';
    const op: Opcion[] = [];
    const agregar = (cond: boolean, texto: string, icono: string, grupo: Opcion['grupo'], hacer: () => void, peligro = false) => {
      if (cond) op.push({ texto, icono, grupo, hacer, peligro });
    };

    agregar(vigente, 'Ver expediente', 'eye', 'ver', () => this.router.navigate(expediente));
    agregar(vigente, 'Abrir en otra pestaña', 'export', 'ver', () => window.open(expediente.join('/'), '_blank'));

    agregar(true, 'Imprimir solicitud', 'printer', 'documentos', () => this.imprimir(s));
    agregar(s.fotos > 0, 'Imprimir fotos de la unidad', 'file-pdf', 'documentos', () => this.imprimir(s, 'fotos'));
    agregar(s.diagnosticado, 'Imprimir hoja de diagnóstico', 'file-pdf', 'documentos', () => this.imprimir(s, 'diagnostico'));
    agregar(recibida, 'Imprimir bitácora del vehículo', 'file-pdf', 'documentos', () => this.imprimir(s, 'bitacora'));
    agregar(recibida, 'Imprimir expediente completo', 'file-done', 'documentos', () => this.imprimir(s, 'completo'));

    agregar(porRecibir, 'Agregar fotos (placa, daño)', 'upload', 'solicitud', () => this.abrirFotos(s));
    agregar(s.estado === 'solicitado', 'Corregir solicitud', 'edit', 'solicitud', () => this.corregir(s));
    agregar(s.estado === 'solicitado', 'Cancelar solicitud', 'stop', 'solicitud', () => this.cancelar(s), true);
    return op;
  }

  private vacia(): Captura {
    return {
      vehiculo_id: null, fecha_solicitud: this.hoy, kilometraje: null, tipo: 'correctivo', descripcion: '', subdireccion: '',
      resguardante: '', solicitante: this.datos()?.solicitante ?? '', autoriza: '', enlace_administrativo: ''
    };
  }

  cargar(page: number): void {
    let params = new HttpParams().set('page', page);
    if (this.buscar) {
      params = params.set('buscar', this.buscar);
    }
    if (this.estado) {
      params = params.set('estado', this.estado);
    }
    this.http.get<Respuesta>(this.api, { params }).subscribe((d) => this.datos.set(d));
  }

  nueva(): void {
    this.editando.set(null);
    this.captura = this.vacia();
    this.fotosCaptura = { placa: [], dano: [], otra: [] };
    this.errores.set({});
    this.modal.open(this.tplCaptura(), { size: 'lg' });
  }

  corregir(s: Solicitud): void {
    this.editando.set(s);
    this.captura = {
      vehiculo_id: s.vehiculo_id, fecha_solicitud: s.fecha_solicitud ?? this.hoy, kilometraje: s.kilometraje, tipo: s.tipo,
      descripcion: s.descripcion ?? '', subdireccion: s.subdireccion ?? '', resguardante: s.resguardante ?? '',
      solicitante: s.solicitante ?? '', autoriza: s.autoriza ?? '', enlace_administrativo: s.enlace_administrativo ?? ''
    };
    this.errores.set({});
    this.modal.open(this.tplCaptura(), { size: 'lg' });
  }

  /** Al elegir el vehículo se precargan su resguardante y el titular que autoriza. */
  elegirVehiculo(id: number | null): void {
    this.captura.vehiculo_id = id;
    const v = this.datos()?.vehiculos.find((x) => x.id === id);
    if (v) {
      this.captura.resguardante ||= v.resguardante ?? '';
      this.captura.autoriza ||= v.autoriza ?? '';
    }
  }

  elegirFotosCaptura(tipo: 'placa' | 'dano' | 'otra', evento: Event): void {
    this.fotosCaptura[tipo] = Array.from((evento.target as HTMLInputElement).files ?? []);
  }

  guardar(ventana: NgbModalRef): void {
    const s = this.editando();
    const peticion = s
      ? this.http.put<{ message: string; id?: number }>(`${this.api}/${s.id}`, this.captura)
      : this.http.post<{ message: string; id?: number }>(this.api, this.captura);
    this.ocupado.set(true);
    this.errores.set({});
    peticion.subscribe({
      next: (r) => {
        const terminar = (aviso = '') => {
          this.ocupado.set(false);
          ventana.close();
          this.mensaje.set({ tipo: aviso ? 'danger' : 'success', texto: r.message + aviso });
          this.cargar(1);
        };
        // Nueva con fotos: se suben una vez creada (una petición por tipo).
        const envios = s || !r.id ? [] : (Object.entries(this.fotosCaptura) as ['placa' | 'dano' | 'otra', File[]][])
          .filter(([, archivos]) => archivos.length)
          .map(([tipo, archivos]) => this.http.post(`${this.api}/${r.id}/fotos`, this.formularioFotos(tipo, archivos)));
        if (!envios.length) {
          terminar();
          return;
        }
        forkJoin(envios).subscribe({
          next: () => terminar(),
          error: (e: HttpErrorResponse) => terminar(` Pero las fotos no se subieron: ${erroresDe(e).mensaje || 'revisa que sean imágenes de hasta 15 MB'}. Agrégalas con clic derecho › Agregar fotos.`)
        });
      },
      error: (e: HttpErrorResponse) => {
        this.ocupado.set(false);
        const { campos, mensaje } = erroresDe(e);
        this.errores.set(mensaje ? { _general: mensaje, ...campos } : campos);
      }
    });
  }

  private formularioFotos(tipo: string, archivos: File[]): FormData {
    const f = new FormData();
    f.append('tipo', tipo);
    archivos.forEach((a) => f.append('fotos[]', a));
    return f;
  }

  abrirFotos(s: Solicitud): void {
    this.conFotos.set(s);
    this.nuevaFoto = { tipo: 'placa', archivos: [] };
    this.errores.set({});
    this.modal.open(this.tplFotos());
  }

  elegirFotos(evento: Event): void {
    this.nuevaFoto.archivos = Array.from((evento.target as HTMLInputElement).files ?? []);
  }

  subirFotos(ventana: NgbModalRef): void {
    this.ocupado.set(true);
    this.errores.set({});
    this.http.post<{ message: string }>(`${this.api}/${this.conFotos()!.id}/fotos`, this.formularioFotos(this.nuevaFoto.tipo, this.nuevaFoto.archivos)).subscribe({
      next: (r) => {
        this.ocupado.set(false);
        ventana.close();
        this.mensaje.set({ tipo: 'success', texto: r.message });
        this.cargar(1);
      },
      error: (e: HttpErrorResponse) => {
        this.ocupado.set(false);
        const { campos, mensaje } = erroresDe(e);
        this.errores.set(mensaje ? { _general: mensaje, ...campos } : campos);
      }
    });
  }

  async cancelar(s: Solicitud): Promise<void> {
    const ok = await this.dialogo.confirmar(`¿Cancelar la solicitud ${s.folio_ucymv} de ${s.vehiculo}? El taller ya no la verá.`, {
      titulo: 'Cancelar solicitud', aceptar: 'Cancelar solicitud', cancelar: 'No', peligro: true
    });
    if (!ok) {
      return;
    }
    this.http.post<{ message: string }>(`${this.api}/${s.id}/cancelar`, {}).subscribe({
      next: (r) => {
        this.mensaje.set({ tipo: 'success', texto: r.message });
        this.cargar(1);
      },
      error: (e: HttpErrorResponse) => this.mensaje.set({ tipo: 'danger', texto: erroresDe(e).mensaje })
    });
  }

  imprimir(s: Solicitud, formato: 'solicitud' | 'fotos' | 'diagnostico' | 'bitacora' | 'completo' = 'solicitud'): void {
    this.http
      .get(`${environment.apiUrl}/vehiculos/mantenimientos/${s.id}/expediente/pdf/${formato}`, { responseType: 'blob' })
      .subscribe({
        next: (b) => abrirBlob(b, `${formato}-${s.folio}.pdf`),
        error: () => this.mensaje.set({ tipo: 'danger', texto: `No se pudo obtener el PDF de ${s.folio}.` })
      });
  }
}
