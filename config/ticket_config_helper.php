<?php
/**
 * ============================================================================
 * Helper de Configuración de Ticket Térmico 80mm (Almacenamiento JSON)
 * House & Ice • Sistema Administrativo (ERP Licorero)
 * Ubicación: config/ticket_config_helper.php
 * No modifica ninguna tabla ni esquema de la base de datos PostgreSQL.
 * ============================================================================
 */

if (!function_exists('obtenerRutaConfigTicket')) {
    function obtenerRutaConfigTicket(): string
    {
        return __DIR__ . '/configuracion_ticket.json';
    }
}

if (!function_exists('obtenerConfiguracionTicketDefault')) {
    function obtenerConfiguracionTicketDefault(): array
    {
        return [
            'nombre_negocio'       => 'HOUSE & ICE S.R.L.',
            'rnc_negocio'          => '1-32-00000-0',
            'direccion_telefono'   => 'Santiago, R.D. • Tel: 809-000-0000',
            'mostrar_cantidad'     => true,
            'mostrar_precio_unit'  => true,
            'mostrar_itbis_linea'  => true,
            'mostrar_importe'      => true,
            'mostrar_desglose_imp' => true,
            'mostrar_politica_b04' => true,
            'etiqueta_cantidad'     => 'CANT',
            'etiqueta_precio_unit'  => 'P.UNIT',
            'etiqueta_itbis'        => 'ITBIS',
            'etiqueta_importe'      => 'IMPORTE',
            'etiqueta_desglose_imp' => 'IMPUESTOS (ITBIS/ISC):',
            'dias_devolucion'      => 15,
            'titulo_politica'      => 'POLITICA DE DEVOLUCIONES (NCF B04)',
            'linea_politica_1'     => 'Devoluciones hasta 15 dias con factura original.',
            'linea_politica_2'     => 'Se emite Nota de Credito B04 (saldo valido 15 dias).',
            'linea_politica_3'     => 'No se aceptan articulos abiertos, rotos o danados.',
            'linea_politica_4'     => 'El producto debe estar sellado y en buen estado.',
            'mensaje_verificacion' => 'Verifique su mercancia al recibir.',
            'mensaje_despedida'    => 'Gracias por su preferencia!',
        ];
    }
}

if (!function_exists('obtenerConfiguracionTicket')) {
    function obtenerConfiguracionTicket(): array
    {
        $defaults = obtenerConfiguracionTicketDefault();
        $ruta = obtenerRutaConfigTicket();
        if (!is_file($ruta)) {
            return $defaults;
        }
        $raw = @file_get_contents($ruta);
        if ($raw === false || trim($raw) === '') {
            return $defaults;
        }
        $decoded = json_decode($raw, true);
        if (!is_array($decoded)) {
            return $defaults;
        }
        return array_merge($defaults, $decoded);
    }
}

if (!function_exists('guardarConfiguracionTicket')) {
    function guardarConfiguracionTicket(array $datos): array
    {
        $defaults = obtenerConfiguracionTicketDefault();
        $bool = static function ($v): bool {
            return $v === true || $v === 'true' || $v === '1' || $v === 1 || $v === 'on';
        };

        $limpio = [
            'nombre_negocio'       => mb_substr(trim((string) ($datos['nombre_negocio'] ?? $defaults['nombre_negocio'])), 0, 60, 'UTF-8') ?: $defaults['nombre_negocio'],
            'rnc_negocio'          => mb_substr(trim((string) ($datos['rnc_negocio'] ?? $defaults['rnc_negocio'])), 0, 30, 'UTF-8'),
            'direccion_telefono'   => mb_substr(trim((string) ($datos['direccion_telefono'] ?? $defaults['direccion_telefono'])), 0, 80, 'UTF-8'),
            'mostrar_cantidad'     => $bool($datos['mostrar_cantidad'] ?? false),
            'mostrar_precio_unit'  => $bool($datos['mostrar_precio_unit'] ?? false),
            'mostrar_itbis_linea'  => $bool($datos['mostrar_itbis_linea'] ?? false),
            'mostrar_importe'      => $bool($datos['mostrar_importe'] ?? false),
            'mostrar_desglose_imp' => $bool($datos['mostrar_desglose_imp'] ?? false),
            'mostrar_politica_b04' => $bool($datos['mostrar_politica_b04'] ?? false),
            'etiqueta_cantidad'     => mb_substr(trim((string) ($datos['etiqueta_cantidad'] ?? $defaults['etiqueta_cantidad'])), 0, 10, 'UTF-8') ?: $defaults['etiqueta_cantidad'],
            'etiqueta_precio_unit'  => mb_substr(trim((string) ($datos['etiqueta_precio_unit'] ?? $defaults['etiqueta_precio_unit'])), 0, 10, 'UTF-8') ?: $defaults['etiqueta_precio_unit'],
            'etiqueta_itbis'        => mb_substr(trim((string) ($datos['etiqueta_itbis'] ?? $defaults['etiqueta_itbis'])), 0, 10, 'UTF-8') ?: $defaults['etiqueta_itbis'],
            'etiqueta_importe'      => mb_substr(trim((string) ($datos['etiqueta_importe'] ?? $defaults['etiqueta_importe'])), 0, 12, 'UTF-8') ?: $defaults['etiqueta_importe'],
            'etiqueta_desglose_imp' => mb_substr(trim((string) ($datos['etiqueta_desglose_imp'] ?? $defaults['etiqueta_desglose_imp'])), 0, 30, 'UTF-8') ?: $defaults['etiqueta_desglose_imp'],
            'dias_devolucion'      => max(1, min(365, intval($datos['dias_devolucion'] ?? 15))),
            'titulo_politica'      => mb_substr(trim((string) ($datos['titulo_politica'] ?? $defaults['titulo_politica'])), 0, 50, 'UTF-8'),
            'linea_politica_1'     => mb_substr(trim((string) ($datos['linea_politica_1'] ?? '')), 0, 56, 'UTF-8'),
            'linea_politica_2'     => mb_substr(trim((string) ($datos['linea_politica_2'] ?? '')), 0, 56, 'UTF-8'),
            'linea_politica_3'     => mb_substr(trim((string) ($datos['linea_politica_3'] ?? '')), 0, 56, 'UTF-8'),
            'linea_politica_4'     => mb_substr(trim((string) ($datos['linea_politica_4'] ?? '')), 0, 56, 'UTF-8'),
            'mensaje_verificacion' => mb_substr(trim((string) ($datos['mensaje_verificacion'] ?? '')), 0, 56, 'UTF-8'),
            'mensaje_despedida'    => mb_substr(trim((string) ($datos['mensaje_despedida'] ?? $defaults['mensaje_despedida'])), 0, 56, 'UTF-8'),
        ];

        $json = json_encode($limpio, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $ok = @file_put_contents(obtenerRutaConfigTicket(), $json . "\n", LOCK_EX);
        if ($ok === false) {
            throw new RuntimeException('No se pudo escribir el archivo config/configuracion_ticket.json.');
        }

        return $limpio;
    }
}
