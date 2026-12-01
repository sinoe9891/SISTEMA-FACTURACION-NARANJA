<?php
// Recibo de una factura (PDF con firma y sello): botón en ver_factura, fecha elegible, anuladas y otras empresas.
suite('Recibo de una factura con firma y sello', function () {
    $pdo = db();
    $c = login('qa.admin@local.test');
    $o = login('qa.ccic@local.test');

    $fac = (int)$pdo->query("SELECT id FROM facturas WHERE cliente_id = 2 AND estado = 'emitida' ORDER BY id DESC LIMIT 1")->fetchColumn();
    check('hay una factura emitida para probar', $fac > 0);
    $r = $c->get('factura_recibo_pdf', ['id' => $fac, 'fecha' => '2026-12-01']);
    check('el recibo de la factura sale en PDF', $r['code'] === 200 && str_contains($r['head'], 'application/pdf') && str_starts_with($r['body'], '%PDF'), $r['head']);
    check('se puede descargar', str_contains($c->get('factura_recibo_pdf', ['id' => $fac, 'descargar' => 1])['head'], 'attachment'));
    $pg = $c->get('ver_factura', ['id' => $fac]);
    check('ver_factura ofrece generar el recibo con fecha elegible', sinErroresPhp($pg['body']) && str_contains($pg['body'], 'factura_recibo_pdf') && str_contains($pg['body'], 'Generar recibo'), errorPhp($pg['body']));
    check('otra empresa no ve el recibo de esa factura', $o->get('factura_recibo_pdf', ['id' => $fac])['code'] === 404);
    check('una factura que no existe da error', $c->get('factura_recibo_pdf', ['id' => 99999999])['code'] === 404);

    $pdo->exec("UPDATE facturas SET estado = 'anulada' WHERE id = $fac");
    $r = $c->get('factura_recibo_pdf', ['id' => $fac]);
    $pg = $c->get('ver_factura', ['id' => $fac]);
    $pdo->exec("UPDATE facturas SET estado = 'emitida' WHERE id = $fac");
    check('una factura anulada no genera recibo', $r['code'] === 404 && str_contains($r['body'], 'anulada'), $r['body']);
    check('en una anulada no aparece el botón', !str_contains($pg['body'], 'Generar recibo'));
});
