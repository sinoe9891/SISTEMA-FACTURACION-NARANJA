<?php
// Nombre de archivo de las facturas en PDF (ver_factura, descarga individual y ZIP).
/** Nombre del PDF de una factura: «Factura 000-002-01-00000201 - CLIENTE - 16 de noviembre de 2026.pdf» (con (ANULADA) si lo está). */
function facturaNombreArchivo(array $f): string
{
    $MES = [1 => 'enero', 'febrero', 'marzo', 'abril', 'mayo', 'junio', 'julio', 'agosto', 'septiembre', 'octubre', 'noviembre', 'diciembre'];
    $limpia = fn($t) => trim(preg_replace('#\s+#u', ' ', preg_replace('#[\\\\/:*?"<>|\x00-\x1f]+#u', ' ', (string)$t)));
    $fecha = !empty($f['fecha_emision']) ? (int)substr($f['fecha_emision'], 8, 2) . ' de ' . $MES[(int)substr($f['fecha_emision'], 5, 2)] . ' de ' . substr($f['fecha_emision'], 0, 4) : '';
    $cliente = mb_substr($limpia($f['receptor_nombre'] ?? ''), 0, 70);
    $partes = array_filter(['Factura ' . $limpia($f['correlativo'] ?? $f['id']), $cliente, $fecha]);
    return implode(' - ', $partes) . (($f['estado'] ?? '') === 'anulada' ? ' (ANULADA)' : '') . '.pdf';
}
