import { Injectable, inject } from '@angular/core';
import { HttpClient, HttpParams } from '@angular/common/http';

import { environment } from 'src/environments/environment';
import { Paginado } from 'src/app/core/api';
import type { ResumenCombustible } from '../combustible/combustible.service';

/**
 * servicio (/servicios, TS-…), fondo revolvente (/fondos, FR-…), viáticos (/viaticos, VI-…: como el fondo, sin límite
 * por factura) o bitácora de combustible (/combustible, BC-…).
 */
export type TipoTramite = 'servicio' | 'fondo' | 'viatico' | 'combustible';
export const RUTA_TIPO: Record<TipoTramite, string> = { servicio: 'servicios', fondo: 'fondos', viatico: 'viaticos', combustible: 'combustible' };
/** Nombres para títulos y enlaces. */
export const NOMBRE_TIPO: Record<TipoTramite, { lista: string; uno: string; nuevo: string }> = {
  servicio: { lista: 'Trámites de servicios', uno: 'Trámite', nuevo: 'Nuevo trámite' },
  fondo: { lista: 'Fondos revolventes', uno: 'Fondo revolvente', nuevo: 'Nuevo fondo revolvente' },
  viatico: { lista: 'Viáticos', uno: 'Viáticos', nuevo: 'Nuevos viáticos' },
  combustible: { lista: 'Bitácoras de combustible', uno: 'Bitácora de combustible', nuevo: 'Nueva bitácora' }
};

export type EstadoTramite = 'captura' | 'por_validar' | 'rechazado' | 'validado' | 'cancelado';
/** Para mostrar y filtrar: facturas_validadas = por validar, con todas sus facturas ya validadas; falta_generar = por validar, ya con suficiencia (falta generar requisición, OC y CLC). */
export type EstadoClaveTramite = EstadoTramite | 'facturas_validadas' | 'falta_generar';

export interface FilaTramite {
  id: number;
  folio: string;
  fecha: string | null;
  unidad: string | null;
  concepto: string;
  proveedor: string | null;
  rfc: string | null;
  facturas: number;
  importe: number;
  estado: EstadoTramite;
  estado_clave: EstadoClaveTramite;
  estado_texto: string;
  requisicion_id: number | null;
  requisicion: string | null;
  /** CLC generada y por dónde va (Seguimiento CLC). */
  clc: { folio: string; estado: string | null; estado_texto: string } | null;
  /** Combustible: vales con datos faltantes (alerta). */
  vales_incompletos?: number | null;
}

export interface ListaTramites extends Paginado<FilaTramite> {
  estados: Partial<Record<EstadoClaveTramite | 'clc_en_tramite' | 'clc_pagada', string>>;
}

export interface ConceptoFactura {
  /** Fondo revolvente: cada artículo con su partida / proyecto / fuente. */
  partida?: string | null;
  proyecto?: string | null;
  fuente?: string | null;
  nombre_partida?: string | null;
  iva?: number;
  isr?: number;
  cantidad: number | null;
  unidad: string | null;
  clave: string | null;
  descripcion: string | null;
  valor_unitario: number;
  descuento: number;
  importe: number;
}

export interface FacturaTramite {
  id: number;
  uuid: string;
  serie_folio: string | null;
  fecha: string | null;
  emisor: string | null;
  rfc_emisor: string;
  subtotal: number;
  descuento: number;
  iva: number;
  isr: number;
  total: number;
  importe: number;
  conceptos: ConceptoFactura[];
  /** Fondo: montos de la factura por partida (lo de sus artículos). */
  por_partida: { fuente: string; proyecto: string; partida: string; nombre_partida: string | null; base: number; iva: number; isr: number; importe: number }[];
  sat_estado: string | null;
  fuente: string | null;
  proyecto: string | null;
  partida: string | null;
  nombre_partida: string | null;
  concepto: string | null;
  /** Fondo: tipo de gasto (viáticos llevan la comisión). */
  tipo_gasto: string | null;
  comision: string | null;
  /** Ya tiene su PDF (representación impresa). */
  pdf: boolean;
  clasificada: boolean;
  /** El área puede editarla o cancelarla (en captura, o en un fondo en revisión si no se validó). */
  editable: boolean;
  /** Fondo en revisión: no validada; el área la corrige y vuelve a solicitar su revisión. */
  solicitar_revision: boolean;
  /** Fondo: revisión de Control Presupuestal (null: por revisar). */
  revision: RevisionFactura | null;
  revision_texto: string | null;
  revision_observaciones: string | null;
  revisada_por: string | null;
  revisada_at: string | null;
}

export type RevisionFactura = 'validada' | 'rechazada';

/** suficiencia: primer paso de la validación (servicios y combustible); validar genera los documentos. */
export type AccionTramite = 'enviar' | 'suficiencia' | 'validar' | 'rechazar' | 'cancelar';

export interface SuficienciaTramite {
  suficiente: boolean;
  revisada_at: string;
  revisada_por: string | null;
  total: number | null;
  partidas: {
    clave: string;
    fuente: string;
    proyecto: string;
    partida: string;
    nombre_partida: string | null;
    existe: boolean;
    requerido: number;
    disponible: number;
    faltante: number;
    suficiente: boolean;
  }[];
}

export interface LineaTramite {
  fuente: string;
  nombre_fuente: string | null;
  proyecto: string;
  nombre_proyecto: string | null;
  partida: string;
  nombre_partida: string | null;
  disponible: number;
}

export interface DetalleTramite {
  tramite: {
    id: number;
    tipo: TipoTramite;
    folio: string;
    fecha: string | null;
    id_unidad: number;
    unidad: string | null;
    unidad_clave: string;
    concepto: string;
    estado: EstadoTramite;
    estado_clave: EstadoClaveTramite;
    estado_texto: string;
    observaciones: string | null;
    capturo: string | null;
    enviado_at: string | null;
    validado_at: string | null;
    validado_por: string | null;
    proveedor_rfc: string | null;
    proveedor_nombre: string | null;
    proveedor: { id: number; nombre: string; activo: boolean } | null;
    impedimento_proveedor: string | null;
    trabajador_nombre: string | null;
    trabajador_numero: string | null;
    trabajador_puesto: string | null;
    /** Fondo: máximo por factura; null mientras está sin límite. */
    limite_factura: number | null;
    /** Límite quitado a todos los fondos (menú "Quitar límite"): hasta cuándo (null si no) y quién lo quitó. */
    sin_limite_hasta: string | null;
    sin_limite_por: string | null;
    importe: number;
    neto: number;
    isr: number;
    requisicion_id: number | null;
    requisicion: string | null;
    /** Servicios y combustible: revisión de suficiencia presupuestal (primer paso de la validación); null sin revisar. */
    suficiencia: SuficienciaTramite | null;
    orden: { id: number; folio: string; clc: string | null; clc_estado: string | null } | null;
  };
  facturas: FacturaTramite[];
  /** Fondo: catálogo de tipos de gasto y cuánto va de cada uno. */
  tipos_gasto: Record<string, string> | null;
  por_tipo_gasto: { tipo: string | null; nombre: string; facturas: number; importe: number }[];
  lineas: LineaTramite[];
  /** revisar: fondo enviado a validar; Control Presupuestal valida o no cada factura. */
  /** cancelar_todo: fondo validado; al cancelarlo se cancelan también su CLC y su requisición. */
  /** suficiencia: revisar la suficiencia (servicios y combustible); validar: generar requisición, OC y CLC (ya con suficiencia). */
  puede: { editar: boolean; enviar: boolean; suficiencia: boolean; validar: boolean; revisar: boolean; rechazar: boolean; cancelar: boolean; cancelar_todo: boolean; documentos: boolean };
  /** Solo en una bitácora de combustible: sus facturas del Excel del proveedor y sus tickets. */
  combustible: ResumenCombustible | null;
}

interface Mensaje {
  message: string;
  aviso?: string | null;
  id?: number;
}

/** Llamadas a /api/servicios (TramiteServicioController). */
@Injectable({ providedIn: 'root' })
export class ServiciosService {
  private http = inject(HttpClient);
  private api = (tipo: TipoTramite) => `${environment.apiUrl}/${RUTA_TIPO[tipo]}`;

  lista(tipo: TipoTramite, filtros: Record<string, string | number>) {
    let params = new HttpParams();
    for (const [k, v] of Object.entries(filtros)) {
      if (v !== '' && v !== null && v !== undefined) params = params.set(k, v);
    }
    return this.http.get<ListaTramites>(this.api(tipo), { params });
  }

  crear(tipo: TipoTramite, datos: { id_cat_egreso_unidad_administrativa: number | null; concepto: string; trabajador_nombre?: string; trabajador_numero?: string; trabajador_puesto?: string }) {
    return this.http.post<Mensaje>(this.api(tipo), datos);
  }

  detalle(tipo: TipoTramite, id: number) {
    return this.http.get<DetalleTramite>(`${this.api(tipo)}/${id}`);
  }

  actualizar(tipo: TipoTramite, id: number, datos: { concepto: string; trabajador_nombre?: string | null; trabajador_numero?: string | null; trabajador_puesto?: string | null }) {
    return this.http.put<Mensaje>(`${this.api(tipo)}/${id}`, datos);
  }

  subirFactura(tipo: TipoTramite, id: number, archivo: File) {
    const datos = new FormData();
    datos.append('xml', archivo);
    return this.http.post<Mensaje>(`${this.api(tipo)}/${id}/facturas`, datos);
  }

  /** Servicio: partida de la factura. Fondo: articulos[i] con la partida de cada artículo. */
  clasificar(tipo: TipoTramite, id: number, factura: number, datos: object) {
    return this.http.put<Mensaje>(`${this.api(tipo)}/${id}/facturas/${factura}`, datos);
  }

  quitarFactura(tipo: TipoTramite, id: number, factura: number) {
    return this.http.delete<Mensaje>(`${this.api(tipo)}/${id}/facturas/${factura}`);
  }

  /** Sustituye el XML de una factura (la anterior se quita si la nueva pasa). */
  sustituirXml(tipo: TipoTramite, id: number, factura: number, archivo: File) {
    const datos = new FormData();
    datos.append('xml', archivo);
    return this.http.post<Mensaje>(`${this.api(tipo)}/${id}/facturas/${factura}/xml`, datos);
  }

  /** Fondo en revisión: el área ya corrigió una factura no validada y vuelve a solicitar su revisión. */
  solicitarRevision(tipo: TipoTramite, id: number, factura: number) {
    return this.http.post<Mensaje>(`${this.api(tipo)}/${id}/facturas/${factura}/solicitar-revision`, {});
  }

  /** Fondo: Control Presupuestal valida o no una factura (pendiente la regresa a por revisar). */
  revisar(tipo: TipoTramite, id: number, factura: number, revision: RevisionFactura | 'pendiente', observaciones: string | null = null) {
    return this.http.post<Mensaje>(`${this.api(tipo)}/${id}/facturas/${factura}/revisar`, { revision, observaciones });
  }

  descargarXml(tipo: TipoTramite, id: number, factura: number) {
    return this.http.get(`${this.api(tipo)}/${id}/facturas/${factura}/xml`, { responseType: 'blob' });
  }

  subirPdf(tipo: TipoTramite, id: number, factura: number, archivo: File) {
    const datos = new FormData();
    datos.append('pdf', archivo);
    return this.http.post<Mensaje>(`${this.api(tipo)}/${id}/facturas/${factura}/pdf`, datos);
  }

  descargarPdf(tipo: TipoTramite, id: number, factura: number) {
    return this.http.get(`${this.api(tipo)}/${id}/facturas/${factura}/pdf`, { responseType: 'blob' });
  }

  accion(tipo: TipoTramite, id: number, accion: AccionTramite, datos: object = {}) {
    return this.http.post<Mensaje>(`${this.api(tipo)}/${id}/${accion}`, datos);
  }
}

/** Color de la revisión de una factura del fondo. */
export function claseRevision(revision: RevisionFactura | null): string {
  return revision === 'validada' ? 'bg-light-success text-success' : revision === 'rechazada' ? 'bg-light-danger text-danger' : 'bg-light-warning text-warning';
}

/** Color del estado del trámite. */
export function claseEstadoTramite(estado: EstadoClaveTramite): string {
  return (
    {
      captura: 'bg-light-secondary text-secondary',
      por_validar: 'bg-light-warning text-warning',
      facturas_validadas: 'bg-light-primary text-primary',
      falta_generar: 'bg-light-info text-info',
      rechazado: 'bg-light-danger text-danger',
      validado: 'bg-light-success text-success',
      cancelado: 'bg-light-dark text-dark'
    } as const
  )[estado];
}
