<?php
/**
 * ============================================================================
 * Barra Lateral de Navegación Unificada (Sidebar Principal con RBAC)
 * Ubicación: Raíz del proyecto (c:\xampp\htdocs\Liquor_Store\sidebar.php)
 * House & Ice • Sistema Administrativo (ERP Licorero)
 * ============================================================================
 */

$currentPage = basename($_SERVER['PHP_SELF']);
$currentDir = basename(dirname($_SERVER['PHP_SELF']));

// Detección de nivel de carpeta respecto a la raíz del proyecto (Liquor_Store/)
$isSubdir = in_array($currentDir, [
  'almacenes',
  'cajas',
  'clasificaciones',
  'clientes',
  'cuentas-bancarias',
  'impuestos',
  'lotes',
  'metodos-pago',
  'monedas',
  'personal',
  'conductores',
  'horarios',
  'presentaciones',
  'productos',
  'proveedores',
  'retenciones',
  'roles',
  'secuencias-dgii',
  'usuarios',
  'zonas-delivery',
  'vehiculos',
  'configuracion-ticket',
  'Delivery',
  'Facturacion',
  'ControlCaja',
  'Cotizaciones',
  'Devoluciones',
  'HistorialVentas',
  'Movimientos',
  'Traslados',
  'Lotes',
  'ordenes_compra',
  'recepciones',
  'cuentas_por_pagar',
  'CuentasPorCobrar',
  'cuentas_por_cobrar',
  'Consignaciones',
  'AuditoriaForense',
  'MovimientosBancarios',
  'KardexFefo',
  'FiscalDgii',
  'ReportesOperativos',
  'promociones',
  'cupones'
]);

if ($isSubdir) {
  $rootPfx = '../../';
} elseif ($currentDir === 'Liquor_Store') {
  $rootPfx = './';
} else {
  $rootPfx = '../';
}

$menuLink = $rootPfx . 'Login y Menu/menu.php';
$logoutLink = $rootPfx . 'Login y Menu/logout.php';
$identidadPfx = $rootPfx . 'Gestion de Identidad/';
$cfgPfx = $rootPfx . 'Panel de configuracion/';
$seguridadPfx = $rootPfx . 'Seguridad y Control/';
$inventarioPfx = $rootPfx . 'Inventario y Stock/';
$promoPfx = $rootPfx . 'Gestion de Promociones/';
$ventasPfx = $rootPfx . 'Ventas y Facturacion/';
$comprasPfx = $rootPfx . 'Compras y Recepcion/';
$tesoreriaPfx = $rootPfx . 'Tesoreria/';
$reportesPfx = $rootPfx . 'Reportes y Auditoria/';

// ============================================================================
// EVALUACIÓN DE PERMISOS RBAC PARA VISIBILIDAD DEL MENÚ
// ============================================================================
$esAdmin = function_exists('usuarioEsAdministrador') ? usuarioEsAdministrador() : false;
$tienePermiso = static function (string $clave): bool {
  return function_exists('usuarioTienePermiso') && usuarioTienePermiso($clave);
};

// Módulo 1: Identidad
$pClientes = function_exists('usuarioPuedeAccederClientes') ? usuarioPuedeAccederClientes() : true;
$pProveedores = function_exists('usuarioPuedeAccederProveedores') ? usuarioPuedeAccederProveedores() : $esAdmin;
$pPersonal = function_exists('usuarioPuedeAccederPersonal') ? usuarioPuedeAccederPersonal() : $esAdmin;
$pHorarios = $pPersonal || !empty($sesionEsSupervisor);
$pUsuarios = function_exists('usuarioPuedeAccederSeguridad') ? usuarioPuedeAccederSeguridad() : $esAdmin;
$verIdentidad = $pClientes || $pProveedores || $pPersonal || $pHorarios || $pUsuarios;

// Módulo 2: Seguridad (Auditoría Forense vive en Reportes & Auditoría)
$pSeguridad = function_exists('usuarioPuedeAccederSeguridad') ? usuarioPuedeAccederSeguridad() : $esAdmin;
$pAuditoria = function_exists('usuarioPuedeAccederAuditoria') ? usuarioPuedeAccederAuditoria() : $esAdmin;
$verSeguridad = $pSeguridad;

// Módulo 3: Inventario & Stock (Procesos)
$pLotes = function_exists('usuarioPuedeAccederLotes') ? usuarioPuedeAccederLotes() : $esAdmin;
$pMovInv = function_exists('usuarioPuedeAccederMovimientosInventario') ? usuarioPuedeAccederMovimientosInventario() : $esAdmin;
$pTraslados = function_exists('usuarioPuedeAccederTraslados') ? usuarioPuedeAccederTraslados() : $esAdmin;
$verInventario = $pLotes || $pMovInv || $pTraslados;

// Módulo 4: Ventas y Facturación (Procesos)
$pControlCaja = function_exists('usuarioPuedeAccederControlCaja') ? usuarioPuedeAccederControlCaja() : true;
$pFacturacion = function_exists('usuarioPuedeAccederFacturacion') ? usuarioPuedeAccederFacturacion() : true;
$pDelivery = function_exists('usuarioPuedeAccederDelivery') ? usuarioPuedeAccederDelivery() : $esAdmin;
$pCotizaciones = function_exists('usuarioPuedeAccederCotizaciones') ? usuarioPuedeAccederCotizaciones() : $esAdmin;
$pConsignaciones = (function_exists('usuarioPuedeAccederConsignaciones') ? usuarioPuedeAccederConsignaciones() : $esAdmin)
  || $tienePermiso('CONSIGNACIONES_SEGUIMIENTO_VER')
  || $tienePermiso('CONSIGNACIONES_VIAJES_CONFIRMAR');
$pDevoluciones = function_exists('usuarioPuedeAccederDevoluciones') ? usuarioPuedeAccederDevoluciones() : $esAdmin;
$pCxc = function_exists('usuarioPuedeAccederCxc') ? usuarioPuedeAccederCxc() : $esAdmin;
$pNotaDebito = $esAdmin || $tienePermiso('EMITIR_NOTA_DEBITO') || $tienePermiso('GESTIONAR_CXC');
$verVentas = $pControlCaja || $pFacturacion || $pDelivery || $pCotizaciones || $pConsignaciones || $pDevoluciones || $pCxc;

// Módulo 5: Compras y Recepción (Procesos)
$pOrdenCompra = $esAdmin || $tienePermiso('CREAR_ORDEN_COMPRA');
$pRecepcion = $esAdmin || $tienePermiso('REGISTRAR_RECEPCION_COMPRA');
$pCxp = $esAdmin || $tienePermiso('GESTIONAR_CXP');
$verCompras = $pOrdenCompra || $pRecepcion || $pCxp;

// Módulo 6: Promociones
$verPromociones = function_exists('usuarioPuedeAccederPromociones') ? usuarioPuedeAccederPromociones() : $esAdmin;

// Módulo 7: Movimientos Bancarios (Tesorería)
$pBancos = (function_exists('usuarioPuedeAccederBancos') && usuarioPuedeAccederBancos())
  || $esAdmin
  || $tienePermiso('REGISTRAR_MOVIMIENTOS_BANCARIOS')
  || $tienePermiso('VER_REPORTES_FINANCIEROS');
$verBancos = $pBancos;

// Reportes & Auditoría
$pRepOperativos = $esAdmin
  || $tienePermiso('REPORTES_VENTAS_PROPIAS_VER')
  || $tienePermiso('REPORTES_VENTAS_VER')
  || $tienePermiso('REPORTES_COMPRAS_VER')
  || $tienePermiso('REPORTES_FINANZAS_VER')
  || $tienePermiso('REPORTES_PROMOCIONES_VER')
  || $tienePermiso('VER_PEDIDOS_ASIGNADOS');
if (!$pRepOperativos) {
  $rolUpStr = mb_strtoupper(implode(' ', array_merge($_SESSION['usuario']['roles_upper'] ?? [], [(string) ($_SESSION['usuario']['rol'] ?? '')])), 'UTF-8');
  foreach (['SUPERVISOR', 'CAJERO', 'ALMACENISTA', 'ALMACÉN', 'ALMACEN', 'COMPRAS', 'REPARTIDOR', 'TESORERIA', 'CREDITO', 'FINANZAS', 'CONTABILIDAD'] as $rPat) {
    if (mb_strpos($rolUpStr, $rPat, 0, 'UTF-8') !== false) {
      $pRepOperativos = true;
      break;
    }
  }
}
$pRepFiscal = $esAdmin || $tienePermiso('EJECUTAR_CIERRES_FISCALES_PERIODO') || $tienePermiso('VER_REPORTES_FINANCIEROS');
$pRepKardex = $esAdmin || $pMovInv || $pLotes;
$verReportes = $pRepOperativos || $pRepFiscal || $pRepKardex || $pAuditoria;

// Panel de Configuración (Mantenimientos)
$pCfgProductos = function_exists('usuarioPuedeGestionarProductos') ? usuarioPuedeGestionarProductos() : $esAdmin;
$pCfgInfra = function_exists('usuarioPuedeAccederConfigInfraestructura') ? usuarioPuedeAccederConfigInfraestructura() : $esAdmin;
$pCfgSecuencias = function_exists('usuarioPuedeAccederSecuenciasFiscales') ? usuarioPuedeAccederSecuenciasFiscales() : $esAdmin;
$pCfgMonedas = function_exists('usuarioPuedeAccederMonedas') ? usuarioPuedeAccederMonedas() : $esAdmin;
$pCfgImpuestos = function_exists('usuarioPuedeAccederImpuestos') ? usuarioPuedeAccederImpuestos() : $esAdmin;
$pCfgRetenciones = function_exists('usuarioPuedeAccederRetenciones') ? usuarioPuedeAccederRetenciones() : $esAdmin;
$pCfgMetodosPago = function_exists('usuarioPuedeAccederMetodosPago') ? usuarioPuedeAccederMetodosPago() : $esAdmin;
$pCfgBancos = function_exists('usuarioPuedeAccederBancos') ? usuarioPuedeAccederBancos() : $esAdmin;
$pCfgTicket = function_exists('usuarioPuedeAccederConfigTicket') ? usuarioPuedeAccederConfigTicket() : $esAdmin;
$pCfgVehiculos = $pCfgInfra || $tienePermiso('GESTIONAR_VEHICULOS');
$verConfig = $pCfgProductos || $pCfgInfra || $pCfgVehiculos || $pCfgSecuencias || $pCfgMonedas || $pCfgImpuestos || $pCfgRetenciones || $pCfgBancos || $pCfgMetodosPago || $pCfgTicket;

// Lista de páginas pertenecientes al panel de configuración
$configPages = [
  'clasificaciones.php',
  'productos.php',
  'presentaciones.php',
  'almacenes.php',
  'cajas.php',
  'secuencias-dgii.php',
  'cuentas-bancarias.php',
  'metodos-pago.php',
  'monedas.php',
  'impuestos.php',
  'retenciones.php',
  'zonas-delivery.php',
  'vehiculos.php',
  'configuracion-ticket.php'
];

// Detección de módulo activo para abrir el acordeón correspondiente
$isIdentidadActive = in_array($currentPage, ['clientes.php', 'proveedores.php', 'personal.php', 'conductores.php', 'horarios.php', 'usuarios.php']);
$isSeguridadActive = in_array($currentPage, ['roles.php']);
$isInventarioActive = in_array($currentPage, ['movimientos.php', 'traslados.php', 'lotes.php']);
$isVentasActive = in_array($currentPage, ['delivery.php', 'facturacion.php', 'control_caja.php', 'cotizaciones.php', 'devoluciones.php', 'historial_ventas.php', 'cuentas_por_cobrar.php', 'consignaciones.php']);
$isComprasActive = in_array($currentPage, ['ordenes_compra.php', 'recepciones.php', 'cuentas_por_pagar.php']);
$isPromocionesActive = in_array($currentPage, ['promociones.php', 'cupones.php']);
$isBancosActive = in_array($currentPage, ['movimientos_bancarios.php']);
$isReportesActive = in_array($currentPage, ['reportes_operativos.php', 'kardex_fefo.php', 'fiscal_dgii.php', 'auditoria.php']);
$isConfigOnlyActive = in_array($currentPage, $configPages);
$isConfigActive = $isConfigOnlyActive;
?>
<link rel="stylesheet" href="<?= $rootPfx ?>assets/responsive_mobile.css?v=4" />
<aside class="sidebar">
  <ul class="sidebar-nav">

    <!-- Inicio -->
    <li class="sidebar-item">
      <a href="<?= $menuLink ?>" class="sidebar-link <?= ($currentPage === 'menu.php') ? 'active' : '' ?>">
        <span>🏠 Inicio</span>
      </a>
    </li>

    <!-- MÓDULO 1: Gestión de Identidad ▸ -->
    <?php if ($verIdentidad): ?>
      <li class="sidebar-item <?= $isIdentidadActive ? '' : 'collapsed' ?>" id="menuIdentidad">
        <div class="sidebar-link <?= $isIdentidadActive ? 'active' : '' ?>" onclick="toggleSidebarMenu('menuIdentidad')">
          <span>👥 Gestión de Identidad</span>
          <span class="sidebar-chevron">▸</span>
        </div>
        <ul class="sidebar-subnav">
          <?php if ($pUsuarios): ?>
            <li><a href="<?= $identidadPfx ?>usuarios/usuarios.php"
                class="sidebar-sublink <?= ($currentPage === 'usuarios.php') ? 'active' : '' ?>"><span>👤</span>
                Usuarios y Accesos</a></li>
          <?php endif; ?>
          <?php if ($pClientes): ?>
            <li><a href="<?= $identidadPfx ?>clientes/clientes.php"
                class="sidebar-sublink <?= ($currentPage === 'clientes.php') ? 'active' : '' ?>"><span>👥</span>
                Clientes</a></li>
          <?php endif; ?>
          <?php if ($pProveedores): ?>
            <li><a href="<?= $identidadPfx ?>proveedores/proveedores.php"
                class="sidebar-sublink <?= ($currentPage === 'proveedores.php') ? 'active' : '' ?>"><span>🏭</span>
                Proveedores</a></li>
          <?php endif; ?>
          <?php if ($pPersonal): ?>
            <li><a href="<?= $identidadPfx ?>personal/personal.php"
                class="sidebar-sublink <?= ($currentPage === 'personal.php') ? 'active' : '' ?>"><span>👔</span>
                Personal</a></li>
            <li><a href="<?= $identidadPfx ?>conductores/conductores.php"
                class="sidebar-sublink <?= ($currentPage === 'conductores.php') ? 'active' : '' ?>"><span>🚚</span>
                Conductores</a></li>
          <?php endif; ?>
          <?php if ($pHorarios): ?>
            <li><a href="<?= $identidadPfx ?>horarios/horarios.php"
                class="sidebar-sublink <?= ($currentPage === 'horarios.php') ? 'active' : '' ?>"><span>🕒</span> Horarios
                de Empleados</a></li>
          <?php endif; ?>
        </ul>
      </li>
    <?php endif; ?>

    <!-- MÓDULO 2: Seguridad y Control ▸ -->
    <?php if ($verSeguridad): ?>
      <li class="sidebar-item <?= $isSeguridadActive ? '' : 'collapsed' ?>" id="menuSeguridad">
        <div class="sidebar-link <?= $isSeguridadActive ? 'active' : '' ?>" onclick="toggleSidebarMenu('menuSeguridad')">
          <span>🛡️ Seguridad y Control</span>
          <span class="sidebar-chevron">▸</span>
        </div>
        <ul class="sidebar-subnav">
          <?php if ($pSeguridad): ?>
            <li><a href="<?= $seguridadPfx ?>roles/roles.php"
                class="sidebar-sublink <?= ($currentPage === 'roles.php') ? 'active' : '' ?>"><span>🔑</span> Roles y
                Permisos</a></li>
          <?php endif; ?>
        </ul>
      </li>
    <?php endif; ?>

    <!-- MÓDULO 3: Inventario & Stock (SOLO PROCESOS) ▸ -->
    <?php if ($verInventario): ?>
      <li class="sidebar-item <?= $isInventarioActive ? '' : 'collapsed' ?>" id="menuInventario">
        <div class="sidebar-link <?= $isInventarioActive ? 'active' : '' ?>"
          onclick="toggleSidebarMenu('menuInventario')">
          <span>📦 Inventario &amp; Stock</span>
          <span class="sidebar-chevron">▸</span>
        </div>
        <ul class="sidebar-subnav">
          <?php if ($pLotes): ?>
            <li><a href="<?= $inventarioPfx ?>lotes/lotes.php"
                class="sidebar-sublink <?= ($currentPage === 'lotes.php') ? 'active' : '' ?>"><span>⏳</span> Lotes y
                Vencimientos</a></li>
          <?php endif; ?>
          <?php if ($pMovInv): ?>
            <li><a href="<?= $inventarioPfx ?>Movimientos/movimientos.php"
                class="sidebar-sublink <?= ($currentPage === 'movimientos.php') ? 'active' : '' ?>"><span>⚖️</span> Ajustes
                y Mermas</a></li>
          <?php endif; ?>
          <?php if ($pTraslados): ?>
            <li><a href="<?= $inventarioPfx ?>Traslados/traslados.php"
                class="sidebar-sublink <?= ($currentPage === 'traslados.php') ? 'active' : '' ?>"><span>🚚</span> Traslados
                entre Almacenes</a></li>
          <?php endif; ?>
        </ul>
      </li>
    <?php endif; ?>

    <!-- MÓDULO 4: Ventas y Facturación (SOLO PROCESOS) ▸ -->
    <?php if ($verVentas): ?>
      <li class="sidebar-item <?= $isVentasActive ? '' : 'collapsed' ?>" id="menuVentas">
        <div class="sidebar-link <?= $isVentasActive ? 'active' : '' ?>" onclick="toggleSidebarMenu('menuVentas')">
          <span>🛒 Ventas y Facturación</span>
          <span class="sidebar-chevron">▸</span>
        </div>
        <ul class="sidebar-subnav">
          <?php if ($pControlCaja): ?>
            <li><a href="<?= $ventasPfx ?>ControlCaja/control_caja.php"
                class="sidebar-sublink <?= ($currentPage === 'control_caja.php') ? 'active' : '' ?>"><span>🔒</span> Control
                de Caja</a></li>
          <?php endif; ?>
          <?php if ($pFacturacion): ?>
            <li><a href="<?= $ventasPfx ?>Facturacion/facturacion.php"
                class="sidebar-sublink <?= ($currentPage === 'facturacion.php') ? 'active' : '' ?>"><span>🛒</span>
                Facturación (POS)</a></li>
          <?php endif; ?>
          <?php if ($pDelivery): ?>
            <li><a href="<?= $ventasPfx ?>Delivery/delivery.php"
                class="sidebar-sublink <?= ($currentPage === 'delivery.php') ? 'active' : '' ?>"><span>🛵</span> Despacho
                Delivery</a></li>
          <?php endif; ?>
          <?php if ($pFacturacion): ?>
            <li><a href="<?= $ventasPfx ?>HistorialVentas/historial_ventas.php"
                class="sidebar-sublink <?= ($currentPage === 'historial_ventas.php') ? 'active' : '' ?>"><span>🧾</span>
                Historial de Ventas</a></li>
          <?php endif; ?>
          <?php if ($pCotizaciones): ?>
            <li><a href="<?= $ventasPfx ?>Cotizaciones/cotizaciones.php"
                class="sidebar-sublink <?= ($currentPage === 'cotizaciones.php') ? 'active' : '' ?>"><span>📝</span>
                Cotizaciones</a></li>
          <?php endif; ?>
          <?php if ($pConsignaciones): ?>
            <li><a href="<?= $ventasPfx ?>Consignaciones/consignaciones.php"
                class="sidebar-sublink <?= ($currentPage === 'consignaciones.php') ? 'active' : '' ?>"><span>🍾</span>
                Consignaciones</a>
            </li>
          <?php endif; ?>
          <?php if ($pDevoluciones): ?>
            <li><a href="<?= $ventasPfx ?>Devoluciones/devoluciones.php"
                class="sidebar-sublink <?= ($currentPage === 'devoluciones.php') ? 'active' : '' ?>"><span>🔄</span>
                Devoluciones</a></li>
          <?php endif; ?>
          <?php if ($pCxc): ?>
            <li><a href="<?= $ventasPfx ?>CuentasPorCobrar/cuentas_por_cobrar.php"
                class="sidebar-sublink <?= ($currentPage === 'cuentas_por_cobrar.php') ? 'active' : '' ?>"><span>💳</span>
                Cuentas por Cobrar (CxC / B03)</a></li>
          <?php endif; ?>
        </ul>
      </li>
    <?php endif; ?>

    <!-- MÓDULO 5: Compras y Recepción (SOLO PROCESOS) ▸ -->
    <?php if ($verCompras): ?>
      <li class="sidebar-item <?= $isComprasActive ? '' : 'collapsed' ?>" id="menuCompras">
        <div class="sidebar-link <?= $isComprasActive ? 'active' : '' ?>" onclick="toggleSidebarMenu('menuCompras')">
          <span>📥 Compras y Recepción</span>
          <span class="sidebar-chevron">▸</span>
        </div>
        <ul class="sidebar-subnav">
          <?php if ($pOrdenCompra): ?>
            <li><a href="<?= $comprasPfx ?>ordenes_compra/ordenes_compra.php"
                class="sidebar-sublink <?= ($currentPage === 'ordenes_compra.php') ? 'active' : '' ?>"><span>📥</span>
                Órdenes de Compra</a></li>
          <?php endif; ?>
          <?php if ($pRecepcion): ?>
            <li><a href="<?= $comprasPfx ?>recepciones/recepciones.php"
                class="sidebar-sublink <?= ($currentPage === 'recepciones.php') ? 'active' : '' ?>"><span>🏷️</span>
                Recepción Check-in</a></li>
          <?php endif; ?>
          <?php if ($pCxp): ?>
            <li><a href="<?= $comprasPfx ?>cuentas_por_pagar/cuentas_por_pagar.php"
                class="sidebar-sublink <?= ($currentPage === 'cuentas_por_pagar.php') ? 'active' : '' ?>"><span>🏛️</span>
                Cuentas por Pagar (CxP)</a></li>
          <?php endif; ?>
        </ul>
      </li>
    <?php endif; ?>

    <!-- MÓDULO 6: Gestión de Promociones (PROCESOS) ▸ -->
    <?php if ($verPromociones): ?>
      <li class="sidebar-item <?= $isPromocionesActive ? '' : 'collapsed' ?>" id="menuPromociones">
        <div class="sidebar-link <?= $isPromocionesActive ? 'active' : '' ?>"
          onclick="toggleSidebarMenu('menuPromociones')">
          <span>🎁 Gestión de Promociones</span>
          <span class="sidebar-chevron">▸</span>
        </div>
        <ul class="sidebar-subnav">
          <li><a href="<?= $promoPfx ?>promociones/promociones.php"
              class="sidebar-sublink <?= ($currentPage === 'promociones.php') ? 'active' : '' ?>"><span>🎁</span> Campañas
              y Reglas</a></li>
          <li><a href="<?= $promoPfx ?>cupones/cupones.php"
              class="sidebar-sublink <?= ($currentPage === 'cupones.php') ? 'active' : '' ?>"><span>🏷️</span> Cupones
              &amp; Descuentos</a></li>
        </ul>
      </li>
    <?php endif; ?>

    <!-- MÓDULO 7: Movimientos Bancarios (SOLO PROCESOS) ▸ -->
    <?php if ($verBancos): ?>
      <li class="sidebar-item <?= $isBancosActive ? '' : 'collapsed' ?>" id="menuBancos">
        <div class="sidebar-link <?= $isBancosActive ? 'active' : '' ?>" onclick="toggleSidebarMenu('menuBancos')">
          <span>🏦 Movimientos Bancarios</span>
          <span class="sidebar-chevron">▸</span>
        </div>
        <ul class="sidebar-subnav">
          <li><a href="<?= $tesoreriaPfx ?>MovimientosBancarios/movimientos_bancarios.php"
              class="sidebar-sublink <?= ($currentPage === 'movimientos_bancarios.php') ? 'active' : '' ?>"><span>💰</span>
              Movimientos Bancarios</a></li>
        </ul>
      </li>
    <?php endif; ?>

    <!-- Reportes & Auditoría ▸ -->
    <?php if ($verReportes): ?>
      <li class="sidebar-item <?= $isReportesActive ? '' : 'collapsed' ?>" id="menuReportes">
        <div class="sidebar-link <?= $isReportesActive ? 'active' : '' ?>" onclick="toggleSidebarMenu('menuReportes')">
          <span>📊 Reportes &amp; Auditoría</span>
          <span class="sidebar-chevron">▸</span>
        </div>
        <ul class="sidebar-subnav">
          <?php if ($pRepOperativos): ?>
            <li><a href="<?= $reportesPfx ?>ReportesOperativos/reportes_operativos.php"
                class="sidebar-sublink <?= ($currentPage === 'reportes_operativos.php') ? 'active' : '' ?>"><span>📊</span>
                Reportes Operativos</a></li>
          <?php endif; ?>
          <?php if ($pRepFiscal): ?>
            <li><a href="<?= $reportesPfx ?>FiscalDgii/fiscal_dgii.php"
                class="sidebar-sublink <?= ($currentPage === 'fiscal_dgii.php') ? 'active' : '' ?>"><span>📜</span> Fiscal
                DGII (606 /
                607)</a></li>
          <?php endif; ?>
          <?php if ($pRepKardex): ?>
            <li><a href="<?= $reportesPfx ?>KardexFefo/kardex_fefo.php"
                class="sidebar-sublink <?= ($currentPage === 'kardex_fefo.php') ? 'active' : '' ?>"><span>📊</span> Kardex
                Valorado FEFO</a></li>
          <?php endif; ?>
          <?php if ($pAuditoria): ?>
            <li><a href="<?= $reportesPfx ?>AuditoriaForense/auditoria.php"
                class="sidebar-sublink <?= ($currentPage === 'auditoria.php') ? 'active' : '' ?>"><span>🛡️</span>
                Registro de Auditoría</a></li>
          <?php endif; ?>
        </ul>
      </li>
    <?php endif; ?>

    <!-- ======================================================= -->
    <!-- PANEL DE CONFIGURACIÓN (UBICADO ABAJO DE REPORTES)      -->
    <!-- ======================================================= -->
    <?php if ($verConfig): ?>
      <li class="sidebar-item <?= $isConfigOnlyActive ? '' : 'collapsed' ?>" id="menuConfiguracion">
        <div class="sidebar-link <?= $isConfigOnlyActive ? 'active' : '' ?>"
          onclick="toggleSidebarMenu('menuConfiguracion')" style="cursor: pointer;">
          <span>⚙️ Configuración</span>
          <span class="sidebar-chevron">▸</span>
        </div>
        <ul class="sidebar-subnav">
          <?php if ($pCfgProductos): ?>
            <li><a href="<?= $cfgPfx ?>clasificaciones/clasificaciones.php"
                class="sidebar-sublink <?= ($currentPage === 'clasificaciones.php') ? 'active' : '' ?>"><span>🏷️</span>
                Marcas y Categorías</a></li>
            <li><a href="<?= $cfgPfx ?>productos/productos.php"
                class="sidebar-sublink <?= ($currentPage === 'productos.php') ? 'active' : '' ?>"><span>🍾</span> Maestro de
                Productos</a></li>
            <li><a href="<?= $cfgPfx ?>presentaciones/presentaciones.php"
                class="sidebar-sublink <?= ($currentPage === 'presentaciones.php') ? 'active' : '' ?>"><span>📦</span>
                Presentaciones</a></li>
          <?php endif; ?>
          <?php if ($pCfgInfra): ?>
            <li><a href="<?= $cfgPfx ?>almacenes/almacenes.php"
                class="sidebar-sublink <?= ($currentPage === 'almacenes.php') ? 'active' : '' ?>"><span>🏢</span> Almacenes
                Físicos</a></li>
            <li><a href="<?= $cfgPfx ?>cajas/cajas.php"
                class="sidebar-sublink <?= ($currentPage === 'cajas.php') ? 'active' : '' ?>"><span>💻</span> Cajas
                Registradoras</a></li>
          <?php endif; ?>
          <?php if ($pCfgSecuencias): ?>
            <li><a href="<?= $cfgPfx ?>secuencias-dgii/secuencias-dgii.php"
                class="sidebar-sublink <?= ($currentPage === 'secuencias-dgii.php') ? 'active' : '' ?>"><span>📜</span>
                Secuencias Fiscales</a></li>
          <?php endif; ?>
          <?php if ($pCfgMonedas): ?>
            <li><a href="<?= $cfgPfx ?>monedas/monedas.php"
                class="sidebar-sublink <?= ($currentPage === 'monedas.php') ? 'active' : '' ?>"><span>💱</span> Monedas y
                Tasas</a></li>
          <?php endif; ?>
          <?php if ($pCfgImpuestos): ?>
            <li><a href="<?= $cfgPfx ?>impuestos/impuestos.php"
                class="sidebar-sublink <?= ($currentPage === 'impuestos.php') ? 'active' : '' ?>"><span>🧾</span> Impuestos
                y Tributos</a></li>
          <?php endif; ?>
          <?php if ($pCfgRetenciones): ?>
            <li><a href="<?= $cfgPfx ?>retenciones/retenciones.php"
                class="sidebar-sublink <?= ($currentPage === 'retenciones.php') ? 'active' : '' ?>"><span>🏛️</span>
                Retenciones DGII</a></li>
          <?php endif; ?>
          <?php if ($pCfgBancos): ?>
            <li><a href="<?= $cfgPfx ?>cuentas-bancarias/cuentas-bancarias.php"
                class="sidebar-sublink <?= ($currentPage === 'cuentas-bancarias.php') ? 'active' : '' ?>"><span>🏦</span>
                Cuentas Bancarias</a></li>
          <?php endif; ?>
          <?php if ($pCfgMetodosPago): ?>
            <li><a href="<?= $cfgPfx ?>metodos-pago/metodos-pago.php"
                class="sidebar-sublink <?= ($currentPage === 'metodos-pago.php') ? 'active' : '' ?>"><span>💳</span> Métodos
                de Pago</a></li>
          <?php endif; ?>
          <?php if ($pCfgInfra): ?>
            <li><a href="<?= $cfgPfx ?>zonas-delivery/zonas-delivery.php"
                class="sidebar-sublink <?= ($currentPage === 'zonas-delivery.php') ? 'active' : '' ?>"><span>📍</span> Zonas
                de Envío</a></li>
          <?php endif; ?>
          <?php if ($pCfgVehiculos): ?>
            <li><a href="<?= $cfgPfx ?>vehiculos/vehiculos.php"
                class="sidebar-sublink <?= ($currentPage === 'vehiculos.php') ? 'active' : '' ?>"><span>🚚</span>
                Vehículos</a></li>
          <?php endif; ?>
          <?php if ($pCfgTicket): ?>
            <li><a href="<?= $cfgPfx ?>configuracion-ticket/configuracion-ticket.php"
                class="sidebar-sublink <?= ($currentPage === 'configuracion-ticket.php') ? 'active' : '' ?>"><span>🧾</span> Configuración
                de Ticket</a></li>
          <?php endif; ?>
        </ul>
      </li>
    <?php endif; ?>

  </ul>

  <!-- Pie de la barra lateral: Cerrar sesión -->
  <div class="sidebar-footer">
    <a href="<?= $logoutLink ?>" class="logout-link">
      <span>🚪</span>
      <span>Cerrar Sesión</span>
    </a>
  </div>
</aside>

<!-- Overlay para celulares -->
<div class="sidebar-overlay" id="sidebarOverlay" onclick="toggleMobileSidebar()"></div>

<script>
  if (typeof toggleSidebarMenu !== 'function') {
    function toggleSidebarMenu(menuId) {
      const item = document.getElementById(menuId);
      if (!item) return;

      const willOpen = item.classList.contains('collapsed');

      // Comportamiento acordeón: cerrar los demás módulos abiertos
      document.querySelectorAll('.sidebar-nav > .sidebar-item').forEach(el => {
        if (el !== item && el.classList.contains('sidebar-item')) {
          el.classList.add('collapsed');
        }
      });

      if (willOpen) {
        item.classList.remove('collapsed');
      } else {
        item.classList.add('collapsed');
      }
    }
  }

  if (typeof toggleMobileSidebar !== 'function') {
    function toggleMobileSidebar() {
      const sidebar = document.querySelector('.sidebar');
      const overlay = document.getElementById('sidebarOverlay');
      if (sidebar) sidebar.classList.toggle('mobile-open');
      if (overlay) overlay.classList.toggle('active');
    }
  }

  // =========================================================================
  // VALIDACIÓN ESTRICTA GLOBAL: CAMPOS NUMÉRICOS (SOLO NÚMEROS) Y FORMATOS
  // =========================================================================
  (function () {
    const navKeys = ['Backspace', 'Delete', 'Tab', 'Escape', 'Enter', 'ArrowLeft', 'ArrowRight', 'ArrowUp', 'ArrowDown', 'Home', 'End'];

    const integerIds = new Set([
      'factor_multiplicador', 'secuencia_desde', 'secuencia_hasta', 'secuencia_actual',
      'tiempo_promedio_min', 'dias_credito_habitual', 'regla_cantidad', 'rep_capacidad_pedidos',
      'codigo_barra', 'numero_cuenta', 'pin_autorizacion', 'cantidad_actual', 'orden_calculo'
    ]);

    const phoneIds = new Set([
      'telefono_principal', 'emp_telefono_principal', 'rep_telefono_principal', 'cho_telefono_movil', 'cliRapidoTelefono'
    ]);

    const noDigitsIds = new Set([
      'veh_color'
    ]);

    const docIds = new Set([
      'documento_identidad', 'emp_documento_identidad', 'cliRapidoDocumento'
    ]);

    const codeDashIds = new Set([
      'codigo_cliente', 'codigo_proveedor', 'emp_codigo_empleado', 'sku', 'rep_placa_vehiculo'
    ]);

    function obtenerTipoDocAsociado(el) {
      if (el.id === 'emp_documento_identidad') {
        return (document.getElementById('emp_tipo_documento')?.value || 'CEDULA').toUpperCase();
      }
      if (el.id === 'cliRapidoDocumento') {
        return (document.getElementById('cliRapidoTipoDoc')?.value || 'CEDULA').toUpperCase();
      }
      return (document.getElementById('tipo_documento')?.value || 'CEDULA').toUpperCase();
    }

    document.addEventListener('keydown', function (e) {
      const el = e.target;
      if (!el || el.tagName !== 'INPUT') return;
      if (navKeys.includes(e.key) || e.ctrlKey || e.metaKey || e.altKey) return;

      const id = el.id || '';

      if (integerIds.has(id) || phoneIds.has(id) || id === 'rep_numero_licencia' || id === 'cho_numero_licencia' || el.classList.contains('pos-qty-input')) {
        if (!/^[0-9]$/.test(e.key)) {
          e.preventDefault();
        }
        return;
      }

      if (noDigitsIds.has(id)) {
        if (/^[0-9]$/.test(e.key)) {
          e.preventDefault();
        }
        return;
      }

      if (docIds.has(id)) {
        const tipoDoc = obtenerTipoDocAsociado(el);
        if (tipoDoc === 'CEDULA' || tipoDoc === 'RNC') {
          if (!/^[0-9]$/.test(e.key)) {
            e.preventDefault();
          }
        } else {
          if (!/^[0-9a-zA-Z]$/.test(e.key)) {
            e.preventDefault();
          }
        }
        return;
      }

      if (codeDashIds.has(id)) {
        if (!/^[0-9a-zA-Z-]$/.test(e.key)) {
          e.preventDefault();
        }
        return;
      }

      if (el.type === 'number') {
        const step = el.getAttribute('step') || '';
        const permiteDecimal = (step === 'any' || step.includes('.'));
        if (permiteDecimal) {
          if (!/^[0-9.]$/.test(e.key) || (e.key === '.' && String(el.value).includes('.'))) {
            e.preventDefault();
          }
        } else {
          if (!/^[0-9]$/.test(e.key)) {
            e.preventDefault();
          }
        }
      }
    }, true);

    document.addEventListener('input', function (e) {
      const el = e.target;
      if (!el || el.tagName !== 'INPUT') return;
      const id = el.id || '';

      if (integerIds.has(id) || el.classList.contains('pos-qty-input')) {
        const maxLen = (id === 'codigo_barra') ? 14 : ((id === 'numero_cuenta') ? 20 : 12);
        const limpio = el.value.replace(/[^0-9]/g, '').slice(0, maxLen);
        if (el.value !== limpio) el.value = limpio;
        return;
      }

      if (noDigitsIds.has(id)) {
        const limpio = el.value.replace(/[0-9]/g, '');
        if (el.value !== limpio) el.value = limpio;
      }

      if (codeDashIds.has(id)) {
        const limpio = el.value.toUpperCase().replace(/[^A-Z0-9-]/g, '');
        if (el.value !== limpio) el.value = limpio;
      }
    }, true);
  })();

  // ==========================================================================
  // NOTIFICACIONES TOAST Y MODAL DE CONFIRMACIÓN GLOBALES (SIN DIALOGS NATIVOS)
  // ==========================================================================
  (function () {
    let toastTimer = null;

    window.mostrarToastSistema = function (mensaje, duracion) {
      const texto = String(mensaje ?? '').trim();
      if (!texto) return;

      let toast = document.getElementById('toastSistemaGlobal');
      if (!toast) {
        toast = document.createElement('div');
        toast.id = 'toastSistemaGlobal';
        toast.setAttribute('role', 'status');
        toast.setAttribute('aria-live', 'polite');
        toast.style.cssText = [
          'position: fixed',
          'bottom: 24px',
          'right: 24px',
          'background-color: #211711',
          'color: #ffffff',
          'border-left: 4px solid #c88b3a',
          'padding: 13px 22px',
          'border-radius: 6px',
          'font-family: system-ui, -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif',
          'font-size: 0.9rem',
          'font-weight: 500',
          'line-height: 1.45',
          'max-width: min(520px, calc(100vw - 32px))',
          'white-space: pre-line',
          'box-shadow: 0 10px 28px rgba(0, 0, 0, 0.30)',
          'opacity: 0',
          'transform: translateY(10px)',
          'pointer-events: none',
          'transition: opacity 0.22s ease, transform 0.22s ease',
          'z-index: 100000'
        ].join('; ');
        document.body.appendChild(toast);
      }

      toast.textContent = texto;
      toast.style.opacity = '1';
      toast.style.transform = 'translateY(0)';

      if (toastTimer) clearTimeout(toastTimer);
      const ms = typeof duracion === 'number' ? duracion : (texto.length > 90 ? 5200 : 3800);
      toastTimer = setTimeout(function () {
        toast.style.opacity = '0';
        toast.style.transform = 'translateY(10px)';
      }, ms);
    };

    window.confirmarAccionSistema = function (opciones) {
      const cfg = (typeof opciones === 'string') ? { mensaje: opciones } : (opciones || {});
      const {
        titulo = '¿Confirmar acción?',
        mensaje = '¿Estás seguro de que deseas continuar?',
        detalle = '',
        textoConfirmar = 'Sí, Confirmar',
        textoCancelar = 'Cancelar',
        tipo = 'pregunta'
      } = cfg;

      return new Promise(function (resolve) {
        let modal = document.getElementById('modalConfirmSistemaGlobal');
        if (!modal) {
          modal = document.createElement('div');
          modal.id = 'modalConfirmSistemaGlobal';
          modal.style.cssText = 'display: none; position: fixed; inset: 0; z-index: 99999; align-items: center; justify-content: center; background: rgba(20, 14, 9, 0.65); backdrop-filter: blur(4px); padding: 16px;';
          modal.innerHTML = `
            <div style="max-width: 400px; width: 100%; background: #ffffff; border-radius: 14px; border: 1.5px solid #d4c1a7; box-shadow: 0 18px 45px rgba(28, 18, 12, 0.35); padding: 0; overflow: hidden; animation: hiConfirmPop 0.22s ease-out; margin: auto; text-align: center;">
              <div id="hiConfirmIcono" style="padding-top: 22px;"></div>
              <div style="padding: 10px 24px 20px;">
                <h3 id="hiConfirmTitulo" style="margin: 0 0 10px 0; font-family: Georgia, serif; font-size: 1.2rem; color: #211813; font-weight: 700; line-height: 1.3;"></h3>
                <div id="hiConfirmTexto" style="font-family: system-ui, -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, sans-serif; font-size: 0.92rem; color: #554436; line-height: 1.5;"></div>
                <div id="hiConfirmDetalle" style="margin-top: 10px; font-size: 0.82rem; color: #735d48; background: #faf5ee; border: 1px solid #ebdcc5; border-radius: 6px; padding: 8px 10px; display: none;"></div>
              </div>
              <div style="background: #fbf8f3; border-top: 1px solid #ebdcc5; padding: 14px 20px; display: flex; justify-content: center; gap: 10px;">
                <button type="button" id="hiConfirmBtnCancel" style="padding: 9px 20px; font-weight: 600; border-radius: 8px; font-size: 0.9rem; background: #f5efe6; color: #2d2118; border: 1px solid #d8c8b0; cursor: pointer; font-family: inherit;">Cancelar</button>
                <button type="button" id="hiConfirmBtnOk" style="min-width: 120px; padding: 9px 22px; font-weight: 700; border-radius: 8px; font-size: 0.9rem; background: #9f6728; color: #ffffff; border: 1px solid #8c5920; cursor: pointer; box-shadow: 0 2px 6px rgba(159, 103, 40, 0.25); font-family: inherit;">Confirmar</button>
              </div>
            </div>
          `;
          document.body.appendChild(modal);

          if (!document.getElementById('styleHiConfirmPop')) {
            const st = document.createElement('style');
            st.id = 'styleHiConfirmPop';
            st.textContent = '@keyframes hiConfirmPop { from { opacity: 0; transform: scale(0.92) translateY(6px); } to { opacity: 1; transform: scale(1) translateY(0); } }';
            document.head.appendChild(st);
          }
        }

        const iconoCont = document.getElementById('hiConfirmIcono');
        if (tipo === 'peligro' || tipo === 'error') {
          iconoCont.innerHTML = '<div style="width: 52px; height: 52px; border-radius: 50%; background: #fdeeee; border: 2px solid #f59e9e; color: #c62828; display: flex; align-items: center; justify-content: center; font-size: 24px; font-weight: bold; margin: 0 auto;">⚠️</div>';
        } else {
          iconoCont.innerHTML = '<div style="width: 52px; height: 52px; border-radius: 50%; background: #fff8e6; border: 2px solid #f5cf7a; color: #b78103; display: flex; align-items: center; justify-content: center; font-size: 24px; font-weight: bold; margin: 0 auto;">⚠️</div>';
        }

        const escHtml = (s) => String(s ?? '').replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;');
        document.getElementById('hiConfirmTitulo').textContent = titulo;
        document.getElementById('hiConfirmTexto').innerHTML = escHtml(mensaje).replace(/\n/g, '<br>');

        const detEl = document.getElementById('hiConfirmDetalle');
        if (detalle && String(detalle).trim() !== '') {
          detEl.innerHTML = escHtml(detalle).replace(/\n/g, '<br>');
          detEl.style.display = 'block';
        } else {
          detEl.style.display = 'none';
          detEl.innerHTML = '';
        }

        const btnOk = document.getElementById('hiConfirmBtnOk');
        const btnCancel = document.getElementById('hiConfirmBtnCancel');
        btnOk.textContent = textoConfirmar;
        btnCancel.textContent = textoCancelar;

        const cerrar = function (resultado) {
          modal.style.display = 'none';
          document.removeEventListener('keydown', onKeyDown);
          modal.onclick = null;
          btnOk.onclick = null;
          btnCancel.onclick = null;
          resolve(resultado);
        };

        const onKeyDown = function (e) {
          if (e.key === 'Escape') {
            e.preventDefault();
            cerrar(false);
          }
        };

        btnCancel.onclick = function () { cerrar(false); };
        btnOk.onclick = function () { cerrar(true); };
        modal.onclick = function (e) { if (e.target === modal) cerrar(false); };
        document.addEventListener('keydown', onKeyDown);

        modal.style.display = 'flex';
        btnOk.focus();
      });
    };

    window.imprimirPdfDirecto = function (urlPdf, alFinalizar) {
      if (!urlPdf || urlPdf === '#') {
        if (typeof alFinalizar === 'function') alFinalizar();
        return;
      }
      let frame = document.getElementById('iframeImpresionPdfGlobal');
      if (frame) frame.remove();

      let finalizado = false;
      const terminar = function () {
        if (finalizado) return;
        finalizado = true;
        if (typeof alFinalizar === 'function') alFinalizar();
      };

      frame = document.createElement('iframe');
      frame.id = 'iframeImpresionPdfGlobal';
      frame.style.cssText = 'position:fixed; right:0; bottom:0; width:1px; height:1px; border:0; opacity:0; pointer-events:none;';
      frame.onload = function () {
        try {
          if (typeof alFinalizar === 'function') {
            frame.contentWindow.onafterprint = terminar;
            window.addEventListener('focus', terminar, { once: true });
          }
          frame.contentWindow.focus();
          frame.contentWindow.print();
        } catch (err) {
          window.open(urlPdf, '_blank');
          terminar();
        }
      };
      frame.src = urlPdf;
      document.body.appendChild(frame);
    };

    // Capitalización automática global: primera letra en mayúscula en campos de nombre y descripción
    const RE_CAMPO_EXCLUIDO = /(buscar|search|filtro|username|usuario|email|correo|pass|clave|pin|sku|codigo|barra|ncf|rnc|cedula|tel|url|cuenta|referencia)/i;
    const RE_CAMPO_CAPITALIZAR = /(nombre|descripcion|razon|apellido|equipo|zona|sector|campana|promocion|contacto|concepto|ubicacion|direccion|evento|motivo|observacion|justificacion|banco|marca|modelo|color)/i;

    function debeCapitalizarCampo(el) {
      if (!el || el.readOnly || el.disabled) return false;
      const tag = (el.tagName || '').toUpperCase();
      if (tag !== 'TEXTAREA' && tag !== 'INPUT') return false;
      if (tag === 'INPUT') {
        const tipo = (el.type || 'text').toLowerCase();
        if (tipo !== 'text' && tipo !== '') return false;
      }
      const meta = `${el.name || ''} ${el.id || ''}`;
      if (!meta.trim() || RE_CAMPO_EXCLUIDO.test(meta)) return false;
      return RE_CAMPO_CAPITALIZAR.test(meta);
    }

    function capitalizarPrimeraLetraInput(el) {
      const val = el.value;
      if (!val) return;
      const m = val.match(/^(\s*)(\p{Ll})(.*)$/su);
      if (!m) return;
      const nuevo = m[1] + m[2].toLocaleUpperCase('es-DO') + m[3];
      if (nuevo === val) return;
      const ini = el.selectionStart;
      const fin = el.selectionEnd;
      el.value = nuevo;
      if (typeof ini === 'number' && typeof fin === 'number') {
        try { el.setSelectionRange(ini, fin); } catch (_) {}
      }
    }

    document.addEventListener('input', function (e) {
      if (debeCapitalizarCampo(e.target)) {
        capitalizarPrimeraLetraInput(e.target);
      }
    });
    document.addEventListener('change', function (e) {
      if (debeCapitalizarCampo(e.target)) {
        capitalizarPrimeraLetraInput(e.target);
      }
    });
  })();
</script>