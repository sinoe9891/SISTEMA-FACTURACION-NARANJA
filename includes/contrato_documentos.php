<?php
/**
 * contrato_documentos.php — Documentos de un contrato (orden de compra, propuesta firmada, anexos…).
 * Se administran en la ficha del contrato (agregar, ver, editar, eliminar) y, al armar un correo de cobro de ese
 * contrato, se ofrecen para adjuntarse junto con las facturas, recibos o avisos.
 * Tabla: sql/migraciones/2026-12-09_contratos_documentos.sql
 * Archivos: clientes/naranjaymedia/includes/uploads/contratos_docs/<empresa>/ (se sirven con includes/contrato_documento_accion.php).
 */

const CTRDOC_MAX_BYTES = 10 * 1024 * 1024;
const CTRDOC_EXT = ['pdf', 'doc', 'docx', 'xls', 'xlsx', 'jpg', 'jpeg', 'png', 'webp'];
const CTRDOC_MIME = ['pdf' => 'application/pdf', 'doc' => 'application/msword', 'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
    'xls' => 'application/vnd.ms-excel', 'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp'];

function ctrDocsDisponible(PDO $pdo): bool
{
    static $ok = null;
    if ($ok === null) {
        try { $ok = (bool)$pdo->query("SHOW TABLES LIKE 'contratos_documentos'")->fetchColumn(); } catch (Throwable $e) { $ok = false; }
    }
    return $ok;
}

function ctrDocDir(int $cid): string
{
    return __DIR__ . '/../clientes/naranjaymedia/includes/uploads/contratos_docs/' . $cid . '/';
}

/** Nombre con el que viaja el archivo adjunto: el del documento más su extensión. */
function ctrDocNombreAdjunto(array $d): string
{
    $ext = strtolower(pathinfo((string)$d['archivo'], PATHINFO_EXTENSION));
    $base = trim(preg_replace('#[\\\\/\x00-\x1f]+#', '_', (string)$d['nombre']));
    return $base . ($ext !== '' && !str_ends_with(strtolower($base), '.' . $ext) ? '.' . $ext : '');
}

function ctrDocsLista(PDO $pdo, int $cid, int $contratoId): array
{
    if (!ctrDocsDisponible($pdo)) return [];
    $st = $pdo->prepare("SELECT * FROM contratos_documentos WHERE cliente_id = ? AND contrato_id = ? ORDER BY creado_en, id");
    $st->execute([$cid, $contratoId]);
    return $st->fetchAll(PDO::FETCH_ASSOC);
}

function ctrDocObtener(PDO $pdo, int $cid, int $id): array
{
    $st = $pdo->prepare("SELECT * FROM contratos_documentos WHERE id = ? AND cliente_id = ?");
    $st->execute([$id, $cid]);
    $d = $st->fetch(PDO::FETCH_ASSOC);
    if (!$d) throw new Exception("Documento no encontrado.");
    return $d;
}

/** Documentos de todos los contratos de un cliente (receptor), para ofrecerlos al armar un cobro por correo. */
function ctrDocsPorReceptor(PDO $pdo, int $cid, int $receptorId): array
{
    if (!ctrDocsDisponible($pdo)) return [];
    $st = $pdo->prepare("SELECT d.id, d.contrato_id, d.nombre, d.archivo, d.tamano, d.adjuntar_por_defecto AS defecto, c.nombre_contrato
                         FROM contratos_documentos d JOIN contratos c ON c.id = d.contrato_id AND c.cliente_id = d.cliente_id
                         WHERE d.cliente_id = ? AND c.receptor_id = ? ORDER BY d.contrato_id, d.id");
    $st->execute([$cid, $receptorId]);
    return array_map(fn($d) => ['id' => (int)$d['id'], 'contrato_id' => (int)$d['contrato_id'], 'contrato' => $d['nombre_contrato'], 'nombre' => $d['nombre'], 'defecto' => (int)$d['defecto'],
        'ext' => strtolower(pathinfo($d['archivo'], PATHINFO_EXTENSION)), 'tamano' => (int)$d['tamano']], $st->fetchAll(PDO::FETCH_ASSOC));
}

/** Valida el archivo subido (extensión permitida y contenido acorde) → [extensión, tamaño]. */
function ctrDocValidar(array $a): array
{
    $nombre = basename((string)$a['name']);
    if ($a['error'] === UPLOAD_ERR_INI_SIZE || $a['error'] === UPLOAD_ERR_FORM_SIZE) throw new Exception("«$nombre» supera el tamaño que permite el servidor.");
    if ($a['error'] !== UPLOAD_ERR_OK) throw new Exception("No se pudo subir «$nombre».");
    if ((int)$a['size'] <= 0) throw new Exception("«$nombre» está vacío.");
    if ((int)$a['size'] > CTRDOC_MAX_BYTES) throw new Exception("«$nombre» pesa más de 10 MB.");
    $ext = strtolower(pathinfo($nombre, PATHINFO_EXTENSION));
    if (!in_array($ext, CTRDOC_EXT, true)) throw new Exception("Solo se aceptan archivos " . implode(', ', CTRDOC_EXT) . '.');
    $cab = (string)file_get_contents($a['tmp_name'], false, null, 0, 8);
    $ok = match ($ext) {
        'pdf' => str_starts_with($cab, '%PDF'),
        'docx', 'xlsx' => str_starts_with($cab, 'PK'),
        'doc', 'xls' => str_starts_with($cab, "\xD0\xCF\x11\xE0"),
        'jpg', 'jpeg' => str_starts_with($cab, "\xFF\xD8"),
        'png' => str_starts_with($cab, "\x89PNG"),
        'webp' => str_starts_with($cab, 'RIFF'),
        default => false,
    };
    if (!$ok) throw new Exception("«$nombre» no parece un archivo $ext válido.");
    return [$ext, (int)$a['size']];
}

/**
 * Crea (o edita, con $d['id']) un documento del contrato. $d: id?, contrato_id, nombre, notas, adjuntar_por_defecto.
 * El archivo es obligatorio al crear y opcional al editar (si se sube, reemplaza al anterior).
 */
function ctrDocGuardar(PDO $pdo, int $cid, int $uid, array $d, ?array $archivo): int
{
    if (!ctrDocsDisponible($pdo)) throw new Exception("Falta instalar sql/migraciones/2026-12-09_contratos_documentos.sql.");
    $id = (int)($d['id'] ?? 0);
    $previo = $id ? ctrDocObtener($pdo, $cid, $id) : null;
    $contratoId = $previo ? (int)$previo['contrato_id'] : (int)($d['contrato_id'] ?? 0);
    $st = $pdo->prepare("SELECT COUNT(*) FROM contratos WHERE id = ? AND cliente_id = ?");
    $st->execute([$contratoId, $cid]);
    if (!$st->fetchColumn()) throw new Exception("Contrato no encontrado.");
    $nombre = mb_substr(trim(preg_replace('/\s+/u', ' ', (string)($d['nombre'] ?? ''))), 0, 150);
    $hayArchivo = $archivo && ($archivo['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE;
    if ($nombre === '' && $hayArchivo) $nombre = mb_substr(pathinfo(basename((string)$archivo['name']), PATHINFO_FILENAME), 0, 150);
    if ($nombre === '') throw new Exception("Escribe el nombre del documento.");
    if (!$id && !$hayArchivo) throw new Exception("Adjunta el archivo del documento.");
    $notas = mb_substr(trim((string)($d['notas'] ?? '')), 0, 255) ?: null;
    $defecto = !empty($d['adjuntar_por_defecto']) ? 1 : 0;

    $nuevo = null;
    if ($hayArchivo) {
        [$ext, $tam] = ctrDocValidar($archivo);
        $dir = ctrDocDir($cid);
        if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) throw new Exception("No se pudo crear la carpeta de documentos.");
        $nuevo = ['archivo' => 'ctr_' . $contratoId . '_' . bin2hex(random_bytes(8)) . '.' . $ext, 'mime' => CTRDOC_MIME[$ext], 'tamano' => $tam,
            'archivo_nombre' => mb_substr(preg_replace('/[^\w\s.\-()áéíóúñÁÉÍÓÚÑ]/u', '_', basename((string)$archivo['name'])), 0, 200)];
        $mover = is_uploaded_file($archivo['tmp_name']) ? 'move_uploaded_file' : 'copy';   // copy: pruebas automáticas
        if (!$mover($archivo['tmp_name'], $dir . $nuevo['archivo'])) throw new Exception("No se pudo guardar el archivo.");
    }
    try {
        if ($id) {
            $pdo->prepare("UPDATE contratos_documentos SET nombre = ?, notas = ?, adjuntar_por_defecto = ?" . ($nuevo ? ", archivo = ?, archivo_nombre = ?, mime = ?, tamano = ?" : '') . " WHERE id = ? AND cliente_id = ?")
                ->execute(array_merge([$nombre, $notas, $defecto], $nuevo ? [$nuevo['archivo'], $nuevo['archivo_nombre'], $nuevo['mime'], $nuevo['tamano']] : [], [$id, $cid]));
        } else {
            $pdo->prepare("INSERT INTO contratos_documentos (cliente_id, contrato_id, nombre, archivo, archivo_nombre, mime, tamano, notas, adjuntar_por_defecto, usuario_id) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)")
                ->execute([$cid, $contratoId, $nombre, $nuevo['archivo'], $nuevo['archivo_nombre'], $nuevo['mime'], $nuevo['tamano'], $notas, $defecto, $uid]);
            $id = (int)$pdo->lastInsertId();
        }
    } catch (Throwable $e) {
        if ($nuevo) @unlink(ctrDocDir($cid) . $nuevo['archivo']);
        throw $e;
    }
    if ($nuevo && $previo) @unlink(ctrDocDir($cid) . basename($previo['archivo']));   // el archivo reemplazado ya no se usa (los cobros guardan su propia copia)
    return $id;
}

function ctrDocEliminar(PDO $pdo, int $cid, int $id): void
{
    $d = ctrDocObtener($pdo, $cid, $id);
    $pdo->prepare("DELETE FROM contratos_documentos WHERE id = ? AND cliente_id = ?")->execute([$id, $cid]);
    @unlink(ctrDocDir($cid) . basename($d['archivo']));
}

/**
 * Copia documentos de contrato a la carpeta de un cobro como archivos adjuntos (tabla de extras: se ven en Vista previa,
 * se mandan con el correo y se pueden quitar al editar). Solo de contratos del cliente (receptor) del cobro.
 * Devuelve la cantidad adjuntada.
 */
function ctrDocsAdjuntarACobro(PDO $pdo, int $cid, int $receptorId, int $cobroId, array $ids, string $dirCobro): int
{
    $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
    if (!$ids) return 0;
    if (!ctrDocsDisponible($pdo)) throw new Exception("Falta instalar sql/migraciones/2026-12-09_contratos_documentos.sql.");
    $in = implode(',', array_fill(0, count($ids), '?'));
    $st = $pdo->prepare("SELECT d.* FROM contratos_documentos d JOIN contratos c ON c.id = d.contrato_id AND c.cliente_id = d.cliente_id
                         WHERE d.id IN ($in) AND d.cliente_id = ? AND c.receptor_id = ? ORDER BY d.id");
    $st->execute([...$ids, $cid, $receptorId]);
    $docs = $st->fetchAll(PDO::FETCH_ASSOC);
    if (count($docs) !== count($ids)) throw new Exception("Algún documento del contrato no pertenece a este cliente.");
    $peso = 0;
    foreach ($docs as $d) {
        if (!is_file(ctrDocDir($cid) . basename($d['archivo']))) throw new Exception("Falta el archivo del documento «{$d['nombre']}».");
        $peso += (int)$d['tamano'];
    }
    if ($peso > 15 * 1024 * 1024) throw new Exception("Los documentos del contrato suman más de 15 MB; el correo no llegaría. Desmarca alguno.");
    if (!is_dir($dirCobro) && !mkdir($dirCobro, 0775, true) && !is_dir($dirCobro)) throw new Exception("No se pudo preparar la carpeta de adjuntos.");
    $ins = $pdo->prepare("INSERT INTO cobros_programados_extras (cobro_id, nombre, archivo, tamano) VALUES (?, ?, ?, ?)");
    foreach ($docs as $d) {
        $archivo = 'extra_' . bin2hex(random_bytes(8)) . '.' . strtolower(pathinfo($d['archivo'], PATHINFO_EXTENSION));
        if (!copy(ctrDocDir($cid) . basename($d['archivo']), $dirCobro . $archivo)) throw new Exception("No se pudo adjuntar «{$d['nombre']}».");
        $ins->execute([$cobroId, mb_substr(ctrDocNombreAdjunto($d), 0, 150), $archivo, (int)$d['tamano']]);
    }
    return count($docs);
}
