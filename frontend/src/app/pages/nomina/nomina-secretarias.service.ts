import { Injectable, inject } from '@angular/core';
import { HttpClient } from '@angular/common/http';

import { environment } from 'src/environments/environment';

export interface ConceptoPartida {
  id: number;
  concepto_id: string | null;
  concepto: string;
  partida: string;
  partida_nombre: string;
  fuente: string;
  fondo_iv: boolean;
}

export interface DepartamentoNomina {
  id: number;
  clave: string;
  nombre: string;
  id_cat_egreso_unidad_administrativa: number | null;
  confirmado: boolean;
}

export interface UnidadOpcion {
  id: number;
  clave: string;
  nombre: string;
}

export interface CatalogoNominaSecretarias {
  carga: { archivo: string | null; fecha: string | null; usuario: string | null } | null;
  conceptos: ConceptoPartida[];
  departamentos: DepartamentoNomina[];
  unidades: UnidadOpcion[];
  fuentes: Record<string, string>;
}

export interface RenglonClc {
  id_cat_egreso_unidad_administrativa: number;
  unidad_clave: string;
  unidad: string;
  fuente: string;
  proyecto: string;
  partida: string;
  partida_nombre: string;
  concepto: string;
  importe: number;
  en_presupuesto: boolean;
  disponible: number | null;
}

export interface VistaPreviaNomina {
  renglones: RenglonClc[];
  secretarias: { unidad_clave: string; unidad: string; renglones: number; total: number; por_fuente: Record<string, number> }[];
  hojas: { hoja: string; periodo: string | null; empleados: number; departamentos: number; total_percepciones: number; en_clc: number }[];
  sin_partida: { hoja: string; concepto: string; importe: number }[];
  sin_unidad: { clave: string; nombre: string; importe: number }[];
  sin_presupuesto: { unidad_clave: string; unidad: string; fuente: string; proyecto: string; partida: string; partida_nombre: string; importe: number }[];
  /** Conceptos cuya partida no existe con su fuente en la secretaría y se cargaron a la línea que sí existe. */
  cambios_fuente: {
    unidad_clave: string;
    unidad: string;
    partida: string;
    conceptos: string;
    fuente_concepto: string;
    fuente: string;
    proyecto: string;
    importe: number;
  }[];
  periodo: string | null;
  errores: string[];
  fuentes: Record<string, string>;
  total: number;
}

export interface DatosGenerar {
  periodo: string;
  fecha_pago: string;
  concepto: string;
}

/** Llamadas a /api/nominas/secretarias (NominaSecretariaController). */
@Injectable({ providedIn: 'root' })
export class NominaSecretariasService {
  private http = inject(HttpClient);
  private api = `${environment.apiUrl}/nominas/secretarias`;

  catalogo() {
    return this.http.get<CatalogoNominaSecretarias>(`${this.api}/catalogo`);
  }

  subirPartidas(archivo: File) {
    return this.http.post<{ message: string; avisos: string[] }>(`${this.api}/partidas`, this.formulario(archivo));
  }

  guardarDepartamento(id: number, unidad: number) {
    return this.http.put<{ message: string }>(`${this.api}/departamentos/${id}`, { id_cat_egreso_unidad_administrativa: unidad });
  }

  previsualizar(archivo: File) {
    return this.http.post<VistaPreviaNomina>(`${this.api}/previsualizar`, this.formulario(archivo));
  }

  deducciones(archivo: File) {
    return this.http.post(`${this.api}/deducciones`, this.formulario(archivo), { responseType: 'blob' });
  }

  generar(archivo: File, datos: DatosGenerar) {
    return this.http.post<{ id: number; message: string }>(`${this.api}/generar`, this.formulario(archivo, { ...datos }));
  }

  private formulario(archivo: File, extra: Record<string, string> = {}): FormData {
    const datos = new FormData();
    datos.append('archivo', archivo);
    for (const [k, v] of Object.entries(extra)) if (v) datos.append(k, v);
    return datos;
  }
}
