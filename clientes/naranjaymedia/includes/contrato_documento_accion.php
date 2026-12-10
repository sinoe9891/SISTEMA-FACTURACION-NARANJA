<?php
// clientes/naranjaymedia/includes/contrato_documento_accion.php — Documentos de un contrato (ver includes/contrato_documentos.php).
//   GET  ?ver=<id>                                      → el archivo (PDF o imagen se ven en el navegador; Word/Excel se descargan)
//   POST accion=guardar   id?, contrato_id, nombre, notas, adjuntar_por_defecto, archivo (FILE; obligatorio al crear)
//   POST accion=eliminar  id
require_once '../../../includes/db.php';
require_once '../../../includes/session.php';
require_once '../../../includes/contrato_documentos.php';

try {
    if (!in_array(USUARIO_ROL, ['admin', 'superadmin', 'facturador'], true)) throw new Exception("No tienes permiso para administrar contratos.");
    if (!ctrDocsDisponible($pdo)) throw new Exception("Falta instalar sql/migraciones/2026-12-09_contratos_documentos.sql.");
    $cid = (int)cliente_actual();
    if (!$cid) throw new Exception("Empresa no identificada.");

    if ($_SERVER['REQUEST_METHOD'] === 'GET' && isset($_GET['ver'])) {
        $d = ctrDocObtener($pdo, $cid, (int)$_GET['ver']);
        $ruta = ctrDocDir($cid) . basename($d['archivo']);
        if (!is_file($ruta)) throw new Exception("El archivo ya no está disponible.");
        $ext = strtolower(pathinfo($d['archivo'], PATHINFO_EXTENSION));
        $enLinea = in_array($ext, ['pdf', 'jpg', 'jpeg', 'png', 'webp'], true);
        header('Content-Type: ' . ($d['mime'] ?: 'application/octet-stream'));
        header('Content-Disposition: ' . ($enLinea ? 'inline' : 'attachment') . '; filename="' . str_replace(['"', "\r", "\n"], '', ctrDocNombreAdjunto($d)) . '"; filename*=UTF-8\'\'' . rawurlencode(ctrDocNombreAdjunto($d)));
        header('Content-Length: ' . filesize($ruta));
        header('X-Content-Type-Options: nosniff');
        readfile($ruta);
        exit;
    }
    header('Content-Type: application/json; charset=utf-8');
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') throw new Exception("Método no permitido.");
    if (!$_POST && !$_FILES && (int)($_SERVER['CONTENT_LENGTH'] ?? 0) > 0) throw new Exception("El archivo pesa más de lo que permite el servidor.");
    switch ($_POST['accion'] ?? '') {
        case 'guardar':
            $id = ctrDocGuardar($pdo, $cid, (int)USUARIO_ID, $_POST, $_FILES['archivo'] ?? null);
            echo json_encode(['success' => true, 'id' => $id, 'message' => !empty($_POST['id']) ? 'Documento actualizado.' : 'Documento agregado al contrato.'], JSON_UNESCAPED_UNICODE);
            break;
        case 'eliminar':
            ctrDocEliminar($pdo, $cid, (int)($_POST['id'] ?? 0));
            echo json_encode(['success' => true, 'message' => 'Documento eliminado. Los correos ya programados o enviados conservan su copia.'], JSON_UNESCAPED_UNICODE);
            break;
        default:
            throw new Exception("Acción no válida.");
    }
} catch (Throwable $e) {
    if (!headers_sent()) header('Content-Type: application/json; charset=utf-8');
    http_response_code(400);
    if ($e instanceof PDOException) error_log('contrato_documento_accion.php: ' . $e->getMessage());
    echo json_encode(['success' => false, 'error' => $e instanceof PDOException ? 'Error de base de datos.' : $e->getMessage()], JSON_UNESCAPED_UNICODE);
}
