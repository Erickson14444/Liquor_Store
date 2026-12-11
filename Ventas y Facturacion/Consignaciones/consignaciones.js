/**
 * ============================================================================
 * Lógica Reactiva: Proceso 5 - Consignaciones (Eventos y Bodas)
 * House & Ice • Sistema Administrativo (ERP Licorero)
 * Ubicación: Ventas y Facturacion/Consignaciones/consignaciones.js
 * ============================================================================
 */

let CARRITO_DESPACHO = [];
let CATALOGO_CONSIGNACION_CACHE = [];
let SEARCH_TIMEOUT_CSG = null;
let CONSIGNACION_ACTUAL = null;
let LIQ_PAGOS_SPLIT = [];
let LIQ_DIFERENCIA_OBJETIVO = 0.00;
let procesandoAccionCsg = false;
let DOMICILIO_CSG_CONFIG = {
    activo: false,
    zona_id: 0,
    zona_nombre: '',
    direccion: '',
    chofer_id: '',
    chofer_nombre: '',
    vehiculo_id: 0,
    vehiculo_desc: ''
};
let VIAJE_OPCIONES_ACTUAL = null;
let PENDIENTE_RECARGA_TRAS_MODAL_LIQ = false;

document.addEventListener('DOMContentLoaded', () => {
    document.addEventListener('keydown', (e) => {
        if (e.key === 'Escape') {
            if (document.getElementById('modalDomicilioConsignacion')?.classList.contains('active')) {
                cerrarModal('modalDomicilioConsignacion');
                return;
            }
            [
                'modalProgramarViaje',
                'modalConfirmarViaje',
                'modalNuevaConsignacion',
                'modalRetornoFisico',
                'modalLiquidacionFinanciera',
                'modalDetalleConsignacion'
            ].forEach(cerrarModal);
        }
    });

    document.addEventListener('click', (e) => {
        const box = document.getElementById('boxBusquedaClienteCsg');
        const dd = document.getElementById('dropdownClientesCsg');
        if (box && dd && !box.contains(e.target)) dd.style.display = 'none';
    });
});

async function leerJsonSeguro(resp) {
    const texto = await resp.text();
    try {
        return JSON.parse(texto);
    } catch (e) {
        const limpio = texto.replace(/<[^>]+>/g, ' ').replace(/\s+/g, ' ').trim().slice(0, 260);
        throw new Error('Respuesta no válida del servidor: ' + (limpio || 'vacía'));
    }
}

function escHtml(str) {
    return String(str ?? '')
        .replace(/&/g, '&amp;').replace(/</g, '&lt;')
        .replace(/>/g, '&gt;').replace(/"/g, '&quot;').replace(/'/g, '&#039;');
}

function fmtMoney(v) {
    return 'RD$ ' + (Number(v) || 0).toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
}

function round2(n) {
    return Math.round((Number(n) || 0) * 100) / 100;
}

let TIMER_TOAST_CSG = null;
function mostrarToast(msg, tipo = 'error') {
    const t = document.getElementById('toast');
    if (!t) return;
    t.textContent = msg;
    t.classList.remove('toast-exito', 'toast-error');
    t.classList.add(tipo === 'exito' ? 'toast-exito' : 'toast-error', 'show');
    clearTimeout(TIMER_TOAST_CSG);
    TIMER_TOAST_CSG = setTimeout(() => t.classList.remove('show'), 3800);
}

function obtenerMetodoPorCodigoCsg(cod) {
    return CATALOGO_METODOS.find(m => String(m.codigo).toUpperCase() === cod) || CATALOGO_METODOS[0];
}

// ============================================================================
// TABS, FILTROS Y MODALES
// ============================================================================
function cambiarTabConsignacion(tabId, btn) {
    document.querySelectorAll('.csg-tab-btn').forEach(b => b.classList.remove('active'));
    document.querySelectorAll('.csg-tab-content').forEach(c => c.classList.remove('active'));
    if (btn) btn.classList.add('active');
    const target = document.getElementById(`tab-${tabId}`);
    if (target) target.classList.add('active');

    try {
        const url = new URL(window.location);
        url.searchParams.set('tab', tabId);
        window.history.replaceState({}, '', url);
    } catch (_) {}
}

function filtrarTablaSeguimiento() {
    const est = document.getElementById('filtroEstadoViaje')?.value || '';
    const tipo = document.getElementById('filtroTipoViaje')?.value || '';
    const q = (document.getElementById('filtroTextoSeguimiento')?.value || '').toLowerCase().trim();
    const filas = document.querySelectorAll('#tablaSeguimiento .fila-seguimiento');
    let visibles = 0;

    filas.forEach(f => {
        const fEst = f.getAttribute('data-estado') || '';
        const fTip = f.getAttribute('data-tipo') || '';
        const fBus = f.getAttribute('data-busqueda') || '';
        const ok = (!est || fEst === est) && (!tipo || fTip === tipo) && (!q || fBus.includes(q));
        f.style.display = ok ? '' : 'none';
        if (ok) visibles++;
    });

    const b = document.getElementById('badgeTotalSeguimiento');
    if (b) b.textContent = `${visibles} viaje(s)`;
}

function filtrarTablaActivas() {
    const texto = (document.getElementById('filtroTextoActivas')?.value || '').toLowerCase().trim();
    const filas = document.querySelectorAll('#tablaActivas .fila-csg');
    let visibles = 0;

    filas.forEach(f => {
        const num = (f.getAttribute('data-numero') || '').toLowerCase();
        const cli = (f.getAttribute('data-cliente') || '').toLowerCase();
        const eve = (f.getAttribute('data-evento') || '').toLowerCase();
        if (!texto || num.includes(texto) || cli.includes(texto) || eve.includes(texto)) {
            f.style.display = '';
            visibles++;
        } else {
            f.style.display = 'none';
        }
    });

    const badge = document.getElementById('badgeTotalActivas');
    if (badge) badge.textContent = `${visibles} evento(s)`;
}

function abrirModal(modalId) { document.getElementById(modalId)?.classList.add('active'); }
function cerrarModal(modalId) {
    const el = document.getElementById(modalId);
    if (!el) return;
    const estabaActivo = el.classList.contains('active');
    el.classList.remove('active');
    if (modalId === 'modalLiquidacionFinanciera' && estabaActivo && PENDIENTE_RECARGA_TRAS_MODAL_LIQ) {
        PENDIENTE_RECARGA_TRAS_MODAL_LIQ = false;
        window.location.href = 'consignaciones.php?tab=seguimiento';
    }
}

// ============================================================================
// FASE 1: NUEVA CONSIGNACIÓN, ENTREGA A DOMICILIO, FIANZA Y DESPACHO
// ============================================================================
function abrirModalNuevaConsignacion() {
    document.getElementById('formNuevaConsignacion').reset();
    limpiarClienteSeleccionadoCsg();
    CARRITO_DESPACHO = [];
    renderizarCarritoDespacho();

    DOMICILIO_CSG_CONFIG = { activo: false, zona_id: 0, zona_nombre: '', direccion: '', chofer_id: '', chofer_nombre: '', vehiculo_id: 0, vehiculo_desc: '' };
    actualizarVistaDomicilioCsg();

    document.getElementById('csgMontoFianza').value = '0.00';
    document.getElementById('csgFechaRetorno').value = new Date(Date.now() + 7 * 86400000).toISOString().split('T')[0];

    actualizarSubpanelFianza();
    cargarCatalogoAlmacenCsg();
    abrirModal('modalNuevaConsignacion');
}

function abrirModalDomicilioCsg() {
    const chk = document.getElementById('chkSwitchDomicilioModal');
    const inpBuscar = document.getElementById('inputBuscarZonaCsg');
    const inpZonaId = document.getElementById('domZonaIdSeleccionada');
    const inpDir = document.getElementById('domDireccionEntregaInput');

    // Si aún no estaba activo, lo pre-activamos al abrir el modal para configurar rápido
    if (chk) chk.checked = DOMICILIO_CSG_CONFIG.activo ? true : true;
    if (inpBuscar) inpBuscar.value = '';
    if (inpZonaId) inpZonaId.value = DOMICILIO_CSG_CONFIG.zona_id ? String(DOMICILIO_CSG_CONFIG.zona_id) : '';
    if (inpDir) inpDir.value = DOMICILIO_CSG_CONFIG.direccion || '';

    filtrarZonasModalCsg();
    resaltarZonaSeleccionadaCsg(DOMICILIO_CSG_CONFIG.zona_id || 0);
    if (DOMICILIO_CSG_CONFIG.zona_id > 0) {
        cargarRecursosZonaDomicilioCsg(DOMICILIO_CSG_CONFIG.zona_id, DOMICILIO_CSG_CONFIG.chofer_id, DOMICILIO_CSG_CONFIG.vehiculo_id);
    } else {
        const inpCho = document.getElementById('domChoferId');
        const inpVeh = document.getElementById('domVehiculoId');
        const listCho = document.getElementById('listaChoferesDomCsg');
        const listVeh = document.getElementById('listaVehiculosDomCsg');
        const avCho = document.getElementById('domAvisoChofer');
        const avVeh = document.getElementById('domAvisoVehiculo');
        if (inpCho) { inpCho.value = ''; inpCho.dataset.nombre = ''; }
        if (inpVeh) { inpVeh.value = ''; inpVeh.dataset.desc = ''; }
        if (listCho) listCho.innerHTML = '<div class="csg-pick-empty">Selecciona una zona de envío para ver los choferes disponibles.</div>';
        if (listVeh) listVeh.innerHTML = '<div class="csg-pick-empty">Selecciona una zona de envío para ver los vehículos disponibles.</div>';
        if (avCho) { avCho.style.color = '#7a6b5d'; avCho.textContent = 'Selecciona una zona arriba'; }
        if (avVeh) { avVeh.style.color = '#7a6b5d'; avVeh.textContent = 'Flota disponible'; }
    }
    alAlternarSwitchDomicilioModal();
    abrirModal('modalDomicilioConsignacion');
}

function alAlternarSwitchDomicilioModal() {
    const activo = Boolean(document.getElementById('chkSwitchDomicilioModal')?.checked);
    const wrap = document.getElementById('camposDomicilioModalWrap');
    if (wrap) {
        wrap.style.opacity = activo ? '1' : '0.45';
        wrap.style.pointerEvents = activo ? '' : 'none';
    }
}

function filtrarZonasModalCsg() {
    const q = (document.getElementById('inputBuscarZonaCsg')?.value || '').toLowerCase().trim();
    document.querySelectorAll('#gridZonasDomicilioCsg .csg-zona-pick-btn').forEach(btn => {
        const bus = btn.getAttribute('data-zona-buscar') || '';
        btn.style.display = (!q || bus.includes(q)) ? 'flex' : 'none';
    });
}

function resaltarZonaSeleccionadaCsg(zonaId) {
    document.querySelectorAll('#gridZonasDomicilioCsg .csg-zona-pick-btn').forEach(btn => {
        btn.classList.toggle('selected', Number(btn.getAttribute('data-zona-id')) === Number(zonaId));
    });
}

function seleccionarZonaDomicilioCsg(zonaId, zonaNombre) {
    document.getElementById('domZonaIdSeleccionada').value = String(zonaId);
    document.getElementById('domZonaIdSeleccionada').dataset.nombre = zonaNombre || '';
    resaltarZonaSeleccionadaCsg(zonaId);
    cargarRecursosZonaDomicilioCsg(zonaId);
}

function seleccionarChoferDomicilioCsg(choferId, choferNombre) {
    const inp = document.getElementById('domChoferId');
    if (inp) {
        inp.value = String(choferId || '');
        inp.dataset.nombre = choferNombre || '';
    }
    document.querySelectorAll('#listaChoferesDomCsg .csg-pick-card').forEach(card => {
        card.classList.toggle('selected', String(card.getAttribute('data-chofer-id')) === String(choferId));
    });
}

function seleccionarVehiculoDomicilioCsg(vehiculoId, vehiculoDesc) {
    const inp = document.getElementById('domVehiculoId');
    if (inp) {
        inp.value = vehiculoId ? String(vehiculoId) : '';
        inp.dataset.desc = vehiculoDesc || '';
    }
    document.querySelectorAll('#listaVehiculosDomCsg .csg-pick-card').forEach(card => {
        card.classList.toggle('selected', Number(card.getAttribute('data-vehiculo-id')) === Number(vehiculoId));
    });
}

async function cargarRecursosZonaDomicilioCsg(zonaId, preChoferId = '', preVehiculoId = 0) {
    const inpCho = document.getElementById('domChoferId');
    const inpVeh = document.getElementById('domVehiculoId');
    const listCho = document.getElementById('listaChoferesDomCsg');
    const listVeh = document.getElementById('listaVehiculosDomCsg');
    const avCho = document.getElementById('domAvisoChofer');
    const avVeh = document.getElementById('domAvisoVehiculo');

    if (inpCho) { inpCho.value = ''; inpCho.dataset.nombre = ''; }
    if (inpVeh) { inpVeh.value = ''; inpVeh.dataset.desc = ''; }
    if (listCho) listCho.innerHTML = '<div class="csg-pick-empty">Buscando choferes disponibles en esta zona...</div>';
    if (listVeh) listVeh.innerHTML = '<div class="csg-pick-empty">Buscando vehículos disponibles...</div>';

    const iconosVeh = { MOTOCICLETA: '🛵', PASOLA: '🛵', FURGONETA: '🚐', CAMIONETA: '🛻', CAMION: '🚚' };
    const usosLbl = { CONSIGNACION: 'Consignación', AMBOS: 'Ambos', DELIVERY: 'Delivery' };

    try {
        const resp = await fetch(`procesar_consignaciones.php?accion=consultar_recursos_zona&zona_id=${encodeURIComponent(zonaId)}`);
        const res = await leerJsonSeguro(resp);
        if (!res.ok) {
            if (listCho) listCho.innerHTML = '<div class="csg-pick-empty">Error al cargar choferes.</div>';
            if (listVeh) listVeh.innerHTML = '<div class="csg-pick-empty">Error al cargar vehículos.</div>';
            return;
        }

        const choferes = res.data?.choferes || [];
        const vehiculos = res.data?.vehiculos || [];

        if (listCho) {
            if (choferes.length === 0) {
                listCho.innerHTML = '<div class="csg-pick-empty">⚠️ No hay choferes DISPONIBLES asignados a esta zona.</div>';
                if (avCho) { avCho.style.color = '#b25e09'; avCho.textContent = '0 disponibles'; }
            } else {
                listCho.innerHTML = choferes.map(c => {
                    const esPrin = c.es_ruta_principal === true || c.es_ruta_principal === 't' || c.es_ruta_principal === 1 || c.es_ruta_principal === '1';
                    const enTurno = c.en_horario_activo === true || c.en_horario_activo === 't' || c.en_horario_activo === 1;
                    const tieneHor = c.tiene_horario_configurado === true || c.tiene_horario_configurado === 't' || c.tiene_horario_configurado === 1;
                    const turnoHtml = tieneHor
                        ? (enTurno ? '<span style="color:#1f6e43; font-weight:700;">● En turno ahora</span>' : '<span style="color:#8c7b6b;">○ Fuera de turno</span>')
                        : '<span style="color:#1f6e43; font-weight:600;">● Disponible</span>';
                    const pillHtml = esPrin
                        ? '<span class="csg-pick-pill-prin">★ Ruta Principal</span>'
                        : '<span class="csg-pick-pill-sec">Secundaria</span>';
                    return `
                        <button type="button" class="csg-pick-card"
                            data-chofer-id="${escHtml(c.empleado_id)}"
                            data-chofer-nombre="${escHtml(c.nombre_razon_social)}"
                            onclick="seleccionarChoferDomicilioCsg(this.dataset.choferId, this.dataset.choferNombre)">
                            <span class="csg-pick-check">✓</span>
                            <div class="csg-pick-body">
                                <div class="csg-pick-top">
                                    <span class="csg-pick-title">${escHtml(c.nombre_razon_social)} <span style="font-weight:500; font-size:0.75rem; color:#756556;">• ${escHtml(c.categoria_licencia || '')}</span></span>
                                    ${pillHtml}
                                </div>
                                <div class="csg-pick-sub">
                                    <span>${escHtml(c.codigo_empleado || '')}${c.telefono_movil ? ' • 📞 ' + escHtml(c.telefono_movil) : ''}</span>
                                    ${turnoHtml}
                                </div>
                            </div>
                        </button>`;
                }).join('');

                const targetCho = choferes.find(c => preChoferId && String(c.empleado_id) === String(preChoferId)) || choferes[0];
                if (targetCho) {
                    seleccionarChoferDomicilioCsg(targetCho.empleado_id, targetCho.nombre_razon_social);
                }
                if (avCho) { avCho.style.color = '#2e7d52'; avCho.textContent = `✅ ${choferes.length} disponible(s)`; }
            }
        }

        if (listVeh) {
            if (vehiculos.length === 0) {
                listVeh.innerHTML = '<div class="csg-pick-empty">⚠️ No hay vehículos DISPONIBLES en este momento.</div>';
                if (avVeh) { avVeh.style.color = '#b25e09'; avVeh.textContent = '0 disponibles'; }
            } else {
                listVeh.innerHTML = vehiculos.map(v => {
                    const ic = iconosVeh[String(v.tipo_vehiculo || '').toUpperCase()] || '🚚';
                    const uso = usosLbl[String(v.tipo_uso || '').toUpperCase()] || v.tipo_uso;
                    const desc = `${v.placa} • ${v.marca} ${v.modelo} (${v.capacidad_max_unidades} uds.)`;
                    return `
                        <button type="button" class="csg-pick-card"
                            data-vehiculo-id="${Number(v.id)}"
                            data-vehiculo-desc="${escHtml(desc)}"
                            onclick="seleccionarVehiculoDomicilioCsg(Number(this.dataset.vehiculoId), this.dataset.vehiculoDesc)">
                            <span class="csg-pick-check">✓</span>
                            <div class="csg-pick-body">
                                <div class="csg-pick-top">
                                    <span class="csg-pick-title">${ic} ${escHtml(v.marca)} ${escHtml(v.modelo)} <span class="csg-pick-plate">${escHtml(v.placa)}</span></span>
                                    <span class="csg-pick-pill-sec">${escHtml(uso)}</span>
                                </div>
                                <div class="csg-pick-sub">
                                    <span>Capacidad máx.: <strong style="color:#5c3b11;">${Number(v.capacidad_max_unidades).toLocaleString()} uds.</strong>${v.color ? ' • ' + escHtml(v.color) : ''}</span>
                                    <span style="color:#1f6e43; font-weight:700;">● Disponible</span>
                                </div>
                            </div>
                        </button>`;
                }).join('');

                const targetVeh = vehiculos.find(v => preVehiculoId && Number(v.id) === Number(preVehiculoId)) || vehiculos[0];
                if (targetVeh) {
                    const descT = `${targetVeh.placa} • ${targetVeh.marca} ${targetVeh.modelo} (${targetVeh.capacidad_max_unidades} uds.)`;
                    seleccionarVehiculoDomicilioCsg(targetVeh.id, descT);
                }
                if (avVeh) { avVeh.style.color = '#2e7d52'; avVeh.textContent = `✅ ${vehiculos.length} disponible(s)`; }
            }
        }
    } catch (_) {
        if (listCho) listCho.innerHTML = '<div class="csg-pick-empty">Error de conexión al consultar recursos.</div>';
        if (listVeh) listVeh.innerHTML = '<div class="csg-pick-empty">Error de conexión al consultar flota.</div>';
    }
}

function confirmarModalDomicilioCsg(e) {
    e.preventDefault();
    const activo = Boolean(document.getElementById('chkSwitchDomicilioModal')?.checked);
    if (!activo) {
        quitarConfiguracionDomicilioCsg();
        cerrarModal('modalDomicilioConsignacion');
        return;
    }

    const zonaId = parseInt(document.getElementById('domZonaIdSeleccionada')?.value || '0', 10);
    const dir = (document.getElementById('domDireccionEntregaInput')?.value || '').trim();

    if (!zonaId || zonaId <= 0) {
        mostrarToast('Seleccione una Zona de Envío para la entrega a domicilio.');
        return;
    }
    if (!dir) {
        mostrarToast('Ingrese la Dirección de Entrega del evento.');
        document.getElementById('domDireccionEntregaInput')?.focus();
        return;
    }

    const inpCho = document.getElementById('domChoferId');
    const inpVeh = document.getElementById('domVehiculoId');
    const choferId = inpCho ? (inpCho.value || '').trim() : '';
    const choferNombre = inpCho ? (inpCho.dataset.nombre || '') : '';
    const vehiculoId = inpVeh ? parseInt(inpVeh.value || '0', 10) : 0;
    const vehiculoDesc = inpVeh ? (inpVeh.dataset.desc || '') : '';

    const zObj = (Array.isArray(ZONAS_ENVIO_LISTA) ? ZONAS_ENVIO_LISTA : []).find(z => Number(z.id) === zonaId);
    DOMICILIO_CSG_CONFIG = {
        activo: true,
        zona_id: zonaId,
        zona_nombre: zObj ? zObj.nombre : (document.getElementById('domZonaIdSeleccionada')?.dataset.nombre || `Zona #${zonaId}`),
        direccion: dir,
        chofer_id: choferId,
        chofer_nombre: choferNombre,
        vehiculo_id: vehiculoId,
        vehiculo_desc: vehiculoDesc
    };

    actualizarVistaDomicilioCsg();
    cerrarModal('modalDomicilioConsignacion');
}

function quitarConfiguracionDomicilioCsg() {
    DOMICILIO_CSG_CONFIG = { activo: false, zona_id: 0, zona_nombre: '', direccion: '', chofer_id: '', chofer_nombre: '', vehiculo_id: 0, vehiculo_desc: '' };
    actualizarVistaDomicilioCsg();
}

function actualizarVistaDomicilioCsg() {
    const btn = document.getElementById('btnToggleModalDomicilioCsg');
    const pill = document.getElementById('pillEstadoDomBtn');
    const banner = document.getElementById('bannerDomicilioActivoCsg');
    const txtBanner = document.getElementById('textoResumenDomicilioCsg');
    const btnSubmit = document.getElementById('btnGuardarNuevaConsignacion');

    if (DOMICILIO_CSG_CONFIG.activo) {
        if (btn) btn.classList.add('activo');
        if (pill) pill.textContent = 'SÍ';
        if (banner) banner.style.display = 'flex';
        if (txtBanner) {
            const extraCho = DOMICILIO_CSG_CONFIG.chofer_nombre ? ` &nbsp;•&nbsp; 👨‍✈️ <strong>${escHtml(DOMICILIO_CSG_CONFIG.chofer_nombre)}</strong>` : '';
            const extraVeh = DOMICILIO_CSG_CONFIG.vehiculo_desc ? ` &nbsp;•&nbsp; 🚚 <strong>${escHtml(DOMICILIO_CSG_CONFIG.vehiculo_desc)}</strong>` : '';
            txtBanner.title = `Zona: ${DOMICILIO_CSG_CONFIG.zona_nombre} • Dirección: ${DOMICILIO_CSG_CONFIG.direccion}`;
            txtBanner.innerHTML = `<strong style="color:#7c4d15;">Entrega a Domicilio:</strong> 📍 Zona <strong>${escHtml(DOMICILIO_CSG_CONFIG.zona_nombre)}</strong>${extraCho}${extraVeh} &nbsp;•&nbsp; 🏠 ${escHtml(DOMICILIO_CSG_CONFIG.direccion)}`;
        }
        if (btnSubmit && !procesandoAccionCsg) {
            btnSubmit.textContent = '🚚 Guardar Consignación a Domicilio';
        }
    } else {
        if (btn) btn.classList.remove('activo');
        if (pill) pill.textContent = 'NO';
        if (banner) banner.style.display = 'none';
        if (txtBanner) txtBanner.innerHTML = '';
        if (btnSubmit && !procesandoAccionCsg) {
            btnSubmit.textContent = '📦 Despachar y Reservar Stock';
        }
    }
}

function actualizarSubpanelFianza() {
    const monto = parseFloat(document.getElementById('csgMontoFianza')?.value) || 0;
    const sel = document.getElementById('csgMetodoFianza');
    const cod = sel?.options[sel.selectedIndex]?.getAttribute('data-codigo') || 'EFECTIVO';
    const panel = document.getElementById('csgSubpanelFianza');
    if (!panel) return;

    if (monto <= 0) {
        panel.style.display = 'none';
        panel.innerHTML = '';
        return;
    }

    panel.style.display = 'block';
    const optBancos = CATALOGO_BANCOS.map(b =>
        `<option value="${b.id}">${escHtml(b.nombre_banco)} (${escHtml(b.numero_cuenta)} • DOP)</option>`
    ).join('');

    if (cod === 'EFECTIVO') {
        panel.innerHTML = (SESION_CAJA_ACTIVA && SESION_CAJA_ACTIVA.id)
            ? `<span style="color: #2e7d52; font-weight: 600;">🟢 Se registrará un <strong>INGRESO de ${fmtMoney(monto)}</strong> en ${escHtml(SESION_CAJA_ACTIVA.nombre_equipo)} (blindado para Arqueo Ciego).</span>`
            : `<span style="color: #b53d32; font-weight: 700;">⚠️ No tienes un turno de caja ABIERTO. Abre caja o recibe la fianza por Transferencia Bancaria.</span>`;
    } else if (cod === 'TRANSFERENCIA') {
        panel.innerHTML = `
            <div style="display: grid; grid-template-columns: 1.3fr 1fr 1fr; gap: 6px;">
                <select id="fianzaCuentaId" class="form-control" style="height: 28px; font-size: 0.78rem;">${optBancos || '<option value="">Sin cuentas DOP</option>'}</select>
                <input type="text" id="fianzaBancoOrigen" class="form-control" placeholder="Banco Origen" style="height: 28px; font-size: 0.78rem;" />
                <input type="text" id="fianzaRefTrf" class="form-control" placeholder="No. Referencia *" style="height: 28px; font-size: 0.78rem; font-family: var(--font-mono);" />
            </div>`;
    } else if (cod === 'TARJETA') {
        panel.innerHTML = `
            <div style="display: grid; grid-template-columns: 95px 105px 85px 1fr; gap: 6px;">
                <select id="fianzaTipoTarj" class="form-control" style="height: 28px; font-size: 0.78rem;">
                    <option value="CREDITO">Crédito</option><option value="DEBITO">Débito</option>
                </select>
                <select id="fianzaMarcaTarj" class="form-control" style="height: 28px; font-size: 0.78rem;">
                    <option value="VISA">Visa</option><option value="MASTERCARD">Mastercard</option><option value="AMEX">Amex</option><option value="OTRA">Otra</option>
                </select>
                <input type="text" id="fianzaUlt4" class="form-control" maxlength="4" placeholder="Últ. 4 *" style="height: 28px; font-size: 0.78rem; font-family: var(--font-mono);" oninput="this.value=this.value.replace(/\\D/g,'').slice(0,4)" />
                <input type="text" id="fianzaAutTarj" class="form-control" placeholder="No. Autorización *" style="height: 28px; font-size: 0.78rem;" />
            </div>`;
    } else if (cod === 'CHEQUE') {
        panel.innerHTML = `
            <div style="display: grid; grid-template-columns: 1fr 110px 1.2fr; gap: 6px;">
                <input type="text" id="fianzaBancoChq" class="form-control" placeholder="Banco Emisor *" style="height: 28px; font-size: 0.78rem;" />
                <input type="text" id="fianzaNumChq" class="form-control" placeholder="No. Cheque *" style="height: 28px; font-size: 0.78rem; font-family: var(--font-mono);" />
                <select id="fianzaCuentaChq" class="form-control" style="height: 28px; font-size: 0.78rem;">
                    <option value="0">-- En custodia --</option>${optBancos}
                </select>
            </div>`;
    }
}

function abrirDropdownClientesCsg() {
    filtrarClientesCsg(document.getElementById('inputBuscarClienteCsg')?.value || '');
    const dd = document.getElementById('dropdownClientesCsg');
    if (dd) dd.style.display = 'block';
}

function filtrarClientesCsg(query) {
    const dd = document.getElementById('dropdownClientesCsg');
    if (!dd) return;

    const lista = Array.isArray(CLIENTES_LISTA) ? CLIENTES_LISTA : [];
    const q = (query || '').toLowerCase().trim();
    const filtrados = (q === ''
        ? lista
        : lista.filter(c =>
            (c.nombre_razon_social || '').toLowerCase().includes(q)
            || (c.documento_identidad || '').toLowerCase().includes(q)
            || (c.categoria_cliente || '').toLowerCase().includes(q)
        )).slice(0, 30);

    if (filtrados.length === 0) {
        dd.innerHTML = '<div style="padding: 10px 14px; text-align: center; color: var(--text-muted); font-size: 0.80rem;">No se encontraron clientes coincidentes.</div>';
        dd.style.display = 'block';
        return;
    }

    dd.innerHTML = filtrados.map(c => `
        <div class="csg-client-option" onclick="seleccionarClienteCsg('${escHtml(c.persona_id)}')" style="padding: 8px 12px; border-bottom: 1px solid #f2ede4; cursor: pointer;" onmouseover="this.style.background='#faf5eb'" onmouseout="this.style.background='#ffffff'">
            <div style="font-weight: 700; color: #211813; font-size: 0.84rem;">${escHtml(c.nombre_razon_social)}</div>
            <div style="display: flex; gap: 10px; font-size: 0.73rem; color: #7a6b5d; margin-top: 2px;">
                <span>RNC/Céd: <strong>${escHtml(c.documento_identidad || 'N/A')}</strong></span>
                <span>•</span>
                <span style="font-weight: 600; color: #a66e2e;">${escHtml(c.categoria_cliente || 'GENERAL')}</span>
            </div>
        </div>
    `).join('');
    dd.style.display = 'block';
}

function seleccionarClienteCsg(personaId) {
    const cl = (Array.isArray(CLIENTES_LISTA) ? CLIENTES_LISTA : []).find(c => String(c.persona_id) === String(personaId));
    if (!cl) return;

    document.getElementById('csgCliente').value = cl.persona_id;
    document.getElementById('txtNombreClienteCsg').textContent = cl.nombre_razon_social;
    document.getElementById('txtDetalleClienteCsg').textContent = `(${cl.documento_identidad || 'S/D'} • ${cl.categoria_cliente})`;
    document.getElementById('boxBusquedaClienteCsg').style.display = 'none';
    document.getElementById('badgeClienteElegidoCsg').style.display = 'flex';
    document.getElementById('dropdownClientesCsg').style.display = 'none';
}

function limpiarClienteSeleccionadoCsg() {
    document.getElementById('csgCliente').value = '';
    document.getElementById('boxBusquedaClienteCsg').style.display = 'block';
    document.getElementById('badgeClienteElegidoCsg').style.display = 'none';
    document.getElementById('dropdownClientesCsg').style.display = 'none';
    const inp = document.getElementById('inputBuscarClienteCsg');
    if (inp) inp.value = '';
}

async function cargarCatalogoAlmacenCsg(termino = '') {
    const panel = document.getElementById('panelResultadosCatalogoCsg');
    if (!panel) return;

    const almacenId = document.getElementById('csgAlmacen')?.value || 1;
    panel.innerHTML = '<div style="text-align: center; padding: 25px; color: var(--text-muted); font-size: 0.80rem;">⏳ Cargando catálogo...</div>';

    try {
        const resp = await fetch(`procesar_consignaciones.php?accion=buscar_productos&termino=${encodeURIComponent(termino)}&almacen_id=${encodeURIComponent(almacenId)}`);
        const res = await leerJsonSeguro(resp);
        if (res.ok && Array.isArray(res.data)) {
            CATALOGO_CONSIGNACION_CACHE = res.data;
            renderizarPanelCatalogoCsg();
        } else {
            panel.innerHTML = `<div style="text-align: center; padding: 25px; color: #b53d32; font-size: 0.80rem;">⚠️ ${escHtml(res.mensaje || 'No hay artículos con stock disponible en este almacén.')}</div>`;
        }
    } catch (e) {
        panel.innerHTML = `<div style="text-align: center; padding: 20px; color: #b53d32; font-size: 0.80rem;">${escHtml(e.message)}</div>`;
    }
}

function alFiltrarCatalogoCsg(query) {
    clearTimeout(SEARCH_TIMEOUT_CSG);
    SEARCH_TIMEOUT_CSG = setTimeout(() => cargarCatalogoAlmacenCsg(query), 240);
}

function obtenerPresentacionesProductoCsg(prod) {
    if (prod && Array.isArray(prod.presentaciones) && prod.presentaciones.length > 0) {
        return prod.presentaciones;
    }
    return [{ nombre: 'Unidad (x1)', nombre_corto: 'Ud', factor: 1, precio_venta: parseFloat(prod?.precio_base_unidad || 0) }];
}

function renderizarPanelCatalogoCsg() {
    const panel = document.getElementById('panelResultadosCatalogoCsg');
    if (!panel) return;

    if (CATALOGO_CONSIGNACION_CACHE.length === 0) {
        panel.innerHTML = '<div style="text-align: center; padding: 20px; color: var(--text-muted); font-size: 0.80rem;">Sin productos con stock disponible.</div>';
        return;
    }

    panel.innerHTML = CATALOGO_CONSIGNACION_CACHE.map(p => {
        const prodId = parseInt(p.id, 10);
        const stock = parseInt(p.stock_disponible || 0, 10);
        const precio = parseFloat(p.precio_base_unidad || 0);
        const presentaciones = obtenerPresentacionesProductoCsg(p);

        let enCarrito = false;
        const botonesHtml = presentaciones.map((pres, idx) => {
            const fac = Math.max(1, parseInt(pres.factor, 10) || 1);
            const cantEnCar = CARRITO_DESPACHO
                .filter(it => parseInt(it.producto_id, 10) === prodId && parseInt(it.pres_index, 10) === idx)
                .reduce((acc, it) => acc + (parseInt(it.cantidad, 10) || 0), 0);
            if (cantEnCar > 0) enCarrito = true;

            const corto = pres.nombre_corto || (fac === 1 ? 'Ud' : pres.nombre);
            const yaTieneFactor = new RegExp(`x\\s*${fac}\\b`, 'i').test(corto);
            const labelBase = fac === 1 ? 'Ud' : (yaTieneFactor ? corto : `${corto} x${fac}`);
            const textoBtn = cantEnCar > 0 ? `${labelBase} (${cantEnCar})` : `+ ${labelBase}`;
            const sinStockParaPres = stock < fac;

            return `<button type="button" class="pres-btn ${cantEnCar > 0 ? 'active' : ''}" onclick="agregarPresentacionDesdeCatalogoCsg(${prodId}, ${idx})" ${sinStockParaPres ? 'disabled title="Stock insuficiente para esta presentación"' : ''}>${escHtml(textoBtn)}</button>`;
        }).join('');

        return `
            <div style="padding: 8px 10px; background: ${enCarrito ? '#faf5ec' : '#ffffff'}; border: 1px solid #ebd9c2; border-radius: 6px;">
                <div style="display: flex; justify-content: space-between; align-items: baseline; gap: 6px;">
                    <div style="font-weight: 700; font-size: 0.82rem; color: #211813; overflow: hidden; text-overflow: ellipsis; white-space: nowrap;">${escHtml(p.nombre)}</div>
                    <span style="color: ${stock > 0 ? '#2e7d52' : '#b53d32'}; font-size: 0.72rem; font-weight: 700; white-space: nowrap;">Disp: ${stock} uds</span>
                </div>
                <div style="font-size: 0.71rem; color: #7a6b5d; margin-top: 1px;">
                    <span>${escHtml(p.sku)}</span> •
                    <span style="font-family: var(--font-mono); font-weight: 600;">Base: ${fmtMoney(precio)}</span>
                </div>
                <div class="pres-btn-row">${botonesHtml}</div>
            </div>`;
    }).join('');
}

function agregarPresentacionDesdeCatalogoCsg(prodId, presIndex) {
    const prod = CATALOGO_CONSIGNACION_CACHE.find(p => parseInt(p.id, 10) === parseInt(prodId, 10));
    if (!prod) return;

    const presentaciones = obtenerPresentacionesProductoCsg(prod);
    const idx = parseInt(presIndex, 10) || 0;
    const pres = presentaciones[idx] || presentaciones[0];
    const factor = Math.max(1, parseInt(pres.factor, 10) || 1);
    const presNombre = pres.nombre || (factor === 1 ? 'Unidad (x1)' : `Empaque (x${factor})`);

    const stockTotalProd = parseInt(prod.stock_disponible || 0, 10);
    const yaReservadoBaseProd = CARRITO_DESPACHO
        .filter(i => parseInt(i.producto_id, 10) === parseInt(prod.id, 10))
        .reduce((acc, i) => acc + (parseInt(i.cantidad, 10) * Math.max(1, parseInt(i.factor || 1, 10))), 0);

    if (yaReservadoBaseProd + factor > stockTotalProd) {
        mostrarToast(`Stock insuficiente: solo quedan ${Math.max(0, stockTotalProd - yaReservadoBaseProd)} uds. disponibles para este producto.`);
        return;
    }

    let loteId = 0;
    let numLote = 'SIN LOTE (GENÉRICO)';
    let loteDisp = stockTotalProd;

    if (Array.isArray(prod.lotes) && prod.lotes.length > 0) {
        loteId = parseInt(prod.lotes[0].lote_id, 10);
        numLote = prod.lotes[0].numero_lote || ('LOTE-' + loteId);
        loteDisp = parseInt(prod.lotes[0].disponible || 0, 10);
    }

    const existe = CARRITO_DESPACHO.find(i =>
        parseInt(i.producto_id, 10) === parseInt(prod.id, 10)
        && parseInt(i.pres_index, 10) === idx
        && parseInt(i.lote_id, 10) === loteId
    );

    if (existe) {
        alCambiarCantidadItemDespacho(CARRITO_DESPACHO.indexOf(existe), existe.cantidad + 1);
    } else {
        const precioBase = parseFloat(prod.precio_base_unidad || 0);
        const precioPres = round2(parseFloat(pres.precio_venta || 0) > 0 ? parseFloat(pres.precio_venta) : (precioBase * factor));
        CARRITO_DESPACHO.push({
            producto_id: parseInt(prod.id, 10),
            pres_index: idx,
            presentacion: presNombre,
            factor: factor,
            sku: prod.sku,
            nombre: prod.nombre,
            lote_id: loteId,
            numero_lote: numLote,
            disponible: loteDisp,
            stock_total_producto: stockTotalProd,
            cantidad: 1,
            precio: precioPres,
            subtotal: precioPres,
            lotes_disponibles: prod.lotes || []
        });
        renderizarCarritoDespacho();
    }

    renderizarPanelCatalogoCsg();
}

function renderizarCarritoDespacho() {
    const tbody = document.getElementById('csgTbodyCarrito');
    if (!tbody) return;

    if (CARRITO_DESPACHO.length === 0) {
        tbody.innerHTML = '<tr><td colspan="6" style="text-align: center; padding: 24px; color: var(--text-muted); font-size: 0.80rem;">Haz clic en los botones de presentación del catálogo izquierdo.</td></tr>';
        actualizarTotalesDespacho();
        return;
    }

    tbody.innerHTML = CARRITO_DESPACHO.map((item, idx) => {
        const factor = Math.max(1, parseInt(item.factor || 1, 10));
        const udsBase = item.cantidad * factor;
        let lotesOptions = `<option value="0" ${item.lote_id === 0 ? 'selected' : ''}>SIN LOTE (GENÉRICO)</option>`;
        if (Array.isArray(item.lotes_disponibles) && item.lotes_disponibles.length > 0) {
            lotesOptions = item.lotes_disponibles.map(l =>
                `<option value="${l.lote_id}" ${parseInt(l.lote_id, 10) === parseInt(item.lote_id, 10) ? 'selected' : ''}>${escHtml(l.numero_lote)} (Disp: ${l.disponible})</option>`
            ).join('');
        }

        const totalProd = item.stock_total_producto || item.disponible;
        const maxPres = Math.max(1, Math.floor(totalProd / factor));

        return `
            <tr>
                <td style="padding: 6px 8px;">
                    <strong style="font-size: 0.82rem; color: #251c16;">${escHtml(item.nombre)}</strong>
                    <div style="font-size: 0.70rem; color: #8c8173;">${escHtml(item.sku)} • <strong style="color: #2e7d52;">Disp: ${totalProd} uds</strong></div>
                    <div class="pres-meta-fila">
                        <span class="pres-badge-fila">${escHtml(item.presentacion || 'Unidad (x1)')}</span>
                        <span class="uds-base-fila">→ ${udsBase.toLocaleString()} uds</span>
                    </div>
                </td>
                <td style="padding: 4px;">
                    <select class="form-control" style="font-size: 0.74rem; height: 28px; padding: 1px 4px;" onchange="alCambiarLoteItemDespacho(${idx}, this.value)">${lotesOptions}</select>
                    ${udsBase > item.disponible ? `<div style="font-size: 0.67rem; color: #8c581c; font-weight: 700; margin-top: 2px;">⚡ FEFO auto: completará con siguiente(s) lote(s)</div>` : ''}
                </td>
                <td class="text-center" style="padding: 4px;">
                    <input type="number" min="1" max="${maxPres}" value="${item.cantidad}" class="form-control" style="width: 64px; height: 28px; text-align: center; margin: 0 auto; font-weight: 700; font-size: 0.80rem;" onchange="alCambiarCantidadItemDespacho(${idx}, this.value)" />
                </td>
                <td class="text-right" style="padding: 4px;">
                    <input type="number" step="0.01" min="0" value="${item.precio.toFixed(2)}" class="form-control" style="width: 84px; height: 28px; text-align: right; margin-left: auto; font-family: var(--font-mono); font-weight: 700; font-size: 0.80rem;" onchange="alCambiarPrecioItemDespacho(${idx}, this.value)" />
                </td>
                <td class="text-right" style="padding: 4px 6px; font-family: var(--font-mono); font-weight: 700; font-size: 0.82rem;">${fmtMoney(item.subtotal)}</td>
                <td class="text-center" style="padding: 4px 2px;">
                    <button type="button" class="split-pago-del-btn" style="width: 24px; height: 24px; font-size: 0.72rem;" onclick="quitarItemDespacho(${idx})">✕</button>
                </td>
            </tr>`;
    }).join('');

    actualizarTotalesDespacho();
}

function alCambiarLoteItemDespacho(idx, nuevoLoteId) {
    const item = CARRITO_DESPACHO[idx];
    if (!item) return;
    const loteNum = parseInt(nuevoLoteId, 10);
    item.lote_id = loteNum;
    const loteObj = (item.lotes_disponibles || []).find(l => parseInt(l.lote_id, 10) === loteNum);
    if (loteObj) {
        item.disponible = parseInt(loteObj.disponible, 10);
        item.numero_lote = loteObj.numero_lote;
    }
    renderizarCarritoDespacho();
}

function alCambiarCantidadItemDespacho(idx, val) {
    const item = CARRITO_DESPACHO[idx];
    if (!item) return;

    const factor = Math.max(1, parseInt(item.factor || 1, 10));
    let c = parseInt(val, 10);
    if (isNaN(c) || c <= 0) c = 1;

    const stockTotalProd = parseInt(item.stock_total_producto || item.disponible || 0, 10);
    const usadoPorOtrasFilas = CARRITO_DESPACHO
        .filter((x, i) => i !== idx && parseInt(x.producto_id, 10) === parseInt(item.producto_id, 10))
        .reduce((acc, x) => acc + (parseInt(x.cantidad, 10) * Math.max(1, parseInt(x.factor || 1, 10))), 0);

    const maxBasePermitido = Math.max(0, stockTotalProd - usadoPorOtrasFilas);
    const maxPresPermitido = Math.max(1, Math.floor(maxBasePermitido / factor));

    if (c > maxPresPermitido) {
        c = maxPresPermitido;
        mostrarToast(`Solo hay ${maxBasePermitido} uds. base disponibles para esta fila (máx. ${maxPresPermitido} ${item.presentacion}).`);
    }

    item.cantidad = c;
    item.subtotal = round2(item.cantidad * item.precio);
    renderizarCarritoDespacho();
    renderizarPanelCatalogoCsg();
}

function alCambiarPrecioItemDespacho(idx, val) {
    const item = CARRITO_DESPACHO[idx];
    if (!item) return;
    let p = parseFloat(val);
    if (isNaN(p) || p < 0) p = 0;
    item.precio = round2(p);
    item.subtotal = round2(item.cantidad * item.precio);
    renderizarCarritoDespacho();
}

function quitarItemDespacho(idx) {
    CARRITO_DESPACHO.splice(idx, 1);
    renderizarCarritoDespacho();
    renderizarPanelCatalogoCsg();
}

function limpiarCarritoDespacho() {
    CARRITO_DESPACHO = [];
    renderizarCarritoDespacho();
    renderizarPanelCatalogoCsg();
}

function actualizarTotalesDespacho() {
    let botBase = 0, val = 0;
    CARRITO_DESPACHO.forEach(i => {
        const factor = Math.max(1, parseInt(i.factor || 1, 10));
        botBase += (i.cantidad * factor);
        val = round2(val + i.subtotal);
    });
    document.getElementById('csgTxtTotalBotellas').textContent = String(botBase);
    document.getElementById('csgTxtTotalValor').textContent = fmtMoney(val);
}

async function guardarNuevaConsignacion(e) {
    e.preventDefault();
    if (procesandoAccionCsg) return;

    if (CARRITO_DESPACHO.length === 0) {
        mostrarToast('Debe agregar al menos un artículo para el despacho.');
        return;
    }

    const clienteId = document.getElementById('csgCliente')?.value;
    const evento = document.getElementById('csgNombreEvento')?.value.trim();
    const responsable = document.getElementById('csgResponsable')?.value.trim();
    const fechaRetorno = document.getElementById('csgFechaRetorno')?.value;
    const almacenId = parseInt(document.getElementById('csgAlmacen')?.value, 10);
    const montoFianza = round2(parseFloat(document.getElementById('csgMontoFianza')?.value) || 0);
    const selMet = document.getElementById('csgMetodoFianza');
    const metodoFianza = parseInt(selMet?.value || '0', 10);
    const codFianza = selMet?.options[selMet.selectedIndex]?.getAttribute('data-codigo') || 'EFECTIVO';
    const supervisorId = document.getElementById('csgSupervisor')?.value;
    const pin = document.getElementById('csgPin')?.value.trim();

    if (!clienteId || !evento || !responsable || !fechaRetorno || !supervisorId || !pin) {
        mostrarToast('Complete todos los campos obligatorios y la autorización del supervisor.');
        return;
    }

    if (DOMICILIO_CSG_CONFIG.activo && (!DOMICILIO_CSG_CONFIG.zona_id || !DOMICILIO_CSG_CONFIG.direccion)) {
        mostrarToast('Complete la Zona de Envío y la Dirección de Entrega a domicilio.');
        abrirModalDomicilioCsg();
        return;
    }

    const fianzaDatos = {};
    if (montoFianza > 0) {
        if (codFianza === 'TRANSFERENCIA') {
            fianzaDatos.cuenta_bancaria_id = parseInt(document.getElementById('fianzaCuentaId')?.value || '0', 10);
            fianzaDatos.banco_origen = (document.getElementById('fianzaBancoOrigen')?.value || '').trim();
            fianzaDatos.numero_referencia = (document.getElementById('fianzaRefTrf')?.value || '').trim();
        } else if (codFianza === 'TARJETA') {
            fianzaDatos.tipo_tarjeta = document.getElementById('fianzaTipoTarj')?.value || 'CREDITO';
            fianzaDatos.marca_tarjeta = document.getElementById('fianzaMarcaTarj')?.value || 'VISA';
            fianzaDatos.ultimos_4 = (document.getElementById('fianzaUlt4')?.value || '').trim();
            fianzaDatos.numero_autorizacion = (document.getElementById('fianzaAutTarj')?.value || '').trim();
        } else if (codFianza === 'CHEQUE') {
            fianzaDatos.banco_emisor = (document.getElementById('fianzaBancoChq')?.value || '').trim();
            fianzaDatos.numero_cheque = (document.getElementById('fianzaNumChq')?.value || '').trim();
            fianzaDatos.cuenta_bancaria_id = parseInt(document.getElementById('fianzaCuentaChq')?.value || '0', 10);
        }
    }

    const btn = document.getElementById('btnGuardarNuevaConsignacion');
    procesandoAccionCsg = true;
    btn.disabled = true;
    btn.textContent = 'Procesando despacho y reserva...';

    try {
        const resp = await fetch('procesar_consignaciones.php?accion=crear_consignacion', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({
                accion: 'crear_consignacion',
                cliente_id: clienteId,
                nombre_evento: evento,
                responsable_evento: responsable,
                fecha_estimada_retorno: fechaRetorno,
                almacen_id: almacenId,
                monto_deposito_garantia: montoFianza,
                metodo_garantia_id: metodoFianza,
                fianza_datos: fianzaDatos,
                supervisor_id: supervisorId,
                pin_autorizacion: pin,
                es_a_domicilio: DOMICILIO_CSG_CONFIG.activo,
                zona_id: DOMICILIO_CSG_CONFIG.activo ? DOMICILIO_CSG_CONFIG.zona_id : null,
                direccion_entrega: DOMICILIO_CSG_CONFIG.activo ? DOMICILIO_CSG_CONFIG.direccion : '',
                chofer_preferido_id: DOMICILIO_CSG_CONFIG.activo ? (DOMICILIO_CSG_CONFIG.chofer_id || null) : null,
                vehiculo_preferido_id: DOMICILIO_CSG_CONFIG.activo ? (DOMICILIO_CSG_CONFIG.vehiculo_id || null) : null,
                enviar_correo: Boolean(document.getElementById('chkEnviarCorreoNuevaCsg')?.checked),
                items: CARRITO_DESPACHO.map(i => {
                    const factor = Math.max(1, parseInt(i.factor || 1, 10));
                    const udsBase = i.cantidad * factor;
                    const precioBase = i.precio / factor;
                    return {
                        producto_maestro_id: i.producto_id,
                        lote_id: i.lote_id,
                        presentacion_usada: i.presentacion || 'Unidad (x1)',
                        cantidad_presentacion: i.cantidad,
                        factor_multiplicador: factor,
                        cantidad_despachada: udsBase,
                        precio_pactado_unitario: round2(precioBase),
                        subtotal_linea: round2(i.subtotal)
                    };
                })
            })
        });
        const res = await leerJsonSeguro(resp);
        if (res.ok) {
            mostrarToast(res.mensaje, 'exito');
            setTimeout(() => window.location.reload(), 900);
        } else {
            mostrarToast('Error en Consignación: ' + res.mensaje);
        }
    } catch (err) {
        mostrarToast('Error de conexión al procesar la consignación: ' + err.message);
    } finally {
        procesandoAccionCsg = false;
        btn.disabled = false;
        btn.textContent = DOMICILIO_CSG_CONFIG.activo
            ? '🚚 Guardar Consignación a Domicilio'
            : '📦 Despachar y Reservar Stock';
    }
}

// ============================================================================
// FASE 3 Y 5: PROGRAMAR VIAJES (DESPACHO Y RETORNO) + SEGUIMIENTO EN VIVO
// ============================================================================
async function abrirModalProgramarViaje(csgId, tipoViaje = 'DESPACHO', iniciarRetorno = false) {
    try {
        const url = `procesar_consignaciones.php?accion=obtener_opciones_viaje&consignacion_id=${encodeURIComponent(csgId)}&tipo_viaje=${encodeURIComponent(tipoViaje)}&iniciar_retorno=${iniciarRetorno ? '1' : '0'}`;
        const resp = await fetch(url);
        const res = await leerJsonSeguro(resp);
        if (!res.ok) {
            mostrarToast(res.mensaje);
            return;
        }

        VIAJE_OPCIONES_ACTUAL = res.data;
        const csg = res.data.consignacion;
        const choferes = res.data.choferes || [];
        const vehiculos = res.data.vehiculos || [];
        const items = res.data.items || [];
        const numViaje = res.data.siguiente_numero_viaje || 1;
        const esRetorno = (tipoViaje === 'RETORNO');

        document.getElementById('formProgramarViaje').reset();
        document.getElementById('viajeConsignacionId').value = csg.id;
        document.getElementById('viajeTipoInput').value = tipoViaje;

        document.getElementById('tituloModalProgramarViaje').innerHTML = esRetorno
            ? `<span>🔄</span> Programar Viaje de Retorno #${numViaje} (Recogida Post-Evento)`
            : `<span>🚚</span> Programar Viaje de Despacho #${numViaje}`;

        document.getElementById('viajeBannerInfo').innerHTML = `
            <div style="display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 8px;">
                <div>
                    <strong style="color: #251c16; font-size: 0.92rem;">${escHtml(csg.numero_consignacion)}</strong> •
                    <strong>${escHtml(csg.cliente_nombre)}</strong> (${escHtml(csg.nombre_evento)})
                    <div style="color: #1e6091; font-weight: 600; margin-top: 2px;">
                        📍 Zona: <strong>${escHtml(csg.zona_nombre || 'Sin zona')}</strong> &nbsp;•&nbsp; 🏠 ${escHtml(csg.direccion_entrega || '')}
                    </div>
                </div>
                <span class="viaje-tipo-pill viaje-tipo-${escHtml(tipoViaje)}">
                    ${esRetorno ? `🔄 RETORNO #${numViaje}` : `🚚 DESPACHO #${numViaje}`}
                </span>
            </div>`;

        const secSelectores = document.getElementById('viajeSeccionSelectores');
        const panelSinSaldo = document.getElementById('viajePanelSinSaldoRetorno');
        const btnSubmit = document.getElementById('btnConfirmarSalidaViaje');

        if (esRetorno && items.length === 0) {
            secSelectores.style.display = 'none';
            panelSinSaldo.style.display = 'block';
            btnSubmit.style.display = 'none';
            abrirModal('modalProgramarViaje');
            return;
        }

        secSelectores.style.display = 'block';
        panelSinSaldo.style.display = 'none';
        btnSubmit.style.display = 'inline-flex';
        btnSubmit.textContent = esRetorno
            ? `🔄 Despachar Unidad de Retorno #${numViaje} (EN RUTA)`
            : `🚚 Confirmar Salida Viaje #${numViaje} (EN RUTA)`;

        // 1. Choferes disponibles asignados a la zona
        const selChofer = document.getElementById('viajeChoferId');
        const avisoChofer = document.getElementById('viajeAvisoChofer');
        const choferPrefId = res.data.chofer_preferido_id ? String(res.data.chofer_preferido_id) : '';
        if (choferes.length === 0) {
            selChofer.innerHTML = `<option value="">-- Sin choferes DISPONIBLES en zona ${escHtml(csg.zona_nombre || '')} --</option>`;
            avisoChofer.innerHTML = `<span style="color:#c62828; font-weight:700;">⚠️ No hay choferes activos en DISPONIBLE con la zona «${escHtml(csg.zona_nombre || '')}» asignada.</span>`;
        } else {
            selChofer.innerHTML = choferes.map(ch => {
                const esPrin = (ch.es_ruta_principal === true || ch.es_ruta_principal === 't' || ch.es_ruta_principal == 1);
                return `<option value="${escHtml(ch.empleado_id)}">${esPrin ? '★ ' : ''}${escHtml(ch.nombre_razon_social)} (${escHtml(ch.categoria_licencia)} • ${escHtml(ch.telefono_movil)})</option>`;
            }).join('');
            if (choferPrefId && Array.from(selChofer.options).some(o => o.value === choferPrefId)) {
                selChofer.value = choferPrefId;
                avisoChofer.innerHTML = `<span style="color:#2e7d52; font-weight:600;">✓ Chofer preseleccionado de la consignación (${choferes.length} disponibles).</span>`;
            } else {
                avisoChofer.textContent = `${choferes.length} chofer(es) disponible(s) asignado(s) a esta zona.`;
            }
        }

        // 2. Vehículos disponibles (CONSIGNACION/AMBOS y sin turno activo de repartidor)
        const selVeh = document.getElementById('viajeVehiculoId');
        const avisoVeh = document.getElementById('viajeAvisoVehiculo');
        const vehPrefId = res.data.vehiculo_preferido_id ? Number(res.data.vehiculo_preferido_id) : 0;
        if (vehiculos.length === 0) {
            selVeh.innerHTML = `<option value="" data-capacidad="0">-- Sin vehículos DISPONIBLES para consignación --</option>`;
            avisoVeh.innerHTML = `<span style="color:#c62828; font-weight:700;">⚠️ No hay vehículos CONSIGNACION/AMBOS en DISPONIBLE libres de turno delivery.</span>`;
        } else {
            selVeh.innerHTML = vehiculos.map(v =>
                `<option value="${v.id}" data-capacidad="${v.capacidad_max_unidades}">${escHtml(v.placa)} • ${escHtml(v.tipo_vehiculo)} ${escHtml(v.marca)} ${escHtml(v.modelo)} (Cap. máx: ${v.capacidad_max_unidades} uds.)</option>`
            ).join('');
            if (vehPrefId > 0 && Array.from(selVeh.options).some(o => Number(o.value) === vehPrefId)) {
                selVeh.value = String(vehPrefId);
                avisoVeh.innerHTML = `<span style="color:#2e7d52; font-weight:600;">✓ Vehículo preseleccionado de la consignación (${vehiculos.length} disponibles).</span>`;
            } else {
                avisoVeh.textContent = `${vehiculos.length} vehículo(s) disponible(s) fuera de turno activo de delivery.`;
            }
        }

        // 3. Tabla de productos/lotes
        document.getElementById('thColReferenciaViaje').textContent = esRetorno ? 'Entregadas al Cliente' : 'Total Consignación';
        document.getElementById('thColPendienteViaje').textContent = esRetorno ? 'Máx. por Recoger' : 'Pendiente Despachar';

        document.getElementById('tbodyItemsProgramarViaje').innerHTML = items.map((it, idx) => {
            const refCant = esRetorno ? Number(it.entregado_cliente || 0) : Number(it.cantidad_despachada || 0);
            const saldo = Number(it.saldo_disponible_viaje || 0);
            return `
                <tr class="fila-carga-viaje"
                    data-prod-id="${it.producto_maestro_id}"
                    data-lote-id="${it.lote_id}"
                    data-saldo="${saldo}">
                    <td>
                        <strong>${escHtml(it.producto_nombre)}</strong>
                        <div style="font-size: 0.73rem; color: #7a6b5d;">${escHtml(it.sku)}</div>
                    </td>
                    <td><span class="code-inline" style="font-size: 0.75rem;">${escHtml(it.numero_lote)}</span></td>
                    <td class="text-center" style="font-family: var(--font-mono);">${refCant} uds</td>
                    <td class="text-center" style="font-family: var(--font-mono); font-weight: 800; color: #1e6091;">${saldo} uds</td>
                    <td class="text-center">
                        <input type="number" min="0" max="${saldo}" value="0"
                            class="form-control input-carga-viaje"
                            data-idx="${idx}"
                            style="width: 92px; height: 30px; margin: 0 auto; text-align: center; font-weight: 700; font-family: var(--font-mono);"
                            oninput="alEditarInputCargaViaje(this)" />
                    </td>
                </tr>`;
        }).join('');

        if (esRetorno) {
            recalcularCapacidadViaje();
        } else {
            autoCargarHastaCapacidadViaje();
        }
        abrirModal('modalProgramarViaje');
    } catch (err) {
        mostrarToast('No se pudo abrir la programación del viaje: ' + err.message);
    }
}

function obtenerCapacidadVehiculoSeleccionado() {
    const sel = document.getElementById('viajeVehiculoId');
    const opt = sel?.options[sel.selectedIndex];
    return parseInt(opt?.getAttribute('data-capacidad') || '0', 10) || 0;
}

function autoCargarHastaCapacidadViaje() {
    let capRestante = obtenerCapacidadVehiculoSeleccionado();
    document.querySelectorAll('#tbodyItemsProgramarViaje .fila-carga-viaje').forEach(fila => {
        const saldo = parseInt(fila.getAttribute('data-saldo') || '0', 10) || 0;
        const inp = fila.querySelector('.input-carga-viaje');
        if (!inp) return;
        if (capRestante <= 0) {
            inp.value = '0';
        } else {
            const asig = Math.min(saldo, capRestante);
            inp.value = String(asig);
            capRestante -= asig;
        }
    });
    recalcularCapacidadViaje();
}

function limpiarCargaViaje() {
    document.querySelectorAll('#tbodyItemsProgramarViaje .input-carga-viaje').forEach(inp => { inp.value = '0'; });
    recalcularCapacidadViaje();
}

function alEditarInputCargaViaje(inp) {
    const fila = inp.closest('.fila-carga-viaje');
    const maxSaldo = parseInt(fila?.getAttribute('data-saldo') || '0', 10) || 0;
    let v = parseInt(inp.value || '0', 10);
    if (isNaN(v) || v < 0) v = 0;
    if (v > maxSaldo) {
        v = maxSaldo;
        inp.value = String(maxSaldo);
    }
    recalcularCapacidadViaje();
}

function recalcularCapacidadViaje() {
    const capMax = obtenerCapacidadVehiculoSeleccionado();
    let totalCargado = 0;
    document.querySelectorAll('#tbodyItemsProgramarViaje .input-carga-viaje').forEach(inp => {
        totalCargado += Math.max(0, parseInt(inp.value || '0', 10) || 0);
    });

    document.getElementById('txtUnidadesCargadasViaje').textContent = String(totalCargado);
    document.getElementById('txtCapacidadMaxViaje').textContent = String(capMax);

    const barra = document.getElementById('barraCapacidadViaje');
    const pct = capMax > 0 ? Math.min(100, Math.round((totalCargado / capMax) * 100)) : 0;
    if (barra) {
        barra.style.width = `${pct}%`;
        barra.classList.remove('warn', 'over');
        if (capMax > 0 && totalCargado > capMax) {
            barra.classList.add('over');
        } else if (pct >= 85) {
            barra.classList.add('warn');
        }
    }

    const choferOk = Boolean(document.getElementById('viajeChoferId')?.value);
    const vehOk = Boolean(document.getElementById('viajeVehiculoId')?.value) && capMax > 0;
    const btn = document.getElementById('btnConfirmarSalidaViaje');
    if (btn) {
        btn.disabled = !(choferOk && vehOk && totalCargado > 0 && totalCargado <= capMax);
    }
}

function irDirectoALiquidarDesdeViaje() {
    const csgId = parseInt(document.getElementById('viajeConsignacionId')?.value || '0', 10);
    cerrarModal('modalProgramarViaje');
    if (csgId > 0) abrirModalLiquidacion(csgId);
}

async function guardarViajeProgramado(e) {
    e.preventDefault();
    if (procesandoAccionCsg) return;

    const csgId = parseInt(document.getElementById('viajeConsignacionId')?.value || '0', 10);
    const tipoViaje = document.getElementById('viajeTipoInput')?.value || 'DESPACHO';
    const choferId = document.getElementById('viajeChoferId')?.value || '';
    const vehiculoId = parseInt(document.getElementById('viajeVehiculoId')?.value || '0', 10);
    const capMax = obtenerCapacidadVehiculoSeleccionado();
    const obs = (document.getElementById('viajeObservaciones')?.value || '').trim();

    if (!choferId || vehiculoId <= 0) {
        mostrarToast('Seleccione un chofer disponible y un vehículo disponible.');
        return;
    }

    const items = [];
    let total = 0;
    document.querySelectorAll('#tbodyItemsProgramarViaje .fila-carga-viaje').forEach(fila => {
        const cant = Math.max(0, parseInt(fila.querySelector('.input-carga-viaje')?.value || '0', 10) || 0);
        if (cant > 0) {
            items.push({
                producto_maestro_id: parseInt(fila.getAttribute('data-prod-id'), 10),
                lote_id: parseInt(fila.getAttribute('data-lote-id'), 10),
                cantidad_enviada: cant
            });
            total += cant;
        }
    });

    if (total <= 0) {
        mostrarToast('Debe cargar al menos 1 unidad en el viaje.');
        return;
    }
    if (total > capMax) {
        mostrarToast(`La carga (${total} uds.) supera la capacidad máxima del vehículo (${capMax} uds.).`);
        return;
    }

    const btn = document.getElementById('btnConfirmarSalidaViaje');
    const txtOriginal = btn.textContent;
    procesandoAccionCsg = true;
    btn.disabled = true;
    btn.textContent = 'Despachando viaje...';

    try {
        const resp = await fetch('procesar_consignaciones.php?accion=programar_viaje_consignacion', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({
                accion: 'programar_viaje_consignacion',
                consignacion_id: csgId,
                tipo_viaje: tipoViaje,
                chofer_id: choferId,
                vehiculo_id: vehiculoId,
                observaciones: obs,
                items
            })
        });
        const res = await leerJsonSeguro(resp);
        if (res.ok) {
            mostrarToast(res.mensaje, 'exito');
            setTimeout(() => { window.location.href = 'consignaciones.php?tab=seguimiento'; }, 850);
        } else {
            mostrarToast(res.mensaje);
            btn.disabled = false;
        }
    } catch (err) {
        mostrarToast('Error al programar el viaje: ' + err.message);
        btn.disabled = false;
    } finally {
        procesandoAccionCsg = false;
        btn.textContent = txtOriginal;
    }
}

// ============================================================================
// FASE 4 Y 5: CONFIRMAR ENTREGA / LLEGADA Y MERMA_ROTURA EN SEGUIMIENTO
// ============================================================================
let CONF_VIAJE_ACTUAL = null;
const LABELS_CALIF_VIAJE = {
    1: '1/5 • Muy malo',
    2: '2/5 • Regular',
    3: '3/5 • Bueno',
    4: '4/5 • Muy bueno',
    5: '5/5 • Excelente'
};

function seleccionarCalificacionViaje(valor) {
    const inp = document.getElementById('confCalificacionViaje');
    if (!inp) return;
    const v = parseInt(valor, 10) || 0;
    inp.value = (v >= 1 && v <= 5) ? String(v) : '';
    actualizarEstrellasViaje(v, false);
}

function actualizarEstrellasViaje(valor, soloLectura = false) {
    const v = parseInt(valor, 10) || 0;
    document.querySelectorAll('#confEstrellasBar .csg-star-btn').forEach(btn => {
        const s = parseInt(btn.getAttribute('data-star') || '0', 10);
        btn.classList.toggle('active', s <= v);
        btn.disabled = Boolean(soloLectura);
    });
    const lbl = document.getElementById('confLblCalificacion');
    if (lbl) {
        lbl.textContent = v >= 1 && v <= 5 ? (LABELS_CALIF_VIAJE[v] || `${v}/5`) : 'Sin calificar';
        lbl.style.color = v >= 1 ? '#8c581c' : '#7a6b5d';
    }
    const btnClear = document.getElementById('btnConfLimpiarEstrellas');
    if (btnClear) {
        btnClear.style.display = (!soloLectura && v >= 1) ? 'inline-flex' : 'none';
    }
}

function usarResponsableEventoReceptor() {
    const inp = document.getElementById('confRecibidoPor');
    if (!inp || !CONF_VIAJE_ACTUAL) return;
    const nombre = (CONF_VIAJE_ACTUAL.responsable_evento || CONF_VIAJE_ACTUAL.cliente_nombre || '').trim();
    if (nombre) {
        inp.value = nombre;
        inp.focus();
    }
}

function agregarObsRapidaViaje(texto) {
    const t = String(texto || '').trim();
    if (!t) return;
    // Si hay alguna fila con rotura > 0 y observación vacía, también sugerir ahí o llenar observaciones del viaje
    const filaRotSinObs = Array.from(document.querySelectorAll('#tbodyConfirmarViaje .fila-conf-viaje')).find(f => {
        const rot = parseInt(f.querySelector('.inp-conf-rota')?.value || '0', 10) || 0;
        const obs = (f.querySelector('.inp-conf-obs')?.value || '').trim();
        return rot > 0 && !obs;
    });
    if (filaRotSinObs && /rota|golpeada|dañ/i.test(t)) {
        const inpRow = filaRotSinObs.querySelector('.inp-conf-obs');
        if (inpRow) {
            inpRow.value = t;
            inpRow.focus();
            return;
        }
    }
    const area = document.getElementById('confObservacionesViaje');
    if (!area || area.disabled) return;
    const actual = area.value.trim();
    if (!actual) {
        area.value = t;
    } else if (!actual.includes(t)) {
        area.value = actual + ' ' + t;
    }
    area.focus();
}

function renderEstrellasTexto(calif) {
    const v = parseInt(calif, 10) || 0;
    if (v < 1 || v > 5) return '';
    return `<span style="color:#d48f22; letter-spacing:1px;" title="${v}/5 estrellas">${'★'.repeat(v)}${'☆'.repeat(5 - v)}</span> <small style="color:#7a6b5d;">(${v}/5)</small>`;
}

async function abrirModalConfirmarViaje(envioId, soloLectura = false) {
    try {
        const resp = await fetch(`procesar_consignaciones.php?accion=obtener_detalle_viaje&envio_id=${encodeURIComponent(envioId)}`);
        const res = await leerJsonSeguro(resp);
        if (!res.ok) {
            mostrarToast(res.mensaje);
            return;
        }

        const ev = res.data.envio;
        CONF_VIAJE_ACTUAL = ev;
        const items = res.data.items || [];
        const esRetorno = (String(ev.tipo_viaje).toUpperCase() === 'RETORNO');
        const yaConfirmado = soloLectura || !['EN_RUTA', 'PROGRAMADO'].includes(String(ev.estado).toUpperCase());

        document.getElementById('confEnvioId').value = ev.id;
        document.getElementById('confTipoViaje').value = ev.tipo_viaje;

        document.getElementById('tituloModalConfirmarViaje').innerHTML = yaConfirmado
            ? `<span>📋</span> Acta de ${esRetorno ? 'Retorno' : 'Entrega'} • Viaje #${ev.numero_viaje}`
            : (esRetorno
                ? `<span>🔄</span> Confirmar Llegada de Retorno al Almacén • Viaje #${ev.numero_viaje}`
                : `<span>✅</span> Confirmar Entrega al Cliente e Incidencias • Viaje #${ev.numero_viaje}`);

        document.getElementById('thConfEntregadas').textContent = esRetorno ? 'Recibidas Sanas *' : 'Entregadas Sanas *';

        const estadoLbl = ev.estado === 'EN_RUTA' ? '🚚 EN RUTA' : (ev.estado === 'ENTREGADO' ? '✅ ENTREGADO' : ev.estado);
        document.getElementById('confBannerViaje').innerHTML = `
            <div style="display: flex; justify-content: space-between; align-items: flex-start; flex-wrap: wrap; gap: 10px;">
                <div style="display: flex; flex-direction: column; gap: 5px;">
                    <div style="display: flex; align-items: center; gap: 7px; flex-wrap: wrap;">
                        <span class="code-inline" style="font-weight: 700; font-size: 0.74rem;">${escHtml(ev.numero_consignacion)}</span>
                        <strong style="color: #251c16; font-size: 0.90rem;">${escHtml(ev.cliente_nombre)}</strong>
                        <span style="color: #7a6b5d; font-size: 0.78rem;">• ${escHtml(ev.nombre_evento)}</span>
                    </div>
                    <div style="display: flex; align-items: center; gap: 8px; flex-wrap: wrap; font-size: 0.78rem; color: #5f5246;">
                        <span>👨‍✈️ <strong>${escHtml(ev.chofer_nombre)}</strong> <span class="seg-cat-chip">${escHtml(ev.categoria_licencia)}</span></span>
                        <span>•</span>
                        <span>🚚 <span class="csg-pick-plate" style="margin-left: 0;">${escHtml(ev.vehiculo_placa)}</span> ${escHtml(ev.vehiculo_marca)} ${escHtml(ev.vehiculo_modelo)}</span>
                    </div>
                    <div style="display: flex; align-items: center; gap: 6px; flex-wrap: wrap;">
                        <span class="seg-zona-chip">📍 ${escHtml(ev.zona_nombre || 'Zona')}</span>
                        <span style="font-size: 0.76rem; color: #5c4a39;">${escHtml(ev.direccion_entrega || '')}</span>
                    </div>
                </div>
                <span class="viaje-est-pill viaje-est-${escHtml(ev.estado)}" style="white-space: nowrap;">${escHtml(estadoLbl)}</span>
            </div>`;

        document.getElementById('tbodyConfirmarViaje').innerHTML = items.map(it => {
            const env = parseInt(it.cantidad_enviada, 10) || 0;
            const entInit = yaConfirmado ? (parseInt(it.cantidad_entregada, 10) || 0) : env;
            const rotInit = yaConfirmado ? (parseInt(it.cantidad_rota_merma, 10) || 0) : 0;
            const obsInit = it.observacion_incidencia || '';

            return `
                <tr class="fila-conf-viaje"
                    data-prod-id="${it.producto_maestro_id}"
                    data-lote-id="${it.lote_id}"
                    data-enviada="${env}">
                    <td>
                        <div style="font-weight: 700; color: #251c16;">${escHtml(it.producto_nombre)}</div>
                        <div style="display: flex; align-items: center; gap: 6px; flex-wrap: wrap; font-size: 0.73rem; color: #7a6b5d; margin-top: 2px;">
                            <span>${escHtml(it.sku)}</span>
                            <span class="code-inline" style="white-space: nowrap; font-size: 0.70rem;">${escHtml(it.numero_lote)}</span>
                        </div>
                    </td>
                    <td class="text-center">
                        <span class="seg-carga-pill" style="font-family: var(--font-mono); font-weight: 800;">${env}</span>
                    </td>
                    <td class="text-center">
                        <input type="number" min="0" max="${env}" value="${entInit}"
                            class="form-control inp-conf-entregada"
                            ${yaConfirmado ? 'readonly disabled' : ''}
                            style="width: 82px; height: 32px; margin: 0 auto; text-align: center; font-weight: 700; color: #2e7d52; border-color: #c2e5d1;"
                            oninput="alCambiarCantConfirmacionViaje(this, 'entregada')" />
                    </td>
                    <td class="text-center">
                        <input type="number" min="0" max="${env}" value="${rotInit}"
                            class="form-control inp-conf-rota"
                            ${yaConfirmado ? 'readonly disabled' : ''}
                            style="width: 82px; height: 32px; margin: 0 auto; text-align: center; font-weight: 700; color: #c62828; border-color: #efc7c2;"
                            oninput="alCambiarCantConfirmacionViaje(this, 'rota')" />
                    </td>
                    <td>
                        <input type="text" maxlength="220" value="${escHtml(obsInit)}"
                            class="form-control inp-conf-obs"
                            ${yaConfirmado ? 'readonly disabled' : ''}
                            placeholder="Ej: Botella rota por frenazo en ruta..."
                            style="width: 100%; height: 32px; font-size: 0.79rem;" />
                    </td>
                </tr>`;
        }).join('');

        const btnSave = document.getElementById('btnGuardarConfirmacionViaje');
        const wrapIrLiq = document.getElementById('confWrapIrALiquidar');

        if (yaConfirmado) {
            btnSave.style.display = 'none';
            wrapIrLiq.style.display = 'none';
        } else {
            btnSave.style.display = 'inline-flex';
            btnSave.textContent = esRetorno
                ? '✅ Confirmar Llegada al Almacén y Liberar Stock'
                : '✅ Confirmar Entrega y Liberar Chofer / Vehículo';
            wrapIrLiq.style.display = esRetorno ? 'block' : 'none';
            if (esRetorno) {
                document.getElementById('chkAbrirLiquidacionTrasRetorno').checked = true;
            }
        }

        const inpRecibido = document.getElementById('confRecibidoPor');
        const inpObsViaje = document.getElementById('confObservacionesViaje');
        const btnResp = document.getElementById('btnConfUsarResponsable');
        const chipsWrap = document.getElementById('confChipsObsWrap');

        if (inpRecibido) {
            inpRecibido.value = ev.recibido_por || '';
            inpRecibido.readOnly = yaConfirmado;
            inpRecibido.disabled = yaConfirmado;
        }
        if (inpObsViaje) {
            inpObsViaje.value = ev.observaciones || '';
            inpObsViaje.readOnly = yaConfirmado;
            inpObsViaje.disabled = yaConfirmado;
        }
        if (btnResp) btnResp.style.display = yaConfirmado ? 'none' : 'inline-flex';
        if (chipsWrap) chipsWrap.style.display = yaConfirmado ? 'none' : 'flex';

        const califVal = ev.calificacion_viaje ? parseInt(ev.calificacion_viaje, 10) : 0;
        const inpCalif = document.getElementById('confCalificacionViaje');
        if (inpCalif) inpCalif.value = (califVal >= 1 && califVal <= 5) ? String(califVal) : '';
        actualizarEstrellasViaje(califVal, yaConfirmado);

        recalcularResumenConfirmacionViaje();
        abrirModal('modalConfirmarViaje');
    } catch (err) {
        mostrarToast('No se pudo cargar el viaje: ' + err.message);
    }
}

function alCambiarCantConfirmacionViaje(input, campo) {
    const fila = input.closest('.fila-conf-viaje');
    if (!fila) return;
    const env = parseInt(fila.getAttribute('data-enviada') || '0', 10) || 0;
    const inpEnt = fila.querySelector('.inp-conf-entregada');
    const inpRot = fila.querySelector('.inp-conf-rota');
    const inpObs = fila.querySelector('.inp-conf-obs');

    let ent = parseInt(inpEnt.value || '0', 10);
    let rot = parseInt(inpRot.value || '0', 10);
    if (isNaN(ent) || ent < 0) ent = 0;
    if (isNaN(rot) || rot < 0) rot = 0;

    if (campo === 'rota') {
        if (rot > env) rot = env;
        inpRot.value = String(rot);
        // Ajustar entregadas automáticamente al restar las rotas
        ent = Math.max(0, env - rot);
        inpEnt.value = String(ent);
    } else {
        if (ent > env) ent = env;
        inpEnt.value = String(ent);
        if (ent + rot > env) {
            rot = Math.max(0, env - ent);
            inpRot.value = String(rot);
        }
    }

    if (inpObs) {
        inpObs.required = (rot > 0);
        inpObs.style.borderColor = (rot > 0 && !inpObs.value.trim()) ? '#c62828' : '';
    }

    recalcularResumenConfirmacionViaje();
}

function recalcularResumenConfirmacionViaje() {
    let totSanas = 0;
    let totRotas = 0;
    document.querySelectorAll('#tbodyConfirmarViaje .fila-conf-viaje').forEach(fila => {
        totSanas += Math.max(0, parseInt(fila.querySelector('.inp-conf-entregada')?.value || '0', 10) || 0);
        totRotas += Math.max(0, parseInt(fila.querySelector('.inp-conf-rota')?.value || '0', 10) || 0);
    });

    document.getElementById('confTxtTotalSanas').textContent = String(totSanas);
    document.getElementById('confTxtTotalRotas').textContent = String(totRotas);
    const avisoMerma = document.getElementById('confAvisoMermaAuto');
    if (avisoMerma) avisoMerma.style.display = (totRotas > 0) ? 'block' : 'none';
}

async function guardarConfirmacionViaje(e) {
    e.preventDefault();
    if (procesandoAccionCsg) return;

    const envioId = parseInt(document.getElementById('confEnvioId')?.value || '0', 10);
    const recibidoPor = (document.getElementById('confRecibidoPor')?.value || '').trim();
    const califStr = (document.getElementById('confCalificacionViaje')?.value || '').trim();
    const calificacionViaje = califStr ? parseInt(califStr, 10) : null;
    const obsViaje = (document.getElementById('confObservacionesViaje')?.value || '').trim();
    const items = [];

    if (recibidoPor.length < 2) {
        mostrarToast('Debe indicar quién recibió la entrega (Recibido por).');
        document.getElementById('confRecibidoPor')?.focus();
        return;
    }

    for (const fila of document.querySelectorAll('#tbodyConfirmarViaje .fila-conf-viaje')) {
        const env = parseInt(fila.getAttribute('data-enviada') || '0', 10) || 0;
        const ent = Math.max(0, parseInt(fila.querySelector('.inp-conf-entregada')?.value || '0', 10) || 0);
        const rot = Math.max(0, parseInt(fila.querySelector('.inp-conf-rota')?.value || '0', 10) || 0);
        const obs = (fila.querySelector('.inp-conf-obs')?.value || '').trim();

        if (ent + rot > env) {
            mostrarToast('La suma de unidades sanas + rotas no puede superar la cantidad enviada.');
            return;
        }
        if (rot > 0 && !obs) {
            mostrarToast('Debe escribir la observación de incidencia en los productos con rotura/merma.');
            fila.querySelector('.inp-conf-obs')?.focus();
            return;
        }

        items.push({
            producto_maestro_id: parseInt(fila.getAttribute('data-prod-id'), 10),
            lote_id: parseInt(fila.getAttribute('data-lote-id'), 10),
            cantidad_entregada: ent,
            cantidad_rota_merma: rot,
            observacion_incidencia: obs
        });
    }

    const btn = document.getElementById('btnGuardarConfirmacionViaje');
    const txtOrig = btn.textContent;
    procesandoAccionCsg = true;
    btn.disabled = true;
    btn.textContent = 'Procesando confirmación...';

    try {
        const resp = await fetch('procesar_consignaciones.php?accion=confirmar_viaje_consignacion', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({
                accion: 'confirmar_viaje_consignacion',
                envio_id: envioId,
                recibido_por: recibidoPor,
                calificacion_viaje: calificacionViaje,
                observaciones: obsViaje,
                items
            })
        });
        const res = await leerJsonSeguro(resp);
        if (res.ok) {
            mostrarToast(res.mensaje, 'exito');
            const abrirLiq = Boolean(document.getElementById('chkAbrirLiquidacionTrasRetorno')?.checked);
            cerrarModal('modalConfirmarViaje');

            if (res.listo_para_liquidar && abrirLiq && res.consignacion_id) {
                PENDIENTE_RECARGA_TRAS_MODAL_LIQ = true;
                setTimeout(() => abrirModalLiquidacion(res.consignacion_id), 350);
            } else {
                setTimeout(() => { window.location.href = 'consignaciones.php?tab=seguimiento'; }, 850);
            }
        } else {
            mostrarToast(res.mensaje);
            btn.disabled = false;
        }
    } catch (err) {
        mostrarToast('Error al confirmar el viaje: ' + err.message);
        btn.disabled = false;
    } finally {
        procesandoAccionCsg = false;
        btn.textContent = txtOrig;
    }
}

// ============================================================================
// FASE 2: REGISTRO DE RETORNO FÍSICO
// ============================================================================
async function abrirModalRetorno(csgId) {
    try {
        const resp = await fetch(`procesar_consignaciones.php?accion=obtener_detalle_consignacion&id=${encodeURIComponent(csgId)}`);
        const res = await leerJsonSeguro(resp);
        if (!res.ok) { mostrarToast(res.mensaje); return; }

        const csg = res.data.consignacion;
        const det = res.data.detalles || [];

        document.getElementById('formRetornoFisico').reset();
        document.getElementById('retConsignacionId').value = csg.id;
        document.getElementById('retCabeceraInfo').innerHTML = `
            <div style="display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 10px;">
                <div>
                    <h4 style="font-size: 1rem; color: #251c16; margin-bottom: 4px;">
                        Expediente: <span class="code-inline" style="font-weight: 700;">${escHtml(csg.numero_consignacion)}</span> • ${escHtml(csg.nombre_evento)}
                    </h4>
                    <div style="font-size: 0.8rem; color: #8c8173;">
                        Cliente: <strong>${escHtml(csg.cliente_nombre)}</strong> (${escHtml(csg.cliente_rnc || 'S/D')}) • Contacto: ${escHtml(csg.responsable_evento)}
                    </div>
                </div>
                <div style="text-align: right;">
                    <div style="font-size: 0.78rem; color: #8c8173;">Fianza en Garantía:</div>
                    <strong style="font-size: 1.1rem; color: #2e7d52; font-family: var(--font-mono);">${fmtMoney(csg.monto_deposito_garantia)}</strong>
                </div>
            </div>`;

        document.getElementById('retTbodyArticulos').innerHTML = det.map(d => {
            const presUsada = d.presentacion_usada || 'Unidad (x1)';
            const cantPres = parseFloat(d.cantidad_presentacion || d.cantidad_despachada || 0);
            const facCaja = parseInt(d.factor_caja_ref || 0, 10);
            const esPresCompuesta = presUsada && !presUsada.toLowerCase().startsWith('unidad (x1)');
            const badgePres = esPresCompuesta
                ? `<div class="pres-badge-fila" style="margin-top: 2px;">${escHtml(presUsada)} (${d.cantidad_despachada} uds)</div>`
                : '';

            let presLista = [];
            try {
                const rawPres = typeof d.presentaciones_json === 'string'
                    ? JSON.parse(d.presentaciones_json)
                    : (Array.isArray(d.presentaciones_json) ? d.presentaciones_json : []);
                presLista = (Array.isArray(rawPres) ? rawPres : [])
                    .map(p => ({ nombre: String(p.nombre || `x${p.factor}`), factor: parseInt(p.factor, 10) || 1 }))
                    .filter(p => p.factor > 1 && p.factor <= parseInt(d.cantidad_despachada || 0, 10));
            } catch (_) {
                presLista = [];
            }

            if (presLista.length === 0 && facCaja > 1 && facCaja <= parseInt(d.cantidad_despachada || 0, 10)) {
                presLista = [{ nombre: `Empaque (x${facCaja})`, factor: facCaja }];
            }

            // Seleccionar por defecto la presentación usada en el despacho si cabe en lo despachado
            let presActiva = presLista.find(p => presUsada.toLowerCase().includes(p.nombre.toLowerCase()) || presUsada.includes(`x${p.factor}`))
                || presLista[presLista.length - 1]
                || null;

            let helperCajasHtml = '';
            const tienePresCompuesta = (presLista.length > 0 && presActiva);
            if (tienePresCompuesta) {
                const cantDevInit = parseInt(d.cantidad_devuelta || 0, 10);
                const cajasInit = Math.floor(cantDevInit / presActiva.factor);
                const sueltasInit = cantDevInit % presActiva.factor;
                const opcionesPres = presLista.map(p => {
                    const sel = (p.factor === presActiva.factor && p.nombre === presActiva.nombre) ? 'selected' : '';
                    return `<option value="${p.factor}" ${sel}>${escHtml(p.nombre)} (x${p.factor})</option>`;
                }).join('');

                helperCajasHtml = `
                    <div style="display:flex; flex-direction:column; gap:5px; align-items:center; margin-bottom:6px; font-size:0.70rem; color:#6d5e51;">
                        <select class="form-control select-ret-pres"
                                style="height:26px; padding:1px 6px; font-size:0.72rem; width:148px;"
                                title="Elegir presentación" onchange="alCambiarPresentacionRetorno(this)">
                            ${opcionesPres}
                        </select>
                        <div style="display:flex; gap:5px; align-items:center; justify-content:center; white-space:nowrap;">
                            <input type="number" min="0" value="${cajasInit}" class="form-control input-ret-cajas" data-factor="${presActiva.factor}"
                                   style="width:52px; height:26px; padding:1px 4px; text-align:center; font-size:0.76rem; font-weight:600;"
                                   title="Cantidad de empaques" oninput="calcularDevolucionDesdeCajas(this)" />
                            <span>+</span>
                            <input type="number" min="0" value="${sueltasInit}" class="form-control input-ret-sueltas"
                                   style="width:52px; height:26px; padding:1px 4px; text-align:center; font-size:0.76rem; font-weight:600;"
                                   title="Unidades sueltas" oninput="calcularDevolucionDesdeCajas(this)" />
                            <span>ud</span>
                        </div>
                    </div>`;
            }

            const totalInputStyle = tienePresCompuesta
                ? 'width: 82px; height: 28px; text-align: center; margin: 0 auto; font-weight: 700; font-size: 0.85rem; border-color: #d8c7ae; background: #f5efe6; color: #3a2a1d; cursor: default;'
                : 'width: 82px; text-align: center; margin: 0 auto; font-weight: 700; border-color: #a66e2e;';

            return `
            <tr class="fila-retorno-articulo"
                data-prod-id="${d.producto_maestro_id}"
                data-lote-id="${d.lote_id}"
                data-despachada="${d.cantidad_despachada}"
                data-precio="${d.precio_pactado_unitario}">
                <td>
                    <strong>${escHtml(d.producto_nombre)}</strong>
                    <div style="font-size: 0.74rem; color: #8c8173;">${escHtml(d.sku)}</div>
                    ${badgePres}
                </td>
                <td style="white-space: nowrap;"><span class="code-inline" style="font-size: 0.76rem; white-space: nowrap; display: inline-block;">${escHtml(d.numero_lote)}</span></td>
                <td class="text-center" style="font-weight: 700; color: #1e6091;">${d.cantidad_despachada}</td>
                <td class="text-center">
                    ${helperCajasHtml}
                    <input type="number" min="0" max="${d.cantidad_despachada}" value="${d.cantidad_devuelta}" class="form-control input-cant-devuelta"
                           ${tienePresCompuesta ? 'readonly tabindex="-1" title="Total en unidades base (calculado automáticamente)"' : ''}
                           style="${totalInputStyle}" oninput="alCambiarInputRetorno()" />
                </td>
                <td class="text-center" style="font-weight: 800; color: #b53d32; font-size: 0.95rem;"><span class="txt-cant-consumida">${d.cantidad_consumida}</span></td>
                <td class="text-right" style="font-family: var(--font-mono);">${fmtMoney(d.precio_pactado_unitario)}</td>
                <td class="text-right" style="font-family: var(--font-mono); font-weight: 700;"><span class="txt-subtotal-consumo">${fmtMoney(d.subtotal_consumido)}</span></td>
            </tr>`;
        }).join('');

        alCambiarInputRetorno();
        abrirModal('modalRetornoFisico');
    } catch (err) {
        mostrarToast('No se pudo abrir el registro de retorno: ' + err.message);
    }
}

function alCambiarPresentacionRetorno(sel) {
    const fila = sel.closest('.fila-retorno-articulo');
    if (!fila) return;
    const inpCajas = fila.querySelector('.input-ret-cajas');
    const inpSueltas = fila.querySelector('.input-ret-sueltas');
    const inpTotal = fila.querySelector('.input-cant-devuelta');
    const factor = Math.max(1, parseInt(sel.value || '1', 10));
    if (inpCajas) inpCajas.setAttribute('data-factor', String(factor));
    const totalActual = Math.max(0, parseInt(inpTotal?.value || '0', 10) || 0);
    if (inpCajas) inpCajas.value = String(Math.floor(totalActual / factor));
    if (inpSueltas) inpSueltas.value = String(totalActual % factor);
}

function calcularDevolucionDesdeCajas(el) {
    const fila = el.closest('.fila-retorno-articulo');
    if (!fila) return;
    const inpCajas = fila.querySelector('.input-ret-cajas');
    const inpSueltas = fila.querySelector('.input-ret-sueltas');
    const selPres = fila.querySelector('.select-ret-pres');
    const inpTotal = fila.querySelector('.input-cant-devuelta');
    if (!inpTotal) return;

    const factor = Math.max(1, parseInt(selPres?.value || inpCajas?.getAttribute('data-factor') || '1', 10));
    const cajas = Math.max(0, parseInt(inpCajas?.value || '0', 10) || 0);
    const sueltas = Math.max(0, parseInt(inpSueltas?.value || '0', 10) || 0);
    const maxDesp = parseInt(fila.getAttribute('data-despachada') || '0', 10);

    const bruto = (cajas * factor) + sueltas;
    const totalUds = Math.min(maxDesp, bruto);
    inpTotal.value = String(totalUds);

    if (bruto > maxDesp) {
        if (inpCajas) inpCajas.value = String(Math.floor(totalUds / factor));
        if (inpSueltas) inpSueltas.value = String(totalUds % factor);
    }
    alCambiarInputRetorno();
}

function alCambiarInputRetorno() {
    let totalDev = 0, totalCons = 0, totalMonto = 0;
    document.querySelectorAll('.fila-retorno-articulo').forEach(f => {
        const desp = parseInt(f.getAttribute('data-despachada'), 10);
        const precio = parseFloat(f.getAttribute('data-precio'));
        const input = f.querySelector('.input-cant-devuelta');
        let dev = parseInt(input?.value, 10);
        if (isNaN(dev) || dev < 0) dev = 0;
        if (dev > desp) { dev = desp; if (input) input.value = desp; }

        const cons = desp - dev;
        const sub = round2(cons * precio);

        f.querySelector('.txt-cant-consumida').textContent = String(cons);
        f.querySelector('.txt-subtotal-consumo').textContent = fmtMoney(sub);
        totalDev += dev;
        totalCons += cons;
        totalMonto = round2(totalMonto + sub);
    });

    document.getElementById('retTxtTotalDevueltas').textContent = String(totalDev);
    document.getElementById('retTxtTotalConsumidas').textContent = String(totalCons);
    document.getElementById('retTxtTotalConsumoMonto').textContent = fmtMoney(totalMonto);
}

async function guardarRetornoFisico(e) {
    e.preventDefault();
    if (procesandoAccionCsg) return;

    const csgId = parseInt(document.getElementById('retConsignacionId')?.value, 10);
    const supervisorId = document.getElementById('retSupervisor')?.value;
    const pin = document.getElementById('retPin')?.value.trim();

    if (!csgId || !supervisorId || !pin) {
        mostrarToast('Debe completar la autorización del supervisor con su PIN.');
        return;
    }

    const retornos = Array.from(document.querySelectorAll('.fila-retorno-articulo')).map(f => ({
        producto_maestro_id: parseInt(f.getAttribute('data-prod-id'), 10),
        lote_id: parseInt(f.getAttribute('data-lote-id'), 10),
        cantidad_devuelta: parseInt(f.querySelector('.input-cant-devuelta')?.value || '0', 10)
    }));

    const btn = document.getElementById('btnGuardarRetorno');
    procesandoAccionCsg = true;
    btn.disabled = true;
    btn.textContent = 'Asentando conteo físico...';

    try {
        const resp = await fetch('procesar_consignaciones.php?accion=registrar_retorno', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ accion: 'registrar_retorno', consignacion_id: csgId, supervisor_id: supervisorId, pin_autorizacion: pin, retornos })
        });
        const res = await leerJsonSeguro(resp);
        if (res.ok) {
            mostrarToast(res.mensaje, 'exito');
            setTimeout(() => window.location.reload(), 900);
        } else {
            mostrarToast('Error en Retorno: ' + res.mensaje);
        }
    } catch (err) {
        mostrarToast('Error de conexión al registrar retorno: ' + err.message);
    } finally {
        procesandoAccionCsg = false;
        btn.disabled = false;
        btn.textContent = '💾 Asentar Conteo y Actualizar Consumo';
    }
}

// ============================================================================
// FASE 3: LIQUIDACIÓN FINANCIERA, IMPUESTOS Y SPLIT (EFECTIVO CONSOLIDADO)
// ============================================================================
async function abrirModalLiquidacion(csgId) {
    try {
        const resp = await fetch(`procesar_consignaciones.php?accion=obtener_detalle_consignacion&id=${encodeURIComponent(csgId)}`);
        const res = await leerJsonSeguro(resp);
        if (!res.ok) { mostrarToast(res.mensaje); return; }

        CONSIGNACION_ACTUAL = res.data;
        const csg = res.data.consignacion;
        const fiscal = res.data.resumen_fiscal;

        document.getElementById('formLiquidacionFinanciera').reset();
        document.getElementById('liqConsignacionId').value = csg.id;

        // Preseleccionar el almacén real de origen
        const selAlm = document.getElementById('liqAlmacen');
        if (selAlm && res.data.almacen_origen_id) {
            selAlm.value = String(res.data.almacen_origen_id);
        }

        // Sugerir B01 si el cliente tiene RNC
        const selNcf = document.getElementById('liqTipoNcf');
        if (selNcf) {
            selNcf.value = (String(csg.cliente_tipo_doc || '').toUpperCase() === 'RNC') ? 'B01' : 'B02';
        }

        // Resumen del conteo físico / logístico
        const esDomLiq = Boolean(csg.es_a_domicilio);
        const infoMermaHtml = (esDomLiq && Number(fiscal.botellas_merma_ruta || 0) > 0)
            ? ` • Merma Ruta (No cobrada): <strong style="color: #c62828;">${fiscal.botellas_merma_ruta}</strong>`
            : '';
        document.getElementById('liqBannerConteo').innerHTML = `
            <div>
                <strong>${escHtml(csg.numero_consignacion)}</strong> • ${escHtml(csg.cliente_nombre)} (${escHtml(csg.nombre_evento)})
                ${esDomLiq ? `<span style="margin-left:6px; font-size:0.72rem; color:#0277bd; font-weight:700;">🚚 ${escHtml(csg.zona_nombre || 'Domicilio')}</span>` : ''}
            </div>
            <div>
                ${esDomLiq ? `Entregadas al Cliente: <strong>${fiscal.botellas_entregadas_cliente}</strong>` : `Despachadas: <strong>${fiscal.botellas_despachadas}</strong>`} •
                Retornadas: <strong style="color: #2e7d52;">${fiscal.botellas_devueltas}</strong>${infoMermaHtml} •
                Consumidas a Facturar: <strong style="color: #b53d32;">${fiscal.botellas_consumidas}</strong>
            </div>`;

        const totalFacturar = Number(fiscal.total_facturar || 0);
        const fianza = Number(csg.monto_deposito_garantia || 0);

        document.getElementById('liqTxtSubtotal').textContent = fmtMoney(fiscal.subtotal_consumo);
        document.getElementById('liqTxtImpuestos').textContent = fmtMoney(fiscal.impuestos_consumo);
        document.getElementById('liqTxtTotalConsumido').textContent = fmtMoney(totalFacturar);
        document.getElementById('liqTxtMontoFianza').textContent = fmtMoney(fianza);

        const pillsImp = (fiscal.resumen_impuestos || []).map(i => `${escHtml(i.siglas)}: ${fmtMoney(i.monto)}`).join(' • ');
        document.getElementById('liqPillsImpuestos').textContent = pillsImp || 'Sin impuestos';

        const secSplit = document.getElementById('liqSeccionSplitDiferencia');
        const secReembolso = document.getElementById('liqSeccionReembolso');
        const lblBal = document.getElementById('liqLblBalance');
        const txtBal = document.getElementById('liqTxtBalanceDiferencia');

        LIQ_PAGOS_SPLIT = [];
        LIQ_DIFERENCIA_OBJETIVO = 0.00;

        if (totalFacturar > fianza) {
            const dif = round2(totalFacturar - fianza);
            LIQ_DIFERENCIA_OBJETIVO = dif;
            lblBal.textContent = 'Diferencia a Cobrar';
            txtBal.textContent = fmtMoney(dif);
            txtBal.style.color = '#b53d32';

            secSplit.style.display = 'block';
            secReembolso.style.display = 'none';
            document.getElementById('liqTxtMontoDiferenciaSpan').textContent = fmtMoney(dif);

            const metIni = (SESION_CAJA_ACTIVA && SESION_CAJA_ACTIVA.id)
                ? obtenerMetodoPorCodigoCsg('EFECTIVO')
                : obtenerMetodoPorCodigoCsg('TRANSFERENCIA');
            agregarFilaSplitLiq(metIni ? metIni.id : null, dif);
        } else if (totalFacturar < fianza) {
            const sobrante = round2(fianza - totalFacturar);
            lblBal.textContent = 'Excedente a Devolver';
            txtBal.textContent = fmtMoney(sobrante);
            txtBal.style.color = '#2e7d52';

            secSplit.style.display = 'none';
            secReembolso.style.display = 'block';
            document.getElementById('liqTxtReembolsoMonto').textContent = fmtMoney(sobrante);
            document.getElementById('liqReembolsoMetodo').value = (SESION_CAJA_ACTIVA && SESION_CAJA_ACTIVA.id) ? 'EFECTIVO' : 'TRANSFERENCIA';
            alCambiarReembolsoMetodo();
            document.getElementById('btnProcesarLiquidacion').disabled = false;
        } else {
            lblBal.textContent = 'Cuadre Exacto con Fianza';
            txtBal.textContent = fmtMoney(0);
            txtBal.style.color = '#2e7d52';
            secSplit.style.display = 'none';
            secReembolso.style.display = 'none';
            document.getElementById('btnProcesarLiquidacion').disabled = false;
        }

        abrirModal('modalLiquidacionFinanciera');
    } catch (err) {
        mostrarToast('No se pudo preparar la liquidación: ' + err.message);
    }
}

function alCambiarReembolsoMetodo() {
    const modo = document.getElementById('liqReembolsoMetodo')?.value || 'EFECTIVO';
    const esTrf = (modo === 'TRANSFERENCIA');
    document.getElementById('liqReemCuentaWrap').style.display = esTrf ? 'block' : 'none';
    document.getElementById('liqReemRefWrap').style.display = esTrf ? 'block' : 'none';
}

function obtenerFaltanteLiq() {
    let cub = 0.00;
    LIQ_PAGOS_SPLIT.forEach(p => { cub = round2(cub + Math.max(0, (Number(p.monto) || 0) - (Number(p.monto_devuelta) || 0))); });
    return Math.max(0, round2(LIQ_DIFERENCIA_OBJETIVO - cub));
}

function agregarFilaSplitLiq(metodoId = null, monto = null) {
    const yaEf = LIQ_PAGOS_SPLIT.some(p => p.codigo === 'EFECTIVO');
    let metObj = null;

    if (metodoId) {
        metObj = CATALOGO_METODOS.find(m => parseInt(m.id, 10) === parseInt(metodoId, 10)) || CATALOGO_METODOS[0];
    } else if (!yaEf && SESION_CAJA_ACTIVA && SESION_CAJA_ACTIVA.id) {
        metObj = obtenerMetodoPorCodigoCsg('EFECTIVO');
    } else {
        metObj = CATALOGO_METODOS.find(m => String(m.codigo).toUpperCase() === 'TRANSFERENCIA')
            || CATALOGO_METODOS.find(m => String(m.codigo).toUpperCase() !== 'EFECTIVO')
            || CATALOGO_METODOS[0];
    }

    const cod = metObj ? String(metObj.codigo).toUpperCase() : 'EFECTIVO';
    const mtoIni = (monto !== null) ? Number(monto) : obtenerFaltanteLiq();

    if (cod === 'EFECTIVO' && yaEf) {
        const ef = LIQ_PAGOS_SPLIT.find(p => p.codigo === 'EFECTIVO');
        ef.monto = round2((Number(ef.monto) || 0) + (mtoIni || 0));
        renderizarSplitLiq();
        recalcularCuadreLiq();
        return;
    }

    LIQ_PAGOS_SPLIT.push({
        id_temp: Date.now() + Math.floor(Math.random() * 10000),
        metodo_pago_id: metObj ? parseInt(metObj.id, 10) : 1,
        codigo: cod,
        monto: mtoIni || 0,
        monto_devuelta: 0.00,
        cuenta_bancaria_id: (cod === 'CHEQUE') ? 0 : (CATALOGO_BANCOS[0] ? parseInt(CATALOGO_BANCOS[0].id, 10) : 0),
        numero_referencia: '',
        banco_origen: '',
        numero_cheque: '',
        banco_emisor: '',
        tipo_tarjeta: 'CREDITO',
        marca_tarjeta: 'VISA',
        ultimos_4: '',
        numero_autorizacion: ''
    });

    renderizarSplitLiq();
    recalcularCuadreLiq();
}

function eliminarFilaSplitLiq(idTemp) {
    if (LIQ_PAGOS_SPLIT.length <= 1) {
        mostrarToast('Debe mantener al menos un instrumento de pago para cubrir la diferencia.');
        return;
    }
    LIQ_PAGOS_SPLIT = LIQ_PAGOS_SPLIT.filter(p => p.id_temp !== idTemp);
    renderizarSplitLiq();
    recalcularCuadreLiq();
}

function renderizarSplitLiq() {
    const wrap = document.getElementById('liqContenedorSplit');
    if (!wrap) return;
    wrap.innerHTML = '';

    const optBancos = CATALOGO_BANCOS.map(b =>
        `<option value="${b.id}">${escHtml(b.nombre_banco)} (${escHtml(b.numero_cuenta)} • DOP)</option>`
    ).join('');

    LIQ_PAGOS_SPLIT.forEach(p => {
        const div = document.createElement('div');
        div.className = 'split-pago-row-csg';

        const optMet = CATALOGO_METODOS.map(m =>
            `<option value="${m.id}" data-codigo="${escHtml(m.codigo)}" ${parseInt(m.id, 10) === parseInt(p.metodo_pago_id, 10) ? 'selected' : ''}>${escHtml(m.descripcion)}</option>`
        ).join('');

        let subHtml = '';
        if (p.codigo === 'EFECTIVO') {
            const aviso = (SESION_CAJA_ACTIVA && SESION_CAJA_ACTIVA.id)
                ? '<span style="font-size: 0.78rem; color: #2e7d52; font-weight: 700; white-space: nowrap;">💵 Caja Mostrador</span>'
                : '<span style="font-size: 0.75rem; color: #b53d32; font-weight: 700; white-space: nowrap;">⚠️ Sin caja abierta</span>';
            subHtml = `
                <div style="display: flex; gap: 8px; align-items: center; min-width: 0;">
                    ${aviso}
                    <input type="number" step="0.01" min="0" id="liqDevuelta_${p.id_temp}" class="form-control" placeholder="Devuelta" value="${p.monto_devuelta > 0 ? Number(p.monto_devuelta).toFixed(2) : ''}"
                           style="width: 120px; font-family: var(--font-mono); font-size: 0.80rem;"
                           oninput="alCambiarDevueltaLiq(${p.id_temp}, this.value)" />
                </div>`;
        } else if (p.codigo === 'TARJETA') {
            subHtml = `
                <div style="display: flex; gap: 6px; flex-wrap: wrap; min-width: 0;">
                    <select class="form-control" style="width: 88px; font-size: 0.78rem;" onchange="alCambiarPropLiq(${p.id_temp}, 'tipo_tarjeta', this.value)">
                        <option value="CREDITO" ${p.tipo_tarjeta === 'CREDITO' ? 'selected' : ''}>Crédito</option>
                        <option value="DEBITO" ${p.tipo_tarjeta === 'DEBITO' ? 'selected' : ''}>Débito</option>
                    </select>
                    <select class="form-control" style="width: 102px; font-size: 0.78rem;" onchange="alCambiarPropLiq(${p.id_temp}, 'marca_tarjeta', this.value)">
                        <option value="VISA" ${p.marca_tarjeta === 'VISA' ? 'selected' : ''}>Visa</option>
                        <option value="MASTERCARD" ${p.marca_tarjeta === 'MASTERCARD' ? 'selected' : ''}>Mastercard</option>
                        <option value="AMEX" ${p.marca_tarjeta === 'AMEX' ? 'selected' : ''}>Amex</option>
                        <option value="OTRA" ${p.marca_tarjeta === 'OTRA' ? 'selected' : ''}>Otra</option>
                    </select>
                    <input type="text" maxlength="4" placeholder="Últ. 4 *" value="${escHtml(p.ultimos_4)}" class="form-control" style="width: 72px; font-family: var(--font-mono); font-size: 0.78rem;" oninput="this.value=this.value.replace(/\\D/g,'').slice(0,4); alCambiarPropLiq(${p.id_temp}, 'ultimos_4', this.value)" />
                    <input type="text" placeholder="No. Autorización *" value="${escHtml(p.numero_autorizacion)}" class="form-control" style="flex: 1; min-width: 100px; font-size: 0.78rem;" oninput="alCambiarPropLiq(${p.id_temp}, 'numero_autorizacion', this.value.trim())" />
                </div>`;
        } else if (p.codigo === 'TRANSFERENCIA') {
            subHtml = `
                <div style="display: flex; gap: 6px; flex-wrap: wrap; min-width: 0;">
                    <select class="form-control" style="flex: 1.2; min-width: 140px; font-size: 0.78rem;" onchange="alCambiarPropLiq(${p.id_temp}, 'cuenta_bancaria_id', parseInt(this.value, 10))">${optBancos}</select>
                    <input type="text" placeholder="Banco Origen" value="${escHtml(p.banco_origen)}" class="form-control" style="flex: 0.8; min-width: 95px; font-size: 0.78rem;" oninput="alCambiarPropLiq(${p.id_temp}, 'banco_origen', this.value)" />
                    <input type="text" placeholder="No. Referencia *" value="${escHtml(p.numero_referencia)}" class="form-control" style="flex: 0.9; min-width: 105px; font-family: var(--font-mono); font-size: 0.78rem;" oninput="alCambiarPropLiq(${p.id_temp}, 'numero_referencia', this.value.trim())" />
                </div>`;
        } else {
            subHtml = `
                <div style="display: flex; gap: 6px; flex-wrap: wrap; min-width: 0;">
                    <input type="text" placeholder="Banco Emisor *" value="${escHtml(p.banco_emisor)}" class="form-control" style="flex: 1; min-width: 100px; font-size: 0.78rem;" oninput="alCambiarPropLiq(${p.id_temp}, 'banco_emisor', this.value)" />
                    <input type="text" placeholder="No. Cheque *" value="${escHtml(p.numero_cheque)}" class="form-control" style="width: 105px; font-family: var(--font-mono); font-size: 0.78rem;" oninput="alCambiarPropLiq(${p.id_temp}, 'numero_cheque', this.value.trim())" />
                    <select class="form-control" style="flex: 1; min-width: 120px; font-size: 0.76rem;" onchange="alCambiarPropLiq(${p.id_temp}, 'cuenta_bancaria_id', parseInt(this.value, 10))"><option value="0">-- En custodia --</option>${optBancos}</select>
                </div>`;
        }

        div.innerHTML = `
            <div><select class="form-control" style="font-size: 0.80rem; font-weight: 600;" onchange="alCambiarMetodoSplitLiq(${p.id_temp}, this)">${optMet}</select></div>
            ${subHtml}
            <div><input type="number" step="0.01" min="0.01" value="${p.monto.toFixed(2)}" class="form-control" style="font-family: var(--font-mono); font-weight: 700; text-align: right; font-size: 0.86rem;" oninput="alCambiarMontoLiq(${p.id_temp}, this.value)" /></div>
            <div style="display: flex; justify-content: center;"><button type="button" class="split-pago-del-btn" onclick="eliminarFilaSplitLiq(${p.id_temp})">✕</button></div>
        `;
        wrap.appendChild(div);

        // Sincronizar valor seleccionado de banco
        const selB = div.querySelector('select[onchange*="cuenta_bancaria_id"]');
        if (selB && p.cuenta_bancaria_id) selB.value = String(p.cuenta_bancaria_id);
    });
}

function alCambiarPropLiq(idTemp, prop, val) {
    const p = LIQ_PAGOS_SPLIT.find(x => x.id_temp === idTemp);
    if (p) p[prop] = val;
}

function alCambiarMetodoSplitLiq(idTemp, sel) {
    const item = LIQ_PAGOS_SPLIT.find(x => x.id_temp === idTemp);
    if (!item) return;
    const cod = String(sel.options[sel.selectedIndex]?.getAttribute('data-codigo') || 'EFECTIVO').toUpperCase();

    if (cod === 'EFECTIVO') {
        const ef = LIQ_PAGOS_SPLIT.find(x => x.id_temp !== idTemp && x.codigo === 'EFECTIVO');
        if (ef) {
            ef.monto = round2((Number(ef.monto) || 0) + (Number(item.monto) || 0));
            ef.monto_devuelta = round2((Number(ef.monto_devuelta) || 0) + (Number(item.monto_devuelta) || 0));
            LIQ_PAGOS_SPLIT = LIQ_PAGOS_SPLIT.filter(x => x.id_temp !== idTemp);
            renderizarSplitLiq();
            recalcularCuadreLiq();
            mostrarToast('Ya existe una línea en Efectivo; el monto se consolidó automáticamente en ella.');
            return;
        }
    }

    item.metodo_pago_id = parseInt(sel.value, 10);
    item.codigo = cod;
    if (cod !== 'EFECTIVO') item.monto_devuelta = 0.00;
    if (cod === 'CHEQUE') item.cuenta_bancaria_id = 0;

    renderizarSplitLiq();
    recalcularCuadreLiq();
}

function alCambiarMontoLiq(idTemp, val) {
    const p = LIQ_PAGOS_SPLIT.find(x => x.id_temp === idTemp);
    if (!p) return;
    p.monto = parseFloat(val) || 0;

    if (p.codigo === 'EFECTIVO') {
        const otrosNeto = LIQ_PAGOS_SPLIT
            .filter(x => x.id_temp !== p.id_temp)
            .reduce((acc, x) => acc + Math.max(0, (Number(x.monto) || 0) - (Number(x.monto_devuelta) || 0)), 0);
        const faltante = round2(Math.max(0, LIQ_DIFERENCIA_OBJETIVO - otrosNeto));
        p.monto_devuelta = (p.monto > faltante) ? round2(p.monto - faltante) : 0.00;
        const inpDev = document.getElementById(`liqDevuelta_${p.id_temp}`);
        if (inpDev) inpDev.value = p.monto_devuelta > 0 ? p.monto_devuelta.toFixed(2) : '';
    }

    recalcularCuadreLiq();
}

function alCambiarDevueltaLiq(idTemp, val) {
    const p = LIQ_PAGOS_SPLIT.find(x => x.id_temp === idTemp);
    if (p) { p.monto_devuelta = Math.max(0, parseFloat(val) || 0); recalcularCuadreLiq(); }
}

function autoCuadrarSplitLiq() {
    if (LIQ_PAGOS_SPLIT.length > 0) {
        LIQ_PAGOS_SPLIT[0].monto = LIQ_DIFERENCIA_OBJETIVO;
        LIQ_PAGOS_SPLIT[0].monto_devuelta = 0.00;
        for (let i = 1; i < LIQ_PAGOS_SPLIT.length; i++) LIQ_PAGOS_SPLIT[i].monto = 0.00;
        renderizarSplitLiq();
        recalcularCuadreLiq();
    }
}

function recalcularCuadreLiq() {
    if (LIQ_DIFERENCIA_OBJETIVO <= 0) return;

    let totalNeto = 0.00;
    LIQ_PAGOS_SPLIT.forEach(p => {
        totalNeto = round2(totalNeto + Math.max(0, (Number(p.monto) || 0) - (Number(p.monto_devuelta) || 0)));
    });

    document.getElementById('liqLblTotalSplit').textContent = fmtMoney(totalNeto);
    const dif = round2(totalNeto - LIQ_DIFERENCIA_OBJETIVO);
    const lbl = document.getElementById('liqLblEstadoCuadre');
    const btn = document.getElementById('btnProcesarLiquidacion');

    if (Math.abs(dif) <= 0.02) {
        lbl.innerHTML = `<span style="color: #2e7d52;">● Cuadre Exacto</span>`;
        if (btn) btn.disabled = false;
    } else if (dif < 0) {
        lbl.innerHTML = `<span style="color: #b53d32;">⚠️ Faltan ${fmtMoney(Math.abs(dif))}</span>`;
        if (btn) btn.disabled = true;
    } else {
        lbl.innerHTML = `<span style="color: #b78103;">⚠️ Excede por ${fmtMoney(dif)} (usa Devuelta si es efectivo)</span>`;
        if (btn) btn.disabled = true;
    }
}

async function guardarLiquidacionFinanciera(e) {
    e.preventDefault();
    if (procesandoAccionCsg) return;

    const csgId = parseInt(document.getElementById('liqConsignacionId')?.value, 10);
    const tipoNcf = document.getElementById('liqTipoNcf')?.value || 'B02';
    const almacenId = parseInt(document.getElementById('liqAlmacen')?.value, 10);
    const supervisorId = document.getElementById('liqSupervisor')?.value;
    const pin = document.getElementById('liqPin')?.value.trim();

    if (!csgId || !supervisorId || !pin) {
        mostrarToast('Debe autorizar la liquidación con el supervisor y su PIN.');
        return;
    }

    const btn = document.getElementById('btnProcesarLiquidacion');
    procesandoAccionCsg = true;
    btn.disabled = true;
    btn.textContent = 'Liquidando y emitiendo factura fiscal...';

    try {
        const resp = await fetch('procesar_consignaciones.php?accion=liquidar_consignacion', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({
                accion: 'liquidar_consignacion',
                consignacion_id: csgId,
                tipo_ncf: tipoNcf,
                almacen_id: almacenId,
                supervisor_id: supervisorId,
                pin_autorizacion: pin,
                pagos_diferencia: LIQ_PAGOS_SPLIT,
                reembolso_metodo: document.getElementById('liqReembolsoMetodo')?.value || 'EFECTIVO',
                reembolso_cuenta_id: parseInt(document.getElementById('liqReembolsoCuenta')?.value || '0', 10),
                reembolso_referencia: (document.getElementById('liqReembolsoRef')?.value || '').trim()
            })
        });
        const res = await leerJsonSeguro(resp);
        if (res.ok) {
            mostrarToast(res.mensaje, 'exito');
            setTimeout(() => window.location.reload(), 900);
        } else {
            mostrarToast('Error en Liquidación: ' + res.mensaje);
        }
    } catch (err) {
        mostrarToast('Error de conexión al liquidar consignación: ' + err.message);
    } finally {
        procesandoAccionCsg = false;
        btn.disabled = false;
        btn.textContent = '🧾 Emitir Factura Fiscal y Cerrar Consignación';
    }
}

// ============================================================================
// MODAL DETALLE / EXPEDIENTE
// ============================================================================
let DETALLE_CSG_ACTUAL = null;

async function abrirModalDetalle(csgId) {
    try {
        const resp = await fetch(`procesar_consignaciones.php?accion=obtener_detalle_consignacion&id=${encodeURIComponent(csgId)}`);
        const res = await leerJsonSeguro(resp);
        if (!res.ok) { mostrarToast(res.mensaje); return; }

        const csg = res.data.consignacion;
        const det = res.data.detalles || [];
        const fiscal = res.data.resumen_fiscal || {};
        const fac = res.data.factura;
        const envios = res.data.envios || [];
        const esDomDet = Boolean(csg.es_a_domicilio);

        const itemsHtml = det.map(d => {
            const presUsada = String(d.presentacion_usada || 'Unidad (x1)').trim() || 'Unidad (x1)';
            const cantPres = parseFloat(d.cantidad_presentacion || d.cantidad_despachada || 0);
            const esBase = presUsada.toLowerCase().startsWith('unidad (x1)');
            let badgePres = '';
            if (esBase) {
                badgePres = `<div class="pres-meta-fila"><span class="pres-badge-fila">Unidad (x1)</span></div>`;
            } else {
                const cFmt = Number.isInteger(cantPres) ? String(cantPres) : cantPres.toFixed(2);
                const presLimpia = presUsada.replace(/(x\s*(\d+)[^+(]*?)\s*\(x\2\)/gi, '$1').replace(/\s+/g, ' ').trim();
                const txt = presLimpia.includes('+') ? `${presLimpia} → ${d.cantidad_despachada} uds` : `${cFmt} ${presLimpia} → ${d.cantidad_despachada} uds`;
                badgePres = `<div class="pres-meta-fila"><span class="pres-badge-fila">${escHtml(txt)}</span></div>`;
            }
            const mermaNota = (esDomDet && Number(d.merma_total || 0) > 0)
                ? `<div style="font-size:0.70rem; color:#c62828; font-weight:700;">💔 Merma ruta: ${d.merma_total} uds</div>`
                : '';
            const cantBaseCol = esDomDet ? `${d.entregado_cliente} <small style="color:#8c8173;">/ ${d.cantidad_despachada}</small>` : `${d.cantidad_despachada} uds`;

            return `
            <tr>
                <td><strong>${escHtml(d.producto_nombre)}</strong> (${escHtml(d.sku)})${badgePres}${mermaNota}</td>
                <td style="white-space: nowrap;"><span class="code-inline" style="font-size: 0.74rem; white-space: nowrap; display: inline-block;">${escHtml(d.numero_lote)}</span></td>
                <td class="text-center">${cantBaseCol}</td>
                <td class="text-center" style="color: #2e7d52; font-weight: 700;">${d.cantidad_devuelta}</td>
                <td class="text-center" style="color: #b53d32; font-weight: 800;">${d.cantidad_consumida}</td>
                <td class="text-right" style="font-family: var(--font-mono);">${fmtMoney(d.precio_pactado_unitario)}</td>
                <td class="text-right" style="font-family: var(--font-mono); font-weight: 700;">${fmtMoney(d.subtotal_consumido)}</td>
            </tr>`;
        }).join('');

        const facHtml = fac ? `
            <div style="background: #edf4fb; border: 1px solid #c7ddf2; border-radius: 8px; padding: 12px 16px; margin-bottom: 14px;">
                <div style="font-size: 0.78rem; color: #1e6091; font-weight: 700; text-transform: uppercase;">Factura Fiscal Vinculada</div>
                <div style="display: flex; justify-content: space-between; align-items: center; margin-top: 4px; flex-wrap: wrap; gap: 8px;">
                    <div><strong style="font-size: 1.05rem; color: #1e6091;">${escHtml(fac.numero_factura)}</strong> • NCF: <span class="code-inline">${escHtml(fac.ncf)}</span></div>
                    <div style="font-family: var(--font-mono); font-weight: 700; font-size: 1.08rem; color: #1e6091;">
                        ${fmtMoney(fac.monto_total)} <small style="font-weight: 500; color: #556;">(Base: ${fmtMoney(fac.monto_subtotal)} + Imp: ${fmtMoney(fac.monto_impuestos)})</small>
                    </div>
                </div>
            </div>` : '';

        const domInfoHtml = esDomDet ? `
            <div style="margin-top: 6px; padding: 6px 10px; background: #eff6fd; border: 1px solid #b9d7f0; border-radius: 6px; font-size: 0.80rem; color: #15496e;">
                <strong>🚚 Entrega a Domicilio</strong> • 📍 Zona: <strong>${escHtml(csg.zona_nombre || 'S/D')}</strong> • 🏠 ${escHtml(csg.direccion_entrega || '')}
            </div>` : '';

        let enviosHtml = '';
        if (esDomDet && envios.length > 0) {
            const filasEnv = envios.map(ev => {
                const recHtml = ev.recibido_por
                    ? `<div style="font-size:0.74rem; color:#4a3522;"><strong>Recibió:</strong> ${escHtml(ev.recibido_por)}</div>`
                    : `<span style="font-size:0.73rem; color:#9c8e80;">—</span>`;
                const calHtml = ev.calificacion_viaje
                    ? `<div style="margin-top:2px;">${renderEstrellasTexto(ev.calificacion_viaje)}</div>`
                    : '';
                return `
                <tr>
                    <td><strong>Viaje #${ev.numero_viaje}</strong> <span class="viaje-tipo-pill viaje-tipo-${escHtml(ev.tipo_viaje)}">${escHtml(ev.tipo_viaje)}</span></td>
                    <td>${escHtml(ev.chofer_nombre)} <small style="color:#7a6b5d;">(${escHtml(ev.categoria_licencia)})</small></td>
                    <td><span class="code-inline">${escHtml(ev.vehiculo_placa)}</span> <small>${escHtml(ev.vehiculo_marca)} ${escHtml(ev.vehiculo_modelo)}</small></td>
                    <td class="text-center" style="font-family:var(--font-mono);">Env: ${ev.total_enviada} • Sanas: <strong style="color:#2e7d52;">${ev.total_entregada}</strong>${Number(ev.total_merma) > 0 ? ` • <strong style="color:#c62828;">Merma: ${ev.total_merma}</strong>` : ''}</td>
                    <td>${recHtml}${calHtml}</td>
                    <td class="text-center"><span class="viaje-est-pill viaje-est-${escHtml(ev.estado)}">${escHtml(ev.estado)}</span></td>
                </tr>`;
            }).join('');
            enviosHtml = `
                <h4 style="font-size: 0.88rem; font-weight: 700; margin: 14px 0 8px;">🚚 Historial de Viajes (Despachos y Retornos)</h4>
                <div class="table-wrapper" style="max-height: 200px; overflow-y: auto;">
                    <table class="data-table" style="font-size: 0.80rem;">
                        <thead><tr><th>Viaje</th><th>Chofer</th><th>Vehículo</th><th class="text-center">Unidades</th><th>Recepción / Calif.</th><th class="text-center">Estado</th></tr></thead>
                        <tbody>${filasEnv}</tbody>
                    </table>
                </div>`;
        }

        document.getElementById('bodyDetalleConsignacion').innerHTML = `
            <div style="display: grid; grid-template-columns: 1.3fr 0.7fr; gap: 14px; background: #fdfaf6; border: 1px solid var(--border-light); border-radius: 8px; padding: 14px 18px; margin-bottom: 14px;">
                <div>
                    <h4 style="font-size: 1.08rem; margin-bottom: 4px; color: var(--text-dark);">${escHtml(csg.numero_consignacion)} • ${escHtml(csg.nombre_evento)}</h4>
                    <div style="font-size: 0.84rem; color: var(--text-muted);">
                        Cliente: <strong>${escHtml(csg.cliente_nombre)}</strong> (${escHtml(csg.cliente_rnc || 'S/D')})<br />
                        Responsable: ${escHtml(csg.responsable_evento)} • Tel: ${escHtml(csg.cliente_telefono || 'S/D')}<br />
                        Supervisor: 🛡️ ${escHtml(csg.supervisor_username)}
                    </div>
                    ${domInfoHtml}
                </div>
                <div style="text-align: right;">
                    <span class="csg-state-pill csg-state-${escHtml(csg.estado)}" style="font-size: 0.80rem;">${escHtml(String(csg.estado).replace(/_/g, ' '))}</span>
                    <div style="margin-top: 8px;">
                        <span style="font-size: 0.78rem; color: var(--text-muted);">Fianza en Garantía:</span><br />
                        <strong style="font-size: 1.2rem; font-family: var(--font-mono); color: #2e7d52;">${fmtMoney(csg.monto_deposito_garantia)}</strong>
                    </div>
                </div>
            </div>
            ${facHtml}
            <h4 style="font-size: 0.88rem; font-weight: 700; margin-bottom: 8px;">Artículos ${esDomDet ? '(Entregados / Contratados, Retornados y Consumidos)' : 'Despachados, Devueltos y Consumidos'}</h4>
            <div class="table-wrapper" style="max-height: 240px; overflow-y: auto;">
                <table class="data-table" style="font-size: 0.84rem;">
                    <thead>
                        <tr>
                            <th>Producto</th><th>Lote</th><th class="text-center">${esDomDet ? 'Ent. / Cont.' : 'Desp.'}</th>
                            <th class="text-center">Ret.</th><th class="text-center">Cons.</th>
                            <th class="text-right">Precio Pactado</th><th class="text-right">Subtotal Base</th>
                        </tr>
                    </thead>
                    <tbody>${itemsHtml}</tbody>
                    <tfoot>
                        <tr style="background: #faf7f2; font-weight: 700;">
                            <td colspan="2">Totales (Base + Imp: ${fmtMoney(fiscal.impuestos_consumo)} = ${fmtMoney(fiscal.total_facturar)})</td>
                            <td class="text-center">${esDomDet ? `${fiscal.botellas_entregadas_cliente || 0} / ${fiscal.botellas_despachadas || 0}` : (fiscal.botellas_despachadas || 0)}</td>
                            <td class="text-center" style="color: #2e7d52;">${fiscal.botellas_devueltas || 0}</td>
                            <td class="text-center" style="color: #b53d32;">${fiscal.botellas_consumidas || 0}</td>
                            <td></td>
                            <td class="text-right" style="font-family: var(--font-mono);">${fmtMoney(fiscal.subtotal_consumo)}</td>
                        </tr>
                    </tfoot>
                </table>
            </div>
            ${enviosHtml}`;

        DETALLE_CSG_ACTUAL = { csg, factura: fac };

        const btnPdf = document.getElementById('btnVerPdfDetalleCsg');
        if (btnPdf) btnPdf.href = `PDF/ver_pdf_consignacion.php?id=${encodeURIComponent(csg.id)}`;

        const btnTicket = document.getElementById('btnVerTicketDetalleCsg');
        if (btnTicket) {
            if (fac && fac.id) {
                btnTicket.href = `../Facturacion/ticket/ver_ticket_factura.php?id=${encodeURIComponent(fac.id)}`;
                btnTicket.style.display = 'inline-flex';
            } else {
                btnTicket.href = '#';
                btnTicket.style.display = 'none';
            }
        }

        abrirModal('modalDetalleConsignacion');
    } catch (err) {
        mostrarToast('No se pudo abrir el detalle: ' + err.message);
    }
}

function imprimirPdfConsignacion() {
    if (!DETALLE_CSG_ACTUAL || !DETALLE_CSG_ACTUAL.csg) {
        mostrarToast('Abra primero el expediente de la consignación.');
        return;
    }
    const url = `PDF/ver_pdf_consignacion.php?id=${encodeURIComponent(DETALLE_CSG_ACTUAL.csg.id)}`;
    const win = window.open(url, '_blank');
    if (win) {
        win.addEventListener('load', () => {
            try { win.focus(); win.print(); } catch (_) {}
        });
    }
}

function abrirModalCorreoConsignacion() {
    if (!DETALLE_CSG_ACTUAL || !DETALLE_CSG_ACTUAL.csg) {
        mostrarToast('Abra primero el expediente de la consignación.');
        return;
    }
    const csg = DETALLE_CSG_ACTUAL.csg;
    document.getElementById('correoCsgId').value = String(csg.id);
    document.getElementById('correoCsgDestinatario').value = csg.cliente_email || '';
    document.getElementById('correoCsgAsunto').value = `Consignación ${csg.numero_consignacion} • ${csg.nombre_evento} - House & Ice`;
    document.getElementById('correoCsgNota').value = '';
    document.getElementById('correoCsgResumen').innerHTML = `
        <strong>${escHtml(csg.numero_consignacion)}</strong> • ${escHtml(csg.nombre_evento)}<br />
        <span style="color:#6f6256;">Cliente: ${escHtml(csg.cliente_nombre)}</span>
    `;
    abrirModal('modalCorreoConsignacion');
}

async function enviarCorreoConsignacion(e) {
    e.preventDefault();
    if (procesandoAccionCsg) return;

    const csgId = parseInt(document.getElementById('correoCsgId')?.value || '0', 10);
    const email = (document.getElementById('correoCsgDestinatario')?.value || '').trim();
    const asunto = (document.getElementById('correoCsgAsunto')?.value || '').trim();
    const nota = (document.getElementById('correoCsgNota')?.value || '').trim();

    if (!csgId || !email) {
        mostrarToast('Debe indicar un correo destinatario válido.');
        return;
    }

    const btn = document.getElementById('btnEnviarCorreoCsg');
    const txtOrig = btn ? btn.textContent : '📧 Enviar Correo';
    procesandoAccionCsg = true;
    if (btn) {
        btn.disabled = true;
        btn.textContent = 'Enviando correo...';
    }

    try {
        const resp = await fetch('procesar_consignaciones.php?accion=enviar_correo_consignacion', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({
                accion: 'enviar_correo_consignacion',
                consignacion_id: csgId,
                email,
                asunto,
                nota_adicional: nota
            })
        });
        const res = await leerJsonSeguro(resp);
        if (res.ok) {
            mostrarToast(res.mensaje || 'Correo enviado exitosamente.', 'exito');
            cerrarModal('modalCorreoConsignacion');
        } else {
            mostrarToast(res.mensaje || 'No se pudo enviar el correo.');
        }
    } catch (err) {
        mostrarToast('Error al enviar el correo: ' + err.message);
    } finally {
        procesandoAccionCsg = false;
        if (btn) {
            btn.disabled = false;
            btn.textContent = txtOrig;
        }
    }
}