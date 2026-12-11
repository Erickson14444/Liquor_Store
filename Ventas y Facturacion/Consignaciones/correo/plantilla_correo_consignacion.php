<?php
/**
 * ============================================================================
 * Plantilla HTML de Correo Electrónico para Consignaciones
 * House & Ice • Sistema Administrativo (ERP Licorero)
 * Ubicación: Ventas y Facturacion/Consignaciones/correo/plantilla_correo_consignacion.php
 * ============================================================================
 */

function generarPlantillaHtmlConsignacion(array $datos, string $notaAdicional = ''): string
{
    $cab = $datos['cabecera'] ?? [];
    $detalles = $datos['detalles'] ?? [];
    $factura = $datos['factura'] ?? null;

    $numCsg = htmlspecialchars((string) ($cab['numero_consignacion'] ?? 'CSG'), ENT_QUOTES, 'UTF-8');
    $estado = htmlspecialchars(str_replace('_', ' ', strtoupper((string) ($cab['estado'] ?? ''))), ENT_QUOTES, 'UTF-8');
    $cliente = htmlspecialchars((string) ($cab['cliente_nombre'] ?? 'Cliente'), ENT_QUOTES, 'UTF-8');
    $evento = htmlspecialchars((string) ($cab['nombre_evento'] ?? 'Evento'), ENT_QUOTES, 'UTF-8');
    $responsable = htmlspecialchars((string) ($cab['responsable_evento'] ?? '—'), ENT_QUOTES, 'UTF-8');
    $fechaDesp = htmlspecialchars((string) ($cab['fecha_despacho_fmt'] ?? ''), ENT_QUOTES, 'UTF-8');
    $fechaRet = htmlspecialchars((string) ($cab['fecha_retorno_fmt'] ?? '—'), ENT_QUOTES, 'UTF-8');
    $fianzaFmt = number_format((float) ($cab['monto_deposito_garantia'] ?? 0), 2);
    $esDom = !empty($cab['es_a_domicilio_bool']);
    $zona = htmlspecialchars((string) ($cab['zona_nombre'] ?? ''), ENT_QUOTES, 'UTF-8');
    $dir = htmlspecialchars((string) ($cab['direccion_entrega'] ?? ''), ENT_QUOTES, 'UTF-8');

    $modalidad = $esDom
        ? ('Entrega a Domicilio' . ($zona !== '' ? " • {$zona}" : '') . ($dir !== '' ? " ({$dir})" : ''))
        : 'Retiro en Mostrador';

    $bloqueNota = '';
    $notaLimpia = trim($notaAdicional);
    if ($notaLimpia !== '') {
        $notaHtml = nl2br(htmlspecialchars($notaLimpia, ENT_QUOTES, 'UTF-8'));
        $bloqueNota = "
            <div style=\"margin:16px 0;padding:12px 14px;background:#fff8eb;border:1px solid #e6c89c;border-left:4px solid #a66e2e;border-radius:6px;\">
                <div style=\"font-size:12px;font-weight:700;color:#8c581c;text-transform:uppercase;margin-bottom:4px;\">Nota adicional</div>
                <div style=\"font-size:13.5px;color:#2b1e16;line-height:1.5;\">{$notaHtml}</div>
            </div>";
    }

    $bloqueFactura = '';
    if ($factura) {
        $numFac = htmlspecialchars((string) ($factura['numero_factura'] ?? ''), ENT_QUOTES, 'UTF-8');
        $ncf = htmlspecialchars((string) ($factura['ncf'] ?? 'S/N'), ENT_QUOTES, 'UTF-8');
        $totFac = number_format((float) ($factura['monto_total'] ?? 0), 2);
        $bloqueFactura = "
            <div style=\"margin:14px 0;padding:10px 14px;background:#eef8f2;border:1px solid #c2e5d1;border-radius:6px;font-size:13px;color:#1e5c3a;\">
                <strong>Factura de Liquidación:</strong> {$numFac} (NCF: {$ncf}) &bull; <strong>Total: RD$ {$totFac}</strong>
            </div>";
    }

    $filasHtml = '';
    foreach ($detalles as $ln) {
        $prod = htmlspecialchars((string) ($ln['producto_nombre'] ?? 'Producto'), ENT_QUOTES, 'UTF-8');
        $sku = htmlspecialchars((string) ($ln['sku'] ?? ''), ENT_QUOTES, 'UTF-8');
        $contr = (int) ($ln['cantidad_despachada'] ?? 0);
        $precio = number_format((float) ($ln['precio_pactado_unitario'] ?? 0), 2);
        $filasHtml .= "
            <tr>
                <td style=\"padding:8px 10px;border-bottom:1px solid #efe7da;font-size:13px;color:#251c16;\"><strong>{$prod}</strong><br><span style=\"font-size:11px;color:#7a6b5d;\">{$sku}</span></td>
                <td style=\"padding:8px 10px;border-bottom:1px solid #efe7da;text-align:center;font-size:13px;font-weight:700;color:#251c16;\">{$contr}</td>
                <td style=\"padding:8px 10px;border-bottom:1px solid #efe7da;text-align:right;font-size:13px;color:#4a3b32;\">RD$ {$precio}</td>
            </tr>";
    }

    return "<!DOCTYPE html>
<html lang=\"es\">
<head><meta charset=\"UTF-8\"></head>
<body style=\"margin:0;padding:20px;background:#f7f3ec;font-family:Arial,Helvetica,sans-serif;color:#251c16;\">
    <div style=\"max-width:640px;margin:0 auto;background:#ffffff;border:1px solid #e5d8c3;border-radius:10px;overflow:hidden;\">
        <div style=\"background:#211712;padding:20px 24px;border-bottom:3px solid #a66e2e;\">
            <div style=\"font-size:20px;font-weight:800;color:#ffffff;letter-spacing:1px;\">HOUSE &amp; ICE</div>
            <div style=\"font-size:12px;color:#d9b885;margin-top:3px;\">Consignaciones para Eventos y Bodas &bull; {$numCsg}</div>
        </div>
        <div style=\"padding:22px 24px;\">
            <p style=\"margin:0 0 12px 0;font-size:14px;\">Estimado/a <strong>{$cliente}</strong>,</p>
            <p style=\"margin:0 0 14px 0;font-size:13.5px;color:#4a3b32;line-height:1.5;\">
                Adjuntamos en formato PDF el documento oficial de su consignación <strong>{$numCsg}</strong> correspondiente al evento <strong>{$evento}</strong>.
            </p>
            {$bloqueNota}
            {$bloqueFactura}
            <div style=\"background:#faf6ef;border:1px solid #e6d7be;border-radius:8px;padding:12px 14px;margin:14px 0;font-size:13px;line-height:1.6;\">
                <div><strong>Estado:</strong> {$estado}</div>
                <div><strong>Responsable:</strong> {$responsable}</div>
                <div><strong>Modalidad:</strong> {$modalidad}</div>
                <div><strong>Despacho:</strong> {$fechaDesp} &nbsp;|&nbsp; <strong>Retorno Estimado:</strong> {$fechaRet}</div>
                <div><strong>Fianza en Garantía:</strong> RD$ {$fianzaFmt}</div>
            </div>
            <table style=\"width:100%;border-collapse:collapse;margin-top:12px;\">
                <thead>
                    <tr style=\"background:#f3e9d8;\">
                        <th style=\"padding:8px 10px;text-align:left;font-size:11.5px;color:#5a3e24;text-transform:uppercase;\">Producto</th>
                        <th style=\"padding:8px 10px;text-align:center;font-size:11.5px;color:#5a3e24;text-transform:uppercase;\">Cant.</th>
                        <th style=\"padding:8px 10px;text-align:right;font-size:11.5px;color:#5a3e24;text-transform:uppercase;\">Precio Base</th>
                    </tr>
                </thead>
                <tbody>{$filasHtml}</tbody>
            </table>
            <p style=\"margin:18px 0 0 0;font-size:12px;color:#7a6b5d;line-height:1.5;\">
                Gracias por confiar en <strong>House &amp; Ice</strong>. Para cualquier consulta sobre su evento o devolución de mercancía, contáctenos respondiendo a este correo.
            </p>
        </div>
        <div style=\"background:#faf6ef;padding:12px 24px;border-top:1px solid #eadcc6;font-size:11px;color:#8a7b70;text-align:center;\">
            House &amp; Ice &bull; Sistema Administrativo
        </div>
    </div>
</body>
</html>";
}
