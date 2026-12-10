const _datosVehiculos = document.getElementById('datosVehiculos');
let vehiculos = _datosVehiculos ? JSON.parse(_datosVehiculos.dataset.vehiculos || '[]') : [];
let editandoId = null;

const ICONOS_TIPO = {
  MOTOCICLETA: '🛵',
  PASOLA: '🛵',
  FURGONETA: '🚐',
  CAMIONETA: '🛻',
  CAMION: '🚚'
};

const LABELS_TIPO = {
  MOTOCICLETA: 'Motocicleta',
  PASOLA: 'Pasola',
  FURGONETA: 'Furgoneta',
  CAMIONETA: 'Camioneta',
  CAMION: 'Camión'
};

const LABELS_USO = {
  DELIVERY: 'Delivery',
  CONSIGNACION: 'Consignación',
  AMBOS: 'Ambos'
};

function escapeHtml(str) {
  return String(str ?? '').replace(/[&<>"']/g, m => ({
    '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;'
  })[m]);
}

function esBoolActivo(v) {
  return v === true || v === 't' || v === 1 || v === '1';
}

function renderizarTabla() {
  const tbody = document.getElementById('tablaVehiculos');
  if (!tbody) return;
  tbody.innerHTML = '';

  const q = (document.getElementById('inputBuscar')?.value || '').toLowerCase().trim();
  const usoFiltro = document.getElementById('filtroUso')?.value || '';
  const estFiltro = document.getElementById('filtroEstado')?.value || '';

  const filtrados = vehiculos.filter(v => {
    if (usoFiltro && String(v.tipo_uso) !== usoFiltro) return false;
    if (estFiltro && String(v.estado) !== estFiltro) return false;
    if (q) {
      const txt = `${v.placa} ${v.tipo_vehiculo} ${v.marca} ${v.modelo} ${v.anio || ''} ${v.color || ''}`.toLowerCase();
      if (!txt.includes(q)) return false;
    }
    return true;
  });

  document.getElementById('badgeCount').textContent = `${vehiculos.length} unidades`;
  const fc = document.getElementById('footerCount');
  if (fc) fc.textContent = `Mostrando ${filtrados.length} de ${vehiculos.length} vehículos`;

  if (filtrados.length === 0) {
    tbody.innerHTML = `<tr><td colspan="7" style="text-align: center; padding: 30px; color: var(--text-muted);">No se encontraron vehículos registrados con los filtros seleccionados.</td></tr>`;
    return;
  }

  filtrados.forEach(v => {
    const isActivo = esBoolActivo(v.activo);
    const icono = ICONOS_TIPO[v.tipo_vehiculo] || '🚚';
    const tipoLbl = LABELS_TIPO[v.tipo_vehiculo] || v.tipo_vehiculo;
    const usoLbl = LABELS_USO[v.tipo_uso] || v.tipo_uso;
    const enRuta = v.estado === 'EN_RUTA';
    const metaExtra = [
      v.anio ? `Año ${escapeHtml(v.anio)}` : null,
      v.color ? `Color ${escapeHtml(v.color)}` : null,
      Number(v.repartidores_asignados) > 0 ? `${Number(v.repartidores_asignados)} rep. asignado(s)` : null
    ].filter(Boolean).join(' • ');

    let estadoHtml = '';
    if (enRuta) {
      estadoHtml = `<span class="veh-estado-pill veh-estado-EN_RUTA">🚚 EN RUTA</span>`;
    } else {
      estadoHtml = `
        <select class="veh-estado-select" onchange="cambiarEstadoRapido(${Number(v.id)}, this.value)" title="Cambiar estado operativo">
          <option value="DISPONIBLE" ${v.estado === 'DISPONIBLE' ? 'selected' : ''}>🟢 DISPONIBLE</option>
          <option value="MANTENIMIENTO" ${v.estado === 'MANTENIMIENTO' ? 'selected' : ''}>🔧 MANTENIMIENTO</option>
          <option value="INACTIVO" ${v.estado === 'INACTIVO' ? 'selected' : ''}>⚪ INACTIVO</option>
        </select>
      `;
    }

    const tr = document.createElement('tr');
    tr.innerHTML = `
      <td><span class="veh-plate-badge">${escapeHtml(v.placa)}</span></td>
      <td>
        <div style="font-weight: 700; color: #2b1f18;">
          <span>${icono}</span> ${escapeHtml(v.marca)} ${escapeHtml(v.modelo)}
          <span style="font-weight: 500; font-size: 0.78rem; color: #8c7b6b;">(${escapeHtml(tipoLbl)})</span>
        </div>
        ${metaExtra ? `<div style="font-size: 0.76rem; color: #7a6b5d; margin-top: 2px;">${metaExtra}</div>` : ''}
      </td>
      <td class="text-center" style="font-family: var(--font-mono); font-weight: 700; color: #1e6091;">
        ${Number(v.capacidad_max_unidades).toLocaleString()} uds.
      </td>
      <td class="text-center">
        <span class="veh-uso-pill veh-uso-${escapeHtml(v.tipo_uso)}">${escapeHtml(usoLbl)}</span>
      </td>
      <td class="text-center">${estadoHtml}</td>
      <td class="text-center">
        <label class="toggle-wrap" title="${enRuta ? 'No se puede desactivar mientras está EN RUTA' : 'Activar / Desactivar'}">
          <input type="checkbox" ${isActivo ? 'checked' : ''} ${enRuta ? 'disabled' : ''} onchange="toggleActivoVehiculo(${Number(v.id)}, this.checked, this)" />
          <span class="toggle-slider"></span>
          <span class="toggle-text">${isActivo ? 'Activo' : 'Inactivo'}</span>
        </label>
      </td>
      <td class="text-right">
        <button type="button" class="link-edit" onclick="abrirModalVehiculo(${Number(v.id)})">Editar</button>
      </td>
    `;
    tbody.appendChild(tr);
  });
}

function formatearPlacaVehiculo(input) {
  if (!input) return;
  const raw = input.value.toUpperCase().replace(/[^A-Z0-9]/g, '');
  if (!raw) {
    input.value = '';
    return;
  }
  const matchLetra = raw.match(/[A-Z]/);
  if (!matchLetra) {
    input.value = '';
    return;
  }
  const idxLetra = raw.indexOf(matchLetra[0]);
  const letra = raw[idxLetra];
  const digitos = raw.slice(idxLetra + 1).replace(/[^0-9]/g, '').slice(0, 7);
  input.value = letra + digitos;
}

function sanitizarColorVehiculo(input) {
  if (!input) return;
  const limpio = input.value.replace(/[0-9]/g, '');
  if (input.value !== limpio) {
    input.value = limpio;
  }
}

function calcularCapacidadDesdeCajas() {
  const inpCajas = document.getElementById('veh_calc_cajas');
  const selFactor = document.getElementById('veh_calc_factor');
  const inpCap = document.getElementById('veh_capacidad');
  if (!inpCajas || !selFactor || !inpCap) return;

  const cajas = parseInt(inpCajas.value || '', 10);
  const factor = parseInt(selFactor.value || '24', 10) || 24;
  if (!isNaN(cajas) && cajas > 0) {
    inpCap.value = String(cajas * factor);
  }
}

function alEditarCapacidadManual() {
  const inpCajas = document.getElementById('veh_calc_cajas');
  if (inpCajas && inpCajas.value !== '') {
    inpCajas.value = '';
  }
}

function abrirModalVehiculo(id = null) {
  editandoId = id;
  const form = document.getElementById('formVehiculo');
  form.reset();

  const selEst = document.getElementById('veh_estado');
  const optRuta = document.getElementById('optEstadoEnRuta');
  const avisoRuta = document.getElementById('vehAvisoEnRuta');
  const inpCajas = document.getElementById('veh_calc_cajas');
  const selFactor = document.getElementById('veh_calc_factor');
  if (inpCajas) inpCajas.value = '';
  if (selFactor) selFactor.value = '24';

  selEst.disabled = false;
  optRuta.disabled = true;
  avisoRuta.style.display = 'none';

  if (id) {
    const v = vehiculos.find(x => Number(x.id) === Number(id));
    if (!v) return;
    document.getElementById('modalTitulo').textContent = `Editar Vehículo (${v.placa})`;
    document.getElementById('veh_placa').value = v.placa || '';
    document.getElementById('veh_tipo_vehiculo').value = v.tipo_vehiculo || 'MOTOCICLETA';
    document.getElementById('veh_marca').value = v.marca || '';
    document.getElementById('veh_modelo').value = v.modelo || '';
    document.getElementById('veh_anio').value = v.anio || '';
    document.getElementById('veh_color').value = v.color || '';
    document.getElementById('veh_capacidad').value = v.capacidad_max_unidades || '';
    document.getElementById('veh_tipo_uso').value = v.tipo_uso || 'AMBOS';

    if (v.estado === 'EN_RUTA') {
      optRuta.disabled = false;
      selEst.value = 'EN_RUTA';
      selEst.disabled = true;
      avisoRuta.style.display = 'block';
    } else {
      selEst.value = v.estado || 'DISPONIBLE';
    }
  } else {
    document.getElementById('modalTitulo').textContent = 'Nuevo Vehículo';
    document.getElementById('veh_tipo_vehiculo').value = 'FURGONETA';
    document.getElementById('veh_tipo_uso').value = 'AMBOS';
    selEst.value = 'DISPONIBLE';
  }

  document.getElementById('modalVehiculo').classList.add('open');
  setTimeout(() => document.getElementById('veh_placa')?.focus(), 80);
}

async function cerrarModalVehiculo(forzar = false) {
  if (!forzar && typeof confirmarAccionSistema === 'function') {
    const ok = await confirmarAccionSistema({
      titulo: '¿Cancelar operación?',
      mensaje: '¿Estás seguro de que deseas cerrar el formulario? Se perderán los cambios no guardados.',
      textoConfirmar: 'Sí, Cancelar',
      textoCancelar: 'Volver'
    });
    if (!ok) return;
  }
  document.getElementById('modalVehiculo').classList.remove('open');
  editandoId = null;
}

async function guardarVehiculo(e) {
  e.preventDefault();
  const placaInp = document.getElementById('veh_placa');
  formatearPlacaVehiculo(placaInp);
  const placa = (placaInp?.value || '').trim().toUpperCase();
  if (!/^[A-Z][0-9]{6,7}$/.test(placa)) {
    showToast('⚠️ La placa debe iniciar con 1 letra seguida de 6 o 7 dígitos (ej. K031222 o M1234567).');
    placaInp?.focus();
    return;
  }

  const colorInp = document.getElementById('veh_color');
  sanitizarColorVehiculo(colorInp);
  const colorVal = (colorInp?.value || '').trim();
  if (/[0-9]/.test(colorVal)) {
    showToast('⚠️ El color del vehículo no puede contener números.');
    colorInp?.focus();
    return;
  }

  const fd = new FormData();
  fd.append('action', 'guardar');
  if (editandoId) fd.append('id', editandoId);
  fd.append('placa', placa);
  fd.append('tipo_vehiculo', document.getElementById('veh_tipo_vehiculo').value);
  fd.append('marca', document.getElementById('veh_marca').value.trim());
  fd.append('modelo', document.getElementById('veh_modelo').value.trim());
  fd.append('anio', document.getElementById('veh_anio').value.trim());
  fd.append('color', colorVal);
  fd.append('capacidad_max_unidades', document.getElementById('veh_capacidad').value);
  fd.append('tipo_uso', document.getElementById('veh_tipo_uso').value);
  fd.append('estado', document.getElementById('veh_estado').value);

  const btn = document.getElementById('btnGuardarVehiculo');
  btn.disabled = true;
  btn.textContent = 'Guardando...';

  try {
    const res = await fetch('procesar_vehiculos.php', { method: 'POST', body: fd });
    const data = await res.json();
    btn.disabled = false;
    btn.textContent = 'Guardar Vehículo';

    if (data.status === 'success' && data.vehiculo) {
      if (editandoId) {
        const idx = vehiculos.findIndex(x => Number(x.id) === Number(editandoId));
        if (idx !== -1) vehiculos[idx] = data.vehiculo;
      } else {
        vehiculos.push(data.vehiculo);
      }
      cerrarModalVehiculo(true);
      showToast(data.message || 'Vehículo guardado correctamente.');
      renderizarTabla();
    } else {
      showToast('⚠️ ' + (data.message || 'No se pudo guardar el vehículo.'));
    }
  } catch (err) {
    btn.disabled = false;
    btn.textContent = 'Guardar Vehículo';
    showToast('⚠️ Error de conexión con el servidor.');
  }
}

async function cambiarEstadoRapido(id, nuevoEstado) {
  const fd = new FormData();
  fd.append('action', 'cambiar_estado');
  fd.append('id', id);
  fd.append('estado', nuevoEstado);

  try {
    const res = await fetch('procesar_vehiculos.php', { method: 'POST', body: fd });
    const data = await res.json();
    if (data.status === 'success') {
      const v = vehiculos.find(x => Number(x.id) === Number(id));
      if (v) {
        v.estado = data.estado;
        v.activo = data.activo;
      }
      showToast(data.message || 'Estado del vehículo actualizado.');
      renderizarTabla();
    } else {
      showToast('⚠️ ' + (data.message || 'No se pudo cambiar el estado.'));
      renderizarTabla();
    }
  } catch (err) {
    showToast('⚠️ Error al conectar con el servidor.');
    renderizarTabla();
  }
}

async function toggleActivoVehiculo(id, checked, inputEl) {
  const fd = new FormData();
  fd.append('action', 'toggle_activo');
  fd.append('id', id);
  fd.append('activo', checked ? '1' : '0');

  try {
    const res = await fetch('procesar_vehiculos.php', { method: 'POST', body: fd });
    const data = await res.json();
    if (data.status === 'success') {
      const v = vehiculos.find(x => Number(x.id) === Number(id));
      if (v) {
        v.activo = data.activo;
        v.estado = data.estado;
      }
      showToast(data.message || 'Vehículo actualizado.');
      renderizarTabla();
    } else {
      if (inputEl) inputEl.checked = !checked;
      showToast('⚠️ ' + (data.message || 'No se pudo actualizar el vehículo.'));
    }
  } catch (err) {
    if (inputEl) inputEl.checked = !checked;
    showToast('⚠️ Error de conexión.');
  }
}

function showToast(msg) {
  const t = document.getElementById('toast');
  if (!t) return;
  t.textContent = msg;
  t.classList.add('show');
  clearTimeout(window._vehToastTimer);
  window._vehToastTimer = setTimeout(() => t.classList.remove('show'), 4000);
}

document.addEventListener('DOMContentLoaded', () => {
  renderizarTabla();
  document.addEventListener('keydown', (e) => {
    if (e.key === 'Escape' && document.getElementById('modalVehiculo')?.classList.contains('open')) {
      cerrarModalVehiculo();
    }
  });
});
