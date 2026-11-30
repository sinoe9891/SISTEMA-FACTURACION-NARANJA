<?php
// Archivos extra (reporte Excel/PDF/Word…) en los correos de cobros: al crear, enviar, editar, reenviar y eliminar.
suite('Cobros por correo: archivos extra', function () {
    $pdo = db();
    if (!$pdo->query("SHOW TABLES LIKE 'cobros_programados_extras'")->fetchColumn()) { check('migración de archivos extra instalada', false); return; }
    $dir = __DIR__ . '/../qa/correos';
    $c = login('qa.admin@local.test');
    $o = login('qa.ccic@local.test');
    $c->post('includes/correo_accion.php', ['accion' => 'guardar', 'perfil' => 'facturacion', 'host' => '127.0.0.1', 'puerto' => 2525, 'seguridad' => 'ninguna',
        'usuario' => 'qa', 'clave' => 'clave-de-prueba', 'remitente_email' => 'facturacion@ejemplo.test', 'responder_a' => 'gerencia@ejemplo.test', 'activo' => 1]);
    $rid = (int)$pdo->query("SELECT receptor_id FROM facturas WHERE cliente_id = 2 AND estado = 'emitida' AND fecha_emision >= DATE_SUB(CURDATE(), INTERVAL 24 MONTH) GROUP BY receptor_id ORDER BY COUNT(*) DESC LIMIT 1")->fetchColumn();
    $fid = (int)$pdo->query("SELECT id FROM facturas WHERE cliente_id = 2 AND receptor_id = $rid AND estado = 'emitida' ORDER BY id DESC LIMIT 1")->fetchColumn();
    $xlsx = tempnam(sys_get_temp_dir(), 'qa') . '.xlsx';
    $z = new ZipArchive(); $z->open($xlsx, ZipArchive::CREATE); $z->addFromString('[Content_Types].xml', '<x/>'); $z->close();
    $docx = tempnam(sys_get_temp_dir(), 'qa') . '.docx'; copy($xlsx, $docx);
    $base = ['accion' => 'crear', 'receptor_id' => $rid, 'tipo' => 'saldo_pendiente', 'para' => 'cliente@ejemplo.test', 'asunto' => 'QA extras', 'mensaje_html' => '<p>Hola QA extras</p>', "factura_ids[0]" => $fid];
    $ids = [];

    // Prueba con archivos extra: viajan en el correo con su nombre
    $antes = count(glob("$dir/*.eml") ?: []);
    $r = $c->post('cobro_accion.php', $base + ['modo' => 'prueba', 'para_prueba' => 'yo@ejemplo.test',
        'extras[0]' => new CURLFile($xlsx, 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'Reporte de ventas.xlsx'),
        'extras[1]' => new CURLFile(archivoTemporal('pdf'), 'application/pdf', 'detalle.pdf')]);
    $ids[] = $idPrueba = (int)($r['json']['id'] ?? 0);
    $ult = glob("$dir/*.eml"); sort($ult); $eml = file_get_contents(end($ult));
    check('la prueba con archivos extra se envía', !empty($r['json']['success']) && count($ult) === $antes + 1, $r['body']);
    check('el correo trae el Excel y el PDF extra con su nombre', str_contains($eml, 'Reporte de ventas.xlsx') && str_contains($eml, 'detalle.pdf'), substr($eml, 0, 300));
    check('los archivos extra no agregan el párrafo de documentos de la empresa', !str_contains($eml, 'documentación de respaldo'));

    // Programar con extras, ver, abrir y descargar
    $r = $c->post('cobro_accion.php', $base + ['modo' => 'programar', 'programado_para' => date('Y-m-d\TH:i', strtotime('+1 day')), 'extras[0]' => new CURLFile($xlsx, 'application/octet-stream', 'ventas.xlsx')]);
    $ids[] = $id = (int)($r['json']['id'] ?? 0);
    check('al programar se guardan los archivos extra', $id && (int)$pdo->query("SELECT COUNT(*) FROM cobros_programados_extras WHERE cobro_id = $id")->fetchColumn() === 1, $r['body']);
    $ver = $c->get('cobro_accion.php', ['ver' => $id]);
    $ex = array_values(array_filter($ver['json']['adjuntos'] ?? [], fn($a) => !empty($a['extra_id'])));
    check('el detalle lista el archivo extra', count($ex) === 1 && $ex[0]['etiqueta'] === 'ventas.xlsx' && $ex[0]['existe'], $ver['body']);
    $eid = (int)($ex[0]['extra_id'] ?? 0);
    $dl = $c->get('cobro_accion.php', ['pdf' => $id, 'extra' => $eid]);
    check('el Excel se descarga con su nombre', $dl['code'] === 200 && str_contains($dl['head'], 'attachment') && str_contains($dl['head'], 'ventas.xlsx'), $dl['head']);
    check('otra empresa no ve el archivo extra', ($o->get('cobro_accion.php', ['pdf' => $id, 'extra' => $eid])['code'] ?? 0) !== 200);

    // Validaciones
    $r = $c->post('cobro_accion.php', $base + ['modo' => 'programar', 'programado_para' => date('Y-m-d\TH:i', strtotime('+1 day')), 'extras[0]' => new CURLFile(archivoTemporal('txt'), 'text/plain', 'malo.php')]);
    check('un archivo .php se rechaza', empty($r['json']['success']), $r['body']);
    $r = $c->post('cobro_accion.php', $base + ['modo' => 'programar', 'programado_para' => date('Y-m-d\TH:i', strtotime('+1 day')), 'extras[0]' => new CURLFile(archivoTemporal('txt'), 'application/pdf', 'falso.pdf')]);
    check('un «pdf» que no lo es se rechaza', empty($r['json']['success']), $r['body']);
    $nAntes = (int)$pdo->query("SELECT COUNT(*) FROM cobros_programados WHERE cliente_id = 2 AND asunto = 'QA extras'")->fetchColumn();
    check('lo rechazado no deja cobros a medias', $nAntes === 2, (string)$nAntes);

    // Vista previa con nombres
    $pv = $c->post('cobro_accion.php', ['accion' => 'previsualizar', 'receptor_id' => $rid, 'cobro_id' => $id, 'asunto' => 'X', 'mensaje_html' => '<p>Hola</p>', 'extras_nombres[0]' => 'nuevo.docx']);
    check('la vista previa muestra los archivos extra guardados y los nuevos', in_array('ventas.xlsx', $pv['json']['adjuntos'] ?? [], true) && in_array('nuevo.docx', $pv['json']['adjuntos'] ?? [], true), $pv['body']);
    $pv = $c->post('cobro_accion.php', ['accion' => 'previsualizar', 'receptor_id' => $rid, 'cobro_id' => $id, 'asunto' => 'X', 'mensaje_html' => '<p>Hola</p>', 'quitar_extras[0]' => $eid]);
    check('la vista previa omite el que se va a quitar', !in_array('ventas.xlsx', $pv['json']['adjuntos'] ?? [], true), $pv['body']);

    // Editar: agregar un Word y quitar el Excel
    $ed = ['accion' => 'editar', 'id' => $id, 'para' => 'cliente@ejemplo.test', 'asunto' => 'QA extras', 'mensaje_html' => '<p>Hola QA extras</p>', 'programado_para' => date('Y-m-d\TH:i', strtotime('+2 day'))];
    $r = $c->post('cobro_accion.php', $ed + ['extras[0]' => new CURLFile($docx, 'application/octet-stream', 'carta.docx'), 'quitar_extras[0]' => $eid]);
    $nombres = $pdo->query("SELECT nombre FROM cobros_programados_extras WHERE cobro_id = $id")->fetchAll(PDO::FETCH_COLUMN);
    check('al editar se agrega el Word y se quita el Excel', !empty($r['json']['success']) && $nombres === ['carta.docx'], $r['body'] . json_encode($nombres));
    check('el archivo quitado se borra del disco', !is_file(cobroDirTest(2, $id) . 'x') && count(glob(cobroDirTest(2, $id) . 'extra_*.xlsx') ?: []) === 0);
    $r = $c->post('cobro_accion.php', $ed + ['extras[0]' => new CURLFile(archivoTemporal('txt'), 'text/plain', 'x.exe')]);
    check('al editar tampoco acepta archivos peligrosos', empty($r['json']['success']), $r['body']);
    $r = $c->post('cobro_accion.php', ['accion' => 'editar', 'id' => $id, 'para' => 'cliente@ejemplo.test', 'asunto' => 'QA extras', 'mensaje_html' => '<p>Hola</p>', 'programado_para' => date('Y-m-d\TH:i', strtotime('+2 day'))]);
    check('editar sin tocar los archivos los conserva', !empty($r['json']['success']) && (int)$pdo->query("SELECT COUNT(*) FROM cobros_programados_extras WHERE cobro_id = $id")->fetchColumn() === 1, $r['body']);

    // Enviar ya: el Word viaja
    $antes = count(glob("$dir/*.eml") ?: []);
    $r = $c->post('cobro_accion.php', ['accion' => 'enviar_ya', 'id' => $id]);
    $ult = glob("$dir/*.eml"); sort($ult); $eml = file_get_contents(end($ult));
    check('al enviar viaja el archivo extra', !empty($r['json']['success']) && count($ult) === $antes + 1 && str_contains($eml, 'carta.docx'), $r['body']);

    // Reenviar copia los extra
    $r = $c->post('cobro_accion.php', ['accion' => 'reenviar', 'id' => $id, 'para' => 'otro@ejemplo.test', 'prueba' => 1]);
    $ids[] = $copia = (int)($r['json']['id'] ?? 0);
    check('reenviar copia los archivos extra', $copia && (int)$pdo->query("SELECT COUNT(*) FROM cobros_programados_extras WHERE cobro_id = $copia")->fetchColumn() === 1, $r['body']);

    // Pantallas
    $pg = $c->get('nuevo_cobro', ['receptor_id' => $rid]);
    check('el formulario de nuevo cobro ofrece archivos extra', sinErroresPhp($pg['body']) && str_contains($pg['body'], 'name="extras[]"'), errorPhp($pg['body']));
    $pg = $c->get('cobros_programados');
    check('la edición ofrece agregar y quitar archivos extra', sinErroresPhp($pg['body']) && str_contains($pg['body'], 'id="eExtrasNuevos"') && str_contains($pg['body'], 'quitar_extras[]'), errorPhp($pg['body']));

    // Eliminar (la prueba y la copia se pueden borrar): se van registro y archivos
    foreach ([$idPrueba, $copia] as $x) if ($x) $c->post('cobro_accion.php', ['accion' => 'eliminar', 'id' => $x]);
    check('al eliminar se borran los archivos extra', !$pdo->query("SELECT COUNT(*) FROM cobros_programados_extras WHERE cobro_id IN ($idPrueba, $copia)")->fetchColumn() && !is_dir(cobroDirTest(2, $copia)));
    // limpieza
    $pdo->exec("UPDATE cobros_programados SET estado = 'cancelado' WHERE id = $id");
    foreach ([$id] as $x) $c->post('cobro_accion.php', ['accion' => 'eliminar', 'id' => $x]);
    $pdo->exec("DELETE FROM cobros_programados WHERE asunto = 'QA extras'");
    $pdo->exec("DELETE FROM configuracion_correo WHERE cliente_id = 2");
});

function cobroDirTest(int $cid, int $id): string { return __DIR__ . '/../../clientes/naranjaymedia/includes/uploads/cobros/' . $cid . '/' . $id . '/'; }
