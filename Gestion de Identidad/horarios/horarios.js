/**
 * ============================================================================
 * Lógica de Interfaz — Mantenimiento de Horarios de Empleados
 * House & Ice • Sistema Administrativo (ERP Licorero)
 * ============================================================================
 */

const DIAS_SEMANA = {
  1: "Lunes",
  2: "Martes",
  3: "Miércoles",
  4: "Jueves",
  5: "Viernes",
  6: "Sábado",
  7: "Domingo",
};

const datosEl = document.getElementById("datosHorarios");
let horariosData = [];
try {
  horariosData = JSON.parse(datosEl?.dataset?.horarios || "[]");
} catch (e) {
  horariosData = [];
}

const tablaBody = document.getElementById("tablaBody");
const badgeCount = document.getElementById("badgeCount");
const footerCount = document.getElementById("footerCount");
const inputBuscar = document.getElementById("inputBuscar");
const filtroDiaSemana = document.getElementById("filtroDiaSemana");

const modalHorario = document.getElementById("modalHorario");
const formHorario = document.getElementById("formHorario");
const modalHorarioTitle = document.getElementById("modalHorarioTitle");
const btnGuardarHorario = document.getElementById("btnGuardarHorario");
const horOrigEmpleadoId = document.getElementById("horOrigEmpleadoId");
const horOrigDiaSemana = document.getElementById("horOrigDiaSemana");
const horOrigHoraInicio = document.getElementById("horOrigHoraInicio");
const horEmpleadoId = document.getElementById("horEmpleadoId");
const horHoraInicio = document.getElementById("horHoraInicio");
const horHoraFin = document.getElementById("horHoraFin");

function escapeHtml(str) {
  return String(str ?? "")
    .replace(/&/g, "&amp;")
    .replace(/</g, "&lt;")
    .replace(/>/g, "&gt;")
    .replace(/"/g, "&quot;")
    .replace(/'/g, "&#39;");
}

function escapeJs(str) {
  return String(str ?? "").replace(/\\/g, "\\\\").replace(/'/g, "\\'");
}

function showToast(mensaje, esError = false) {
  if (typeof window.mostrarToastSistema === "function") {
    window.mostrarToastSistema(esError ? "⚠️ " + mensaje : "✅ " + mensaje);
  } else {
    alert(mensaje);
  }
}

function filtrarDatos() {
  renderTabla();
}

function renderTabla() {
  const q = (inputBuscar ? inputBuscar.value : "").trim().toLowerCase();
  const diaFiltro = filtroDiaSemana ? filtroDiaSemana.value.trim() : "";

  // Agrupar por (empleado_id, hora_inicio, hora_fin) — si la hora es distinta, queda aparte
  const gruposMap = new Map();
  horariosData.forEach((item) => {
    const diaNum = Number(item.dia_semana);
    if (diaFiltro && String(diaNum) !== String(diaFiltro)) {
      return;
    }
    const key = `${item.empleado_id}|${item.hora_inicio}|${item.hora_fin}`;
    if (!gruposMap.has(key)) {
      gruposMap.set(key, {
        empleado_id: item.empleado_id,
        nombre_razon_social: item.nombre_razon_social || "",
        codigo_empleado: item.codigo_empleado || "",
        cargo: item.cargo || "Empleado",
        estado_laboral: item.estado_laboral || "ACTIVO",
        hora_inicio: item.hora_inicio || "",
        hora_fin: item.hora_fin || "",
        dias: [],
      });
    }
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
    const txt = `${g.nombre_razon_social} ${g.codigo_empleado} ${g.cargo} ${g.estado_laboral} ${diasNombres} ${g.hora_inicio} ${g.hora_fin}`.toLowerCase();
    return txt.includes(q);
  });

  tablaBody.innerHTML = "";

  if (filtrados.length === 0) {
    tablaBody.innerHTML = `
      <tr>
        <td colspan="6" style="text-align: center; padding: 32px; color: var(--text-muted);">
          No hay horarios de empleados asignados que coincidan con el filtro actual.
        </td>
      </tr>
    `;
    badgeCount.textContent = "0 turnos";
    footerCount.textContent = "Mostrando 0 horarios de trabajo";
    return;
  }

  filtrados.forEach((g) => {
    const diasCsv = g.dias.join(",");
    const diasChipsHtml = g.dias
      .map((d) => `<span class="emp-day-chip">${escapeHtml(DIAS_SEMANA[d] || `Día ${d}`)}</span>`)
      .join("");
    const estado = String(g.estado_laboral || "ACTIVO").toUpperCase();
    const colorEstado = estado === "ACTIVO" ? "#2e7d32" : "#b78103";

    const tr = document.createElement("tr");
    tr.innerHTML = `
      <td>
        <div style="font-weight: 700; color: var(--text-dark);">${escapeHtml(g.nombre_razon_social)}</div>
        <div style="font-size: 0.78rem; color: var(--text-muted);">
          <span class="code-inline">${escapeHtml(g.codigo_empleado)}</span>
        </div>
      </td>
      <td>
        <div style="font-weight: 600; font-size: 0.86rem; color: var(--text-dark);">👔 ${escapeHtml(g.cargo || "Empleado")}</div>
        <div style="font-size: 0.75rem; color: var(--text-muted);">
          Estado: <strong style="color: ${colorEstado};">${escapeHtml(estado)}</strong>
        </div>
      </td>
      <td>
        <div class="emp-days-grid">${diasChipsHtml}</div>
      </td>
      <td class="text-center" style="white-space: nowrap;">
        <span class="emp-time-pill">🕒 ${escapeHtml(g.hora_inicio)}</span>
      </td>
      <td class="text-center" style="white-space: nowrap;">
        <span class="emp-time-pill fin">🏁 ${escapeHtml(g.hora_fin)}</span>
      </td>
      <td style="text-align: right; white-space: nowrap;">
        <div class="action-btns">
          <button type="button" class="link-edit"
            onclick="abrirEditarHorario('${escapeJs(g.empleado_id)}', '${diasCsv}', '${escapeJs(g.hora_inicio)}', '${escapeJs(g.hora_fin)}')">
            Editar
          </button>
          <button type="button" class="btn-sm btn-danger"
            onclick="eliminarHorario('${escapeJs(g.empleado_id)}', '${diasCsv}', '${escapeJs(g.hora_inicio)}', '${escapeJs(g.hora_fin)}')">
            Eliminar
          </button>
        </div>
      </td>
    `;
    tablaBody.appendChild(tr);
  });

  badgeCount.textContent = `${filtrados.length} ${filtrados.length === 1 ? "turno" : "turnos"} • ${horariosData.length} días`;
  footerCount.textContent = `Mostrando ${filtrados.length} de ${gruposTodos.length} turnos (${horariosData.length} días asignados)`;
}

// ============================================================================
// CONTROLES DEL MODAL DE HORARIOS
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
  formHorario.reset();
  horOrigEmpleadoId.value = "";
  horOrigDiaSemana.value = "";
  horOrigHoraInicio.value = "";
  seleccionarDiasPreset([]);
  horHoraInicio.value = "08:00";
  horHoraFin.value = "17:00";
  modalHorarioTitle.textContent = "Asignar Horario de Trabajo";
  btnGuardarHorario.textContent = "Guardar Horario";
  modalHorario.classList.add("open");
  horEmpleadoId.focus();
}

function abrirEditarHorario(empleadoId, diasParam, horaInicio, horaFin = "") {
  const diasArr = String(diasParam || "")
    .split(",")
    .map((d) => Number(d.trim()))
    .filter((d) => d >= 1 && d <= 7);
  if (diasArr.length === 0) return;

  const item = horariosData.find(
    (h) =>
      String(h.empleado_id) === String(empleadoId) &&
      diasArr.includes(Number(h.dia_semana)) &&
      String(h.hora_inicio) === String(horaInicio)
  );
  if (!item) return;

  horOrigEmpleadoId.value = item.empleado_id;
  horOrigDiaSemana.value = diasArr.join(",");
  horOrigHoraInicio.value = item.hora_inicio;
  horEmpleadoId.value = item.empleado_id;
  seleccionarDiasPreset(diasArr);
  horHoraInicio.value = item.hora_inicio;
  horHoraFin.value = horaFin || item.hora_fin;
  modalHorarioTitle.textContent = "Editar Horario de Trabajo";
  btnGuardarHorario.textContent = "Actualizar Horario";
  modalHorario.classList.add("open");
}

async function cerrarModalHorario(forzar = false) {
  if (
    !forzar &&
    typeof window.confirmarAccionSistema === "function" &&
    !(await confirmarAccionSistema({
      titulo: "¿Cancelar operación?",
      mensaje: "¿Estás seguro de que deseas cancelar? Se perderán los cambios no guardados.",
      textoConfirmar: "Sí, Cancelar",
      textoCancelar: "Volver",
    }))
  ) {
    return;
  }
  if (modalHorario) modalHorario.classList.remove("open");
}

async function guardarHorario(e) {
  e.preventDefault();
  const empleadoId = horEmpleadoId.value.trim();
  const diasSeleccionados = obtenerDiasSeleccionados();
  const horaInicio = horHoraInicio.value.trim();
  const horaFin = horHoraFin.value.trim();

  if (!empleadoId || diasSeleccionados.length === 0 || !horaInicio || !horaFin) {
    showToast("Completa el empleado, al menos un día y las horas del turno.", true);
    return;
  }
  if (horaFin <= horaInicio) {
    showToast("La Hora de Fin debe ser posterior a la Hora de Inicio.", true);
    return;
  }

  const fd = new FormData();
  fd.append("action", "guardar_horario");
  fd.append("empleado_id", empleadoId);
  fd.append("dias_semana", diasSeleccionados.join(","));
  fd.append("hora_inicio", horaInicio);
  fd.append("hora_fin", horaFin);
  if (horOrigEmpleadoId.value) {
    fd.append("orig_empleado_id", horOrigEmpleadoId.value);
    fd.append("orig_dias_semana", horOrigDiaSemana.value);
    fd.append("orig_hora_inicio", horOrigHoraInicio.value);
  }

  btnGuardarHorario.disabled = true;
  try {
    const res = await fetch("procesar_horarios.php", { method: "POST", body: fd });
    const data = await res.json();
    if (data.status === "success") {
      if (Array.isArray(data.horarios)) {
        horariosData = data.horarios;
      }
      cerrarModalHorario(true);
      renderTabla();
      showToast(data.message || "Horario guardado correctamente.");
    } else {
      showToast(data.message || "No se pudo guardar el horario.", true);
    }
  } catch (err) {
    showToast("Error de conexión al guardar el horario.", true);
  } finally {
    btnGuardarHorario.disabled = false;
  }
}

async function eliminarHorario(empleadoId, diasParam, horaInicio, horaFin = "") {
  const diasArr = String(diasParam || "")
    .split(",")
    .map((d) => Number(d.trim()))
    .filter((d) => d >= 1 && d <= 7);
  if (diasArr.length === 0) return;

  const diasTexto = diasArr.map((d) => DIAS_SEMANA[d] || `Día ${d}`).join(", ");
  const rango = horaFin ? `${horaInicio} - ${horaFin}` : horaInicio;
  const confirmado =
    typeof window.confirmarAccionSistema === "function"
      ? await confirmarAccionSistema({
          titulo: "¿Eliminar Horario?",
          mensaje: `¿Estás seguro de que deseas eliminar el turno (${rango}) de los días: ${diasTexto}?`,
          textoConfirmar: "Sí, Eliminar",
          textoCancelar: "Cancelar",
          tipo: "peligro",
        })
      : confirm(`¿Eliminar el turno (${rango}) de los días: ${diasTexto}?`);

  if (!confirmado) return;

  const fd = new FormData();
  fd.append("action", "eliminar_horario");
  fd.append("empleado_id", empleadoId);
  fd.append("dias_semana", diasArr.join(","));
  fd.append("hora_inicio", horaInicio);

  try {
    const res = await fetch("procesar_horarios.php", { method: "POST", body: fd });
    const data = await res.json();
    if (data.status === "success") {
      if (Array.isArray(data.horarios)) {
        horariosData = data.horarios;
      } else {
        horariosData = horariosData.filter(
          (h) =>
            !(
              String(h.empleado_id) === String(empleadoId) &&
              diasArr.includes(Number(h.dia_semana)) &&
              String(h.hora_inicio) === String(horaInicio)
            )
        );
      }
      renderTabla();
      showToast(data.message || "Horario eliminado correctamente.");
    } else {
      showToast(data.message || "No se pudo eliminar el horario.", true);
    }
  } catch (err) {
    showToast("Error de conexión al eliminar el horario.", true);
  }
}

document.addEventListener("keydown", (e) => {
  if (e.key === "Escape" && modalHorario && modalHorario.classList.contains("open")) {
    cerrarModalHorario();
  }
});

// Render inicial
renderTabla();
