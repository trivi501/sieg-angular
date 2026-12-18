export interface NavigationItem {
  id: string;
  title: string;
  type: 'item' | 'collapse' | 'group';
  translate?: string;
  icon?: string;
  hidden?: boolean;
  url?: string;
  classes?: string;
  groupClasses?: string;
  exactMatch?: boolean;
  external?: boolean;
  target?: boolean;
  breadcrumbs?: boolean;
  children?: NavigationItem[];
  link?: string;
  description?: string;
  path?: string;
  /** Permiso (o lista; basta uno) para mostrar la entrada. Un grupo sin entradas visibles se oculta. */
  permission?: string | string[];
}

// Menú de SIEG por flujo de trabajo: cuatro secciones y, dentro, un desplegable por área. Cada opción conserva el
// permiso de su ruta (app-routing.module.ts); un desplegable o una sección sin opciones visibles se ocultan.
const item = (id: string, title: string, url: string, permission?: string | string[], extra: Partial<NavigationItem> = {}): NavigationItem => ({
  id,
  title,
  type: 'item',
  url,
  ...(permission ? { permission } : {}),
  ...extra
});

const area = (id: string, title: string, icon: string, children: NavigationItem[]): NavigationItem => ({
  id,
  title,
  type: 'collapse',
  icon,
  children
});

const group = (id: string, title: string, children: NavigationItem[]): NavigationItem => ({
  id,
  title,
  type: 'group',
  icon: 'icon-navigation',
  children
});

// El taller (vehiculos-mantenimiento) ve las órdenes de compra y CLC de sus mantenimientos, y solo esas.
const PERMISOS_ORDENES_COMPRA = ['recursos-materiales-index', 'ordenes-compra-create', 'ordenes-compra-cancelar', 'ordenes-compra-pagar', 'ordenes-compra-verificar-sat', 'vehiculos-mantenimiento'];

export const NavigationItems: NavigationItem[] = [
  group('operacion', 'Operación', [
    item('inicio', 'Inicio', '/inicio', undefined, { classes: 'nav-item', icon: 'dashboard', breadcrumbs: false }),
    area('tramite', 'Trámite', 'file-text', [
      // /requisiciones/gasto tiene su propia entrada.
      item('requisiciones', 'Requisiciones', '/requisiciones', 'requisiciones-index', { exactMatch: true }),
      item('recursos-materiales', 'Recursos Materiales', '/recursos-materiales', 'recursos-materiales-index'),
      item('ordenes-compra', 'Órdenes de compra', '/ordenes-compra', PERMISOS_ORDENES_COMPRA),
      item('facturas', 'Facturas', '/facturas', 'facturas-index'),
      item('contratos', 'Arrendamientos y contratos', '/contratos', 'contratos-index'),
      item('nomina', 'Nómina', '/nomina', 'nomina-index'),
      item('nomina-secretarias', 'CLC de nómina por secretaría', '/nomina-secretarias', 'nomina-clc-secretaria')
    ]),
    area('fondos-servicios', 'Fondos y servicios', 'wallet', [
      item('servicios', 'Servicios', '/servicios', 'servicios-index'),
      item('fondos', 'Fondos revolventes', '/fondos', 'fondos-index'),
      item('viaticos', 'Viáticos', '/viaticos', 'viaticos-index'),
      item('combustible-bitacoras', 'Bitácoras de combustible', '/combustible/bitacoras', 'combustible-index'),
      // Carga de XML y validación de lotes de la unidad de combustibles (antes sin entrada en el menú).
      item('combustible-carga', 'Carga de combustible', '/combustible', ['combustible-cargar', 'combustible-validar'], { exactMatch: true }),
      item('fondos-limite', 'Quitar límite', '/fondos-limite', 'fondos-sin-limite')
    ]),
    area('seguimiento', 'Seguimiento CLC', 'file-search', [
      item('clc', 'Seguimiento CLC', '/clc', ['clc-index', 'vehiculos-mantenimiento'])
    ])
  ]),
  group('finanzas', 'Finanzas', [
    area('presupuesto-menu', 'Presupuesto', 'calculator', [
      item('presupuesto', 'Presupuesto', '/presupuesto', 'presupuesto-index'),
      item('gasto', 'Ejercicio y control del gasto', '/requisiciones/gasto', 'gasto-index'),
      item('modificaciones', 'Modificaciones presupuestales', '/modificaciones', 'modificaciones-index'),
      item('calendario-captura', 'Calendario de captura', '/catalogos/calendario-captura', 'catalogos-calendario-captura-index'),
      item('calendario-modificaciones', 'Calendario de modificaciones', '/catalogos/calendario-modificaciones', 'catalogos-calendario-modificaciones-index')
    ]),
    area('tesoreria-menu', 'Tesorería', 'bank', [
      item('tesoreria-mesa', 'Mesa de control de pagos', '/tesoreria', 'tesoreria-index', { exactMatch: true }),
      item('tesoreria-pagos', 'Pagos', '/tesoreria/pagos', 'tesoreria-index'),
      item('tesoreria-movimientos', 'Movimientos y conciliación', '/tesoreria/movimientos', 'tesoreria-index'),
      item('tesoreria-reportes', 'Reportes', '/tesoreria/reportes', 'tesoreria-index'),
      item('tesoreria-cuentas', 'Cuentas bancarias', '/catalogos/tesoreria-cuentas', 'catalogos-tesoreria-cuentas-index'),
      item('contabilidad-isr', 'ISR retenido (Contabilidad)', '/contabilidad/isr', 'contabilidad-isr')
    ])
  ]),
  group('recursos', 'Recursos', [
    area('almacen-menu', 'Almacén', 'shop', [
      // El inventario tiene su propia entrada.
      item('almacen', 'Almacén', '/almacen', 'almacen-index', { exactMatch: true }),
      item('inventario', 'Inventario', '/almacen/inventario', 'almacen-index')
    ]),
    area('vehiculos-menu', 'Vehículos', 'car', [
      item('padron-vehicular', 'Padrón vehicular', '/catalogos/vehiculos', 'catalogos-vehiculos-index'),
      // Cada área solicita la reparación de los vehículos que tiene en resguardo; el taller la recibe en Mantenimiento.
      item('solicitudes-reparacion', 'Solicitar reparación', '/vehiculos/solicitudes', 'vehiculos-solicitar'),
      item('mantenimientos', 'Mantenimiento', '/vehiculos/mantenimientos', 'vehiculos-mantenimiento', { exactMatch: true }),
      item('mantenimiento-reporte', 'Costo de mantenimiento', '/vehiculos/mantenimientos/reporte', ['vehiculos-mantenimiento', 'catalogos-vehiculos-index']),
      // Ya no se sube el Excel del proveedor: los datos de los vales se capturan a mano en cada bitácora.
      item('combustible-reporte', 'Consumo de combustible', '/combustible/reporte', 'combustible-index')
    ]),
    area('padron-menu', 'Padrón', 'safety-certificate', [
      item('padron', 'Padrón de proveedores (OIC)', '/padron', 'padron-index'),
      item('proveedores', 'Proveedores', '/catalogos/proveedores', 'proveedores-index')
    ])
  ]),
  group('configuracion', 'Configuración', [
    area('catalogos-menu', 'Catálogos', 'database', [
      // Proveedores usa el prefijo "proveedores" en lugar de "catalogos-proveedores".
      item('catalogos-generales', 'Catálogos generales', '/catalogos', ['catalogos-*-index', 'proveedores-index'], { exactMatch: true })
    ]),
    area('administracion-menu', 'Administración', 'setting', [
      item('usuarios', 'Usuarios', '/usuarios', 'users-index'),
      item('roles', 'Roles', '/roles', 'roles-index'),
      item('permisos', 'Permisos', '/permisos', 'permisos-index'),
      item('tickets', 'Tickets de soporte', '/tickets', 'tickets-index'),
      item('auditoria', 'Bitácora de auditoría', '/auditoria', 'auditoria-index')
    ])
  ])
];

/** Copia del menú solo con lo que el usuario puede ver. */
export function filtrarNavegacion(items: NavigationItem[], can: (permiso: string | string[]) => boolean): NavigationItem[] {
  return items
    .filter((item) => !item.permission || can(item.permission))
    .map((item) => (item.children ? { ...item, children: filtrarNavegacion(item.children, can) } : item))
    .filter((item) => item.type === 'item' || (item.children?.length ?? 0) > 0);
}

/**
 * Ruta del menú (sección › área › opción) de la opción que corresponde a la URL: la exacta o, si no hay, la de URL más
 * larga que la contenga como prefijo (p. ej. /requisiciones/15 → Trámite › Requisiciones).
 */
export function rutaMenu(url: string, items: NavigationItem[] = NavigationItems): NavigationItem[] {
  const limpia = url.split(/[?#]/)[0];
  let mejor: NavigationItem[] = [];
  let largo = -1;
  const recorrer = (lista: NavigationItem[], padres: NavigationItem[]) => {
    for (const it of lista) {
      if (it.type === 'item' && it.url) {
        const coincide = limpia === it.url ? 10000 : limpia.startsWith(it.url + '/') ? it.url.length : -1;
        if (coincide > largo) {
          largo = coincide;
          mejor = [...padres, it];
        }
      }
      if (it.children) recorrer(it.children, [...padres, it]);
    }
  };
  recorrer(items, []);
  return mejor;
}
