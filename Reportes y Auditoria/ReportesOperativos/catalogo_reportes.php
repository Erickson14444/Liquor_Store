<?php
/**
 * ============================================================================
 * Catálogo Maestro de Reportes Operativos Dinámicos (Configuración + RBAC)
 * House & Ice • Sistema Administrativo (ERP Licorero)
 * Ubicación: Reportes y Auditoria/ReportesOperativos/catalogo_reportes.php
 * ============================================================================
 * NOTA: Excluye intencionalmente Fiscal DGII (606/607/608), Kardex Valorado
 * FEFO y Auditoría Forense, que ya existen como pantallas independientes.
 */

$CATALOGO_REPORTES = [
    // ========================================================================
    // MÓDULO: VENTAS Y CAJA
    // ========================================================================
    'ventas_periodo' => [
        'codigo'          => 'ventas_periodo',
        'modulo'          => 'Ventas y Caja',
        'modulo_icono'    => '🛒',
        'icono'           => '🧾',
        'titulo'          => 'Ventas por Período y Cajero',
        'titulo_propio'   => 'Mis Ventas del Turno',
        'descripcion'     => 'Facturas emitidas, canales de venta, descuentos aplicados, ticket promedio y desglose por cajero.',
        'keywords'        => 'ventas facturas pos mostrador caja cajero ingresos ticket descuentos ventas del dia turno facturacion',
        'permiso'         => 'REPORTES_VENTAS_VER',
        'permiso_propio'  => 'REPORTES_VENTAS_PROPIAS_VER',
        'roles_globales'  => ['ADMINISTRADOR', 'SUPERVISOR'],
        'roles_propios'   => ['CAJERO'],
        'columna_usuario' => 'f.vendedor_id',
        'tipo_id_usuario' => 'usuario_id',
        'filtro_usuario'  => 'cajero_id',
        'filtros'         => ['fecha_inicio', 'fecha_fin', 'cajero_id', 'estado'],
        'estados'         => ['EMITIDA', 'ANULADA', 'EN_TRANSITO', 'ENTREGADA', 'PAGADA'],
    ],
    'arqueos_caja' => [
        'codigo'          => 'arqueos_caja',
        'modulo'          => 'Ventas y Caja',
        'modulo_icono'    => '🛒',
        'icono'           => '🔒',
        'titulo'          => 'Arqueos de Caja y Diferencias',
        'descripcion'     => 'Auditoría de turnos abiertos y cerrados: efectivo esperado vs. declarado, sobrantes y faltantes.',
        'keywords'        => 'arqueo caja cierre turno cuadre efectivo sobrante faltante descuadre gaveta cajero sesiones',
        'permiso'         => 'REPORTES_VENTAS_VER',
        'permiso_propio'  => null,
        'roles_globales'  => ['ADMINISTRADOR', 'SUPERVISOR'],
        'roles_propios'   => [],
        'columna_usuario' => 'sc.cajero_id',
        'tipo_id_usuario' => 'usuario_id',
        'filtro_usuario'  => 'cajero_id',
        'filtros'         => ['fecha_inicio', 'fecha_fin', 'cajero_id', 'estado'],
        'estados'         => ['ABIERTA', 'EN_CUADRE', 'CERRADA'],
    ],
    'cotizaciones' => [
        'codigo'          => 'cotizaciones',
        'modulo'          => 'Ventas y Caja',
        'modulo_icono'    => '🛒',
        'icono'           => '📝',
        'titulo'          => 'Estado de Cotizaciones',
        'descripcion'     => 'Seguimiento de presupuestos emitidos, tasa de conversión a factura y cotizaciones vencidas.',
        'keywords'        => 'cotizaciones presupuestos proforma clientes conversion vencidas pendientes ventas',
        'permiso'         => 'REPORTES_VENTAS_VER',
        'permiso_propio'  => null,
        'roles_globales'  => ['ADMINISTRADOR', 'SUPERVISOR'],
        'roles_propios'   => [],
        'columna_usuario' => 'c.vendedor_id',
        'tipo_id_usuario' => 'usuario_id',
        'filtro_usuario'  => null,
        'filtros'         => ['fecha_inicio', 'fecha_fin', 'cliente_id', 'estado'],
        'estados'         => ['PENDIENTE', 'CONVERTIDA_A_FACTURA', 'VENCIDA', 'CANCELADA'],
    ],
    'consignaciones' => [
        'codigo'          => 'consignaciones',
        'modulo'          => 'Ventas y Caja',
        'modulo_icono'    => '🛒',
        'icono'           => '🍾',
        'titulo'          => 'Consignaciones de Eventos',
        'descripcion'     => 'Control de mercancía despachada a bodas y eventos, depósitos en garantía y liquidaciones.',
        'keywords'        => 'consignaciones eventos bodas fianzas garantia prestamo botellas liquidadas despachadas',
        'permiso'         => 'REPORTES_VENTAS_VER',
        'permiso_propio'  => null,
        'roles_globales'  => ['ADMINISTRADOR', 'SUPERVISOR'],
        'roles_propios'   => [],
        'columna_usuario' => 'cg.supervisor_id',
        'tipo_id_usuario' => 'usuario_id',
        'filtro_usuario'  => null,
        'filtros'         => ['fecha_inicio', 'fecha_fin', 'cliente_id', 'estado'],
        'estados'         => ['DESPACHADA', 'LIQUIDADA', 'CANCELADA'],
    ],
    'delivery' => [
        'codigo'          => 'delivery',
        'modulo'          => 'Ventas y Caja',
        'modulo_icono'    => '🛒',
        'icono'           => '🛵',
        'titulo'          => 'Despacho y Entregas Delivery',
        'titulo_propio'   => 'Mis Entregas Delivery',
        'descripcion'     => 'Pedidos a domicilio por zona y repartidor, tiempos reales de entrega y tarifas recaudadas.',
        'keywords'        => 'delivery domicilio envios repartidores motoristas zonas despacho tarifas entregas ruta',
        'permiso'         => 'REPORTES_VENTAS_VER',
        'permiso_propio'  => 'VER_PEDIDOS_ASIGNADOS',
        'roles_globales'  => ['ADMINISTRADOR', 'SUPERVISOR'],
        'roles_propios'   => ['REPARTIDOR'],
        'columna_usuario' => 'pd.repartidor_id',
        'tipo_id_usuario' => 'empleado_id',
        'filtro_usuario'  => 'repartidor_id',
        'filtros'         => ['fecha_inicio', 'fecha_fin', 'repartidor_id', 'estado'],
        'estados'         => ['PENDIENTE', 'EN_CAMINO', 'ENTREGADO', 'CANCELADO'],
    ],
    'devoluciones_b04' => [
        'codigo'          => 'devoluciones_b04',
        'modulo'          => 'Ventas y Caja',
        'modulo_icono'    => '🛒',
        'icono'           => '🔄',
        'titulo'          => 'Devoluciones y Notas de Crédito (B04)',
        'descripcion'     => 'Notas de crédito B04 emitidas, reembolsos por método y saldos a favor vigentes de clientes.',
        'keywords'        => 'devoluciones b04 nota credito reembolso saldo favor cliente retorno botellas',
        'permiso'         => 'REPORTES_VENTAS_VER',
        'permiso_propio'  => null,
        'roles_globales'  => ['ADMINISTRADOR', 'SUPERVISOR'],
        'roles_propios'   => [],
        'columna_usuario' => 'd.supervisor_id',
        'tipo_id_usuario' => 'usuario_id',
        'filtro_usuario'  => null,
        'filtros'         => ['fecha_inicio', 'fecha_fin', 'cliente_id'],
        'estados'         => [],
    ],

    // ========================================================================
    // MÓDULO: COMPRAS Y FINANZAS
    // ========================================================================
    'cxc_cartera' => [
        'codigo'          => 'cxc_cartera',
        'modulo'          => 'Compras y Finanzas',
        'modulo_icono'    => '💼',
        'icono'           => '💳',
        'titulo'          => 'Cuentas por Cobrar, Cobros y Notas de Débito (B03)',
        'descripcion'     => 'Cartera de crédito de clientes, documentos vencidos y por vencer, notas B03 y cobros del período.',
        'keywords'        => 'cxc cuentas por cobrar fiado credito deuda clientes morosos vencidas b03 nota debito recibos cobros',
        'permiso'         => 'REPORTES_FINANZAS_VER',
        'permiso_propio'  => null,
        'roles_globales'  => ['ADMINISTRADOR', 'TESORERIA', 'CREDITO', 'FINANZAS', 'CONTABILIDAD'],
        'roles_propios'   => [],
        'columna_usuario' => null,
        'tipo_id_usuario' => null,
        'filtro_usuario'  => null,
        'filtros'         => ['fecha_inicio', 'fecha_fin', 'cliente_id', 'estado'],
        'estados'         => ['PENDIENTE', 'PAGADA_PARCIAL', 'PAGADA', 'ANULADA', 'INCOBRABLE'],
    ],
    'compras_ordenes' => [
        'codigo'          => 'compras_ordenes',
        'modulo'          => 'Compras y Finanzas',
        'modulo_icono'    => '💼',
        'icono'           => '📥',
        'titulo'          => 'Órdenes de Compra y Recepciones',
        'descripcion'     => 'Abastecimiento a proveedores, avance de recepciones físicas (check-in) y backorders pendientes.',
        'keywords'        => 'compras ordenes suplidor proveedor recepciones check-in pedidos backorder abastecimiento',
        'permiso'         => 'REPORTES_COMPRAS_VER',
        'permiso_propio'  => null,
        'roles_globales'  => ['ADMINISTRADOR', 'ALMACENISTA', 'ALMACÉN', 'ALMACEN', 'COMPRAS'],
        'roles_propios'   => [],
        'columna_usuario' => 'oc.usuario_id',
        'tipo_id_usuario' => 'usuario_id',
        'filtro_usuario'  => null,
        'filtros'         => ['fecha_inicio', 'fecha_fin', 'proveedor_id', 'estado'],
        'estados'         => ['PENDIENTE', 'RECIBIDA_PARCIAL', 'COMPLETADA', 'CANCELADA'],
    ],
    'cxp_egresos' => [
        'codigo'          => 'cxp_egresos',
        'modulo'          => 'Compras y Finanzas',
        'modulo_icono'    => '💼',
        'icono'           => '🏛️',
        'titulo'          => 'Cuentas por Pagar y Comprobantes de Egreso',
        'descripcion'     => 'Obligaciones con suplidores, facturas en mora, desembolsos realizados y retenciones fiscales.',
        'keywords'        => 'cxp cuentas por pagar suplidor proveedor deuda egresos pagos desembolsos retenciones isr itbis mora',
        'permiso'         => 'REPORTES_FINANZAS_VER',
        'permiso_propio'  => null,
        'roles_globales'  => ['ADMINISTRADOR', 'TESORERIA', 'CREDITO', 'FINANZAS', 'CONTABILIDAD'],
        'roles_propios'   => [],
        'columna_usuario' => null,
        'tipo_id_usuario' => null,
        'filtro_usuario'  => null,
        'filtros'         => ['fecha_inicio', 'fecha_fin', 'proveedor_id', 'estado'],
        'estados'         => ['PENDIENTE', 'PAGADA_PARCIAL', 'PAGADA', 'ANULADA'],
    ],
    'movimientos_bancarios' => [
        'codigo'          => 'movimientos_bancarios',
        'modulo'          => 'Compras y Finanzas',
        'modulo_icono'    => '💼',
        'icono'           => '🏦',
        'titulo'          => 'Bitácora de Movimientos Bancarios',
        'descripcion'     => 'Transferencias y cheques registrados por cuenta bancaria, entradas, salidas y flujo neto.',
        'keywords'        => 'bancos movimientos bancarios transferencias cheques tesoreria cuentas flujo efectivo banco',
        'permiso'         => 'REPORTES_FINANZAS_VER',
        'permiso_propio'  => null,
        'roles_globales'  => ['ADMINISTRADOR', 'TESORERIA', 'CREDITO', 'FINANZAS', 'CONTABILIDAD'],
        'roles_propios'   => [],
        'columna_usuario' => null,
        'tipo_id_usuario' => null,
        'filtro_usuario'  => null,
        'filtros'         => ['fecha_inicio', 'fecha_fin', 'cuenta_bancaria_id'],
        'estados'         => [],
    ],

    // ========================================================================
    // MÓDULO: COMERCIAL Y PROMOCIONES
    // ========================================================================
    'promociones_cupones' => [
        'codigo'          => 'promociones_cupones',
        'modulo'          => 'Comercial y Promociones',
        'modulo_icono'    => '🎁',
        'icono'           => '🏷️',
        'titulo'          => 'Rendimiento de Promociones y Cupones',
        'descripcion'     => 'Impacto de campañas activas (Happy Hour, Volumen, Cross-Selling) y canje de cupones de descuento.',
        'keywords'        => 'promociones cupones descuentos happy hour ofertas combos cashback fidelizacion campanas marketing',
        'permiso'         => 'REPORTES_PROMOCIONES_VER',
        'permiso_propio'  => null,
        'roles_globales'  => ['ADMINISTRADOR', 'SUPERVISOR'],
        'roles_propios'   => [],
        'columna_usuario' => null,
        'tipo_id_usuario' => null,
        'filtro_usuario'  => null,
        'filtros'         => ['fecha_inicio', 'fecha_fin'],
        'estados'         => [],
    ],
];

/**
 * Comprueba si alguno de los roles del usuario en sesión coincide con los patrones indicados.
 */
if (!function_exists('usuarioCoincideRolReporte')) {
    function usuarioCoincideRolReporte(array $patrones): bool
    {
        if (empty($patrones)) {
            return false;
        }
        $roles = [];
        $rolesUpper = $_SESSION['usuario']['roles_upper'] ?? [];
        if (is_array($rolesUpper)) {
            foreach ($rolesUpper as $r) {
                $roles[] = mb_strtoupper(trim((string) $r), 'UTF-8');
            }
        }
        $rolTxt = mb_strtoupper(trim((string) ($_SESSION['usuario']['rol'] ?? '')), 'UTF-8');
        if ($rolTxt !== '') {
            $roles[] = $rolTxt;
        }

        foreach ($roles as $rolActual) {
            foreach ($patrones as $pat) {
                $patUp = mb_strtoupper(trim((string) $pat), 'UTF-8');
                if ($patUp !== '' && mb_strpos($rolActual, $patUp, 0, 'UTF-8') !== false) {
                    return true;
                }
            }
        }
        return false;
    }
}

/**
 * Indica si el usuario tiene acceso GLOBAL al reporte indicado (por permiso o matriz de rol).
 */
if (!function_exists('usuarioTieneAccesoGlobalReporte')) {
    function usuarioTieneAccesoGlobalReporte(array $cfg): bool
    {
        if (function_exists('usuarioEsAdministrador') && usuarioEsAdministrador()) {
            return true;
        }
        if (!empty($cfg['permiso']) && function_exists('usuarioTienePermiso') && usuarioTienePermiso($cfg['permiso'])) {
            return true;
        }
        if (!empty($cfg['roles_globales']) && usuarioCoincideRolReporte($cfg['roles_globales'])) {
            return true;
        }
        return false;
    }
}

/**
 * Determina si el usuario actual solo tiene acceso restringido a sus propios
 * registros (Cajero en ventas_periodo; Repartidor en delivery).
 */
if (!function_exists('reporteOperativoSoloPropio')) {
    function reporteOperativoSoloPropio(array $cfg): bool
    {
        if (usuarioTieneAccesoGlobalReporte($cfg)) {
            return false;
        }
        if (!empty($cfg['permiso_propio']) && function_exists('usuarioTienePermiso') && usuarioTienePermiso($cfg['permiso_propio'])) {
            return true;
        }
        if (!empty($cfg['roles_propios']) && usuarioCoincideRolReporte($cfg['roles_propios'])) {
            return true;
        }
        return false;
    }
}

/**
 * Evalúa si el usuario autenticado posee acceso (global o propio) para consultar un reporte.
 */
if (!function_exists('usuarioPuedeVerReporteOperativo')) {
    function usuarioPuedeVerReporteOperativo(array $cfg): bool
    {
        return usuarioTieneAccesoGlobalReporte($cfg) || reporteOperativoSoloPropio($cfg);
    }
}

/**
 * Devuelve únicamente los reportes autorizados para el usuario en sesión,
 * ajustando título y ocultando el selector de cajero/repartidor si es solo propio.
 */
if (!function_exists('obtenerCatalogoReportesAutorizado')) {
    function obtenerCatalogoReportesAutorizado(): array
    {
        global $CATALOGO_REPORTES;
        $autorizados = [];
        foreach ($CATALOGO_REPORTES as $codigo => $cfg) {
            if (!usuarioPuedeVerReporteOperativo($cfg)) {
                continue;
            }
            $soloPropio = reporteOperativoSoloPropio($cfg);
            $item = $cfg;
            $item['solo_propio'] = $soloPropio;
            if ($soloPropio) {
                if (!empty($cfg['titulo_propio'])) {
                    $item['titulo'] = $cfg['titulo_propio'];
                }
                // La interfaz oculta el filtro selector de cajero o repartidor cuando es solo propio
                $filtroOcultar = $cfg['filtro_usuario'] ?? 'cajero_id';
                $item['filtros'] = array_values(array_filter(
                    $cfg['filtros'],
                    static fn(string $f): bool => $f !== $filtroOcultar && $f !== 'cajero_id' && $f !== 'repartidor_id'
                ));
            }
            $autorizados[$codigo] = $item;
        }
        return $autorizados;
    }
}

/**
 * Indica si el usuario puede ver al menos un reporte operativo (para sidebar).
 */
if (!function_exists('usuarioPuedeAccederReportesOperativos')) {
    function usuarioPuedeAccederReportesOperativos(): bool
    {
        if (function_exists('usuarioEsAdministrador') && usuarioEsAdministrador()) {
            return true;
        }
        return count(obtenerCatalogoReportesAutorizado()) > 0;
    }
}
