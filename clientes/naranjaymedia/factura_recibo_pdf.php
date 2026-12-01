<?php
// Recibo de una factura en PDF, con firma y sello: ?id=<factura> [&fecha=AAAA-MM-DD] [&descargar=1]
require_once '../../includes/db.php';
require_once '../../includes/session.php';
require_once '../../includes/recibo_pdf.php';

try {
    if (!in_array(USUARIO_ROL, ['admin', 'superadmin', 'facturador'], true)) throw new Exception("No autorizado.");
    $cid = (int)cliente_actual();
    $id = (int)($_GET['id'] ?? 0);
    $datos = reciboFacturaDatos($pdo, $cid, $id, $_GET['fecha'] ?? null);
    $pdf = reciboRender($pdo, $cid, $datos);
    $archivo = reciboFacturaArchivo($datos['num']);
    header('Content-Type: application/pdf');
    header('Content-Disposition: ' . (!empty($_GET['descargar']) ? 'attachment' : 'inline') . '; filename="' . $archivo . '"');
    header('Content-Length: ' . strlen($pdf));
    echo $pdf;
} catch (Throwable $e) {
    http_response_code(404);
    header('Content-Type: text/plain; charset=utf-8');
    echo $e->getMessage();
}
