<?php
// clientes/naranjaymedia/includes/prestamo_otorgado_accion.php — Préstamos e inversiones otorgados (admin / superadmin).
//   POST accion=guardar       deudor, descripcion, monto, fecha, tasa_mensual, fecha_vence, cuenta_id, referencia, notas, comprobante
//   POST accion=editar        id, tasa_mensual, fecha_vence, deudor, descripcion, notas   (recalcula el interés)
//   POST accion=cobrar        id, fecha, capital, interes, cuenta_id, referencia, notas, comprobante
//   POST accion=anular_cobro  cobro_id
//   POST accion=anular        id
require_once '../../../includes/db.php';
require_once '../../../includes/session.php';
require_once '../../../includes/prestamos_otorgados.php';
require_once __DIR__ . '/_gasto_adjuntos.php';
header('Content-Type: application/json; charset=utf-8');

$nuevo = null;
try {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') throw new Exception("Método no permitido.");
    if (!poDisponible($pdo)) throw new Exception("Falta instalar sql/migraciones/2026-12-14_prestamos_otorgados.sql.");
    if (!in_array(USUARIO_ROL, ['admin', 'superadmin'], true)) throw new Exception("Solo un administrador puede administrar los préstamos otorgados.");
    $cid = (int)cliente_actual();
    if (!$cid) throw new Exception("Empresa no identificada.");
    $uid = (int)USUARIO_ID;
    $nuevo = guardarAdjuntoGasto($_FILES['comprobante'] ?? null, $cid);
    $pdo->beginTransaction();
    switch ($_POST['accion'] ?? '') {
        case 'guardar':
            poRegistrar($pdo, $cid, $uid, $_POST, $nuevo);
            $msg = 'Préstamo registrado.';
            break;
        case 'editar':
            poEditar($pdo, $cid, (int)($_POST['id'] ?? 0), $_POST);
            $msg = 'Listo: el interés se recalculó con los nuevos datos.';
            break;
        case 'cobrar':
            poCobrar($pdo, $cid, $uid, (int)($_POST['id'] ?? 0), $_POST, $nuevo);
            $msg = 'Pago registrado.';
            break;
        case 'anular_cobro':
            poAnularCobro($pdo, $cid, (int)($_POST['cobro_id'] ?? 0));
            $msg = 'Pago anulado.';
            break;
        case 'anular':
            poAnular($pdo, $cid, (int)($_POST['id'] ?? 0));
            $msg = 'Préstamo anulado.';
            break;
        default:
            throw new Exception("Acción no válida.");
    }
    $pdo->commit();
    echo json_encode(['success' => true, 'message' => $msg], JSON_UNESCAPED_UNICODE);
} catch (Throwable $e) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    if ($nuevo) @unlink(gastoAdjuntoDir() . $nuevo[0]);
    http_response_code(400);
    echo json_encode(['success' => false, 'error' => $e->getMessage()], JSON_UNESCAPED_UNICODE);
}
