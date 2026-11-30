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
        $nombre_equipo = trim($_POST['nombre_equipo'] ?? '');
        $estado = $_POST['estado'] ?? 'CERRADA';

        if (empty($nombre_equipo)) {
            throw new Exception("El nombre del equipo/caja es obligatorio.");
        }

        // Validar que no exista otra caja registradora con el mismo nombre de equipo (sin distinguir mayúsculas/minúsculas)
        if ($id) {
            $stmtDup = $pdo->prepare("SELECT 1 FROM ventas.cajas_pos WHERE LOWER(TRIM(nombre_equipo)) = LOWER(TRIM(?)) AND id <> ? LIMIT 1");
            $stmtDup->execute([$nombre_equipo, $id]);
        } else {
            $stmtDup = $pdo->prepare("SELECT 1 FROM ventas.cajas_pos WHERE LOWER(TRIM(nombre_equipo)) = LOWER(TRIM(?)) LIMIT 1");
            $stmtDup->execute([$nombre_equipo]);
        }
        if ($stmtDup->fetchColumn()) {
            throw new Exception("Ya existe una caja registradora registrada con el nombre '{$nombre_equipo}'.");
        }

        if ($id) {
            $stmt = $pdo->prepare("UPDATE ventas.cajas_pos SET nombre_equipo = ?, estado = ? WHERE id = ?");
            $stmt->execute([$nombre_equipo, $estado, $id]);
        } else {
            $stmt = $pdo->prepare("INSERT INTO ventas.cajas_pos (nombre_equipo, estado) VALUES (?, ?) RETURNING id");
            $stmt->execute([$nombre_equipo, $estado]);
            $id = $stmt->fetchColumn();
        }

        echo json_encode(['status' => 'success', 'id' => intval($id), 'nombre_equipo' => $nombre_equipo, 'estado' => $estado]);
        exit;
    }

    if ($action === 'cambiar_estado') {
        $id = intval($_POST['id']);
        $estado = $_POST['estado'];
        $stmt = $pdo->prepare("UPDATE ventas.cajas_pos SET estado = ? WHERE id = ?");
        $stmt->execute([$estado, $id]);
        echo json_encode(['status' => 'success']);
        exit;
    }

    throw new Exception("Acción no reconocida.");
} catch (PDOException $e) {
    http_response_code(400);
    $msg = ((string) $e->getCode() === '23505')
        ? 'Ya existe una caja registradora con ese mismo nombre de equipo.'
        : 'Error al guardar la caja registradora en la base de datos.';
    echo json_encode(['status' => 'error', 'message' => $msg]);
    exit;
} catch (Exception $e) {
    http_response_code(400);
    echo json_encode(['status' => 'error', 'message' => $e->getMessage()]);
    exit;
}
