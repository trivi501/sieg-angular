import { Injectable, inject } from '@angular/core';
import { HttpClient, HttpParams } from '@angular/common/http';

import { environment } from 'src/environments/environment';

export interface Clc {
  id: number;
  clc: string;
  clc_fecha: string | null;
  estado: string;
  estado_texto: string;
  orden: string;
  importe: number;
  isr: number;
  neto: number;
  proveedor: string | null;
  requisicion_id: number;
  requisicion: string | null;
  concepto: string | null;
  unidad: string | null;
  /** Fondo revolvente, viáticos o combustible: el área la envía directo a Control Presupuestal (sin Recursos Materiales). */
  directo: boolean;
  /** Nómina: entra directo a Egresos, que la sube a Sindicatura; Sindicatura la regresa a Egresos. */
  nomina: boolean;
  /** La subió un regidor o su asistente: cargo y nombre del regidor. */
  regidor: string | null;
  relacion: string | null;
  relacion_id: number | null;
  pago_fecha: string | null;
  pago_forma: string | null;
  transferencia: string | null;
  cancelacion: string | null;
  sat_estado: string | null;
  sat_estatus_cancelacion: string | null;
  sat_efos: boolean;
  sat_verificado_at: string | null;
  devolucion: string | null;
  seguimiento: boolean;
}

export interface AccionClc {
  etiqueta: string;
  permiso: string;
  envio: string | null;
  relacion: boolean;
  recibe: boolean;
  observaciones: boolean;
  pago: boolean;
  a: string;
}

export interface Relacion {
  id: number;
  folio: string;
  origen: string;
  destino: string;
  clcs: number;
  usuario: string | null;
  fecha: string | null;
}

export interface TramiteClc {
  clcs: Clc[];
  veTodo: boolean;
  seguimientoTodas: boolean;
  verRelaciones: boolean;
  relaciones: Relacion[];
  estados: Record<string, string>;
  acciones: Record<string, AccionClc>;
  formasPago: Record<string, string>;
}

/** Llamadas a /api/clc (SIEG: ClcController y TramiteClc). */
@Injectable({ providedIn: 'root' })
export class ClcService {
  private http = inject(HttpClient);
  private api = environment.apiUrl;

  tramite() {
    return this.http.get<TramiteClc>(`${this.api}/clc`);
  }

  /** Reporte de CLC en Excel con filtros (estado, búsqueda, periodo de la CLC, con o sin canceladas). */
  excel(filtros: Record<string, string | number>) {
    let params = new HttpParams();
    for (const [k, v] of Object.entries(filtros)) {
      if (v !== '' && v !== null && v !== undefined) params = params.set(k, v);
    }
    return this.http.get(`${this.api}/clc/excel`, { params, responseType: 'blob' });
  }

  accion(datos: { accion: string; ordenes: number[]; observaciones?: string; pago_fecha?: string; pago_forma?: string; pago_referencia?: string; cuenta_id?: number | null }) {
    return this.http.post<{ message: string; relacion: { id: number; folio: string } | null }>(`${this.api}/clc/accion`, datos);
  }

  relacionPdf(id: number) {
    return this.http.get(`${this.api}/clc/relaciones/${id}/pdf`, { responseType: 'blob' });
  }

  clcPdf(orden: number) {
    return this.http.get(`${this.api}/ordenes-compra/${orden}/clc`, { responseType: 'blob' });
  }
}

/** Grupo de una bandeja: las CLC en ciertos estados y las acciones que se aplican a las seleccionadas. */
export interface Grupo {
  titulo: string;
  estados: string[];
  acciones: string[];
  /** Solo las CLC que van (true) o no van (false) directo a Control Presupuestal; sin indicar, todas. */
  directo?: boolean;
  /** Solo las CLC que son (true) o no son (false) de nómina; sin indicar, todas. */
  nomina?: boolean;
}

export interface Bandeja {
  clave: string;
  titulo: string;
  permisos: string[];
  grupos: Grupo[];
}

/** Bandejas por área, en el orden del trámite (SIEG: pages/clc/Index.tsx). */
export const BANDEJAS: Bandeja[] = [
  {
    clave: 'area',
    titulo: 'Mi área',
    permisos: ['requisiciones-clc'],
    grupos: [
      { titulo: 'CLC generadas — por enviar a Recursos Materiales', estados: ['generada'], acciones: ['enviar_rm'], directo: false },
      {
        titulo: 'Fondos revolventes, viáticos y combustible — por enviar a Control Presupuestal',
        estados: ['generada'],
        acciones: ['enviar_cp_area'],
        directo: true
      }
    ]
  },
  {
    clave: 'rm',
    titulo: 'Recursos Materiales',
    permisos: ['clc-recursos-materiales'],
    grupos: [
      { titulo: 'Por recibir', estados: ['enviada_rm'], acciones: ['recibir_rm'] },
      { titulo: 'En Recursos Materiales — por enviar a Control Presupuestal', estados: ['recibida_rm', 'devuelta'], acciones: ['enviar_cp'] }
    ]
  },
  {
    clave: 'cp',
    titulo: 'Control Presupuestal',
    permisos: ['clc-control-presupuestal'],
    grupos: [
      { titulo: 'Por recibir (de Recursos Materiales; fondos, viáticos y combustible, del área)', estados: ['enviada_cp'], acciones: ['recibir_cp'] },
      { titulo: 'En revisión — enviar a Sindicatura o devolver', estados: ['recibida_cp'], acciones: ['enviar_sindicatura', 'devolver'] },
      { titulo: 'Por recibir de Sindicatura (firmadas)', estados: ['enviada_cp_firmada'], acciones: ['recibir_cp_firmada'] },
      { titulo: 'Firmadas — por enviar a Egresos', estados: ['recibida_cp_firmada'], acciones: ['enviar_egresos'] }
    ]
  },
  {
    clave: 'sindicatura',
    titulo: 'Sindicatura',
    permisos: ['clc-sindicatura'],
    grupos: [
      { titulo: 'Por recibir (de Control Presupuestal; las de nómina, de Egresos)', estados: ['enviada_sindicatura'], acciones: ['recibir_sindicatura'] },
      { titulo: 'En Sindicatura — por enviar a Control Presupuestal', estados: ['recibida_sindicatura'], acciones: ['enviar_cp_firmada'], nomina: false },
      { titulo: 'Nómina en Sindicatura — por regresar a Egresos', estados: ['recibida_sindicatura'], acciones: ['enviar_egresos_firmada'], nomina: true }
    ]
  },
  {
    clave: 'egresos',
    titulo: 'Egresos',
    permisos: ['clc-egresos', 'ordenes-compra-pagar'],
    grupos: [
      { titulo: 'Nómina — por enviar a Sindicatura', estados: ['nomina_egresos'], acciones: ['enviar_sindicatura_egresos'] },
      { titulo: 'Por recibir (de Control Presupuestal; las de nómina, de Sindicatura)', estados: ['enviada_egresos'], acciones: ['recibir_egresos'] },
      { titulo: 'Por pagar', estados: ['recibida_egresos'], acciones: ['pagar'] }
    ]
  }
];

/** Camino de la CLC según su tipo y en qué paso va. */
export function avanceClc(c: Clc): { pasos: string[]; paso: number } {
  const pasos = c.nomina
    ? ['Egresos', 'Sindicatura', 'Egresos (firmada)', 'Pagada']
    : ['Área', ...(c.directo ? [] : ['Recursos Materiales']), 'Control Presupuestal', 'Sindicatura', 'Control Presupuestal (firmada)', 'Egresos', 'Pagada'];
  const actual: Record<string, string> = {
    generada: 'Área',
    enviada_rm: 'Recursos Materiales',
    recibida_rm: 'Recursos Materiales',
    devuelta: 'Recursos Materiales',
    enviada_cp: 'Control Presupuestal',
    recibida_cp: 'Control Presupuestal',
    nomina_egresos: 'Egresos',
    enviada_sindicatura: 'Sindicatura',
    recibida_sindicatura: 'Sindicatura',
    enviada_cp_firmada: 'Control Presupuestal (firmada)',
    recibida_cp_firmada: 'Control Presupuestal (firmada)',
    enviada_egresos: c.nomina ? 'Egresos (firmada)' : 'Egresos',
    recibida_egresos: c.nomina ? 'Egresos (firmada)' : 'Egresos',
    pagada: 'Pagada'
  };
  return { pasos, paso: pasos.indexOf(actual[c.estado] ?? '') + 1 };
}

/** Color del estado de la CLC. */
export function claseEstadoClc(estado: string): string {
  if (estado === 'pagada') {
    return 'bg-light-success text-success';
  }
  if (estado === 'devuelta' || estado === 'cancelada') {
    return 'bg-light-danger text-danger';
  }
  return estado.startsWith('enviada') ? 'bg-light-warning text-warning' : 'bg-light-primary text-primary';
}
