/**
 * ============================================================================
 * Lógica y Vista Previa en Vivo — Configuración de Ticket Térmico 80mm
 * House & Ice • Sistema Administrativo (ERP Licorero)
 * ============================================================================
 */

const previewBox = document.getElementById("ticketPreviewBox");
const btnGuardar = document.getElementById("btnGuardarTicketCfg");

function esc(str) {
  return String(str ?? "")
    .replace(/&/g, "&amp;")
    .replace(/</g, "&lt;")
    .replace(/>/g, "&gt;")
    .replace(/"/g, "&quot;");
}

function obtenerLineasPolitica() {
  const ta = document.getElementById("texto_politica_b04");
  const raw = ta ? ta.value : "";
  const lineas = raw
    .split(/\r?\n/)
    .map((l) => l.trim().slice(0, 56))
    .filter((l) => l.length > 0)
    .slice(0, 4);

  const cntEl = document.getElementById("contadorLineasPolitica");
  if (cntEl) {
    cntEl.textContent = `${lineas.length} / 4 líneas`;
  }
  return [
    lineas[0] || "",
    lineas[1] || "",
    lineas[2] || "",
    lineas[3] || "",
  ];
}

function leerFormulario() {
  const [l1, l2, l3, l4] = obtenerLineasPolitica();
  return {
    nombre_negocio: document.getElementById("nombre_negocio").value.trim() || "HOUSE & ICE S.R.L.",
    rnc_negocio: document.getElementById("rnc_negocio").value.trim(),
    direccion_telefono: document.getElementById("direccion_telefono").value.trim(),
    mostrar_cantidad: document.getElementById("mostrar_cantidad").checked,
    mostrar_precio_unit: document.getElementById("mostrar_precio_unit").checked,
    mostrar_itbis_linea: document.getElementById("mostrar_itbis_linea").checked,
    mostrar_importe: document.getElementById("mostrar_importe").checked,
    mostrar_desglose_imp: document.getElementById("mostrar_desglose_imp").checked,
    mostrar_politica_b04: document.getElementById("mostrar_politica_b04").checked,
    etiqueta_cantidad: document.getElementById("etiqueta_cantidad").value.trim() || "CANT",
    etiqueta_precio_unit: document.getElementById("etiqueta_precio_unit").value.trim() || "P.UNIT",
    etiqueta_itbis: document.getElementById("etiqueta_itbis").value.trim() || "ITBIS",
    etiqueta_importe: document.getElementById("etiqueta_importe").value.trim() || "IMPORTE",
    etiqueta_desglose_imp: document.getElementById("etiqueta_desglose_imp").value.trim() || "IMPUESTOS (ITBIS/ISC):",
    titulo_politica: document.getElementById("titulo_politica").value.trim(),
    linea_politica_1: l1,
    linea_politica_2: l2,
    linea_politica_3: l3,
    linea_politica_4: l4,
    mensaje_verificacion: document.getElementById("mensaje_verificacion").value.trim(),
    mensaje_despedida: document.getElementById("mensaje_despedida").value.trim(),
  };
}

function actualizarVistaPrevia() {
  const c = leerFormulario();

  const itemsEjemplo = [
    { nombre: "Refresco Coca-Cola 2 Litros", cant: "1x", punit: "110.00", itbis: "19.80", importe: "129.80" },
    { nombre: "BuzzBallz Choc Tease 200ml", cant: "1x", punit: "240.00", itbis: "71.52", importe: "311.52" },
  ];

  const itemsHtml = itemsEjemplo
    .map(
      (it) => `
      <div style="margin-bottom: 6px;">
        <div class="tk-bold">${esc(it.nombre)}</div>
        <div class="tk-cols">
          <span>${c.mostrar_cantidad ? esc(it.cant) : ""}</span>
          <span>${c.mostrar_precio_unit ? esc(it.punit) : ""}</span>
          <span>${c.mostrar_itbis_linea ? esc(it.itbis) : ""}</span>
          <span class="tk-bold">${c.mostrar_importe ? esc(it.importe) : ""}</span>
        </div>
      </div>
    `
    )
    .join("");

  const politicaHtml = c.mostrar_politica_b04
    ? `
      <hr class="tk-hr" />
      ${c.titulo_politica ? `<div class="tk-center tk-bold" style="font-size:10px;">${esc(c.titulo_politica)}</div>` : ""}
      ${c.linea_politica_1 ? `<div class="tk-center tk-muted">${esc(c.linea_politica_1)}</div>` : ""}
      ${c.linea_politica_2 ? `<div class="tk-center tk-muted">${esc(c.linea_politica_2)}</div>` : ""}
      ${c.linea_politica_3 ? `<div class="tk-center tk-muted">${esc(c.linea_politica_3)}</div>` : ""}
      ${c.linea_politica_4 ? `<div class="tk-center tk-muted">${esc(c.linea_politica_4)}</div>` : ""}
    `
    : `<hr class="tk-hr" />`;

  previewBox.innerHTML = `
    <div class="tk-center tk-bold" style="font-size: 13px;">${esc(c.nombre_negocio)}</div>
    ${c.rnc_negocio ? `<div class="tk-center tk-muted">RNC: ${esc(c.rnc_negocio)}</div>` : ""}
    ${c.direccion_telefono ? `<div class="tk-center tk-muted">${esc(c.direccion_telefono)}</div>` : ""}
    <hr class="tk-hr" />
    <div class="tk-center tk-bold">FACTURA DE CONSUMO FINAL</div>
    <div class="tk-center tk-muted">NCF: B0200000125</div>
    <div class="tk-row tk-muted" style="margin-top:4px;"><span>Factura: FAC-00125</span><span>04/12/2026</span></div>
    <div class="tk-muted">Cliente: Consumidor Final</div>
    <hr class="tk-hr" />
    <div class="tk-bold">DESCRIPCION</div>
    <div class="tk-cols tk-bold" style="font-size: 10px;">
      <span>${c.mostrar_cantidad ? esc(c.etiqueta_cantidad) : ""}</span>
      <span>${c.mostrar_precio_unit ? esc(c.etiqueta_precio_unit) : ""}</span>
      <span>${c.mostrar_itbis_linea ? esc(c.etiqueta_itbis) : ""}</span>
      <span>${c.mostrar_importe ? esc(c.etiqueta_importe) : ""}</span>
    </div>
    <hr class="tk-hr-solid" />
    ${itemsHtml}
    <hr class="tk-hr" />
    <div class="tk-row"><span>SUBTOTAL:</span><span>RD$ 350.00</span></div>
    ${c.mostrar_desglose_imp ? `<div class="tk-row"><span>${esc(c.etiqueta_desglose_imp)}</span><span>RD$ 91.32</span></div>` : ""}
    <div class="tk-row tk-bold" style="font-size: 12px; margin-top: 3px;"><span>TOTAL A PAGAR:</span><span>RD$ 441.32</span></div>
    <hr class="tk-hr" />
    <div class="tk-bold" style="font-size:10px;">FORMA DE PAGO (CONTADO):</div>
    <div class="tk-row tk-muted"><span>TARJETA:</span><span>RD$ 441.32</span></div>
    ${politicaHtml}
    ${c.mensaje_verificacion ? `<div class="tk-center tk-muted" style="margin-top:6px;">${esc(c.mensaje_verificacion)}</div>` : ""}
    ${c.mensaje_despedida ? `<div class="tk-center tk-bold" style="margin-top:4px;">${esc(c.mensaje_despedida)}</div>` : ""}
  `;
}

async function guardarConfigTicket(e) {
  e.preventDefault();
  const c = leerFormulario();
  const fd = new FormData();
  fd.append("action", "guardar");
  Object.keys(c).forEach((k) => {
    fd.append(k, typeof c[k] === "boolean" ? (c[k] ? "1" : "0") : String(c[k]));
  });

  btnGuardar.disabled = true;
  try {
    const res = await fetch("procesar_configuracion_ticket.php", { method: "POST", body: fd });
    const data = await res.json();
    if (data.status === "success") {
      if (typeof window.mostrarToastSistema === "function") {
        window.mostrarToastSistema("✅ " + (data.message || "Configuración guardada."));
      }
    } else {
      if (typeof window.mostrarToastSistema === "function") {
        window.mostrarToastSistema("⚠️ " + (data.message || "No se pudo guardar."));
      }
    }
  } catch (err) {
    if (typeof window.mostrarToastSistema === "function") {
      window.mostrarToastSistema("⚠️ Error de conexión al guardar configuración.");
    }
  } finally {
    btnGuardar.disabled = false;
  }
}

async function restaurarDefaults() {
  const ok =
    typeof window.confirmarAccionSistema === "function"
      ? await confirmarAccionSistema({
          titulo: "¿Restaurar valores predeterminados?",
          mensaje: "Se restablecerán los textos y columnas del ticket a los valores originales del sistema.",
          textoConfirmar: "Sí, Restaurar",
          textoCancelar: "Cancelar",
        })
      : confirm("¿Restaurar configuración predeterminada del ticket?");

  if (!ok) return;

  const fd = new FormData();
  fd.append("action", "restaurar");

  try {
    const res = await fetch("procesar_configuracion_ticket.php", { method: "POST", body: fd });
    const data = await res.json();
    if (data.status === "success" && data.config) {
      const c = data.config;
      document.getElementById("nombre_negocio").value = c.nombre_negocio || "";
      document.getElementById("rnc_negocio").value = c.rnc_negocio || "";
      document.getElementById("direccion_telefono").value = c.direccion_telefono || "";
      document.getElementById("mostrar_cantidad").checked = Boolean(c.mostrar_cantidad);
      document.getElementById("mostrar_precio_unit").checked = Boolean(c.mostrar_precio_unit);
      document.getElementById("mostrar_itbis_linea").checked = Boolean(c.mostrar_itbis_linea);
      document.getElementById("mostrar_importe").checked = Boolean(c.mostrar_importe);
      document.getElementById("mostrar_desglose_imp").checked = Boolean(c.mostrar_desglose_imp);
      document.getElementById("mostrar_politica_b04").checked = Boolean(c.mostrar_politica_b04);
      document.getElementById("etiqueta_cantidad").value = c.etiqueta_cantidad || "CANT";
      document.getElementById("etiqueta_precio_unit").value = c.etiqueta_precio_unit || "P.UNIT";
      document.getElementById("etiqueta_itbis").value = c.etiqueta_itbis || "ITBIS";
      document.getElementById("etiqueta_importe").value = c.etiqueta_importe || "IMPORTE";
      document.getElementById("etiqueta_desglose_imp").value = c.etiqueta_desglose_imp || "IMPUESTOS (ITBIS/ISC):";
      document.getElementById("titulo_politica").value = c.titulo_politica || "";
      document.getElementById("texto_politica_b04").value = [
        c.linea_politica_1,
        c.linea_politica_2,
        c.linea_politica_3,
        c.linea_politica_4,
      ]
        .filter((v) => v && String(v).trim() !== "")
        .join("\n");
      document.getElementById("mensaje_verificacion").value = c.mensaje_verificacion || "";
      document.getElementById("mensaje_despedida").value = c.mensaje_despedida || "";
      actualizarVistaPrevia();
      if (typeof window.mostrarToastSistema === "function") {
        window.mostrarToastSistema("✅ " + (data.message || "Valores restaurados."));
      }
    }
  } catch (err) {
    if (typeof window.mostrarToastSistema === "function") {
      window.mostrarToastSistema("⚠️ Error de conexión al restaurar.");
    }
  }
}

actualizarVistaPrevia();
