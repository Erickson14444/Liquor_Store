let pestanaActiva = new URLSearchParams(window.location.search).get('tab') === 'repartidores' ? 'repartidores' : 'choferes';
const totalChoferesInicial = document.querySelectorAll('.fila-chofer').length;
const totalRepartidoresInicial = document.querySelectorAll('.fila-repartidor').length;
const _datosCondEl = document.getElementById('datosConductores');
const CHOFERES_LISTA = _datosCondEl ? JSON.parse(_datosCondEl.dataset.choferes || '[]') : [];
const REPARTIDORES_LISTA = _datosCondEl ? JSON.parse(_datosCondEl.dataset.repartidores || '[]') : [];
let choferEditandoObj = null;

// ------------------------------------------
// CONTROL DE PESTAÑAS
// ------------------------------------------
function cambiarPestana(tab) {
  pestanaActiva = tab;

  document.getElementById('tabBtnChoferes').classList.toggle('active', tab === 'choferes');
  document.getElementById('tabBtnRepartidores').classList.toggle('active', tab === 'repartidores');

  document.getElementById('paneChoferes').classList.toggle('active', tab === 'choferes');
  document.getElementById('paneRepartidores').classList.toggle('active', tab === 'repartidores');

  const btn = document.getElementById('btnNuevoConductor');
  btn.textContent = (tab === 'repartidores') ? '+ Nuevo Repartidor' : '+ Nuevo Chofer';

  const url = new URL(window.location);
  url.searchParams.set('tab', tab);
  window.history.replaceState({}, '', url);
}

function abrirModalSegunTab() {
  if (pestanaActiva === 'repartidores') {
    abrirModalRepartidor();
  } else {
    abrirModalChofer();
  }
}

// ------------------------------------------
// MÁSCARAS DE TELÉFONO Y LICENCIA INTRANT
// ------------------------------------------
function formatearTelefono(input) {
  if (!input) return;
  const ev = window.event;
  const isDelete = ev && ev.inputType && ev.inputType.startsWith('delete');
  let val = input.value.replace(/[^0-9]/g, '');

  if (isDelete && input.dataset.prevDigits === val && val.length > 0) {
    val = val.slice(0, -1);
  }
  if (val.length > 10) val = val.substring(0, 10);

  if (val.length > 6) {
    input.value = '(' + val.substring(0, 3) + ') ' + val.substring(3, 6) + '-' + val.substring(6, 10);
  } else if (val.length > 3) {
    input.value = '(' + val.substring(0, 3) + ') ' + val.substring(3);
  } else {
    input.value = val;
  }
  input.dataset.prevDigits = val;
}

function formatearLicencia(input) {
  if (!input) return;
  const ev = window.event;
  const isDelete = ev && ev.inputType && ev.inputType.startsWith('delete');
  let val = input.value.replace(/[^0-9]/g, '');
  if (isDelete && input.dataset.prevLicDigits === val && val.length > 0) {
    val = val.slice(0, -1);
  }
  if (val.length > 11) val = val.substring(0, 11);
  let formatted = '';
  if (val.length > 0) formatted += val.substring(0, Math.min(3, val.length));
  if (val.length > 3) formatted += '-' + val.substring(3, Math.min(10, val.length));
  if (val.length > 10) formatted += '-' + val.substring(10, 11);
  input.value = formatted;
  input.dataset.prevLicDigits = val;

  // Auto-rellenar si la licencia / cédula (11 dígitos) ya existe al crear Chofer o Repartidor
  if (val.length === 11) {
    if (input.id === 'cho_numero_licencia' && document.getElementById('formAccionChofer')?.value === 'crear_chofer') {
      const existente = CHOFERES_LISTA.find(c =>
        String(c.numero_licencia || '').replace(/[^0-9]/g, '') === val ||
        String(c.documento_identidad || '').replace(/[^0-9]/g, '') === val
      );
      if (existente) {
        editarChofer(existente);
        mostrarToast(`ℹ️ La licencia/cédula ${formatted} ya pertenece a ${existente.nombre_razon_social}. Datos cargados para edición.`);
      }
    } else if (input.id === 'rep_numero_licencia' && document.getElementById('formAccionRep')?.value === 'crear_repartidor') {
      const existente = REPARTIDORES_LISTA.find(r =>
        String(r.numero_licencia || '').replace(/[^0-9]/g, '') === val ||
        String(r.documento_identidad || '').replace(/[^0-9]/g, '') === val
      );
      if (existente) {
        editarRepartidor(existente);
        mostrarToast(`ℹ️ La licencia/cédula ${formatted} ya pertenece a ${existente.nombre_razon_social}. Datos cargados para edición.`);
      }
    }
  }
}

// ------------------------------------------
// PESTAÑA 1: CRUD DE CHOFERES
// ------------------------------------------
function cargarZonasEnMatrizChofer(zonasArr = []) {
  const mapa = new Map();
  (Array.isArray(zonasArr) ? zonasArr : []).forEach(z => {
    mapa.set(Number(z.zona_id), Boolean(z.es_ruta_principal));
  });

  document.querySelectorAll('#matrizZonasChoferForm .cho-zona-card').forEach(card => {
    const zId = Number(card.getAttribute('data-zona-id'));
    const chk = card.querySelector('.chk-cho-zona');
    const btnStar = card.querySelector('.btn-star-principal');
    const activa = mapa.has(zId);
    const esPrin = activa && Boolean(mapa.get(zId));

    if (chk) chk.checked = activa;
    if (btnStar) btnStar.classList.toggle('activa', esPrin);
    card.classList.toggle('activa', activa);
    card.classList.toggle('es-principal', esPrin);
  });

  actualizarResumenMatrizChofer();
}

function alCambiarCheckMatrizChofer(chk) {
  const card = chk.closest('.cho-zona-card');
  if (!card) return;
  const btnStar = card.querySelector('.btn-star-principal');

  if (chk.checked) {
    card.classList.add('activa');
    // Si aún no hay ninguna zona principal marcada, asignar esta como principal automáticamente
    const hayPrincipal = document.querySelector('#matrizZonasChoferForm .btn-star-principal.activa');
    if (!hayPrincipal && btnStar) {
      btnStar.classList.add('activa');
      card.classList.add('es-principal');
    }
  } else {
    card.classList.remove('activa', 'es-principal');
    const eraPrincipal = btnStar && btnStar.classList.contains('activa');
    if (btnStar) btnStar.classList.remove('activa');
    if (eraPrincipal) {
      const primeraActiva = document.querySelector('#matrizZonasChoferForm .cho-zona-card.activa');
      if (primeraActiva) {
        primeraActiva.classList.add('es-principal');
        primeraActiva.querySelector('.btn-star-principal')?.classList.add('activa');
      }
    }
  }

  actualizarResumenMatrizChofer();
}

function marcarZonaPrincipalMatrizChofer(zonaId) {
  document.querySelectorAll('#matrizZonasChoferForm .cho-zona-card').forEach(card => {
    const zId = Number(card.getAttribute('data-zona-id'));
    const chk = card.querySelector('.chk-cho-zona');
    const btnStar = card.querySelector('.btn-star-principal');

    if (zId === Number(zonaId)) {
      if (chk && !chk.checked) chk.checked = true;
      card.classList.add('activa', 'es-principal');
      if (btnStar) btnStar.classList.add('activa');
    } else {
      card.classList.remove('es-principal');
      if (btnStar) btnStar.classList.remove('activa');
    }
  });

  actualizarResumenMatrizChofer();
}

function recolectarZonasMatrizChofer() {
  const lista = [];
  document.querySelectorAll('#matrizZonasChoferForm .cho-zona-card').forEach(card => {
    const chk = card.querySelector('.chk-cho-zona');
    const btnStar = card.querySelector('.btn-star-principal');
    if (chk && chk.checked) {
      lista.push({
        zona_id: Number(chk.value),
        es_ruta_principal: Boolean(btnStar && btnStar.classList.contains('activa'))
      });
    }
  });
  return lista;
}

function actualizarResumenMatrizChofer() {
  const lbl = document.getElementById('resumenZonasChoferModal');
  if (!lbl) return;
  const seleccionadas = recolectarZonasMatrizChofer();
  if (seleccionadas.length === 0) {
    lbl.style.color = '#7a6b5d';
    lbl.textContent = 'Selecciona su zona principal (★) y zonas adicionales';
    return;
  }
  const prin = seleccionadas.find(z => z.es_ruta_principal);
  lbl.style.color = '#2e7d52';
  lbl.textContent = `${seleccionadas.length} zona(s) seleccionada(s)${prin ? ' • 1 Ruta Principal ★' : ''}`;
}

function alSeleccionarEmpleadoChofer(select) {
  const opt = select.options[select.selectedIndex];
  const licInput = document.getElementById('cho_numero_licencia');
  const telInput = document.getElementById('cho_telefono_movil');

  if (!opt || !opt.value) {
    if (licInput) { licInput.dataset.prevLicDigits = ''; licInput.value = ''; }
    if (telInput) { telInput.dataset.prevDigits = ''; telInput.value = ''; }
    cargarZonasEnMatrizChofer([]);
    return;
  }

  const doc = (opt.getAttribute('data-documento') || '').trim();
  const tel = (opt.getAttribute('data-telefono') || '').trim();
  let zonasPrevias = [];
  try {
    zonasPrevias = JSON.parse(opt.getAttribute('data-zonas') || '[]') || [];
  } catch (_) {
    zonasPrevias = [];
  }

  if (licInput) {
    licInput.dataset.prevLicDigits = '';
    licInput.value = doc;
    if (doc) formatearLicencia(licInput);
  }

  if (telInput) {
    telInput.dataset.prevDigits = '';
    telInput.value = tel;
    if (tel) formatearTelefono(telInput);
  }

  cargarZonasEnMatrizChofer(zonasPrevias);
}

function abrirModalChofer() {
  choferEditandoObj = null;
  document.getElementById('formAccionChofer').value = 'crear_chofer';
  document.getElementById('modalTituloChofer').textContent = 'Registrar Ficha de Chofer';
  document.getElementById('formChofer').reset();

  document.getElementById('cho_empleado_id_hidden').value = '';
  document.getElementById('grupoSelectEmpleadoChofer').style.display = 'flex';
  document.getElementById('cho_empleado_id').disabled = false;
  document.getElementById('cho_empleado_id').required = true;
  document.getElementById('infoChoferEditando').style.display = 'none';
  cargarZonasEnMatrizChofer([]);

  const selEst = document.getElementById('cho_estado_logistico');
  const optRuta = document.getElementById('optChoferEnRuta');
  optRuta.disabled = true;
  selEst.disabled = false;
  selEst.value = 'DISPONIBLE';
  document.getElementById('cho_categoria_licencia').value = 'CAT_02';

  document.getElementById('btnGuardarChofer').textContent = 'Guardar Chofer';
  document.getElementById('modalChofer').classList.add('open');
  setTimeout(() => document.getElementById('cho_empleado_id')?.focus(), 80);
}

function editarChofer(ch) {
  choferEditandoObj = ch;
  document.getElementById('formAccionChofer').value = 'editar_chofer';
  document.getElementById('modalTituloChofer').textContent = `Editar Chofer (${ch.codigo_empleado})`;

  document.getElementById('cho_empleado_id_hidden').value = ch.empleado_id;
  document.getElementById('grupoSelectEmpleadoChofer').style.display = 'none';
  document.getElementById('cho_empleado_id').required = false;
  document.getElementById('cho_empleado_id').disabled = true;

  document.getElementById('infoChoferEditando').style.display = 'block';
  document.getElementById('labelNombreChofer').textContent = `Chofer: ${ch.nombre_razon_social} (${ch.codigo_empleado})`;

  const licEl = document.getElementById('cho_numero_licencia');
  licEl.value = ch.numero_licencia || '';
  formatearLicencia(licEl);

  document.getElementById('cho_categoria_licencia').value = ch.categoria_licencia || 'CAT_02';
  document.getElementById('cho_fecha_vencimiento').value = ch.fecha_vencimiento_licencia ? String(ch.fecha_vencimiento_licencia).substring(0, 10) : '';

  const telEl = document.getElementById('cho_telefono_movil');
  telEl.dataset.prevDigits = '';
  telEl.value = ch.telefono_movil || '';
  formatearTelefono(telEl);

  cargarZonasEnMatrizChofer(ch.zonas || []);

  const selEst = document.getElementById('cho_estado_logistico');
  const optRuta = document.getElementById('optChoferEnRuta');

  if (ch.estado_logistico === 'EN_RUTA') {
    optRuta.disabled = false;
    selEst.value = 'EN_RUTA';
    selEst.disabled = true;
  } else {
    optRuta.disabled = true;
    selEst.disabled = false;
    selEst.value = ch.estado_logistico || 'DISPONIBLE';
  }

  document.getElementById('btnGuardarChofer').textContent = 'Guardar Cambios';
  document.getElementById('modalChofer').classList.add('open');
}

async function cerrarModalChofer(forzar = false) {
  if (!forzar && typeof confirmarAccionSistema === 'function') {
    const ok = await confirmarAccionSistema({
      titulo: '¿Cancelar operación?',
      mensaje: '¿Deseas cerrar el formulario? Se perderán los cambios no guardados.',
      textoConfirmar: 'Sí, Cancelar',
      textoCancelar: 'Volver'
    });
    if (!ok) return;
  }
  document.getElementById('modalChofer').classList.remove('open');
}

function guardarChofer(e) {
  e.preventDefault();
  const zonasSeleccionadas = recolectarZonasMatrizChofer();
  if (zonasSeleccionadas.length === 0) {
    mostrarToast('⚠️ Selecciona al menos una Zona Principal (★) para el chofer en la matriz.');
    return;
  }

  const form = document.getElementById('formChofer');
  const fd = new FormData(form);

  if (document.getElementById('formAccionChofer').value === 'editar_chofer') {
    fd.set('empleado_id', document.getElementById('cho_empleado_id_hidden').value);
    if (document.getElementById('cho_estado_logistico').disabled) {
      fd.set('estado_logistico', 'EN_RUTA');
    }
  }
  fd.set('zonas_json', JSON.stringify(zonasSeleccionadas));
  fd.append('format', 'json');

  const btn = document.getElementById('btnGuardarChofer');
  btn.disabled = true;
  btn.textContent = 'Guardando...';

  fetch('procesar_conductores.php', { method: 'POST', body: fd })
    .then(r => r.json())
    .then(res => {
      btn.disabled = false;
      if (res.status === 'success') {
        cerrarModalChofer(true);
        mostrarToast(res.message);
        setTimeout(() => {
          location.href = 'conductores.php?tab=choferes&msg=' + encodeURIComponent(res.message);
        }, 380);
      } else {
        btn.textContent = (document.getElementById('formAccionChofer').value === 'editar_chofer') ? 'Guardar Cambios' : 'Guardar Chofer';
        mostrarToast('⚠️ ' + (res.message || 'No se pudo guardar el chofer.'));
      }
    })
    .catch(() => {
      btn.disabled = false;
      btn.textContent = 'Guardar';
      mostrarToast('⚠️ Error de conexión con el servidor.');
    });
}

async function toggleActivoChofer(empleadoId, checked, inputEl) {
  const fd = new FormData();
  fd.append('accion', 'toggle_activo_chofer');
  fd.append('empleado_id', empleadoId);
  fd.append('activo', checked ? '1' : '0');
  fd.append('tab', 'choferes');
  fd.append('format', 'json');

  try {
    const res = await fetch('procesar_conductores.php', { method: 'POST', body: fd });
    const data = await res.json();
    if (data.status === 'success') {
      const lbl = inputEl?.closest('.toggle-wrap')?.querySelector('.toggle-text');
      if (lbl) lbl.textContent = checked ? 'Disponible' : 'Inactivo';
      mostrarToast(data.message || 'Estado del chofer actualizado.');
    } else {
      if (inputEl) inputEl.checked = !checked;
      mostrarToast('⚠️ ' + (data.message || 'No se pudo cambiar el estado del chofer.'));
    }
  } catch (_) {
    if (inputEl) inputEl.checked = !checked;
    mostrarToast('⚠️ Error de conexión con el servidor.');
  }
}

// ------------------------------------------
// ASIGNACIÓN DE ZONAS (ventas.repartidor_zonas)
// ------------------------------------------
function abrirModalZonasConductor(info) {
  document.getElementById('zon_empleado_id').value = info.empleado_id;
  document.getElementById('bannerConductorZonas').innerHTML = `<strong>${escapeHtml(info.nombre)}</strong> <span style="color:#7a6b5d;">(${escapeHtml(info.codigo)})</span>`;

  const mapAsig = new Map();
  (info.zonas || []).forEach(z => {
    mapAsig.set(Number(z.zona_id), Boolean(z.es_ruta_principal));
  });

  document.querySelectorAll('#contenedorZonasChecklist .zona-assign-row').forEach(row => {
    const chkZ = row.querySelector('.chk-zona-asig');
    const chkP = row.querySelector('.chk-zona-principal');
    const zId = Number(chkZ.value);
    const asignada = mapAsig.has(zId);
    chkZ.checked = asignada;
    chkP.disabled = !asignada;
    chkP.checked = asignada && Boolean(mapAsig.get(zId));
    row.classList.toggle('checked', asignada);
  });

  document.getElementById('modalZonasConductor').classList.add('open');
}

function alAlternarCheckZona(chk) {
  const row = chk.closest('.zona-assign-row');
  if (!row) return;
  const chkP = row.querySelector('.chk-zona-principal');
  row.classList.toggle('checked', chk.checked);
  if (chkP) {
    chkP.disabled = !chk.checked;
    if (!chk.checked) chkP.checked = false;
  }
}

function cerrarModalZonasConductor() {
  document.getElementById('modalZonasConductor').classList.remove('open');
}

function guardarZonasConductor(e) {
  e.preventDefault();
  const empId = document.getElementById('zon_empleado_id').value;
  const zonasSeleccionadas = [];

  document.querySelectorAll('#contenedorZonasChecklist .zona-assign-row').forEach(row => {
    const chkZ = row.querySelector('.chk-zona-asig');
    const chkP = row.querySelector('.chk-zona-principal');
    if (chkZ && chkZ.checked) {
      zonasSeleccionadas.push({
        zona_id: Number(chkZ.value),
        es_ruta_principal: Boolean(chkP && chkP.checked)
      });
    }
  });

  const fd = new FormData();
  fd.append('accion', 'guardar_zonas_conductor');
  fd.append('empleado_id', empId);
  fd.append('zonas_json', JSON.stringify(zonasSeleccionadas));
  fd.append('tab', pestanaActiva);
  fd.append('format', 'json');

  const btn = document.getElementById('btnGuardarZonasConductor');
  btn.disabled = true;
  btn.textContent = 'Guardando...';

  fetch('procesar_conductores.php', { method: 'POST', body: fd })
    .then(r => r.json())
    .then(res => {
      btn.disabled = false;
      btn.textContent = 'Guardar Zonas Asignadas';
      if (res.status === 'success') {
        cerrarModalZonasConductor();
        mostrarToast(res.message);
        setTimeout(() => {
          location.href = `conductores.php?tab=${encodeURIComponent(pestanaActiva)}&msg=` + encodeURIComponent(res.message);
        }, 350);
      } else {
        mostrarToast('⚠️ ' + (res.message || 'Error al guardar zonas.'));
      }
    })
    .catch(() => {
      btn.disabled = false;
      btn.textContent = 'Guardar Zonas Asignadas';
      mostrarToast('⚠️ Error de conexión.');
    });
}

// ------------------------------------------
// PESTAÑA 2: CRUD DE REPARTIDORES DELIVERY
// ------------------------------------------
function alSeleccionarEmpleadoRepartidor(select) {
  const opt = select.options[select.selectedIndex];
  const licInput = document.getElementById('rep_numero_licencia');
  const telInput = document.getElementById('rep_telefono_principal');

  if (!opt || !opt.value) {
    if (licInput) { licInput.dataset.prevLicDigits = ''; licInput.value = ''; }
    if (telInput) { telInput.dataset.prevDigits = ''; telInput.value = ''; }
    return;
  }

  const doc = (opt.getAttribute('data-documento') || '').trim();
  const tel = (opt.getAttribute('data-telefono') || '').trim();

  if (licInput) {
    licInput.dataset.prevLicDigits = '';
    licInput.value = doc;
    if (doc) formatearLicencia(licInput);
  }
  if (telInput) {
    telInput.dataset.prevDigits = '';
    telInput.value = tel;
    if (tel) formatearTelefono(telInput);
  }
}

function abrirModalRepartidor() {
  document.getElementById('formAccionRep').value = 'crear_repartidor';
  document.getElementById('modalTituloRepartidor').textContent = 'Asignar Nuevo Repartidor';
  document.getElementById('formRepartidor').reset();

  document.getElementById('rep_empleado_id_hidden').value = '';
  document.getElementById('grupoSelectEmpleadoRep').style.display = 'flex';
  document.getElementById('rep_empleado_id').disabled = false;
  document.getElementById('rep_empleado_id').required = true;
  document.getElementById('infoRepartidorEditando').style.display = 'none';

  document.getElementById('btnGuardarRepartidor').textContent = 'Guardar Repartidor';
  const selEstRep = document.getElementById('rep_estado_logistico');
  document.getElementById('optRepEnRutaEspacio').disabled = true;
  document.getElementById('optRepEnRutaLleno').disabled = true;
  selEstRep.disabled = false;
  selEstRep.value = 'BASE';
  document.getElementById('modalRepartidor').classList.add('open');
  setTimeout(() => document.getElementById('rep_empleado_id')?.focus(), 80);
}

function editarRepartidor(rep) {
  document.getElementById('formAccionRep').value = 'editar_repartidor';
  document.getElementById('modalTituloRepartidor').textContent = `Editar Repartidor (${rep.codigo_empleado})`;

  document.getElementById('rep_empleado_id_hidden').value = rep.empleado_id;
  document.getElementById('grupoSelectEmpleadoRep').style.display = 'none';
  document.getElementById('rep_empleado_id').required = false;
  document.getElementById('rep_empleado_id').disabled = true;

  document.getElementById('infoRepartidorEditando').style.display = 'block';
  document.getElementById('labelNombreRepartidor').textContent = `Conductor: ${rep.nombre_razon_social} (${rep.codigo_empleado})`;

  const licEl = document.getElementById('rep_numero_licencia');
  licEl.value = rep.numero_licencia || '';
  formatearLicencia(licEl);

  const telEl = document.getElementById('rep_telefono_principal');
  telEl.value = rep.telefono_principal || '';
  formatearTelefono(telEl);

  const selVeh = document.getElementById('rep_vehiculo_id');
  if (rep.vehiculo_id) {
    // Si el vehículo actual estuviera inactivo y no estuviera en la lista, añadir opción temporal
    if (!Array.from(selVeh.options).some(o => Number(o.value) === Number(rep.vehiculo_id))) {
      const opt = document.createElement('option');
      opt.value = String(rep.vehiculo_id);
      opt.textContent = `${rep.placa_vehiculo || ('Vehículo #' + rep.vehiculo_id)} • ${rep.tipo_vehiculo || ''} (Actual)`;
      selVeh.appendChild(opt);
    }
    selVeh.value = String(rep.vehiculo_id);
  } else {
    selVeh.value = '';
  }

  document.getElementById('rep_capacidad_pedidos').value = rep.capacidad_pedidos || 1;
 const selEstRep = document.getElementById('rep_estado_logistico');
  const optEspacio = document.getElementById('optRepEnRutaEspacio');
  const optLleno = document.getElementById('optRepEnRutaLleno');

  if (rep.estado_logistico === 'EN_RUTA_CON_ESPACIO' || rep.estado_logistico === 'EN_RUTA_LLENO') {
    optEspacio.disabled = (rep.estado_logistico !== 'EN_RUTA_CON_ESPACIO');
    optLleno.disabled = (rep.estado_logistico !== 'EN_RUTA_LLENO');
    selEstRep.value = rep.estado_logistico;
    selEstRep.disabled = true;
  } else {
    optEspacio.disabled = true;
    optLleno.disabled = true;
    selEstRep.disabled = false;
    selEstRep.value = rep.estado_logistico || 'BASE';
  }

  document.getElementById('btnGuardarRepartidor').textContent = 'Guardar Cambios';
  document.getElementById('modalRepartidor').classList.add('open');
}

async function cerrarModalRepartidor(forzar = false) {
  if (!forzar && typeof confirmarAccionSistema === 'function') {
    const ok = await confirmarAccionSistema({
      titulo: '¿Cancelar operación?',
      mensaje: '¿Estás seguro de que deseas cancelar? Se perderán los cambios no guardados.',
      textoConfirmar: 'Sí, Cancelar',
      textoCancelar: 'Volver'
    });
    if (!ok) return;
  }
  document.getElementById('modalRepartidor').classList.remove('open');
}

function guardarRepartidor(e) {
  e.preventDefault();
  const form = document.getElementById('formRepartidor');
  const fd = new FormData(form);
  if (document.getElementById('formAccionRep').value === 'editar_repartidor') {
    fd.set('empleado_id', document.getElementById('rep_empleado_id_hidden').value);
    
  }
  const selEstRep = document.getElementById('rep_estado_logistico');
  if (selEstRep && selEstRep.disabled) {
    fd.set('estado_logistico', selEstRep.value);
  }
  fd.append('format', 'json');

  const btn = document.getElementById('btnGuardarRepartidor');
  btn.disabled = true;
  btn.textContent = 'Guardando...';

  fetch('procesar_conductores.php', { method: 'POST', body: fd })
    .then(r => r.json())
    .then(res => {
      btn.disabled = false;
      if (res.status === 'success') {
        cerrarModalRepartidor(true);
        mostrarToast(res.message);
        setTimeout(() => {
          location.href = 'conductores.php?tab=repartidores&msg=' + encodeURIComponent(res.message);
        }, 380);
      } else {
        btn.textContent = (document.getElementById('formAccionRep').value === 'editar_repartidor') ? 'Guardar Cambios' : 'Guardar Repartidor';
        mostrarToast('⚠️ ' + (res.message || 'Error al procesar repartidor.'));
      }
    })
    .catch(() => {
      btn.disabled = false;
      btn.textContent = 'Guardar';
      mostrarToast('⚠️ Error de conexión.');
    });
}

async function eliminarRepartidor(empleadoId, nombre) {
  if (typeof confirmarAccionSistema === 'function') {
    const ok = await confirmarAccionSistema({
      titulo: '¿Desvincular Repartidor?',
      mensaje: `¿Deseas desvincular a ${nombre} de la flota de repartidores delivery?\n(Su ficha como empleado no será eliminada).`,
      textoConfirmar: 'Sí, Desvincular',
      textoCancelar: 'Cancelar',
      tipo: 'peligro'
    });
    if (!ok) return;
  }

  const fd = new FormData();
  fd.append('accion', 'eliminar_repartidor');
  fd.append('empleado_id', empleadoId);
  fd.append('tab', 'repartidores');
  fd.append('format', 'json');

  fetch('procesar_conductores.php', { method: 'POST', body: fd })
    .then(r => r.json())
    .then(res => {
      if (res.status === 'success') {
        mostrarToast(res.message);
        setTimeout(() => {
          location.href = 'conductores.php?tab=repartidores&msg=' + encodeURIComponent(res.message);
        }, 350);
      } else {
        mostrarToast('⚠️ ' + (res.message || 'Error al retirar repartidor.'));
      }
    })
    .catch(() => mostrarToast('⚠️ Error de conexión.'));
}

async function toggleEstadoRepartidor(empleadoId, checked, inputEl) {
  const nuevoEstado = checked ? 'BASE' : 'INACTIVO';
  const fd = new FormData();
  fd.append('accion', 'cambiar_estado_repartidor');
  fd.append('empleado_id', empleadoId);
  fd.append('nuevo_estado_logistico', nuevoEstado);
  fd.append('tab', 'repartidores');
  fd.append('format', 'json');

  try {
    const res = await fetch('procesar_conductores.php', { method: 'POST', body: fd });
    const data = await res.json();
    if (data.status === 'success') {
      const lbl = inputEl?.closest('.toggle-wrap')?.querySelector('.toggle-text');
      if (lbl) lbl.textContent = checked ? 'En Base' : 'Inactivo';
      mostrarToast(data.message || 'Estado del repartidor actualizado.');
    } else {
      if (inputEl) inputEl.checked = !checked;
      mostrarToast('⚠️ ' + (data.message || 'No se pudo cambiar el estado del repartidor.'));
    }
  } catch (_) {
    if (inputEl) inputEl.checked = !checked;
    mostrarToast('⚠️ Error de conexión con el servidor.');
  }
}

// ------------------------------------------
// FILTROS EN VIVO Y UTILIDADES
// ------------------------------------------
function filtrarChoferes() {
  const q = (document.getElementById('buscarChoferes')?.value || '').toLowerCase().trim();
  const filas = document.querySelectorAll('.fila-chofer');
  let visibles = 0;

  filas.forEach(f => {
    const txt = f.getAttribute('data-busqueda') || '';
    if (!q || txt.includes(q)) {
      f.style.display = '';
      visibles++;
    } else {
      f.style.display = 'none';
    }
  });

  document.getElementById('countChoferes').textContent = `${visibles} de ${totalChoferesInicial} choferes`;
  document.getElementById('footerChoferes').textContent = `Mostrando ${visibles} de ${totalChoferesInicial} choferes`;
}

function filtrarRepartidores() {
  const q = (document.getElementById('buscarRepartidores')?.value || '').toLowerCase().trim();
  const filas = document.querySelectorAll('.fila-repartidor');
  let visibles = 0;

  filas.forEach(f => {
    const txt = f.getAttribute('data-busqueda') || '';
    if (!q || txt.includes(q)) {
      f.style.display = '';
      visibles++;
    } else {
      f.style.display = 'none';
    }
  });

  document.getElementById('countRepartidores').textContent = `${visibles} de ${totalRepartidoresInicial} unidades`;
  document.getElementById('footerRepartidores').textContent = `Mostrando ${visibles} de ${totalRepartidoresInicial} repartidores`;
}

function escapeHtml(str) {
  return String(str ?? '').replace(/[&<>"']/g, m => ({
    '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;'
  })[m]);
}

function mostrarToast(msg) {
  const t = document.getElementById('toast');
  if (!t) return;
  t.textContent = msg;
  t.classList.add('show');
  clearTimeout(window._condToastTimer);
  window._condToastTimer = setTimeout(() => t.classList.remove('show'), 3800);
}

document.addEventListener('keydown', (e) => {
  if (e.key === 'Escape') {
    if (document.getElementById('modalChofer')?.classList.contains('open')) cerrarModalChofer();
    if (document.getElementById('modalZonasConductor')?.classList.contains('open')) cerrarModalZonasConductor();
    if (document.getElementById('modalRepartidor')?.classList.contains('open')) cerrarModalRepartidor();
  }
});

(() => {
  const _urlMsg = new URLSearchParams(window.location.search).get('msg');
  if (_urlMsg) mostrarToast(_urlMsg);
})();