<?php
/**
 * ============================================================================
 * Backend AJAX — Configuración de Ticket Térmico 80mm
 * House & Ice • Sistema Administrativo (ERP Licorero)
 * ============================================================================
 */

require_once __DIR__ . '/../../config/conexion.php';
require_once __DIR__ . '/../../config/auditoria_helper.php';
require_once __DIR__ . '/../../config/ticket_config_helper.php';

header('Content-Type: application/json; charset=utf-8');

$usuarioSesionId = requerirSesionActiva(true);

$puedeConfig = function_exists('usuarioPuedeAccederConfigTicket')
    ? usuarioPuedeAccederConfigTicket()
    : (function_exists('usuarioEsAdministrador') && usuarioEsAdministrador());

if (!$puedeConfig) {
    http_response_code(403);
    echo json_encode([
        'status' => 'error',
        'message' => 'No tienes permisos para modificar la configuración del ticket.',
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

if (strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    echo json_encode(['status' => 'error', 'message' => 'Método no permitido. Use POST.'], JSON_UNESCAPED_UNICODE);
    exit;
}

$action = trim($_POST['action'] ?? 'guardar');

try {
    $anterior = obtenerConfiguracionTicket();

    if ($action === 'restaurar') {
        $nuevo = guardarConfiguracionTicket(obtenerConfiguracionTicketDefault());
        $msg = 'Configuración de ticket restaurada a los valores predeterminados.';
    } else {
        $nuevo = guardarConfiguracionTicket($_POST);
        $msg = 'Configuración de ticket guardada correctamente.';
    }

    if ($pdo) {
        try {
            registrarAuditoria(
                $pdo,
                $usuarioSesionId,
                null,
                $action === 'restaurar' ? 'TICKET_CONFIG_RESTAURAR' : 'TICKET_CONFIG_ACTUALIZAR',
                'configuracion_ticket',
                $anterior,
                $nuevo
            );
        } catch (Throwable $eAud) {
        }
    }

    echo json_encode([
        'status' => 'success',
        'message' => $msg,
        'config' => $nuevo,
    ], JSON_UNESCAPED_UNICODE);
} catch (Throwable $e) {
    echo json_encode([
        'status' => 'error',
        'message' => 'Error al guardar configuración: ' . $e->getMessage(),
    ], JSON_UNESCAPED_UNICODE);
}
