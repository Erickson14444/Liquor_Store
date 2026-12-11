<?php
/**
 * ============================================================================
 * Despachador de Correo: Envío de Comprobante / Acta de Consignación (PDF)
 * House & Ice • Sistema Administrativo (ERP Licorero)
 * Ubicación: Ventas y Facturacion/Consignaciones/correo/enviar_correo_consignacion.php
 * ============================================================================
 */

require_once __DIR__ . '/../../../config/conexion.php';
require_once __DIR__ . '/../../../config/correo_mailer.php';
require_once __DIR__ . '/plantilla_correo_consignacion.php';
require_once __DIR__ . '/../PDF/generador_pdf_consignacion.php';

/**
 * Envía el PDF Carta de la Consignación por correo electrónico (opcional / manual)
 * con soporte para correo destinatario editable, asunto y mensaje adicional.
 */
function enviarCorreoConsignacionAlCliente(
    PDO $pdo,
    int $consignacionId,
    ?string $emailDestino = null,
    string $asuntoPersonalizado = '',
    string $notaAdicional = ''
): array {
    try {
        if ($consignacionId <= 0) {
            return ['ok' => false, 'mensaje' => 'ID de consignación inválido.'];
        }

        $datos = cargarDatosConsignacionPdf($pdo, $consignacionId);
        if (!$datos) {
            return ['ok' => false, 'mensaje' => 'Consignación no encontrada en el sistema.'];
        }

        $cab = $datos['cabecera'];
        $emailFinal = trim((string) ($emailDestino ?: ($cab['cliente_email'] ?? '')));
        if ($emailFinal === '' || !filter_var($emailFinal, FILTER_VALIDATE_EMAIL)) {
            return [
                'ok' => false,
                'mensaje' => 'Debe indicar una dirección de correo electrónico válida para el destinatario.',
                'correo_destinatario' => $emailFinal
            ];
        }

        $numCsg = (string) ($cab['numero_consignacion'] ?? ('CSG-' . $consignacionId));
        $evento = (string) ($cab['nombre_evento'] ?? 'Evento');
        $asunto = trim($asuntoPersonalizado) !== ''
            ? trim($asuntoPersonalizado)
            : "Consignación {$numCsg} • {$evento} - House & Ice";

        $htmlContenido = generarPlantillaHtmlConsignacion($datos, $notaAdicional);
        $pdfBinario = generarPdfConsignacion($datos);
        $nombrePdf = "Consignacion_" . preg_replace('/[^A-Za-z0-9_-]/', '_', $numCsg) . ".pdf";

        $adjuntos = [
            [
                'nombre' => $nombrePdf,
                'contenido' => $pdfBinario,
                'tipo' => 'application/pdf'
            ]
        ];

        $mailer = new CorreoMailer();
        $resultado = $mailer->enviarHtml(
            $emailFinal,
            (string) ($cab['cliente_nombre'] ?? 'Cliente'),
            $asunto,
            $htmlContenido,
            'House & Ice • Consignaciones',
            $adjuntos
        );

        $resultado['correo_destinatario'] = $emailFinal;
        return $resultado;
    } catch (Throwable $e) {
        return [
            'ok' => false,
            'mensaje' => 'Error al despachar el correo: ' . $e->getMessage(),
            'correo_destinatario' => trim((string) ($emailDestino ?? ''))
        ];
    }
}
