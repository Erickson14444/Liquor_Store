<?php
require_once __DIR__ . '/../../config/conexion.php';
header('Content-Type: application/json; charset=utf-8');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['status' => 'error', 'message' => 'Método no permitido']);
    exit;
}

$action = $_POST['action'] ?? 'guardar';

try {
    if ($action === 'guardar') {
        $id = !empty($_POST['id']) ? intval($_POST['id']) : null;
        $nombre = trim($_POST['nombre'] ?? '');
        $tarifa_envio = floatval($_POST['tarifa_envio'] ?? 0);
        $tiempo_promedio_min = intval($_POST['tiempo_promedio_min'] ?? 30);

        if (empty($nombre)) {
            throw new Exception("El nombre del sector/zona es obligatorio.");
        }

        // Validar que no exista otra zona con exactamente el mismo nombre (sin distinguir mayúsculas/minúsculas)
        if ($id) {
            $stmtDup = $pdo->prepare("SELECT 1 FROM ventas.zonas_delivery WHERE LOWER(TRIM(nombre)) = LOWER(TRIM(?)) AND id <> ? LIMIT 1");
            $stmtDup->execute([$nombre, $id]);
        } else {
            $stmtDup = $pdo->prepare("SELECT 1 FROM ventas.zonas_delivery WHERE LOWER(TRIM(nombre)) = LOWER(TRIM(?)) LIMIT 1");
            $stmtDup->execute([$nombre]);
        }
        if ($stmtDup->fetchColumn()) {
            throw new Exception("Ya existe una zona de delivery registrada con el nombre '{$nombre}'. Usa un nombre diferente o edita la existente.");
        }

        if ($id) {
            $stmt = $pdo->prepare("UPDATE ventas.zonas_delivery SET nombre = ?, tarifa_envio = ?, tiempo_promedio_min = ? WHERE id = ?");
            $stmt->execute([$nombre, $tarifa_envio, $tiempo_promedio_min, $id]);
        } else {
            $stmt = $pdo->prepare("INSERT INTO ventas.zonas_delivery (nombre, tarifa_envio, tiempo_promedio_min, activa) VALUES (?, ?, ?, true) RETURNING id");
            $stmt->execute([$nombre, $tarifa_envio, $tiempo_promedio_min]);
            $id = $stmt->fetchColumn();
        }

        echo json_encode([
            'status' => 'success',
            'id' => intval($id),
            'nombre' => $nombre,
            'tarifa_envio' => $tarifa_envio,
            'tiempo_promedio_min' => $tiempo_promedio_min,
            'activa' => true
        ]);
        exit;
    }

    if ($action === 'toggle_estado') {
        $id = intval($_POST['id']);
        $activa = filter_var($_POST['activa'], FILTER_VALIDATE_BOOLEAN) ? 'true' : 'false';
        $stmt = $pdo->prepare("UPDATE ventas.zonas_delivery SET activa = $activa WHERE id = ?");
        $stmt->execute([$id]);
        echo json_encode(['status' => 'success']);
        exit;
    }

    throw new Exception("Acción no reconocida.");
} catch (PDOException $e) {
    http_response_code(400);
    $msg = ((string) $e->getCode() === '23505')
        ? 'Ya existe una zona de delivery registrada con ese mismo nombre.'
        : 'Error al guardar la zona de delivery en la base de datos.';
    echo json_encode(['status' => 'error', 'message' => $msg]);
    exit;
} catch (Exception $e) {
    http_response_code(400);
    echo json_encode(['status' => 'error', 'message' => $e->getMessage()]);
    exit;
}
