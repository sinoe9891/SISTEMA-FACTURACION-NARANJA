<?php
// Documentos de un contrato (orden de compra…): agregar, ver, editar, eliminar y viajar en el correo de cobro.
suite('Documentos del contrato: administrar y adjuntar al cobro por correo', function () {
    $pdo = db();
    if (!$pdo->query("SHOW TABLES LIKE 'contratos_documentos'")->fetchColumn()) { check('migración de documentos de contrato instalada', false); return; }
    if (!$pdo->query("SHOW TABLES LIKE 'cobros_programados_extras'")->fetchColumn()) { check('migración de archivos extra instalada', false); return; }
    $c = login('qa.admin@local.test');
    $o = login('qa.ccic@local.test');

    // Un contrato con factura emitida (para armar su cobro)
    $f = $pdo->query("SELECT f.id, f.contrato_id, f.receptor_id FROM facturas f JOIN contratos c ON c.id = f.contrato_id WHERE f.cliente_id = 2 AND f.estado = 'emitida' AND c.receptor_id = f.receptor_id ORDER BY f.id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
    if (!$f) { check('hay un contrato con factura para probar', false); return; }
    $ctr = (int)$f['contrato_id']; $rid = (int)$f['receptor_id'];
    $otro = (int)$pdo->query("SELECT id FROM contratos WHERE cliente_id = 2 AND receptor_id <> $rid ORDER BY id DESC LIMIT 1")->fetchColumn();
    $pdo->exec("DELETE FROM contratos_documentos WHERE contrato_id IN ($ctr, " . ($otro ?: 0) . ")");

    $r = $c->post('includes/contrato_documento_accion.php', ['accion' => 'guardar', 'contrato_id' => $ctr, 'nombre' => 'Orden de compra 4500188155', 'notas' => 'OC del cliente', 'adjuntar_por_defecto' => 1,
        'archivo' => new CURLFile(archivoTemporal('pdf'), 'application/pdf', 'OC 4500188155.pdf')]);
    $doc = (int)($r['json']['id'] ?? 0);
    check('agrega la orden de compra al contrato', !empty($r['json']['success']) && $doc, $r['body']);
    $fila = $pdo->query("SELECT * FROM contratos_documentos WHERE id = $doc")->fetch(PDO::FETCH_ASSOC) ?: [];
    check('queda guardada con su nombre, tipo y tamaño', ($fila['nombre'] ?? '') === 'Orden de compra 4500188155' && ($fila['mime'] ?? '') === 'application/pdf' && (int)($fila['tamano'] ?? 0) > 0 && (int)($fila['adjuntar_por_defecto'] ?? 0) === 1, json_encode($fila));
    $ver = $c->get('includes/contrato_documento_accion.php', ['ver' => $doc]);
    check('se abre en el navegador como PDF', $ver['code'] === 200 && str_contains($ver['head'], 'application/pdf') && str_contains($ver['head'], 'inline') && str_starts_with($ver['body'], '%PDF'), $ver['head']);
    check('otra empresa no lo puede ver', $o->get('includes/contrato_documento_accion.php', ['ver' => $doc])['code'] === 400);
    check('otra empresa no lo puede eliminar', empty($o->post('includes/contrato_documento_accion.php', ['accion' => 'eliminar', 'id' => $doc])['json']['success']) && (int)$pdo->query("SELECT COUNT(*) FROM contratos_documentos WHERE id = $doc")->fetchColumn() === 1);

    $r = $c->post('includes/contrato_documento_accion.php', ['accion' => 'guardar', 'contrato_id' => $ctr, 'nombre' => 'Malo', 'archivo' => new CURLFile(archivoTemporal('txt'), 'application/pdf', 'falso.pdf')]);
    check('rechaza un archivo que dice ser PDF y no lo es', empty($r['json']['success']), $r['body']);
    $r = $c->post('includes/contrato_documento_accion.php', ['accion' => 'guardar', 'contrato_id' => $ctr, 'nombre' => 'Malo', 'archivo' => new CURLFile(archivoTemporal('txt'), 'text/plain', 'x.php')]);
    check('rechaza una extensión no permitida', empty($r['json']['success']), $r['body']);
    $r = $c->post('includes/contrato_documento_accion.php', ['accion' => 'guardar', 'contrato_id' => $ctr, 'nombre' => 'Sin archivo']);
    check('pide el archivo al crear', empty($r['json']['success']), $r['body']);

    $r = $c->post('includes/contrato_documento_accion.php', ['accion' => 'guardar', 'id' => $doc, 'nombre' => 'OC 4500188155 (renombrada)', 'notas' => '', 'adjuntar_por_defecto' => 1]);
    check('edita el nombre sin volver a subir el archivo', !empty($r['json']['success']) && (string)$pdo->query("SELECT nombre FROM contratos_documentos WHERE id = $doc")->fetchColumn() === 'OC 4500188155 (renombrada)', $r['body']);
    $archivoViejo = (string)$pdo->query("SELECT archivo FROM contratos_documentos WHERE id = $doc")->fetchColumn();
    $r = $c->post('includes/contrato_documento_accion.php', ['accion' => 'guardar', 'id' => $doc, 'nombre' => 'OC 4500188155', 'archivo' => new CURLFile(archivoTemporal('png'), 'image/png', 'oc.png')]);
    $nuevo = (string)$pdo->query("SELECT archivo FROM contratos_documentos WHERE id = $doc")->fetchColumn();
    check('al reemplazar el archivo queda solo el nuevo', !empty($r['json']['success']) && $nuevo !== $archivoViejo && str_ends_with($nuevo, '.png') && !is_file(__DIR__ . '/../../clientes/naranjaymedia/includes/uploads/contratos_docs/2/' . $archivoViejo), $r['body']);

    $pg = $c->get('facturas_contrato', ['contrato_id' => $ctr]);
    check('la ficha del contrato lista el documento con ver, editar y eliminar', sinErroresPhp($pg['body']) && str_contains($pg['body'], 'id="docsContrato"') && str_contains($pg['body'], 'contrato_documento_accion.php?ver=' . $doc) && str_contains($pg['body'], 'btn-doc-editar') && str_contains($pg['body'], 'btn-doc-borrar'), errorPhp($pg['body']));

    // En Cobros por correo se ofrece para los contratos del cliente
    $l = $c->get('cobro_accion.php', ['facturas' => $rid]);
    $ofrecidos = array_column($l['json']['contrato_docs'] ?? [], 'id');
    check('Cobros por correo ofrece el documento del contrato del cliente', in_array($doc, $ofrecidos, true), substr($l['body'], 0, 200));
    check('…y no ofrece los de otros clientes', !$otro || !array_intersect($ofrecidos, array_map('intval', $pdo->query("SELECT id FROM contratos_documentos WHERE contrato_id = $otro")->fetchAll(PDO::FETCH_COLUMN))));
    $page = $c->get('nuevo_cobro');
    check('la pantalla de cobros tiene el bloque de documentos del contrato', sinErroresPhp($page['body']) && str_contains($page['body'], 'id="cCtrDocs"') && str_contains($page['body'], 'contrato_doc_ids[]'), errorPhp($page['body']));

    // Un documento de otro cliente no se puede adjuntar
    $ajeno = 0;
    if ($otro) {
        $pdo->prepare("INSERT INTO contratos_documentos (cliente_id, contrato_id, nombre, archivo, archivo_nombre, mime, tamano, adjuntar_por_defecto) VALUES (2, ?, 'Ajeno', 'no_existe.pdf', 'x.pdf', 'application/pdf', 10, 1)")->execute([$otro]);
        $ajeno = (int)$pdo->lastInsertId();
    }
    $base = ['accion' => 'crear', 'receptor_id' => $rid, 'tipo' => 'envio_factura', 'para' => 'cliente@ejemplo.test', 'asunto' => 'QA doc contrato', 'mensaje_html' => '<p>Hola</p>', 'factura_ids[0]' => $f['id'],
        'modo' => 'programar', 'programado_para' => date('Y-m-d\TH:i', strtotime('+1 day'))];
    if ($ajeno) {
        $r = $c->post('cobro_accion.php', $base + ['contrato_doc_ids[0]' => $ajeno]);
        check('rechaza adjuntar el documento de un contrato de otro cliente', empty($r['json']['success']), $r['body']);
    }

    $r = $c->post('cobro_accion.php', $base + ['contrato_doc_ids[0]' => $doc]);
    $cobro = (int)($r['json']['id'] ?? 0);
    check('programa el cobro con el documento del contrato', !empty($r['json']['success']) && $cobro, $r['body']);
    $ver = $c->get('cobro_accion.php', ['ver' => $cobro]);
    $ex = array_values(array_filter($ver['json']['adjuntos'] ?? [], fn($a) => !empty($a['extra_id'])));
    check('el detalle lo lista como adjunto junto a la factura', count($ex) === 1 && $ex[0]['etiqueta'] === 'OC 4500188155.png' && $ex[0]['existe'] && count(array_filter($ver['json']['adjuntos'] ?? [], fn($a) => !empty($a['factura_id']))) === 1, $ver['body']);
    $dl = $c->get('cobro_accion.php', ['pdf' => $cobro, 'extra' => (int)$ex[0]['extra_id']]);
    check('el adjunto se descarga con el nombre del documento', $dl['code'] === 200 && str_contains($dl['head'], 'OC 4500188155.png'), $dl['head']);

    // Eliminar el documento del contrato: el cobro ya armado conserva su copia
    $r = $c->post('includes/contrato_documento_accion.php', ['accion' => 'eliminar', 'id' => $doc]);
    check('elimina el documento y su archivo', !empty($r['json']['success']) && !(int)$pdo->query("SELECT COUNT(*) FROM contratos_documentos WHERE id = $doc")->fetchColumn() && !is_file(__DIR__ . '/../../clientes/naranjaymedia/includes/uploads/contratos_docs/2/' . $nuevo), $r['body']);
    $ver = $c->get('cobro_accion.php', ['ver' => $cobro]);
    $ex = array_values(array_filter($ver['json']['adjuntos'] ?? [], fn($a) => !empty($a['extra_id'])));
    check('el cobro ya programado conserva su copia', count($ex) === 1 && $ex[0]['existe']);

    $c->post('cobro_accion.php', ['accion' => 'eliminar', 'id' => $cobro]);
    $pdo->exec("DELETE FROM contratos_documentos WHERE contrato_id IN ($ctr, " . ($otro ?: 0) . ")");
});
