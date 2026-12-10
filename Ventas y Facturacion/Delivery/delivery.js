/**
 * ============================================================================
 * LÓGICA FRONTEND: DESPACHO DELIVERY (PEDIDOS EN VIVO, ACTA, RETORNO/MERMA, HORARIOS Y ZONAS)
 * Archivo: Ventas y Facturacion/Delivery/delivery.js
 * House & Ice • Sistema Administrativo (ERP Licorero)
 * ============================================================================
 */

const _datosDelivery = document.getElementById("datosDelivery");
const puedeConfig = _datosDelivery ? (_datosDelivery.dataset.puedeConfig === "1") : false;
const puedeDevoluciones = _datosDelivery ? (_datosDelivery.dataset.puedeDevoluciones === "1") : false;
let pedidosData = _datosDelivery ? JSON.parse(_datosDelivery.dataset.pedidos || "[]") : [];
let horariosData = _datosDelivery ? JSON.parse(_datosDelivery.dataset.horarios || "[]") : [];
let zonasAsignadasData = _datosDelivery ? JSON.parse(_datosDelivery.dataset.zonasAsignadas || "[]") : [];

let pestanaActiva = "pedidos"; // 'pedidos' | 'horarios' | 'zonas'
let pedidoEntregaActual = null;
let pedidoRetornoActual = null;
let retornoItemsEstado = [];
let procesandoRetorno = false;

const DIAS_SEMANA = {
  1: "Lunes", 2: "Martes", 3: "Miércoles", 4: "Jueves",
  5: "Viernes", 6: "Sábado", 7: "Domingo"
};

const ESTADOS_PEDIDO = {
  PENDIENTE: { label: "PENDIENTE", bg: "#fff3e0", color: "#e65100" },
  EN_CAMINO: { label: "EN CAMINO", bg: "#e3f2fd", color: "#1565c0" },
  ENTREGADO: { label: "ENTREGADO", bg: "#e8f5e9", color: "#2e7d32" },
  CANCELADO: { label: "CANCELADO", bg: "#ffebee", color: "#c62828" }
};

const ETIQUETAS_INCIDENCIA = {
  NINGUNA: "Sin novedades",
  DISGUSTO_CLIENTE: "Disgusto del cliente",
  RETRASO_ENTREGA: "Retraso en entrega",
  PRODUCTO_DANADO: "Producto dañado / incompleto",
  DIFERENCIA_PAGO: "Diferencia de pago",
  DIRECCION_INCORRECTA: "Dirección incorrecta",
  ACCIDENTE_RUTA: "Accidente en ruta",
  RECHAZO_CLIENTE: "Rechazo del cliente",
  CLIENTE_AUSENTE: "Cliente ausente",
  OTRO: "Otro inconveniente"
};

const ETIQUETAS_COBRO = {
  COBRADO_COMPLETO: "Cobrado completo",
  COBRADO_PARCIAL: "Cobrado parcial",
  PAGADO_EN_CAJA: "Pagado en caja / banco",
  CREDITO_CXC: "Crédito (CxC)",
  NO_COBRADO: "No cobrado"
};

// Referencias DOM
const tabPedidos = document.getElementById("tabPedidos");
const tabHorarios = document.getElementById("tabHorarios");
const tabZonas = document.getElementById("tabZonas");
const badgeTabPedidos = document.getElementById("badgeTabPedidos");
const badgeTabHorarios = document.getElementById("badgeTabHorarios");
const badgeTabZonas = document.getElementById("badgeTabZonas");
const btnNuevo = document.getElementById("btnNuevo");
const kpiGridDelivery = document.getElementById("kpiGridDelivery");
const filtroEstadoPedido = document.getElementById("filtroEstadoPedido");
const cardTitle = document.getElementById("cardTitle");
const badgeCount = document.getElementById("badgeCount");
const inputBuscar = document.getElementById("inputBuscar");
const tablaHead = document.getElementById("tablaHead");
const tablaBody = document.getElementById("tablaBody");
const footerCount = document.getElementById("footerCount");
const footerSchema = document.getElementById("footerSchema");

// Modales Horario y Zona (solo presentes para Admin/Supervisor)
const modalHorario = document.getElementById("modalHorario");
const formHorario = document.getElementById("formHorario");
const modalHorarioTitle = document.getElementById("modalHorarioTitle");
const horOrigRepartidorId = document.getElementById("horOrigRepartidorId");
const horOrigDiaSemana = document.getElementById("horOrigDiaSemana");
const horOrigHoraInicio = document.getElementById("horOrigHoraInicio");
const horRepartidorId = document.getElementById("horRepartidorId");
const horHoraInicio = document.getElementById("horHoraInicio");
const horHoraFin = document.getElementById("horHoraFin");
const btnGuardarHorario = document.getElementById("btnGuardarHorario");

const modalZonaAsignacion = document.getElementById("modalZonaAsignacion");
const formZonaAsignacion = document.getElementById("formZonaAsignacion");
const modalZonaTitle = document.getElementById("modalZonaTitle");
const zonOrigRepartidorId = document.getElementById("zonOrigRepartidorId");
const zonOrigZonaId = document.getElementById("zonOrigZonaId");
const zonRepartidorId = document.getElementById("zonRepartidorId");
const zonZonaId = document.getElementById("zonZonaId");
const zonEsRutaPrincipal = document.getElementById("zonEsRutaPrincipal");
const btnGuardarZona = document.getElementById("btnGuardarZona");

document.addEventListener("DOMContentLoaded", () => {
  const params = new URLSearchParams(window.location.search);
  const tabParam = params.get("tab");
  if (puedeConfig && tabParam === "horarios") {
    cambiarPestana("horarios");
  } else if (puedeConfig && tabParam === "zonas") {
    cambiarPestana("zonas");
  } else {
    cambiarPestana("pedidos");
  }

  document.addEventListener("keydown", (e) => {
    if (e.key === "Escape") {
      cerrarModalDetallePedido();
      cerrarModalConfirmarEntrega();
      cerrarModalRetornoPedido();
    }
  });
});

// ============================================================================
// NAVEGACIÓN ENTRE PESTAÑAS
// ============================================================================
function cambiarPestana(pestana) {
  if (!puedeConfig && pestana !== "pedidos") {
    pestana = "pedidos";
  }
  pestanaActiva = pestana;
  if (inputBuscar) inputBuscar.value = "";

  [tabPedidos, tabHorarios, tabZonas].forEach((t) => {
    if (t) t.classList.remove("active");
  });

  if (pestana === "pedidos") {
    if (tabPedidos) tabPedidos.classList.add("active");
    if (btnNuevo) btnNuevo.style.display = "none";
    if (kpiGridDelivery) kpiGridDelivery.style.display = "grid";
    if (filtroEstadoPedido) filtroEstadoPedido.style.display = "";
    cardTitle.textContent = "Monitor de Pedidos a Domicilio";
    inputBuscar.placeholder = "Buscar por factura, cliente, zona, dirección, motorista o novedad...";
    footerSchema.innerHTML = "House &amp; Ice • Despacho en Puerta, Acta de Entrega, Retornos e Incidencias";
  } else if (pestana === "horarios") {
    if (tabHorarios) tabHorarios.classList.add("active");
    if (btnNuevo) {
      btnNuevo.style.display = "inline-flex";
      btnNuevo.textContent = "+ Asignar Horario de Trabajo";
    }
    if (kpiGridDelivery) kpiGridDelivery.style.display = "none";
    if (filtroEstadoPedido) filtroEstadoPedido.style.display = "none";
    cardTitle.textContent = "Horarios de Trabajo Asignados";
    inputBuscar.placeholder = "Buscar horario por repartidor, código, día o vehículo...";
    footerSchema.innerHTML = "House &amp; Ice • Control de Horarios y Turnos de Reparto";
  } else {
    if (tabZonas) tabZonas.classList.add("active");
    if (btnNuevo) {
      btnNuevo.style.display = "inline-flex";
      btnNuevo.textContent = "+ Asignar Zona a Repartidor";
    }
    if (kpiGridDelivery) kpiGridDelivery.style.display = "none";
    if (filtroEstadoPedido) filtroEstadoPedido.style.display = "none";
    cardTitle.textContent = "Zonas de Delivery Asignadas a Repartidores";
    inputBuscar.placeholder = "Buscar asignación por repartidor, código o nombre de zona...";
    footerSchema.innerHTML = "House &amp; Ice • Cobertura de Sectores y Rutas de Entrega";
  }

  actualizarBadgesYKpis();
  renderTabla();
}

function pedidoTieneIncidencia(p) {
  const est = String(p.estado_delivery || "").toUpperCase();
  const resEnt = String(p.resultado_entrega || "").toUpperCase();
  const estCob = String(p.estado_cobro || "").toUpperCase();
  if (est === "ENTREGADO") {
    return resEnt === "CON_INCIDENCIA" || estCob === "COBRADO_PARCIAL" || estCob === "NO_COBRADO";
  }
  if (est === "CANCELADO") {
    return resEnt === "CON_INCIDENCIA";
  }
  return false;
}

function pedidoAdmiteDevolucionB04(p) {
  if (!puedeDevoluciones || !p) return false;
  const estDel = String(p.estado_delivery || "").toUpperCase();
  const estFac = String(p.estado_factura || "").toUpperCase();
  const tipoNcf = String(p.tipo_ncf || "").toUpperCase();
  return (
    estDel === "ENTREGADO" &&
    estFac !== "ANULADA" &&
    (tipoNcf === "B01" || tipoNcf === "B02")
  );
}

function irADevolucionB04(facturaId, numFactura = "", tipoIncidencia = "", observaciones = "") {
  const lblInc = ETIQUETAS_INCIDENCIA[String(tipoIncidencia || "").toUpperCase()] || "Incidencia Delivery";
  const obsLimpia = String(observaciones || "").trim();
  const motivo = obsLimpia
    ? `Delivery ${numFactura} (${lblInc}): ${obsLimpia}`.slice(0, 250)
    : `Devolución por incidencia en Delivery ${numFactura} (${lblInc})`;

  const params = new URLSearchParams({
    factura_id: String(facturaId),
    motivo: motivo
  });
  window.location.href = `../Devoluciones/devoluciones.php?${params.toString()}`;
}

function actualizarBadgesYKpis() {
  if (badgeTabPedidos) badgeTabPedidos.textContent = pedidosData.length;
  if (badgeTabHorarios) badgeTabHorarios.textContent = horariosData.length;
  if (badgeTabZonas) badgeTabZonas.textContent = zonasAsignadasData.length;

  let pend = 0, cam = 0, ent = 0, ret = 0, inc = 0;
  pedidosData.forEach((p) => {
    const e = String(p.estado_delivery || "").toUpperCase();
    if (e === "PENDIENTE") pend++;
    else if (e === "EN_CAMINO") cam++;
    else if (e === "ENTREGADO") {
      ent++;
      if (p.minutos_viaje !== null && p.minutos_viaje !== undefined && Number(p.minutos_viaje) > Number(p.tiempo_promedio_min || 30)) {
        ret++;
      }
      if (pedidoTieneIncidencia(p)) {
        inc++;
      }
    } else if (e === "CANCELADO" && pedidoTieneIncidencia(p)) {
      inc++;
    }
  });

  const setEl = (id, v) => { const el = document.getElementById(id); if (el) el.textContent = v; };
  setEl("kpiValPendientes", pend);
  setEl("kpiValEnCamino", cam);
  setEl("kpiValEntregados", ent);
  setEl("kpiValRetrasos", ret);
  setEl("kpiValIncidencias", inc);
}

function filtrarDatos() {
  renderTabla(inputBuscar ? inputBuscar.value : "");
}

function renderTabla(filtro = "") {
  const q = filtro.toLowerCase().trim();
  if (pestanaActiva === "pedidos") {
    renderTablaPedidos(q);
  } else if (pestanaActiva === "horarios") {
    renderTablaHorarios(q);
  } else {
    renderTablaZonas(q);
  }
  actualizarBadgesYKpis();
}

// ============================================================================
// PESTAÑA 1: MONITOR DE PEDIDOS Y DESPACHO EN VIVO (FASES 3 Y 4)
// ============================================================================
function renderTablaPedidos(q) {
  tablaHead.innerHTML = `
    <tr>
      <th>FACTURA / FECHA</th>
      <th>CLIENTE Y DIRECCIÓN</th>
      <th>ZONA / REPARTIDOR</th>
      <th class="text-center">TIEMPOS / EFICIENCIA</th>
      <th class="text-center">ESTADO / CIERRE</th>
      <th style="text-align: right;">ACCIONES</th>
    </tr>
  `;

  const estFiltro = (filtroEstadoPedido ? filtroEstadoPedido.value : "").toUpperCase();

  const filtrados = pedidosData.filter((p) => {
    const est = String(p.estado_delivery || "").toUpperCase();
    if (estFiltro === "CON_INCIDENCIA") {
      if (!pedidoTieneIncidencia(p)) return false;
    } else if (estFiltro && est !== estFiltro) {
      return false;
    }

    if (!q) return true;
    const lblInc = (ETIQUETAS_INCIDENCIA[String(p.tipo_incidencia || "").toUpperCase()] || "").toLowerCase();
    return (
      (p.numero_factura || "").toLowerCase().includes(q) ||
      (p.ncf || "").toLowerCase().includes(q) ||
      (p.cliente_nombre || "").toLowerCase().includes(q) ||
      (p.direccion_destino || "").toLowerCase().includes(q) ||
      (p.zona_nombre || "").toLowerCase().includes(q) ||
      (p.repartidor_nombre || "").toLowerCase().includes(q) ||
      (p.repartidor_codigo || "").toLowerCase().includes(q) ||
      (p.recibido_por || "").toLowerCase().includes(q) ||
      (p.observaciones_entrega || "").toLowerCase().includes(q) ||
      lblInc.includes(q)
    );
  });

  tablaBody.innerHTML = "";

  if (filtrados.length === 0) {
    tablaBody.innerHTML = `
      <tr>
        <td colspan="6" style="text-align: center; padding: 32px; color: var(--text-muted);">
          No hay pedidos de delivery que coincidan con el filtro actual. Emite una venta con modalidad <strong>🛵 Pedido a Domicilio</strong> desde Facturación (POS).
        </td>
      </tr>
    `;
    badgeCount.textContent = "0 pedidos";
    footerCount.textContent = "Mostrando 0 pedidos de delivery";
    return;
  }

  filtrados.forEach((p) => {
    const est = String(p.estado_delivery || "PENDIENTE").toUpperCase();
    const st = ESTADOS_PEDIDO[est] || { label: est, bg: "#eadecd", color: "#5a3818" };
    const meta = Number(p.tiempo_promedio_min || 30);
    const mins = (p.minutos_viaje !== null && p.minutos_viaje !== undefined) ? Number(p.minutos_viaje) : null;

    let tiempoHtml = `<span style="font-size:0.78rem; color:#8a7b70;">Meta: ~${meta} min</span>`;
    if (est === "EN_CAMINO" && mins !== null) {
      const tarde = mins > meta;
      tiempoHtml = `
        <div style="font-size:0.78rem; font-weight:700; color:${tarde ? "#c62828" : "#1565c0"};">
          ⏱️ ${mins} min en ruta
        </div>
        <div style="font-size:0.72rem; color:#8a7b70;">Meta: ${meta} min • Salió: ${escapeHtml(p.hora_despacho_fmt || "")}</div>
      `;
    } else if (est === "ENTREGADO" && mins !== null) {
      const dif = Number((mins - meta).toFixed(1));
      const ok = dif <= 0;
      tiempoHtml = `
        <span style="display:inline-block; padding:2px 8px; border-radius:99px; font-size:0.74rem; font-weight:700; background:${ok ? "#e8f5e9" : "#ffebee"}; color:${ok ? "#2e7d32" : "#c62828"};">
          ${ok ? "🟢 A tiempo" : `🔴 Retraso +${dif}m`} (${mins}m / ${meta}m)
        </span>
        <div style="font-size:0.71rem; color:#8a7b70; margin-top:2px;">Entregó: ${escapeHtml(p.hora_entrega_fmt || "")}</div>
      `;
    } else if (est === "CANCELADO") {
      tiempoHtml = `
        <span style="display:inline-block; padding:2px 8px; border-radius:99px; font-size:0.73rem; font-weight:700; background:#ffebee; color:#c62828;">
          ↩️ Retornado al local
        </span>
        ${p.hora_entrega_fmt ? `<div style="font-size:0.71rem; color:#8a7b70; margin-top:2px;">Cierre: ${escapeHtml(p.hora_entrega_fmt)}</div>` : ""}
      `;
    } else if (est === "PENDIENTE") {
      tiempoHtml = `
        <div style="font-size:0.78rem; color:#e65100; font-weight:600;">Esperando salida</div>
        <div style="font-size:0.72rem; color:#8a7b70;">Meta zona: ${meta} min</div>
      `;
    }

    // Insignias del acta de cierre (cobro e incidencias) para entregados y retornos cancelados
    let cierreBadgesHtml = "";
    if (est === "ENTREGADO" || est === "CANCELADO") {
      const estCob = String(p.estado_cobro || "").toUpperCase();
      const resEnt = String(p.resultado_entrega || "").toUpperCase();
      const tipInc = String(p.tipo_incidencia || "").toUpperCase();
      const difCob = Number(p.diferencia_cobro || 0);

      if (est === "ENTREGADO" && estCob) {
        const lblCob = ETIQUETAS_COBRO[estCob] || estCob;
        if (estCob === "COBRADO_PARCIAL" || estCob === "NO_COBRADO") {
          const difTxt = difCob < 0 ? ` (${formatMoney(difCob)})` : "";
          cierreBadgesHtml += `<div><span class="deliv-badge-cobro-warn">💵 ${escapeHtml(lblCob)}${escapeHtml(difTxt)}</span></div>`;
        } else {
          cierreBadgesHtml += `<div><span class="deliv-badge-cobro-ok">💵 ${escapeHtml(lblCob)}</span></div>`;
        }
      }

      if (resEnt === "CON_INCIDENCIA") {
        const lblInc = ETIQUETAS_INCIDENCIA[tipInc] || "Incidencia";
        cierreBadgesHtml += `<div><span class="deliv-badge-inc">⚠️ ${escapeHtml(lblInc)}</span></div>`;
      }
    }

    let accionesHtml = `
      <button type="button" class="btn-sm btn-outline" onclick="verDetallePedido(${Number(p.id)})">
        Ver Detalle
      </button>
    `;
    if (est === "PENDIENTE") {
      accionesHtml += `
        <button type="button" class="btn-sm btn-gold" onclick="despacharPedido(${Number(p.id)}, '${escapeJs(p.numero_factura)}')">
          🛵 Despachar
        </button>
      `;
    } else if (est === "EN_CAMINO") {
      accionesHtml += `
        <button type="button" class="btn-sm btn-gold" style="background:#2e7d32; border-color:#2e7d32; color:#fff;"
                onclick="abrirModalConfirmarEntrega(${Number(p.id)})">
          ✅ Registrar Entrega
        </button>
        <button type="button" class="btn-sm btn-danger"
                onclick="abrirModalRetornoPedido(${Number(p.id)})"
                title="Accidente en ruta o rechazo total: anula factura, reingresa sanas y registra merma por rotas">
          ↩️ Retorno / Cancelar
        </button>
      `;
    } else if (pedidoAdmiteDevolucionB04(p) && pedidoTieneIncidencia(p)) {
      accionesHtml += `
        <button type="button" class="btn-sm btn-outline"
                style="border-color:#a66e2e; color:#794a15; background:#fdf8ee; font-weight:700;"
                onclick="irADevolucionB04(${Number(p.factura_id)}, '${escapeJs(p.numero_factura)}', '${escapeJs(p.tipo_incidencia || '')}', '${escapeJs(p.observaciones_entrega || '')}')"
                title="Emitir Nota de Crédito B04 parcial por las unidades devueltas o dañadas">
          🔄 Devolución B04
        </button>
      `;
    }

    const totalFmt = Number(p.monto_total || 0).toLocaleString("es-DO", {
      minimumFractionDigits: 2,
      maximumFractionDigits: 2
    });

    const tr = document.createElement("tr");
    tr.innerHTML = `
      <td style="white-space: nowrap;">
        <div style="font-weight: 800; color: #a66e2e; font-family: monospace;">${escapeHtml(p.numero_factura)}</div>
        <div style="font-size: 0.74rem; color: #5a3818; font-weight: 700;">RD$ ${totalFmt} • ${escapeHtml(p.condicion_pago)}</div>
        <div style="font-size: 0.72rem; color: #8a7b70;">${escapeHtml(p.fecha_factura_fmt || "")}</div>
      </td>
      <td>
        <div style="font-weight: 700; color: var(--text-dark);">${escapeHtml(p.cliente_nombre)}</div>
        ${p.cliente_telefono ? `<div style="font-size:0.74rem; color:#794a15; font-weight:600;">📞 ${escapeHtml(p.cliente_telefono)}</div>` : ""}
        <div style="font-size: 0.78rem; color: #555; max-width: 280px;">📍 ${escapeHtml(p.direccion_destino)}</div>
        ${p.recibido_por ? `<div style="font-size:0.72rem; color:${est === "CANCELADO" ? "#c62828" : "#2e7d32"}; margin-top:2px;">👤 ${est === "CANCELADO" ? "Estado" : "Recibió"}: <strong>${escapeHtml(p.recibido_por)}</strong></div>` : ""}
      </td>
      <td>
        <div style="font-weight: 700; color: var(--text-dark); font-size: 0.85rem;">🗺️ ${escapeHtml(p.zona_nombre)}</div>
        <div style="font-size: 0.8rem; color: #4a3b32; margin-top: 2px;">
          <strong>${escapeHtml(p.repartidor_nombre)}</strong>
          <span class="code-inline">${escapeHtml(p.repartidor_codigo)}</span>
        </div>
        <div style="font-size: 0.72rem; color: #8a7b70;">
          🛵 ${escapeHtml(p.tipo_vehiculo)}${p.placa_vehiculo ? ` [${escapeHtml(p.placa_vehiculo)}]` : ""}
        </div>
      </td>
      <td class="text-center">${tiempoHtml}</td>
      <td class="text-center" style="white-space: nowrap;">
        <span class="badge" style="background:${st.bg}; color:${st.color}; font-weight:800; padding:4px 9px; border-radius:99px;">
          ${escapeHtml(st.label)}
        </span>
        <div style="font-size: 0.7rem; color: #8a7b70; margin-top: 3px;">Fac: ${escapeHtml(p.estado_factura)}</div>
        ${cierreBadgesHtml}
      </td>
      <td style="text-align: right; white-space: nowrap;">
        <div class="action-btns">${accionesHtml}</div>
      </td>
    `;
    tablaBody.appendChild(tr);
  });

  badgeCount.textContent = `${filtrados.length} pedidos`;
  footerCount.textContent = `Mostrando ${filtrados.length} de ${pedidosData.length} pedidos de delivery`;
}

async function despacharPedido(pedidoId, numFactura) {
  const confirmado = typeof confirmarAccionSistema === "function"
    ? await confirmarAccionSistema({
      titulo: "¿Despachar Pedido?",
      mensaje: `¿Confirmas la salida del motorista para ${numFactura}?\n\nEl pedido pasará a EN_CAMINO y la factura quedará bloqueada en EN_TRANSITO.`,
      textoConfirmar: "Sí, Despachar",
      textoCancelar: "Cancelar"
    })
    : true;

  if (!confirmado) return;

  const fd = new FormData();
  fd.append("action", "despachar_pedido");
  fd.append("pedido_id", pedidoId);

  try {
    const res = await fetch("procesar_delivery.php", { method: "POST", body: fd });
    const data = await res.json();
    if (data.status === "success") {
      if (Array.isArray(data.pedidos)) pedidosData = data.pedidos;
      showToast(data.message || "Pedido despachado.");
      renderTabla(inputBuscar ? inputBuscar.value : "");
    } else {
      showToast(data.message || "No se pudo despachar el pedido.", true);
    }
  } catch (err) {
    showToast("Error de conexión al despachar el pedido.", true);
  }
}

// ============================================================================
// ACTA DETALLADA DE CIERRE DE ENTREGA (COBRO, RECEPTOR E INCIDENCIAS)
// ============================================================================
function marcarPedidoEntregado(pedidoId) {
  abrirModalConfirmarEntrega(pedidoId);
}

function abrirModalConfirmarEntrega(pedidoId) {
  const p = pedidosData.find((x) => Number(x.id) === Number(pedidoId));
  if (!p) {
    showToast("No se encontró el pedido seleccionado.", true);
    return;
  }

  pedidoEntregaActual = p;
  const totalFac = Number(p.monto_total || 0);
  const cond = String(p.condicion_pago || "CONTADO").toUpperCase();
  const metodos = String(p.metodos_pago_resumen || "").toUpperCase();

  document.getElementById("formConfirmarEntrega")?.reset();
  document.getElementById("entPedidoId").value = String(p.id);
  document.getElementById("entTituloModal").textContent = `✅ Cierre de Entrega • ${p.numero_factura}`;
  document.getElementById("entSubtituloModal").textContent = `Motorista: ${p.repartidor_nombre} (${p.repartidor_codigo}) • Zona: ${p.zona_nombre}`;

  const resumenBox = document.getElementById("entResumenPedidoBox");
  resumenBox.innerHTML = `
    <div style="display:grid; grid-template-columns:1fr 1fr; gap:6px;">
      <div><strong>Cliente:</strong> ${escapeHtml(p.cliente_nombre)}</div>
      <div><strong>Total Factura:</strong> <span style="font-family:monospace; font-weight:800; color:#5a3818;">${formatMoney(totalFac)}</span></div>
      <div><strong>Condición / Pago:</strong> ${escapeHtml(cond)}${metodos ? ` (${escapeHtml(metodos)})` : ""}</div>
      <div><strong>Despachado:</strong> ${escapeHtml(p.hora_despacho_fmt || "Recién despachado")}</div>
      <div style="grid-column:1 / -1;"><strong>Dirección:</strong> ${escapeHtml(p.direccion_destino)}</div>
    </div>
  `;

  const inpRec = document.getElementById("entRecibidoPor");
  const nomCli = String(p.cliente_nombre || "").trim();
  inpRec.value = (nomCli && nomCli.toLowerCase() !== "consumidor final") ? nomCli : "";

  const selCobro = document.getElementById("entEstadoCobro");
  const tieneEfectivo = metodos.includes("EFECTIVO");
  const tieneElectronico = /(TARJETA|TRANSFERENCIA|CHEQUE|SALDO_FAVOR)/.test(metodos);

  if (cond === "CREDITO") {
    selCobro.value = "CREDITO_CXC";
  } else if (tieneElectronico && !tieneEfectivo) {
    selCobro.value = "PAGADO_EN_CAJA";
  } else {
    selCobro.value = "COBRADO_COMPLETO";
  }

  document.getElementById("entMontoCobrado").value = totalFac.toFixed(2);
  document.getElementById("entResultadoEntrega").value = "CONFORME";
  document.getElementById("entTipoIncidencia").value = "PRODUCTO_DANADO";
  document.getElementById("entObservaciones").value = "";

  alCambiarEstadoCobroEntrega(true);
  alCambiarResultadoEntrega();

  document.getElementById("modalConfirmarEntrega")?.classList.add("open");
  setTimeout(() => inpRec?.focus(), 60);
}

function cerrarModalConfirmarEntrega() {
  document.getElementById("modalConfirmarEntrega")?.classList.remove("open");
  pedidoEntregaActual = null;
}

function usarNombreClienteReceptor() {
  if (!pedidoEntregaActual) return;
  const inp = document.getElementById("entRecibidoPor");
  if (inp) {
    inp.value = pedidoEntregaActual.cliente_nombre || "Cliente";
    inp.focus();
  }
}

function alCambiarEstadoCobroEntrega(esInicial = false) {
  const estado = document.getElementById("entEstadoCobro")?.value || "COBRADO_COMPLETO";
  const grpMonto = document.getElementById("grupoEntMontoCobrado");
  const inpMonto = document.getElementById("entMontoCobrado");
  const totalFac = Number(pedidoEntregaActual?.monto_total || 0);

  const requiereMonto = (estado === "COBRADO_COMPLETO" || estado === "COBRADO_PARCIAL");
  if (grpMonto) grpMonto.style.display = requiereMonto ? "" : "none";
  if (inpMonto) {
    inpMonto.required = requiereMonto;
    if (estado === "COBRADO_COMPLETO") {
      if (esInicial || parseFloat(inpMonto.value || "0") < totalFac) {
        inpMonto.value = totalFac.toFixed(2);
      }
    } else if (estado === "COBRADO_PARCIAL") {
      if (parseFloat(inpMonto.value || "0") >= totalFac || parseFloat(inpMonto.value || "0") <= 0) {
        inpMonto.value = "";
      }
    } else {
      inpMonto.value = "0.00";
    }
  }

  if (!esInicial && (estado === "COBRADO_PARCIAL" || estado === "NO_COBRADO")) {
    const selRes = document.getElementById("entResultadoEntrega");
    const selInc = document.getElementById("entTipoIncidencia");
    if (selRes && selRes.value !== "CON_INCIDENCIA") {
      selRes.value = "CON_INCIDENCIA";
      if (selInc) selInc.value = "DIFERENCIA_PAGO";
      alCambiarResultadoEntrega();
    }
  }

  actualizarRequisitosObservacionesEntrega();
  actualizarDiferenciaCobroEntrega();
}

function actualizarDiferenciaCobroEntrega() {
  const box = document.getElementById("entDiferenciaCobroInfo");
  if (!box || !pedidoEntregaActual) return;

  const estado = document.getElementById("entEstadoCobro")?.value || "COBRADO_COMPLETO";
  const totalFac = Number(pedidoEntregaActual.monto_total || 0);
  const cobrado = parseFloat(document.getElementById("entMontoCobrado")?.value || "0") || 0;

  if (estado === "PAGADO_EN_CAJA") {
    box.style.display = "block";
    box.style.background = "#e3f2fd";
    box.style.color = "#1565c0";
    box.textContent = "ℹ️ Pedido prepagado en caja/banco. No había dinero pendiente por cobrar en puerta.";
    return;
  }
  if (estado === "CREDITO_CXC") {
    box.style.display = "block";
    box.style.background = "#e3f2fd";
    box.style.color = "#1565c0";
    box.textContent = `ℹ️ Factura a Crédito (${formatMoney(totalFac)} cargado a Cuentas por Cobrar).`;
    return;
  }
  if (estado === "NO_COBRADO") {
    box.style.display = "block";
    box.style.background = "#ffebee";
    box.style.color = "#c62828";
    box.textContent = `⚠️ Pendiente sin cobrar en entrega: -${formatMoney(totalFac)}. Explica el motivo en observaciones.`;
    return;
  }

  const dif = Number((cobrado - totalFac).toFixed(2));
  box.style.display = "block";

  if (estado === "COBRADO_COMPLETO") {
    if (dif < -0.009) {
      box.style.background = "#ffebee";
      box.style.color = "#c62828";
      box.textContent = `⚠️ Faltan ${formatMoney(Math.abs(dif))} respecto al total. Cambia a "Cobrado Parcial" si no se recibió completo.`;
    } else if (dif > 0.009) {
      box.style.background = "#edf7ed";
      box.style.color = "#1b5e20";
      box.textContent = `✅ Cobro completo. Cliente pagó con ${formatMoney(cobrado)} (devuelta / excedente: ${formatMoney(dif)}).`;
    } else {
      box.style.background = "#edf7ed";
      box.style.color = "#1b5e20";
      box.textContent = `✅ Monto exacto verificado (${formatMoney(totalFac)}).`;
    }
  } else {
    if (cobrado <= 0 || cobrado >= totalFac) {
      box.style.background = "#fff3e0";
      box.style.color = "#b25e09";
      box.textContent = `Ingresa un monto mayor a RD$ 0.00 y menor a ${formatMoney(totalFac)}.`;
    } else {
      box.style.background = "#ffebee";
      box.style.color = "#c62828";
      box.textContent = `⚠️ Diferencia / Faltante reportado: -${formatMoney(totalFac - cobrado)} (recibido ${formatMoney(cobrado)} de ${formatMoney(totalFac)}).`;
    }
  }
}

function alCambiarResultadoEntrega() {
  const res = document.getElementById("entResultadoEntrega")?.value || "CONFORME";
  const grpInc = document.getElementById("grupoEntTipoIncidencia");
  if (grpInc) {
    grpInc.style.display = (res === "CON_INCIDENCIA") ? "" : "none";
  }
  actualizarRequisitosObservacionesEntrega();
}

function actualizarRequisitosObservacionesEntrega() {
  const res = document.getElementById("entResultadoEntrega")?.value || "CONFORME";
  const cobro = document.getElementById("entEstadoCobro")?.value || "COBRADO_COMPLETO";
  const obligatorio = (res === "CON_INCIDENCIA" || cobro === "COBRADO_PARCIAL" || cobro === "NO_COBRADO");

  const txt = document.getElementById("entObservaciones");
  const badge = document.getElementById("entObsRequeridoBadge");
  if (txt) txt.required = obligatorio;
  if (badge) {
    badge.textContent = obligatorio ? "Obligatorio (mín. 8 caracteres)" : "Opcional";
    badge.style.color = obligatorio ? "#c62828" : "#7a6b5d";
  }
}

function agregarObservacionRapidaEntrega(texto) {
  const txt = document.getElementById("entObservaciones");
  if (!txt) return;
  const actual = txt.value.trim();
  txt.value = actual ? `${actual} ${texto}` : texto;
  txt.focus();
}

async function enviarConfirmacionEntrega(e) {
  e.preventDefault();
  if (!pedidoEntregaActual) return;

  const pedidoId = parseInt(document.getElementById("entPedidoId").value || "0", 10);
  const recibidoPor = document.getElementById("entRecibidoPor").value.trim();
  const estadoCobro = document.getElementById("entEstadoCobro").value;
  const montoCobrado = parseFloat(document.getElementById("entMontoCobrado").value || "0") || 0;
  const resultadoEntrega = document.getElementById("entResultadoEntrega").value;
  const tipoIncidencia = (resultadoEntrega === "CON_INCIDENCIA")
    ? document.getElementById("entTipoIncidencia").value
    : "NINGUNA";
  const observaciones = document.getElementById("entObservaciones").value.trim();
  const totalFac = Number(pedidoEntregaActual.monto_total || 0);

  if (recibidoPor.length < 2) {
    showToast("Indica quién recibió el pedido.", true);
    return;
  }
  if (estadoCobro === "COBRADO_COMPLETO" && montoCobrado + 0.01 < totalFac) {
    showToast("El monto cobrado es menor al total. Selecciona 'Cobrado Parcial' y explica la diferencia.", true);
    return;
  }
  if (estadoCobro === "COBRADO_PARCIAL" && (montoCobrado <= 0 || montoCobrado >= totalFac)) {
    showToast("Para 'Cobrado Parcial', indica un monto mayor a 0 y menor al total de la factura.", true);
    return;
  }
  if ((resultadoEntrega === "CON_INCIDENCIA" || estadoCobro === "COBRADO_PARCIAL" || estadoCobro === "NO_COBRADO") && observaciones.length < 8) {
    showToast("Detalla el inconveniente o la diferencia de pago en observaciones (mínimo 8 caracteres).", true);
    document.getElementById("entObservaciones")?.focus();
    return;
  }

  const btn = document.getElementById("btnConfirmarEntregaFinal");
  const txtOrig = btn.textContent;
  btn.disabled = true;
  btn.textContent = "Guardando acta...";

  const fd = new FormData();
  fd.append("action", "marcar_entregado");
  fd.append("pedido_id", String(pedidoId));
  fd.append("recibido_por", recibidoPor);
  fd.append("estado_cobro", estadoCobro);
  fd.append("monto_cobrado", montoCobrado.toFixed(2));
  fd.append("resultado_entrega", resultadoEntrega);
  fd.append("tipo_incidencia", tipoIncidencia);
  fd.append("observaciones_entrega", observaciones);

  try {
    const res = await fetch("procesar_delivery.php", { method: "POST", body: fd });
    const data = await res.json();
    if (data.status === "success") {
      if (Array.isArray(data.pedidos)) pedidosData = data.pedidos;
      cerrarModalConfirmarEntrega();
      showToast(data.message || "Entrega cerrada correctamente.");
      renderTabla(inputBuscar ? inputBuscar.value : "");
    } else {
      showToast(data.message || "No se pudo cerrar la entrega.", true);
    }
  } catch (err) {
    showToast("Error de conexión al confirmar la entrega.", true);
  } finally {
    btn.disabled = false;
    btn.textContent = txtOrig;
  }
}

// ============================================================================
// MODAL RETORNO FALLIDO / CANCELAR EN RUTA (SANAS VS. ROTAS + PIN SUPERVISOR)
// ============================================================================
async function abrirModalRetornoPedido(pedidoId) {
  const p = pedidosData.find((x) => Number(x.id) === Number(pedidoId));
  if (!p) {
    showToast("No se encontró el pedido seleccionado.", true);
    return;
  }

  pedidoRetornoActual = p;
  retornoItemsEstado = [];

  document.getElementById("formRetornoPedido")?.reset();
  document.getElementById("retPedidoId").value = String(p.id);
  document.getElementById("retTituloModal").textContent = `↩️ Retorno / Cancelar en Ruta • ${p.numero_factura}`;
  document.getElementById("retSubtituloModal").textContent = `Motorista: ${p.repartidor_nombre} (${p.repartidor_codigo}) • Zona: ${p.zona_nombre}`;

  const resumenBox = document.getElementById("retResumenPedidoBox");
  resumenBox.innerHTML = `
    <div style="display:grid; grid-template-columns:1fr 1fr; gap:6px;">
      <div><strong>Cliente:</strong> ${escapeHtml(p.cliente_nombre)}</div>
      <div><strong>Total Factura:</strong> <span style="font-family:monospace; font-weight:800; color:#b71c1c;">${formatMoney(p.monto_total)}</span> (${escapeHtml(p.condicion_pago)})</div>
      <div style="grid-column:1 / -1;"><strong>Dirección:</strong> ${escapeHtml(p.direccion_destino)}</div>
    </div>
  `;

  const tbody = document.getElementById("retTablaProductosBody");
  tbody.innerHTML = '<tr><td colspan="4" style="text-align:center; padding:16px; color:#888;">Cargando artículos despachados...</td></tr>';
  document.getElementById("retResumenUnidades").innerHTML = "<span>Consultando artículos...</span>";
  document.getElementById("modalRetornoPedido")?.classList.add("open");

  try {
    const res = await fetch(`procesar_delivery.php?action=detalle_pedido&pedido_id=${encodeURIComponent(pedidoId)}`);
    const data = await res.json();
    if (data.status !== "success" || !Array.isArray(data.detalles)) {
      tbody.innerHTML = `<tr><td colspan="4" style="text-align:center; padding:16px; color:#c62828;">${escapeHtml(data.message || "No se pudieron cargar los productos.")}</td></tr>`;
      return;
    }

    retornoItemsEstado = data.detalles.map((d) => ({
      producto_maestro_id: Number(d.producto_maestro_id || 0),
      sku: d.sku || "",
      producto_nombre: d.producto_nombre || "",
      presentacion: d.presentacion || "Unidad Base (x1)",
      cantidad_unidades: Number(d.cantidad_unidades || 0),
      cantidad_danada: 0
    }));

    renderTablaRetornoProductos();
  } catch (err) {
    tbody.innerHTML = '<tr><td colspan="4" style="text-align:center; padding:16px; color:#c62828;">Error de red al consultar artículos del pedido.</td></tr>';
  }
}

function cerrarModalRetornoPedido() {
  document.getElementById("modalRetornoPedido")?.classList.remove("open");
  pedidoRetornoActual = null;
  retornoItemsEstado = [];
}

function renderTablaRetornoProductos() {
  const tbody = document.getElementById("retTablaProductosBody");
  if (!tbody) return;

  if (!retornoItemsEstado.length) {
    tbody.innerHTML = '<tr><td colspan="4" style="text-align:center; padding:16px; color:#888;">Sin productos registrados en esta factura.</td></tr>';
    actualizarResumenRetorno();
    return;
  }

  tbody.innerHTML = retornoItemsEstado.map((it, idx) => {
    const sanas = Math.max(0, it.cantidad_unidades - it.cantidad_danada);
    return `
      <tr style="${it.cantidad_danada > 0 ? "background:#fff8f7;" : ""}">
        <td>
          <strong>${escapeHtml(it.sku)}</strong> — ${escapeHtml(it.producto_nombre)}
          <div style="font-size:0.72rem; color:#7a6b5d;">${escapeHtml(it.presentacion)}</div>
        </td>
        <td style="text-align:center; font-family:monospace; font-weight:700;">${it.cantidad_unidades} uds.</td>
        <td style="text-align:center;">
          <div style="display:inline-flex; align-items:center; gap:4px;">
            <button type="button" class="btn-sm btn-outline" style="padding:2px 7px;" onclick="ajustarDanadasRetorno(${idx}, -1)">−</button>
            <input type="number" min="0" max="${it.cantidad_unidades}" step="1" value="${it.cantidad_danada}"
                   style="width:52px; height:28px; text-align:center; font-family:monospace; font-weight:800; border:1px solid #d4c4b0; border-radius:5px;"
                   oninput="fijarDanadasRetorno(${idx}, this.value)" />
            <button type="button" class="btn-sm btn-outline" style="padding:2px 7px;" onclick="ajustarDanadasRetorno(${idx}, 1)">+</button>
          </div>
        </td>
        <td style="text-align:center; font-family:monospace; font-weight:800; color:${sanas > 0 ? "#2e7d32" : "#8a7b70"};">
          +${sanas} uds.
        </td>
      </tr>
    `;
  }).join("");

  actualizarResumenRetorno();
}

function ajustarDanadasRetorno(idx, delta) {
  const it = retornoItemsEstado[idx];
  if (!it) return;
  it.cantidad_danada = Math.max(0, Math.min(it.cantidad_unidades, it.cantidad_danada + delta));
  renderTablaRetornoProductos();
}

function fijarDanadasRetorno(idx, val) {
  const it = retornoItemsEstado[idx];
  if (!it) return;
  let num = parseInt(val, 10);
  if (isNaN(num) || num < 0) num = 0;
  if (num > it.cantidad_unidades) num = it.cantidad_unidades;
  it.cantidad_danada = num;
  actualizarResumenRetorno();

  const filas = document.querySelectorAll("#retTablaProductosBody tr");
  if (filas[idx]) {
    const sanas = Math.max(0, it.cantidad_unidades - num);
    const lastTd = filas[idx].querySelector("td:last-child");
    if (lastTd) {
      lastTd.textContent = `+${sanas} uds.`;
      lastTd.style.color = sanas > 0 ? "#2e7d32" : "#8a7b70";
    }
  }
}

function marcarTodasRetorno(todasRotas) {
  retornoItemsEstado.forEach((it) => {
    it.cantidad_danada = todasRotas ? it.cantidad_unidades : 0;
  });
  renderTablaRetornoProductos();
}

function actualizarResumenRetorno() {
  const el = document.getElementById("retResumenUnidades");
  if (!el) return;
  const totDesp = retornoItemsEstado.reduce((acc, it) => acc + it.cantidad_unidades, 0);
  const totRotas = retornoItemsEstado.reduce((acc, it) => acc + it.cantidad_danada, 0);
  const totSanas = Math.max(0, totDesp - totRotas);

  el.innerHTML = `
    <span style="color:#2e7d32;">✅ Reingresan sanas al stock: <strong>+${totSanas} uds.</strong></span>
    <span style="color:${totRotas > 0 ? "#c62828" : "#7a6b5d"};">💥 Baja por Merma / Rotura: <strong>${totRotas} uds.</strong></span>
  `;
}

function agregarObsRetorno(texto) {
  const txt = document.getElementById("retObservaciones");
  if (!txt) return;
  const actual = txt.value.trim();
  txt.value = actual ? `${actual} ${texto}` : texto;
  txt.focus();
}

async function enviarRetornoPedido(e) {
  e.preventDefault();
  if (procesandoRetorno || !pedidoRetornoActual) return;

  const pedidoId = parseInt(document.getElementById("retPedidoId").value || "0", 10);
  const tipoInc = document.getElementById("retTipoIncidencia").value;
  const obs = document.getElementById("retObservaciones").value.trim();
  const supId = document.getElementById("retSupervisorId").value.trim();
  const pin = document.getElementById("retPinSupervisor").value.trim();

  if (obs.length < 8) {
    showToast("Detalla qué ocurrió en el recorrido (mínimo 8 caracteres).", true);
    document.getElementById("retObservaciones")?.focus();
    return;
  }
  if (!supId || !/^\d{4,6}$/.test(pin)) {
    showToast("Selecciona un supervisor e ingresa un PIN válido de 4 a 6 dígitos.", true);
    return;
  }

  const danadosPayload = retornoItemsEstado
    .filter((it) => it.cantidad_danada > 0)
    .map((it) => ({
      producto_maestro_id: it.producto_maestro_id,
      cantidad_danada: it.cantidad_danada
    }));

  const btn = document.getElementById("btnConfirmarRetornoFinal");
  const txtOrig = btn.textContent;
  procesandoRetorno = true;
  btn.disabled = true;
  btn.textContent = "Procesando retorno...";

  const fd = new FormData();
  fd.append("action", "cancelar_retorno_pedido");
  fd.append("pedido_id", String(pedidoId));
  fd.append("tipo_incidencia", tipoInc);
  fd.append("observaciones_entrega", obs);
  fd.append("supervisor_id", supId);
  fd.append("pin_supervisor", pin);
  fd.append("danados_json", JSON.stringify(danadosPayload));

  try {
    const res = await fetch("procesar_delivery.php", { method: "POST", body: fd });
    const data = await res.json();
    if (data.status === "success") {
      if (Array.isArray(data.pedidos)) pedidosData = data.pedidos;
      cerrarModalRetornoPedido();
      showToast(data.message || "Retorno procesado e inventario actualizado.");
      renderTabla(inputBuscar ? inputBuscar.value : "");
    } else {
      showToast(data.message || "No se pudo procesar el retorno.", true);
    }
  } catch (err) {
    showToast("Error de conexión al procesar el retorno.", true);
  } finally {
    procesandoRetorno = false;
    btn.disabled = false;
    btn.textContent = txtOrig;
  }
}

async function verDetallePedido(pedidoId) {
  const modal = document.getElementById("modalDetallePedido");
  const tit = document.getElementById("detPedTitulo");
  const sub = document.getElementById("detPedSub");
  const body = document.getElementById("detPedBody");
  const footer = document.getElementById("detPedFooter");

  tit.textContent = "Detalle del Pedido Delivery";
  sub.textContent = "Consultando hoja de ruta...";
  body.innerHTML = '<p style="color:#888;">Cargando información...</p>';
  if (footer) {
    footer.innerHTML = '<button type="button" class="btn btn-secondary" onclick="cerrarModalDetallePedido()">Cerrar</button>';
  }
  modal.classList.add("open");

  try {
    const res = await fetch(`procesar_delivery.php?action=detalle_pedido&pedido_id=${encodeURIComponent(pedidoId)}`);
    const data = await res.json();
    if (data.status !== "success" || !data.pedido) {
      body.innerHTML = `<p style="color:#c62828;">${escapeHtml(data.message || "Error al consultar detalle.")}</p>`;
      return;
    }

    const p = data.pedido;
    const dets = Array.isArray(data.detalles) ? data.detalles : [];
    const estDel = String(p.estado_delivery || "").toUpperCase();
    tit.textContent = `Pedido • ${p.numero_factura} (${p.ncf})`;
    sub.textContent = `Estado Delivery: ${p.estado_delivery} • Factura: ${p.estado_factura}`;

    let actaHtml = "";
    if (estDel === "ENTREGADO" || (estDel === "CANCELADO" && (p.observaciones_entrega || p.tipo_incidencia))) {
      const resEnt = String(p.resultado_entrega || "CONFORME").toUpperCase();
      const tipInc = String(p.tipo_incidencia || "NINGUNA").toUpperCase();
      const estCob = String(p.estado_cobro || "").toUpperCase();
      const montoCob = Number(p.monto_cobrado || 0);
      const difCob = Number(p.diferencia_cobro || 0);
      const esCancel = estDel === "CANCELADO";
      const esInc = (esCancel || resEnt === "CON_INCIDENCIA" || estCob === "COBRADO_PARCIAL" || estCob === "NO_COBRADO");

      const bgActa = esCancel ? "#ffebee" : (esInc ? "#fff8eb" : "#edf7ed");
      const bdActa = esCancel ? "#ef9a9a" : (esInc ? "#ffcc80" : "#b7dfb9");
      const clrTit = esCancel ? "#b71c1c" : (esInc ? "#b25e09" : "#1b5e20");
      const tituloActa = esCancel
        ? "↩️ Acta de Retorno Fallido / Cancelación en Ruta"
        : "📋 Acta de Cierre de Entrega";
      const lblRes = esCancel
        ? `❌ Retornado al local (${ETIQUETAS_INCIDENCIA[tipInc] || tipInc})`
        : (resEnt === "CON_INCIDENCIA"
          ? `⚠️ Con Incidencia (${ETIQUETAS_INCIDENCIA[tipInc] || tipInc})`
          : "✅ Entrega Conforme (Sin novedades)");
      const lblCob = estCob ? (ETIQUETAS_COBRO[estCob] || estCob) : "No registrado (entrega previa)";

      const montoDetalle = (!esCancel && (estCob === "COBRADO_COMPLETO" || estCob === "COBRADO_PARCIAL"))
        ? ` • <strong>Recibido:</strong> ${formatMoney(montoCob)}${difCob !== 0 ? ` • <strong>Diferencia:</strong> <span style="color:${difCob < 0 ? "#c62828" : "#1b5e20"};">${formatMoney(difCob)}</span>` : ""}`
        : (!esCancel && estCob === "NO_COBRADO" ? ` • <strong style="color:#c62828;">Pendiente: ${formatMoney(difCob)}</strong>` : "");

      actaHtml = `
        <div style="background:${bgActa}; border:1px solid ${bdActa}; border-radius:8px; padding:12px 14px; margin-bottom:14px; font-size:0.85rem;">
          <div style="font-weight:800; color:${clrTit}; margin-bottom:6px;">${tituloActa}</div>
          <div style="display:grid; grid-template-columns:1fr 1fr; gap:6px;">
            <div><strong>Resultado:</strong> ${escapeHtml(lblRes)}</div>
            <div><strong>${esCancel ? "Resolución" : "Recibido por"}:</strong> ${escapeHtml(p.recibido_por || "No especificado")}</div>
            ${!esCancel ? `<div style="grid-column:1 / -1;"><strong>Verificación de cobro:</strong> ${escapeHtml(lblCob)}${montoDetalle}</div>` : ""}
            ${p.usuario_cierre_nombre ? `<div><strong>Registrado por:</strong> ${escapeHtml(p.usuario_cierre_nombre)}</div>` : ""}
            ${p.hora_entrega_fmt ? `<div><strong>Fecha cierre:</strong> ${escapeHtml(p.hora_entrega_fmt)}</div>` : ""}
            <div style="grid-column:1 / -1;"><strong>Observaciones:</strong> ${escapeHtml(p.observaciones_entrega || "Sin observaciones adicionales.")}</div>
          </div>
        </div>
      `;
    }

    const filas = dets.map((d) => `
      <tr>
        <td><strong>${escapeHtml(d.sku)}</strong> — ${escapeHtml(d.producto_nombre)}</td>
        <td>${escapeHtml(d.presentacion)}</td>
        <td style="text-align:center;"><strong>${d.cantidad_presentacion}</strong> (${d.cantidad_unidades} uds.)</td>
        <td style="text-align:right; font-family:monospace;">RD$ ${Number(d.monto_total || 0).toFixed(2)}</td>
      </tr>
    `).join("");

    body.innerHTML = `
      <div style="display:grid; grid-template-columns:1fr 1fr; gap:10px; background:#faf7f2; border:1px solid #e7dcc8; border-radius:8px; padding:12px 14px; margin-bottom:14px; font-size:0.86rem;">
        <div><strong>Cliente:</strong> ${escapeHtml(p.cliente_nombre)}</div>
        <div><strong>Teléfono:</strong> ${escapeHtml(p.cliente_telefono)}</div>
        <div style="grid-column:1 / -1;"><strong>Dirección de Entrega:</strong> ${escapeHtml(p.direccion_destino)}</div>
        <div><strong>Zona / Tarifa:</strong> ${escapeHtml(p.zona_nombre)} (RD$ ${Number(p.tarifa_envio || 0).toFixed(2)})</div>
        <div><strong>Tiempo Meta:</strong> ${Number(p.tiempo_promedio_min || 30)} minutos</div>
        <div><strong>Motorista:</strong> ${escapeHtml(p.repartidor_nombre)} (${escapeHtml(p.repartidor_codigo)})</div>
        <div><strong>Vehículo:</strong> ${escapeHtml(p.tipo_vehiculo)} ${p.placa_vehiculo ? `[${escapeHtml(p.placa_vehiculo)}]` : ""}</div>
        <div><strong>Hora Despacho:</strong> ${escapeHtml(p.hora_despacho_fmt || "Pendiente")}</div>
        <div><strong>Hora Cierre:</strong> ${escapeHtml(p.hora_entrega_fmt || "Pendiente")}</div>
        <div><strong>Total Factura:</strong> <strong>RD$ ${Number(p.monto_total || 0).toFixed(2)}</strong> (${escapeHtml(p.condicion_pago)}${p.metodos_pago_resumen ? ` • ${escapeHtml(p.metodos_pago_resumen)}` : ""})</div>
        <div><strong>Tiempo Real:</strong> ${p.minutos_viaje !== null ? `<strong>${p.minutos_viaje} min</strong>` : "—"}</div>
      </div>

      ${actaHtml}

      <table class="carrito-reglas-table">
        <thead>
          <tr>
            <th>Producto</th>
            <th>Empaque</th>
            <th style="text-align:center;">Cantidad</th>
            <th style="text-align:right;">Total Línea</th>
          </tr>
        </thead>
        <tbody>
          ${filas || '<tr><td colspan="4" style="text-align:center; padding:16px; color:#888;">Sin líneas registradas.</td></tr>'}
        </tbody>
      </table>
    `;

    if (footer && pedidoAdmiteDevolucionB04(p)) {
      footer.innerHTML = `
        <button type="button" class="btn btn-gold"
                onclick="irADevolucionB04(${Number(p.factura_id)}, '${escapeJs(p.numero_factura)}', '${escapeJs(p.tipo_incidencia || '')}', '${escapeJs(p.observaciones_entrega || '')}')">
          🔄 Emitir Devolución Parcial (B04)
        </button>
        <button type="button" class="btn btn-secondary" onclick="cerrarModalDetallePedido()">Cerrar</button>
      `;
    }
  } catch (err) {
    body.innerHTML = '<p style="color:#c62828;">Error de conexión al consultar detalle del pedido.</p>';
  }
}

function cerrarModalDetallePedido() {
  const modal = document.getElementById("modalDetallePedido");
  if (modal) modal.classList.remove("open");
}

// ============================================================================
// PESTAÑA 2 Y 3: HORARIOS DE TRABAJO Y ZONAS DE DELIVERY (PARAMETRIZACIÓN)
// ============================================================================
function renderTablaHorarios(q) {
  tablaHead.innerHTML = `
    <tr>
      <th>REPARTIDOR / EMPLEADO</th>
      <th>VEHÍCULO / ESTADO</th>
      <th>DÍAS DE LA SEMANA</th>
      <th class="text-center">HORA DE INICIO</th>
      <th class="text-center">HORA DE FIN</th>
      <th style="text-align: right;">ACCIONES</th>
    </tr>
  `;

  // Agrupar filas de ventas.repartidor_horarios por (repartidor_id, hora_inicio, hora_fin)
  const gruposMap = new Map();
  horariosData.forEach((item) => {
    const key = `${item.repartidor_id}|${item.hora_inicio}|${item.hora_fin}`;
    if (!gruposMap.has(key)) {
      gruposMap.set(key, {
        repartidor_id: item.repartidor_id,
        nombre_razon_social: item.nombre_razon_social || "",
        codigo_empleado: item.codigo_empleado || "",
        tipo_vehiculo: item.tipo_vehiculo || "",
        placa_vehiculo: item.placa_vehiculo || "",
        estado_logistico: item.estado_logistico || "BASE",
        hora_inicio: item.hora_inicio || "",
        hora_fin: item.hora_fin || "",
        dias: [],
      });
    }
    const diaNum = Number(item.dia_semana);
    if (!gruposMap.get(key).dias.includes(diaNum)) {
      gruposMap.get(key).dias.push(diaNum);
    }
  });

  const gruposTodos = Array.from(gruposMap.values());
  gruposTodos.forEach((g) => g.dias.sort((a, b) => a - b));
  gruposTodos.sort((a, b) => a.nombre_razon_social.localeCompare(b.nombre_razon_social) || a.hora_inicio.localeCompare(b.hora_inicio));

  const filtrados = gruposTodos.filter((g) => {
    if (!q) return true;
    const diasNombres = g.dias.map((d) => DIAS_SEMANA[d] || "").join(" ");
    const txt = `${g.nombre_razon_social} ${g.codigo_empleado} ${g.tipo_vehiculo} ${g.placa_vehiculo} ${diasNombres} ${g.hora_inicio} ${g.hora_fin}`.toLowerCase();
    return txt.includes(q);
  });

  tablaBody.innerHTML = "";
  if (filtrados.length === 0) {
    tablaBody.innerHTML = `<tr><td colspan="6" style="text-align:center; padding:30px; color:var(--text-muted);">No hay horarios asignados.</td></tr>`;
    badgeCount.textContent = "0 horarios";
    footerCount.textContent = "Mostrando 0 horarios de trabajo";
    return;
  }

  filtrados.forEach((g) => {
    const diasCsv = g.dias.join(",");
    const diasChipsHtml = g.dias
      .map((d) => `<span class="deliv-zone-chip">${escapeHtml(DIAS_SEMANA[d] || `Día ${d}`)}</span>`)
      .join("");

    const tr = document.createElement("tr");
    tr.innerHTML = `
      <td>
        <div style="font-weight:700; color:var(--text-dark);">${escapeHtml(g.nombre_razon_social)}</div>
        <div style="font-size:0.78rem; color:var(--text-muted);"><span class="code-inline">${escapeHtml(g.codigo_empleado)}</span></div>
      </td>
      <td>
        <div style="font-weight:600; font-size:0.85rem;">🛵 ${escapeHtml(g.tipo_vehiculo || "SIN VEHÍCULO")} ${g.placa_vehiculo ? `<span class="code-inline">[${escapeHtml(g.placa_vehiculo)}]</span>` : ""}</div>
        <div style="font-size:0.75rem; color:var(--text-muted);">Estado: <strong>${escapeHtml(g.estado_logistico)}</strong></div>
      </td>
      <td>
        <div style="display:flex; flex-wrap:wrap; gap:2px;">${diasChipsHtml}</div>
      </td>
      <td class="text-center"><span class="code-inline" style="font-weight:600;">🕒 ${escapeHtml(g.hora_inicio)}</span></td>
      <td class="text-center"><span class="code-inline" style="font-weight:600;">🏁 ${escapeHtml(g.hora_fin)}</span></td>
      <td style="text-align:right; white-space:nowrap;">
        <div class="action-btns">
          <button type="button" class="link-edit" onclick="abrirEditarHorario('${escapeJs(g.repartidor_id)}', '${diasCsv}', '${escapeJs(g.hora_inicio)}', '${escapeJs(g.hora_fin)}')">Editar</button>
          <button type="button" class="btn-sm btn-danger" onclick="eliminarHorario('${escapeJs(g.repartidor_id)}', '${diasCsv}', '${escapeJs(g.hora_inicio)}', '${escapeJs(g.hora_fin)}')">Eliminar</button>
        </div>
      </td>
    `;
    tablaBody.appendChild(tr);
  });

  badgeCount.textContent = `${filtrados.length} turnos • ${horariosData.length} días`;
  footerCount.textContent = `Mostrando ${filtrados.length} de ${gruposTodos.length} turnos (${horariosData.length} días asignados)`;
}

function renderTablaZonas(q) {
  tablaHead.innerHTML = `
    <tr>
      <th>REPARTIDOR / MOTORISTA</th>
      <th>VEHÍCULO Y CAPACIDAD</th>
      <th>ZONAS DE DELIVERY ASIGNADAS</th>
      <th style="text-align: right; width: 120px;">ACCIONES</th>
    </tr>
  `;

  // Agrupar filas de ventas.repartidor_zonas por repartidor (1 fila visual por repartidor)
  const gruposMap = new Map();
  zonasAsignadasData.forEach((item) => {
    const key = String(item.repartidor_id);
    if (!gruposMap.has(key)) {
      gruposMap.set(key, {
        repartidor_id: item.repartidor_id,
        nombre_razon_social: item.nombre_razon_social || "",
        codigo_empleado: item.codigo_empleado || "",
        tipo_vehiculo: item.tipo_vehiculo || "",
        placa_vehiculo: item.placa_vehiculo || "",
        capacidad_pedidos: item.capacidad_pedidos || 1,
        zonas: [],
      });
    }
    const esPrincipal = item.es_ruta_principal === true || item.es_ruta_principal === "t" || item.es_ruta_principal === 1 || item.es_ruta_principal === "1";
    gruposMap.get(key).zonas.push({
      zona_id: Number(item.zona_id),
      zona_nombre: item.zona_nombre || "",
      zona_tarifa: Number(item.zona_tarifa || 0),
      zona_tiempo: Number(item.zona_tiempo || 30),
      es_ruta_principal: esPrincipal,
    });
  });

  const gruposTodos = Array.from(gruposMap.values());
  const filtrados = gruposTodos.filter((g) => {
    if (!q) return true;
    const nombresZonas = g.zonas.map((z) => z.zona_nombre).join(" ");
    const txt = `${g.nombre_razon_social} ${g.codigo_empleado} ${g.tipo_vehiculo} ${g.placa_vehiculo} ${nombresZonas}`.toLowerCase();
    return txt.includes(q);
  });

  tablaBody.innerHTML = "";
  if (filtrados.length === 0) {
    tablaBody.innerHTML = `<tr><td colspan="4" style="text-align:center; padding:30px; color:var(--text-muted);">No hay zonas asignadas a repartidores.</td></tr>`;
    badgeCount.textContent = "0 repartidores";
    footerCount.textContent = "Mostrando 0 repartidores con zonas";
    return;
  }

  filtrados.forEach((g) => {
    g.zonas.sort((a, b) => Number(b.es_ruta_principal) - Number(a.es_ruta_principal) || a.zona_nombre.localeCompare(b.zona_nombre));
    const chipsHtml = g.zonas.map((z) => {
      const tarifaFmt = z.zona_tarifa.toLocaleString("es-DO", { minimumFractionDigits: 2, maximumFractionDigits: 2 });
      const titleTxt = `${z.es_ruta_principal ? "Ruta Principal" : "Zona Secundaria"} • RD$ ${tarifaFmt} • ~${z.zona_tiempo} min`;
      return `<span class="deliv-zone-chip ${z.es_ruta_principal ? "principal" : ""}" title="${escapeHtml(titleTxt)}">${z.es_ruta_principal ? "★" : "📍"} ${escapeHtml(z.zona_nombre)}</span>`;
    }).join("");

    const tr = document.createElement("tr");
    tr.innerHTML = `
      <td>
        <div style="font-weight:700; color:var(--text-dark);">${escapeHtml(g.nombre_razon_social)}</div>
        <div style="font-size:0.78rem; color:var(--text-muted);"><span class="code-inline">${escapeHtml(g.codigo_empleado)}</span></div>
      </td>
      <td>
        <div style="font-weight:600; font-size:0.85rem;">🛵 ${escapeHtml(g.tipo_vehiculo || "SIN VEHÍCULO")} ${g.placa_vehiculo ? `<span class="code-inline">[${escapeHtml(g.placa_vehiculo)}]</span>` : ""}</div>
        <div style="font-size:0.75rem; color:var(--text-muted);">Capacidad: <strong>${Number(g.capacidad_pedidos || 1)} pedido(s)</strong></div>
      </td>
      <td>
        <div style="display:flex; flex-wrap:wrap; gap:2px;">${chipsHtml}</div>
      </td>
      <td style="text-align:right; white-space:nowrap;">
        <div class="action-btns">
          <button type="button" class="link-edit" onclick="abrirEditarZona('${escapeJs(g.repartidor_id)}', 0)">Editar</button>
        </div>
      </td>
    `;
    tablaBody.appendChild(tr);
  });

  badgeCount.textContent = `${filtrados.length} repartidores • ${zonasAsignadasData.length} zonas`;
  footerCount.textContent = `Mostrando ${filtrados.length} de ${gruposTodos.length} repartidores (${zonasAsignadasData.length} asignaciones)`;
}

// ============================================================================
// CONTROLES DE MODALES DE HORARIOS Y ZONAS
// ============================================================================
function actualizarEstiloDias() {
  document.querySelectorAll("#gridDiasSemana .day-check-card").forEach((card) => {
    const chk = card.querySelector("input.chk-dia-horario");
    card.classList.toggle("checked", Boolean(chk && chk.checked));
  });
}

function seleccionarDiasPreset(diasArray) {
  const setDias = new Set((diasArray || []).map(Number));
  document.querySelectorAll("#gridDiasSemana input.chk-dia-horario").forEach((chk) => {
    chk.checked = setDias.has(Number(chk.value));
  });
  actualizarEstiloDias();
}

function obtenerDiasSeleccionados() {
  const seleccionados = [];
  document.querySelectorAll("#gridDiasSemana input.chk-dia-horario:checked").forEach((chk) => {
    const num = parseInt(chk.value, 10);
    if (num >= 1 && num <= 7) seleccionados.push(num);
  });
  return seleccionados;
}

function abrirModalNuevo() {
  if (!puedeConfig) return;
  if (pestanaActiva === "horarios") {
    formHorario.reset();
    horOrigRepartidorId.value = "";
    horOrigDiaSemana.value = "";
    horOrigHoraInicio.value = "";
    seleccionarDiasPreset([]);
    horHoraInicio.value = "08:00";
    horHoraFin.value = "22:00";
    modalHorarioTitle.textContent = "Asignar Horario de Trabajo";
    btnGuardarHorario.textContent = "Guardar Horario";
    modalHorario.classList.add("open");
    horRepartidorId.focus();
  } else if (pestanaActiva === "zonas") {
    formZonaAsignacion.reset();
    zonOrigRepartidorId.value = "";
    zonOrigZonaId.value = "";
    cargarZonasEnMatrizDelivery("");
    modalZonaTitle.textContent = "Asignar Zonas de Delivery";
    btnGuardarZona.textContent = "Guardar Zonas";
    modalZonaAsignacion.classList.add("open");
    zonRepartidorId.focus();
  }
}

function abrirEditarHorario(repartidorId, diasParam, horaInicio, horaFin = "") {
  const diasArr = String(diasParam || "")
    .split(",")
    .map((d) => Number(d.trim()))
    .filter((d) => d >= 1 && d <= 7);
  if (diasArr.length === 0) return;

  const item = horariosData.find(
    (h) => String(h.repartidor_id) === String(repartidorId) && diasArr.includes(Number(h.dia_semana)) && String(h.hora_inicio) === String(horaInicio)
  );
  if (!item) return;

  horOrigRepartidorId.value = item.repartidor_id;
  horOrigDiaSemana.value = diasArr.join(",");
  horOrigHoraInicio.value = item.hora_inicio;
  horRepartidorId.value = item.repartidor_id;
  seleccionarDiasPreset(diasArr);
  horHoraInicio.value = item.hora_inicio;
  horHoraFin.value = horaFin || item.hora_fin;
  modalHorarioTitle.textContent = "Editar Horario de Trabajo";
  btnGuardarHorario.textContent = "Actualizar Horario";
  modalHorario.classList.add("open");
}

async function cerrarModalHorario(forzar = false) {
  if (!forzar && typeof confirmarAccionSistema === "function" && !(await confirmarAccionSistema({ titulo: "¿Cancelar operación?", mensaje: "¿Estás seguro de que deseas cancelar? Se perderán los cambios no guardados.", textoConfirmar: "Sí, Cancelar", textoCancelar: "Volver" }))) return;
  if (modalHorario) modalHorario.classList.remove("open");
}

function cargarZonasEnMatrizDelivery(repartidorId) {
  const mapa = new Map();
  if (repartidorId) {
    zonasAsignadasData.forEach((z) => {
      if (String(z.repartidor_id) === String(repartidorId)) {
        const esPrin = z.es_ruta_principal === true || z.es_ruta_principal === "t" || z.es_ruta_principal === 1 || z.es_ruta_principal === "1";
        mapa.set(Number(z.zona_id), esPrin);
      }
    });
  }

  document.querySelectorAll("#matrizZonasDeliveryForm .deliv-zona-card").forEach((card) => {
    const zId = Number(card.getAttribute("data-zona-id"));
    const chk = card.querySelector(".chk-deliv-zona");
    const btnStar = card.querySelector(".deliv-btn-star-principal");
    const activa = mapa.has(zId);
    const esPrin = activa && Boolean(mapa.get(zId));

    if (chk) chk.checked = activa;
    if (btnStar) btnStar.classList.toggle("activa", esPrin);
    card.classList.toggle("activa", activa);
    card.classList.toggle("es-principal", esPrin);
  });

  actualizarResumenMatrizDelivery();
}

function alCambiarRepartidorMatrizZonas() {
  const repId = zonRepartidorId ? zonRepartidorId.value.trim() : "";
  cargarZonasEnMatrizDelivery(repId);
}

function alCambiarCheckMatrizDelivery(chk) {
  const card = chk.closest(".deliv-zona-card");
  if (!card) return;
  const btnStar = card.querySelector(".deliv-btn-star-principal");

  if (chk.checked) {
    card.classList.add("activa");
    const hayPrincipal = document.querySelector("#matrizZonasDeliveryForm .deliv-btn-star-principal.activa");
    if (!hayPrincipal && btnStar) {
      btnStar.classList.add("activa");
      card.classList.add("es-principal");
    }
  } else {
    card.classList.remove("activa", "es-principal");
    const eraPrincipal = btnStar && btnStar.classList.contains("activa");
    if (btnStar) btnStar.classList.remove("activa");
    if (eraPrincipal) {
      const primeraActiva = document.querySelector("#matrizZonasDeliveryForm .deliv-zona-card.activa");
      if (primeraActiva) {
        primeraActiva.classList.add("es-principal");
        primeraActiva.querySelector(".deliv-btn-star-principal")?.classList.add("activa");
      }
    }
  }

  actualizarResumenMatrizDelivery();
}

function marcarZonaPrincipalMatrizDelivery(zonaId) {
  document.querySelectorAll("#matrizZonasDeliveryForm .deliv-zona-card").forEach((card) => {
    const zId = Number(card.getAttribute("data-zona-id"));
    const chk = card.querySelector(".chk-deliv-zona");
    const btnStar = card.querySelector(".deliv-btn-star-principal");

    if (zId === Number(zonaId)) {
      if (chk && !chk.checked) chk.checked = true;
      card.classList.add("activa", "es-principal");
      if (btnStar) btnStar.classList.add("activa");
    } else {
      card.classList.remove("es-principal");
      if (btnStar) btnStar.classList.remove("activa");
    }
  });

  actualizarResumenMatrizDelivery();
}

function recolectarZonasMatrizDelivery() {
  const lista = [];
  document.querySelectorAll("#matrizZonasDeliveryForm .deliv-zona-card").forEach((card) => {
    const chk = card.querySelector(".chk-deliv-zona");
    const btnStar = card.querySelector(".deliv-btn-star-principal");
    if (chk && chk.checked) {
      lista.push({
        zona_id: Number(chk.value),
        es_ruta_principal: Boolean(btnStar && btnStar.classList.contains("activa")),
      });
    }
  });
  return lista;
}

function actualizarResumenMatrizDelivery() {
  const lbl = document.getElementById("resumenZonasDeliveryModal");
  if (!lbl) return;
  const seleccionadas = recolectarZonasMatrizDelivery();
  if (seleccionadas.length === 0) {
    lbl.style.color = "#7a6b5d";
    lbl.textContent = "Selecciona su zona principal (★) y zonas adicionales";
    return;
  }
  const prin = seleccionadas.find((z) => z.es_ruta_principal);
  lbl.style.color = "#2e7d52";
  lbl.textContent = `${seleccionadas.length} zona(s) seleccionada(s)${prin ? " • 1 Ruta Principal ★" : ""}`;
}

function abrirEditarZona(repartidorId, zonaId) {
  zonOrigRepartidorId.value = repartidorId;
  zonOrigZonaId.value = zonaId || "";
  zonRepartidorId.value = repartidorId;
  cargarZonasEnMatrizDelivery(repartidorId);
  modalZonaTitle.textContent = "Editar Zonas del Repartidor";
  btnGuardarZona.textContent = "Actualizar Zonas";
  modalZonaAsignacion.classList.add("open");
}

async function cerrarModalZona(forzar = false) {
  if (!forzar && typeof confirmarAccionSistema === "function" && !(await confirmarAccionSistema({ titulo: "¿Cancelar operación?", mensaje: "¿Estás seguro de que deseas cancelar? Se perderán los cambios no guardados.", textoConfirmar: "Sí, Cancelar", textoCancelar: "Volver" }))) return;
  if (modalZonaAsignacion) modalZonaAsignacion.classList.remove("open");
}

async function guardarHorario(e) {
  e.preventDefault();
  const repartidorId = horRepartidorId.value.trim();
  const diasSeleccionados = obtenerDiasSeleccionados();
  const horaInicio = horHoraInicio.value.trim();
  const horaFin = horHoraFin.value.trim();

  if (!repartidorId || diasSeleccionados.length === 0 || !horaInicio || !horaFin) {
    showToast("Completa el repartidor, al menos un día y las horas del turno.", true);
    return;
  }
  if (horaFin <= horaInicio) {
    showToast("La Hora de Fin debe ser posterior a la Hora de Inicio.", true);
    return;
  }

  const fd = new FormData();
  fd.append("action", "guardar_horario");
  fd.append("repartidor_id", repartidorId);
  fd.append("dias_semana", diasSeleccionados.join(","));
  fd.append("hora_inicio", horaInicio);
  fd.append("hora_fin", horaFin);
  if (horOrigRepartidorId.value) {
    fd.append("orig_repartidor_id", horOrigRepartidorId.value);
    fd.append("orig_dias_semana", horOrigDiaSemana.value);
    fd.append("orig_hora_inicio", horOrigHoraInicio.value);
  }

  btnGuardarHorario.disabled = true;
  const txtOrig = btnGuardarHorario.textContent;
  btnGuardarHorario.textContent = "Guardando...";

  try {
    const res = await fetch("procesar_delivery.php", { method: "POST", body: fd });
    const data = await res.json();
    if (data.status === "success") {
      if (Array.isArray(data.horarios)) horariosData = data.horarios;
      showToast(data.message || "Horario guardado.");
      cerrarModalHorario(true);
      renderTabla(inputBuscar.value);
    } else {
      showToast(data.message || "Error al guardar horario.", true);
    }
  } catch (err) {
    showToast("Error de conexión con el servidor.", true);
  } finally {
    btnGuardarHorario.disabled = false;
    btnGuardarHorario.textContent = txtOrig;
  }
}

async function eliminarHorario(repartidorId, diasParam, horaInicio, horaFin = "") {
  const diasArr = String(diasParam || "")
    .split(",")
    .map((d) => Number(d.trim()))
    .filter((d) => d >= 1 && d <= 7);
  if (diasArr.length === 0) return;

  const diasTexto = diasArr.map((d) => DIAS_SEMANA[d] || `Día ${d}`).join(", ");
  const rango = horaFin ? `${horaInicio} - ${horaFin}` : horaInicio;
  if (typeof confirmarAccionSistema === "function" && !(await confirmarAccionSistema({ titulo: "¿Eliminar Horario?", mensaje: `¿Eliminar el turno (${rango}) de los días: ${diasTexto}?`, textoConfirmar: "Sí, Eliminar", textoCancelar: "Cancelar", tipo: "peligro" }))) return;

  const fd = new FormData();
  fd.append("action", "eliminar_horario");
  fd.append("repartidor_id", repartidorId);
  fd.append("dias_semana", diasArr.join(","));
  fd.append("hora_inicio", horaInicio);

  try {
    const res = await fetch("procesar_delivery.php", { method: "POST", body: fd });
    const data = await res.json();
    if (data.status === "success") {
      horariosData = horariosData.filter(
        (h) => !(String(h.repartidor_id) === String(repartidorId) && diasArr.includes(Number(h.dia_semana)) && String(h.hora_inicio) === String(horaInicio))
      );
      showToast(data.message || "Horario eliminado.");
      renderTabla(inputBuscar.value);
    } else {
      showToast(data.message || "Error al eliminar.", true);
    }
  } catch (err) {
    showToast("Error de conexión.", true);
  }
}

async function guardarZonaAsignacion(e) {
  e.preventDefault();
  const repartidorId = zonRepartidorId.value.trim();
  const zonasSeleccionadas = recolectarZonasMatrizDelivery();

  if (!repartidorId) {
    showToast("Seleccione un Repartidor.", true);
    return;
  }

  const fd = new FormData();
  fd.append("action", "guardar_zonas_matriz");
  fd.append("repartidor_id", repartidorId);
  fd.append("zonas_json", JSON.stringify(zonasSeleccionadas));

  btnGuardarZona.disabled = true;
  const txtOrig = btnGuardarZona.textContent;
  btnGuardarZona.textContent = "Guardando...";

  try {
    const res = await fetch("procesar_delivery.php", { method: "POST", body: fd });
    const data = await res.json();
    if (data.status === "success" && Array.isArray(data.zonas_asignadas)) {
      zonasAsignadasData = data.zonas_asignadas;
      showToast(data.message || "Zonas actualizadas correctamente.");
      cerrarModalZona(true);
      renderTabla(inputBuscar.value);
    } else {
      showToast(data.message || "Error al guardar asignación.", true);
    }
  } catch (err) {
    showToast("Error de conexión.", true);
  } finally {
    btnGuardarZona.disabled = false;
    btnGuardarZona.textContent = txtOrig;
  }
}

async function toggleRutaPrincipal(repartidorId, zonaId, checked) {
  const item = zonasAsignadasData.find(
    (z) => String(z.repartidor_id) === String(repartidorId) && Number(z.zona_id) === Number(zonaId)
  );
  if (!item) return;

  const fd = new FormData();
  fd.append("action", "toggle_ruta_principal");
  fd.append("repartidor_id", repartidorId);
  fd.append("zona_id", zonaId);
  fd.append("es_ruta_principal", checked ? "true" : "false");

  try {
    const res = await fetch("procesar_delivery.php", { method: "POST", body: fd });
    const data = await res.json();
    if (data.status === "success") {
      item.es_ruta_principal = checked;
      showToast(data.message || "Prioridad actualizada.");
    } else {
      showToast(data.message || "No se pudo actualizar.", true);
    }
    renderTabla(inputBuscar.value);
  } catch (err) {
    showToast("Error de conexión.", true);
    renderTabla(inputBuscar.value);
  }
}

async function eliminarZonaAsignada(repartidorId, zonaId) {
  if (typeof confirmarAccionSistema === "function" && !(await confirmarAccionSistema({ titulo: "¿Eliminar Zona Asignada?", mensaje: "¿Eliminar esta asignación de zona al repartidor?", textoConfirmar: "Sí, Eliminar", textoCancelar: "Cancelar", tipo: "peligro" }))) return;

  const fd = new FormData();
  fd.append("action", "eliminar_zona");
  fd.append("repartidor_id", repartidorId);
  fd.append("zona_id", zonaId);

  try {
    const res = await fetch("procesar_delivery.php", { method: "POST", body: fd });
    const data = await res.json();
    if (data.status === "success") {
      zonasAsignadasData = zonasAsignadasData.filter(
        (z) => !(String(z.repartidor_id) === String(repartidorId) && Number(z.zona_id) === Number(zonaId))
      );
      showToast(data.message || "Asignación eliminada.");
      renderTabla(inputBuscar.value);
    } else {
      showToast(data.message || "Error al eliminar.", true);
    }
  } catch (err) {
    showToast("Error de conexión.", true);
  }
}

// ============================================================================
// UTILIDADES
// ============================================================================
function formatMoney(val) {
  const num = Number(val) || 0;
  const signo = num < 0 ? "-" : "";
  return signo + "RD$ " + Math.abs(num).toLocaleString("es-DO", {
    minimumFractionDigits: 2,
    maximumFractionDigits: 2
  });
}

function showToast(msg, isError = false) {
  const toast = document.getElementById("toast");
  if (!toast) return;
  toast.textContent = msg;
  toast.style.backgroundColor = isError ? "var(--accent-danger)" : "#251c16";
  toast.classList.add("show");
  setTimeout(() => toast.classList.remove("show"), 3600);
}

function escapeHtml(str) {
  return String(str ?? "")
    .replace(/&/g, "&amp;")
    .replace(/</g, "&lt;")
    .replace(/>/g, "&gt;")
    .replace(/"/g, "&quot;")
    .replace(/'/g, "&#039;");
}

function escapeJs(str) {
  return String(str ?? "")
    .replace(/\\/g, "\\\\")
    .replace(/'/g, "\\'")
    .replace(/"/g, '\\"');
}