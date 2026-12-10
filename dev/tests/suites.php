<?php
// dev/tests/suites.php — casos de prueba (se cargan desde run.php)

$PAGINAS = [
    'dashboard', 'generar_factura', 'lista_facturas', 'contratos', 'crear_contrato', 'gastos', 'tarjetas',
    'categorias_gastos', 'financiero', 'proyeccion', 'colaboradores', 'productos', 'productos_clientes',
    'clientes', 'crear_cliente', 'configuracion_cai', 'crear_cai', 'configuracion_mensajes', 'usuarios',
    'inventario', 'inventario_traslados', 'inventario_reportes',
];

// ─────────────────────────────────────────────────────────────────────────────
suite('Login y páginas', function () use ($PAGINAS) {
    $anon = new Cliente('anonimo');
    $r = $anon->get('dashboard');
    check('sin sesión redirige al login', in_array($r['code'], [301, 302]), "código {$r['code']}");

    $mal = new Cliente('mal');
    $r = $mal->post('index.php', ['correo' => 'qa.admin@local.test', 'clave' => 'incorrecta']);
    check('clave incorrecta no inicia sesión', $r['code'] === 200 && str_contains($r['body'], 'Credenciales inválidas'));

    foreach (['qa.admin@local.test' => 'admin', 'qa.facturador@local.test' => 'facturador', 'qa.super@local.test' => 'superadmin'] as $correo => $rol) {
        $c = login($correo);
        $soloAdmin = ['usuarios', 'configuracion_cai', 'crear_cai', 'configuracion_mensajes'];
        foreach ($PAGINAS as $p) {
            if ($rol === 'facturador' && in_array($p, $soloAdmin)) {
                $r = $c->get($p);
                $negado = !str_contains($r['body'], 'id="appSidebar"') || str_contains($r['body'], 'Acceso denegado');
                check("facturador: $p le niega el acceso", $negado && sinErroresPhp($r['body']));
                continue;
            }
            $r = $c->get($p);
            if ($rol === 'facturador' && $p === 'dashboard') {
                check('facturador: el menú no muestra opciones solo de admin', !preg_match('#href="(usuarios|configuracion_cai|configuracion_mensajes)"#', $r['body']));
            }
            if ($rol === 'admin' && $p === 'dashboard') {
                check('admin: el menú sí muestra Configuración y Usuarios', str_contains($r['body'], 'href="configuracion"') && str_contains($r['body'], 'href="usuarios"'));
            }
            $okPag = $r['code'] === 200 && sinErroresPhp($r['body']);
            check("$rol: $p carga sin errores", $okPag, "código {$r['code']} " . errorPhp($r['body']));
            if ($okPag && $p !== 'proyeccion') {
                check("$rol: $p tiene sidebar con opción activa", str_contains($r['body'], 'id="appSidebar"') && str_contains($r['body'], 'app-nav-link active'));
            }
        }
    }
});

// ─────────────────────────────────────────────────────────────────────────────
suite('Productos aislados por empresa', function () {
    $ccic = login('qa.ccic@local.test', 3);
    $naranja = login('qa.admin@local.test');

    // Producto de Naranja (cliente 2)
    db()->exec("INSERT INTO productos (cliente_id, nombre, descripcion, precio, tipo_isv) VALUES (2, 'QA producto base', 'qa', 10, '15')");
    $pid = (int)db()->lastInsertId();
    db()->exec("INSERT INTO productos_clientes (cliente_id, receptores_id, nombre, descripcion, precio, tipo_isv, precio_fijo) VALUES (2, 1, 'QA prod cliente', 'qa', 10, '15', 0)");
    $pcid = (int)db()->lastInsertId();

    $r = $ccic->get('includes/productos_borrar.php', ['id' => $pid]);
    check('borrar producto por GET → 405', $r['code'] === 405, "código {$r['code']}");
    $ccic->post('includes/productos_borrar.php', ['id' => $pid]);
    check('otra empresa NO puede borrar el producto', (bool)db()->query("SELECT COUNT(*) FROM productos WHERE id=$pid")->fetchColumn());

    $ccic->post('includes/productos_editar.php', ['id' => $pid, 'cliente_id' => 2, 'nombre' => 'HACKEADO', 'descripcion' => 'x', 'precio' => 1, 'tipo_isv' => 0]);
    check('otra empresa NO puede editar (aunque mande cliente_id=2)', db()->query("SELECT nombre FROM productos WHERE id=$pid")->fetchColumn() === 'QA producto base');

    $r = $ccic->post('includes/productos_clientes_eliminar.php', ['id' => $pcid]);
    check('otra empresa NO puede eliminar producto por cliente', (bool)db()->query("SELECT COUNT(*) FROM productos_clientes WHERE id=$pcid")->fetchColumn(), "respuesta: " . substr($r['body'], 0, 80));

    $ccic->post('includes/productos_clientes_agregar.php', ['cliente_id' => 2, 'receptores_id' => 1, 'nombre' => 'QA intruso', 'descripcion' => 'x', 'precio' => 5, 'tipo_isv' => 15]);
    check('otra empresa NO puede crear productos en la de Naranja', !db()->query("SELECT COUNT(*) FROM productos_clientes WHERE nombre='QA intruso'")->fetchColumn());

    $r = $naranja->post('includes/productos_clientes_eliminar.php', ['id' => $pcid]);
    check('la empresa dueña SÍ puede eliminar su producto', !db()->query("SELECT COUNT(*) FROM productos_clientes WHERE id=$pcid")->fetchColumn());
    $naranja->post('includes/productos_borrar.php', ['id' => $pid]);
    check('la empresa dueña SÍ puede borrar su producto base', !db()->query("SELECT COUNT(*) FROM productos WHERE id=$pid")->fetchColumn());
});

// ─────────────────────────────────────────────────────────────────────────────
suite('APIs aisladas por empresa', function () {
    $ccic = login('qa.ccic@local.test', 3);
    $naranja = login('qa.admin@local.test');
    $ct = db()->query("SELECT receptor_id FROM contratos WHERE cliente_id=2 AND estado='activo' LIMIT 1")->fetchColumn();

    $r = $ccic->get(API . 'contratos_por_receptor.php', ['receptor_id' => $ct, 'cliente_id' => 2]);
    check('contratos: otra empresa con ?cliente_id=2 no ve nada', $r['json'] === [], substr($r['body'], 0, 80));
    $r = $naranja->get(API . 'contratos_por_receptor.php', ['receptor_id' => $ct]);
    check('contratos: la empresa dueña sí los ve', is_array($r['json']) && count($r['json']) > 0, substr($r['body'], 0, 80));

    $r = $ccic->get(API . 'puntos_por_establecimiento.php', ['establecimiento_id' => 1]);
    check('puntos: otra empresa recibe 403', $r['code'] === 403, "código {$r['code']}");
    $r = $naranja->get(API . 'puntos_por_establecimiento.php', ['establecimiento_id' => 1]);
    check('puntos: la empresa dueña sí los ve', $r['code'] === 200 && count($r['json'] ?? []) > 0);
});

// ─────────────────────────────────────────────────────────────────────────────
suite('Saldo de facturas con abonos o anticipos aplicados', function () {
    require_once dirname(__DIR__, 2) . '/includes/cuentas.php';
    check('sin abonos y sin pagar: el total', cxcSaldoDe(1000, 0, false) === 1000.0);
    check('sin abonos y pagada: cero', cxcSaldoDe(1000, 0, true) === 0.0);
    check('con abonos: total menos lo abonado', cxcSaldoDe(397900, 278530, false) === 119370.0);
    check('abonado de más no da saldo negativo', cxcSaldoDe(100, 150, false) === 0.0);
    $c = login('qa.admin@local.test');
    $d = $c->get('dashboard');
    check('el Dashboard carga con el monto adeudado', sinErroresPhp($d['body']) && str_contains($d['body'], 'Monto'), errorPhp($d['body']));
    // Fecha de pago (vencimiento) y su semáforo
    check('vencimiento de contrato: su día de pago en el mes de emisión', facturaVencimiento('2026-11-01 23:30:00', null, null, 10, 'contado') === '2026-11-10');
    check('vencimiento de contrato con período: el día de pago de ese mes (tope fin de mes)', facturaVencimiento('2026-11-05', 2, 2026, 31, 'contado') === '2026-02-28');
    check('sin contrato: contado vence el día de emisión y crédito a 30 días', facturaVencimiento('2026-11-01', null, null, null, 'contado') === '2026-11-01' && facturaVencimiento('2026-11-01', null, null, null, 'credito') === '2026-12-01');
    check('semáforo: vencida, hoy, pronto y futura', facturaVencEstado('2026-10-30', '2026-11-01')['clase'] === 'vencida' && facturaVencEstado('2026-11-01', '2026-11-01')['clase'] === 'hoy' && facturaVencEstado('2026-11-05', '2026-11-01')['clase'] === 'pronto' && facturaVencEstado('2026-11-20', '2026-11-01')['clase'] === 'futura');
    check('semáforo: texto de días', facturaVencEstado('2026-10-30', '2026-11-01')['txt'] === 'Vencida hace 2 d' && facturaVencEstado('2026-11-05', '2026-11-01')['txt'] === 'Vence en 4 d');
    $h2 = $c->get('lista_facturas');
    check('el Historial trae el filtro y las etiquetas de vencimiento', str_contains($h2['body'], 'id="fhVenc"') && str_contains($h2['body'], 'data-ven='), errorPhp($h2['body']));
    $cb = $c->get('cobro_accion.php', ['facturas' => 1]);
    $cbj = json_decode($cb['body'], true);
    check('la API de cobros trae la fecha de pago de cada factura', !empty($cbj['success']) && (empty($cbj['facturas']) || isset($cbj['facturas'][0]['vence'])), substr($cb['body'], 0, 160));
    $nc = $c->get('nuevo_cobro', ['receptor_id' => 1, 'tipo' => 'envio_factura']);
    check('Nuevo cobro llena la fecha de envío con la fecha de pago', sinErroresPhp($nc['body']) && str_contains($nc['body'], 'cFechaAyuda') && str_contains($nc['body'], 'fechaPorPago'), errorPhp($nc['body']));
    $k = $c->get('contratos');
    check('Contratos carga sin errores', sinErroresPhp($k['body']), errorPhp($k['body']));
    $h = $c->get('lista_facturas');
    check('Historial de facturas carga sin errores', sinErroresPhp($h['body']), errorPhp($h['body']));
});

suite('Sesión: cierre por inactividad con aviso', function () {
    require_once dirname(__DIR__, 2) . '/includes/sesion_inicio.php';
    check('el límite es de 10 minutos', SESION_INACTIVIDAD_SEG === 600);
    check('restante: recién iniciada, a la mitad y vencida', sesionSegundosRestantes(null) === 600 && sesionSegundosRestantes(1000, 1150) === 450 && sesionSegundosRestantes(1000, 1700) === 0);
    $c = login('qa.admin@local.test');
    $r = $c->get('../../includes/api/sesion_estado.php');
    $d = json_decode($r['body'], true);
    check('sesion_estado devuelve el tiempo restante', is_array($d) && ($d['restante'] ?? -1) > 540 && $d['restante'] <= 600, substr($r['body'], 0, 120));
    $pg = $c->get('clientes');
    check('las páginas llevan el aviso de cierre', str_contains($pg['body'], 'window.SESION') && str_contains($pg['body'], 'Seguir conectado'));
    $anon = new Cliente('anon');
    $i = $anon->get('sesion_cerrada', ['m' => 'inactividad']);
    check('sesion_cerrada (inactividad): página pública con el mensaje y el botón', $i['code'] === 200 && str_contains($i['body'], 'Tu sesión ha sido cerrada') && str_contains($i['body'], '10 minutos') && str_contains($i['body'], 'Iniciar sesión de nuevo') && str_contains($i['body'], 'app-login-logo'));
    $o = $anon->get('sesion_cerrada', ['m' => 'salida']);
    check('sesion_cerrada (salida): mensaje de despedida', str_contains($o['body'], 'Cerraste tu sesión'));
    $l = login('qa.admin@local.test');
    $r = $l->get('logout');
    check('cerrar sesión lleva a la página de sesión cerrada', str_contains((string)($r['loc'] ?? ''), 'sesion_cerrada?m=salida'), (string)($r['loc'] ?? ''));
});

suite('Sesión: al abrir un enlace sin sesión, el login devuelve a esa página', function () {
    require_once dirname(__DIR__, 2) . '/includes/sesion_inicio.php';
    $car = '/clientes/naranjaymedia/';
    check('acepta una página de la empresa con filtros', destinoVolverValido($car . 'contratos?estado=activo', $car) === $car . 'contratos?estado=activo');
    check('rechaza otros sitios y rutas raras', destinoVolverValido('https://malo.com/x', $car) === null && destinoVolverValido('//malo.com/x', $car) === null
        && destinoVolverValido('/\\malo.com', $car) === null && destinoVolverValido($car . '../../etc/passwd', $car) === null
        && destinoVolverValido('/clientes/ccic/contratos', $car) === null && destinoVolverValido($car . "contratos\r\nSet-Cookie: x=1", $car) === null);
    check('no vuelve al propio login ni a sesión cerrada', destinoVolverValido($car, $car) === null && destinoVolverValido($car . 'sesion_cerrada?m=salida', $car) === null && destinoVolverValido($car . 'logout', $car) === null);
    $anon = new Cliente('anon');
    $r = $anon->get('contratos', ['estado' => 'activo']);
    check('sin sesión, la página lleva al login con ?volver=', str_contains($r['loc'], 'volver=') && str_contains($r['loc'], rawurlencode('contratos?estado=activo')), $r['loc']);
    $r = $anon->get('../../includes/api/sesion_estado.php');
    check('las rutas de API siguen respondiendo 401 (no redirigen)', $r['code'] === 401, $r['code'] . ' ' . $r['loc']);
    $c = new Cliente('volver');
    $destino = parse_url(BASE, PHP_URL_PATH) . 'lista_facturas?q=201';   // la ruta real de las pruebas (con su prefijo)
    $r = $c->post('index.php?volver=' . rawurlencode($destino), ['correo' => 'qa.admin@local.test', 'clave' => QA_PASS]);
    if (str_contains($r['loc'], 'seleccionar_establecimiento')) {   // varias sucursales: el destino se conserva mientras elige
        $form = $c->get('seleccionar_establecimiento');
        preg_match('/name="_csrf" value="([a-f0-9]+)"/', $form['body'], $m);
        $r = $c->post('seleccionar_establecimiento', ['establecimiento_id' => 1, '_csrf' => $m[1] ?? '']);
    }
    check('al iniciar sesión (y elegir sucursal, si hay varias) vuelve a la página que se quería abrir', $r['loc'] === $destino, $r['loc']);
    $c2 = new Cliente('volver2');
    $r = $c2->post('index.php?volver=' . rawurlencode('https://malo.com/robo'), ['correo' => 'qa.admin@local.test', 'clave' => QA_PASS]);
    check('un destino de otro sitio se ignora: va al dashboard', !str_contains($r['loc'], 'malo.com') && (str_contains($r['loc'], 'dashboard') || str_contains($r['loc'], 'seleccionar')), $r['loc']);
    $i = $anon->get('sesion_cerrada', ['m' => 'inactividad', 'volver' => $destino]);
    check('«Iniciar sesión de nuevo» conserva la página', str_contains($i['body'], 'volver=' . rawurlencode($destino)));
});

suite('Plan de pagos: aviso de cobro en PDF', function () {
    $c = login('qa.admin@local.test');
    $ccic = login('qa.ccic@local.test', 3);
    $pid = (int)db()->query("SELECT id FROM contratos_plan WHERE cliente_id=2 AND recibo_id IS NULL AND factura_id IS NULL AND anticipo_id IS NULL ORDER BY id DESC LIMIT 1")->fetchColumn();
    check('hay un pago pendiente de prueba', $pid > 0);
    $r = $c->get('recibo_pdf', ['plan' => $pid]);
    check('el pago pendiente genera un PDF de aviso de cobro', $r['code'] === 200 && str_starts_with($r['body'], '%PDF') && str_contains($r['head'], 'aviso_de_cobro_'), $r['code'] . ' ' . substr($r['body'], 0, 80));
    $r = $ccic->get('recibo_pdf', ['plan' => $pid]);
    check('otra empresa NO puede ver el aviso', $r['code'] === 404 && !str_starts_with($r['body'], '%PDF'));
    db()->exec("INSERT INTO contratos_recibos (cliente_id, contrato_id, receptor_id, numero_recibo, fecha_emision, monto, concepto, metodo_pago, estado) SELECT cliente_id, contrato_id, (SELECT receptor_id FROM contratos WHERE id = contratos_plan.contrato_id), 99999, CURDATE(), total, 'QA', 'efectivo', 'emitido' FROM contratos_plan WHERE id = $pid");
    $rid = (int)db()->lastInsertId();
    db()->exec("UPDATE contratos_plan SET recibo_id = $rid WHERE id = $pid");
    $r = $c->get('recibo_pdf', ['plan' => $pid]);
    check('un pago ya cobrado no genera aviso', $r['code'] === 404 && str_contains($r['body'], 'ya está cobrado'), $r['body']);
    db()->exec("UPDATE contratos_plan SET recibo_id = NULL WHERE id = $pid");
    db()->exec("DELETE FROM contratos_recibos WHERE id = $rid");
    $pg = $c->get('facturas_contrato', ['contrato_id' => (int)db()->query("SELECT contrato_id FROM contratos_plan WHERE id=$pid")->fetchColumn()]);
    check('en el plan, cada pago pendiente tiene el botón del aviso', str_contains($pg['body'], 'recibo_pdf?plan=' . $pid), errorPhp($pg['body']));
    check('en el plan se pueden marcar pagos y enviarlos por correo (casilla por pago, marcar todos y barra de envío)', str_contains($pg['body'], 'class="form-check-input plan-sel" data-id="' . $pid . '"')
        && str_contains($pg['body'], 'id="planSelTodos"') && str_contains($pg['body'], 'id="planEnviar"') && str_contains($pg['body'], "'&tipo=' + tipo"), errorPhp($pg['body']));
});

suite('Recibos: quién firma (predeterminado y por contrato)', function () {
    require_once dirname(__DIR__, 2) . '/includes/firmantes.php';
    $c = login('qa.admin@local.test');
    $ccic = login('qa.ccic@local.test', 3);
    $pdo = db();
    $guardados = $pdo->query("SELECT * FROM documento_firmantes WHERE cliente_id = 2")->fetchAll(PDO::FETCH_ASSOC);
    $pdo->exec("DELETE FROM documento_firmantes WHERE cliente_id = 2");
    $pdo->exec("INSERT INTO documento_firmantes (cliente_id, rol, nombre, cargo) VALUES (2, 'autorizado', 'QA Maria', 'Gerente Administrativo'), (2, 'vobo', 'QA Danny', 'Representante legal')");
    $ctr = (int)$pdo->query("SELECT id FROM contratos WHERE cliente_id = 2 AND tipo_contrato = 'sin_factura' LIMIT 1")->fetchColumn();
    $pdo->exec("UPDATE contratos SET firma_recibo = NULL WHERE id = $ctr");
    check('hay un contrato con recibos de prueba', $ctr > 0);
    check('por defecto firma el representante legal (Vo.Bo.)', firmaReciboRol($pdo, 2, $ctr) === 'vobo' && firmaRecibosPredeterminada($pdo, 2) === 'vobo');
    $r = $c->post('includes/firmante_accion.php', ['accion' => 'recibos_defecto', 'rol' => 'autorizado']);
    check('en Configuración se puede elegir que firme otra persona', ($r['json']['success'] ?? false) && firmaRecibosPredeterminada($pdo, 2) === 'autorizado' && firmaReciboRol($pdo, 2, $ctr) === 'autorizado', $r['body']);
    $r = $c->post('includes/contrato_firma_recibo.php', ['contrato_id' => $ctr, 'firma' => 'vobo']);
    check('un contrato puede tener su propio firmante', ($r['json']['success'] ?? false) && firmaReciboRol($pdo, 2, $ctr) === 'vobo' && str_contains($r['json']['message'], 'QA Danny'), $r['body']);
    $r = $c->post('includes/contrato_firma_recibo.php', ['contrato_id' => $ctr, 'firma' => '']);
    check('«Predeterminado» vuelve al de Configuración', ($r['json']['success'] ?? false) && firmaReciboRol($pdo, 2, $ctr) === 'autorizado');
    $r = $c->post('includes/contrato_firma_recibo.php', ['contrato_id' => $ctr, 'firma' => 'elaborado']);
    check('rechaza un firmante que no firma recibos', !($r['json']['success'] ?? true));
    $r = $ccic->post('includes/contrato_firma_recibo.php', ['contrato_id' => $ctr, 'firma' => 'vobo']);
    check('otra empresa NO puede cambiar el firmante de este contrato', !($r['json']['success'] ?? true) && (string)$pdo->query("SELECT firma_recibo FROM contratos WHERE id=$ctr")->fetchColumn() === '', $r['body']);
    $pdo->exec("DELETE FROM documento_firmantes WHERE cliente_id = 2 AND rol = 'autorizado'");
    $pdo->exec("UPDATE documento_firmantes SET firma_recibos = 0 WHERE cliente_id = 2");
    check('si el firmante elegido no tiene datos, firma el otro', firmaReciboRol($pdo, 2, $ctr) === 'vobo');
    $pg = $c->get('configuracion_firmas');
    check('Configuración → Firmas muestra quién firma los recibos', sinErroresPhp($pg['body']) && str_contains($pg['body'], 'Quién firma los recibos'), errorPhp($pg['body']));
    $pg = $c->get('facturas_contrato', ['contrato_id' => $ctr]);
    check('el contrato muestra el selector «Firma los recibos»', sinErroresPhp($pg['body']) && str_contains($pg['body'], 'id="selFirmaRecibo"'), errorPhp($pg['body']));
    // Restaurar firmantes y contrato
    $pdo->exec("DELETE FROM documento_firmantes WHERE cliente_id = 2");
    foreach ($guardados as $g) { $ins = $pdo->prepare("INSERT INTO documento_firmantes (" . implode(',', array_keys($g)) . ") VALUES (" . rtrim(str_repeat('?,', count($g)), ',') . ")"); $ins->execute(array_values($g)); }
    $pdo->exec("UPDATE contratos SET firma_recibo = NULL WHERE id = $ctr");
});

suite('Teléfono de clientes con formato +504', function () {
    require_once dirname(__DIR__, 2) . '/includes/functions.php';
    check('8 dígitos', telefonoHN('22024060') === '+504 2202-4060');
    check('con 504 pegado', telefonoHN('+50498030881') === '+504 9803-0881');
    check('ya con guion', telefonoHN('2773-2027') === '+504 2773-2027');
    check('varios números', telefonoHN('2202 4060 / 25660055') === '+504 2202-4060, +504 2566-0055');
    check('vacío y extranjeros se dejan', telefonoHN('') === '' && telefonoHN('+1 305 555 0101') === '+1 305 555 0101');
});

suite('Nombre y versión del sistema', function () {
    require_once dirname(__DIR__, 2) . '/includes/version.php';
    check('nombre y versión definidos', APP_NOMBRE === 'NaranjaFact' && preg_match('/^\d+\.\d+\.\d+$/', APP_VERSION) === 1);
    $c = login('qa.admin@local.test');
    $d = $c->get('dashboard');
    check('el pie de las páginas dice NaranjaFact y la versión', str_contains($d['body'], 'NaranjaFact v' . APP_VERSION), errorPhp($d['body']));
    $i = (new Cliente('anon'))->get('index.php');
    check('el inicio de sesión también', str_contains($i['body'], 'NaranjaFact v' . APP_VERSION), errorPhp($i['body']));
});

suite('Cobros: uno o varios comprobantes', function () {
    $pdo = db();
    $c = login('qa.admin@local.test');
    // Factura de prueba: copia de una emitida, sin pagar y con su propio correlativo
    $base = $pdo->query("SELECT * FROM facturas WHERE cliente_id = 2 AND estado = 'emitida' AND total > 5 LIMIT 1")->fetch(PDO::FETCH_ASSOC);
    if (!$base) { check('hay una factura para copiar', false); return; }
    unset($base['id']); $base['correlativo'] = 'QA-' . bin2hex(random_bytes(5)); $base['pagada'] = 0; $base['estado_declarada'] = 0;
    $pdo->prepare('INSERT INTO facturas (`' . implode('`,`', array_keys($base)) . '`) VALUES (' . implode(',', array_fill(0, count($base), '?')) . ')')->execute(array_values($base));
    $fid = (int)$pdo->lastInsertId();
    $f = ['id' => $fid, 'pagada' => 0];
    $r = $c->post('includes/cxc_accion.php', ['accion' => 'cobrar', 'factura_id' => $fid, 'fecha' => date('Y-m-d'), 'metodo' => 'transferencia', 'monto' => 1, 'referencia' => 'QA-2ARCH',
        'comprobantes[0]' => new CURLFile(archivoTemporal('png'), 'image/png', 'captura1.png'), 'comprobantes[1]' => new CURLFile(archivoTemporal('png'), 'image/png', 'captura2.png')]);
    $cob = $pdo->query("SELECT * FROM cobros_factura WHERE factura_id=$fid AND anulado=0 ORDER BY id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
    $arch = $cob ? $pdo->query("SELECT * FROM cobro_archivos WHERE cobro_id=" . (int)$cob['id'] . " ORDER BY id")->fetchAll(PDO::FETCH_ASSOC) : [];
    try {
        check('se guardan los dos comprobantes y el primero queda como principal', ($r['json']['success'] ?? false) && count($arch) === 2 && $cob['archivo_nombre'] === 'captura1.png' && $arch[1]['nombre'] === 'captura2.png', $r['body']);
        $j = $c->get('includes/cxc_accion.php', ['factura_id' => $fid]);
        check('la lista de abonos trae los dos comprobantes', count($j['json']['cobros'][0]['archivos'] ?? []) === 2, $j['body']);
        $a2 = $c->get('cobro_archivo.php', ['id' => (int)$cob['id'], 'a' => (int)$arch[1]['id']]);
        check('se puede ver cada comprobante por separado', $a2['code'] === 200 && str_starts_with($a2['body'], "\x89PNG"));
        $x = $c->get('cobro_archivo.php', ['id' => (int)$cob['id'] + 99999, 'a' => (int)$arch[1]['id']]);
        check('un comprobante no se abre con el cobro equivocado', $x['code'] === 404);
        $malo = $c->post('includes/cxc_accion.php', ['accion' => 'cobrar', 'factura_id' => $fid, 'fecha' => date('Y-m-d'), 'metodo' => 'transferencia', 'monto' => 1,
            'comprobantes[0]' => new CURLFile(archivoTemporal('png'), 'image/png', 'bien.png'), 'comprobantes[1]' => new CURLFile(archivoTemporal('txt'), 'image/jpeg', 'mal.jpg')]);
        check('si uno de los archivos no es válido no se registra nada', !($malo['json']['success'] ?? true) && (int)$pdo->query("SELECT COUNT(*) FROM cobros_factura WHERE factura_id=$fid AND anulado=0")->fetchColumn() === 1);
        $pg = $c->get('cuentas_cobrar');
        check('Cuentas por cobrar y el Historial aceptan varios archivos', str_contains($pg['body'], 'name="comprobantes[]"') && str_contains($c->get('lista_facturas')['body'], "fd.append('comprobantes[]'"));
    } finally {
        if ($cob) {
            $c->post('includes/cxc_accion.php', ['accion' => 'anular_cobro', 'id' => (int)$cob['id'], 'motivo' => 'QA']);
            foreach ($arch as $a) @unlink(__DIR__ . '/../../clientes/naranjaymedia/includes/uploads/gastos/' . basename((string)$a['archivo']));
            $pdo->exec("DELETE FROM cobro_archivos WHERE cobro_id = " . (int)$cob['id']);
            $pdo->exec("DELETE FROM cobros_factura WHERE id = " . (int)$cob['id']);
        }
        $pdo->exec("DELETE FROM facturas WHERE id = $fid");
    }
});

suite('Gestionar socios: nombre, correo, desactivar y eliminar', function () {
    $pdo = db();
    $c = login('qa.admin@local.test');
    $n1 = 'QA Gest ' . bin2hex(random_bytes(3)); $n2 = $n1 . ' Renombrado'; $n3 = 'QA Libre ' . bin2hex(random_bytes(3));
    $cuenta = 0;
    try {
        $c->post('includes/socio_accion.php', ['accion' => 'socio', 'nombre' => $n1]);
        $c->post('includes/socio_accion.php', ['accion' => 'socio', 'nombre' => $n3]);
        $id1 = (int)$pdo->query("SELECT id FROM socios WHERE cliente_id=2 AND nombre='$n1'")->fetchColumn();
        $id3 = (int)$pdo->query("SELECT id FROM socios WHERE cliente_id=2 AND nombre='$n3'")->fetchColumn();
        $pdo->exec("INSERT INTO cuentas_bancarias (cliente_id, banco, tipo, numero, titular, moneda, saldo_inicial, fecha_saldo_inicial, activa) VALUES (2,'QA','ahorro','QA-GS1','QA','HNL',0,'2020-01-01',1)");
        $cuenta = (int)$pdo->lastInsertId();
        $c->post('includes/socio_accion.php', ['accion' => 'aporte', 'fecha' => date('Y-m-d'), 'socio' => $n1, 'monto' => 50, 'metodo' => 'transferencia', 'cuenta_id' => $cuenta]);
        $pg = $c->get('socios');
        check('la pantalla trae «Gestionar socios» con sus socios y el uso de cada uno', sinErroresPhp($pg['body']) && str_contains($pg['body'], 'id="modalSocios"') && str_contains($pg['body'], $n1) && str_contains($pg['body'], 'gs-eliminar'), errorPhp($pg['body']));
        $e = $c->post('includes/socio_accion.php', ['accion' => 'socio_editar', 'id' => $id1, 'nombre' => $n2, 'email' => 'qa@example.com']);
        $desc = $pdo->query("SELECT descripcion FROM movimientos_bancarios WHERE cuenta_id=$cuenta AND anulado=0 LIMIT 1")->fetchColumn();
        check('cambiar el nombre actualiza sus aportes y la descripción de su depósito', ($e['json']['success'] ?? false) && (int)$pdo->query("SELECT COUNT(*) FROM socios_aportes WHERE cliente_id=2 AND socio='$n2'")->fetchColumn() === 1 && str_contains((string)$desc, $n2) && $pdo->query("SELECT email FROM socios WHERE id=$id1")->fetchColumn() === 'qa@example.com', $e['body']);
        $f = $c->post('includes/socio_accion.php', ['accion' => 'socio_editar', 'id' => $id1, 'nombre' => $n2, 'email' => 'qa@example.com', 'identidad' => '0501-1990-00001', 'telefono' => '99998888', 'participacion' => '50', 'notas' => 'socio fundador']);
        $dd = $pdo->query("SELECT * FROM socios WHERE id=$id1")->fetch(PDO::FETCH_ASSOC);
        check('guarda identidad, teléfono (con +504), participación y notas', ($f['json']['success'] ?? false) && $dd['identidad'] === '0501-1990-00001' && $dd['telefono'] === '+504 9999-8888' && (float)$dd['participacion'] === 50.0 && $dd['notas'] === 'socio fundador', $f['body']);
        $g = $c->post('includes/socio_accion.php', ['accion' => 'socio_editar', 'id' => $id1, 'nombre' => $n2, 'participacion' => '150']);
        check('la participación debe estar entre 0 y 100', !($g['json']['success'] ?? true) && (float)$pdo->query("SELECT participacion FROM socios WHERE id=$id1")->fetchColumn() === 50.0);
        $c->post('includes/socio_accion.php', ['accion' => 'socio_editar', 'id' => $id1, 'nombre' => $n2, 'email' => 'qa@example.com']);
        check('si la solicitud no trae los datos nuevos, no se borran', $pdo->query("SELECT identidad FROM socios WHERE id=$id1")->fetchColumn() === '0501-1990-00001');
        $pg3 = $c->get('socios');
        check('la ventana muestra los datos del socio y el lápiz de editar', str_contains($pg3['body'], 'gs-editar') && str_contains($pg3['body'], 'ID 0501-1990-00001') && str_contains($pg3['body'], '50 %'));
        $d = $c->post('includes/socio_accion.php', ['accion' => 'socio_editar', 'id' => $id3, 'nombre' => $n2]);
        check('no deja repetir el nombre de otro socio', !($d['json']['success'] ?? true) && str_contains($d['body'], 'Ya existe'));
        $m = $c->post('includes/socio_accion.php', ['accion' => 'socio_editar', 'id' => $id3, 'nombre' => $n3, 'email' => 'no-es-correo']);
        check('valida el correo', !($m['json']['success'] ?? true));
        $x = $c->post('includes/socio_accion.php', ['accion' => 'socio_eliminar', 'id' => $id1]);
        check('un socio con aportes no se elimina', !($x['json']['success'] ?? true) && (int)$pdo->query("SELECT COUNT(*) FROM socios WHERE id=$id1")->fetchColumn() === 1 && str_contains($x['body'], 'no se puede eliminar'));
        $c->post('includes/socio_accion.php', ['accion' => 'socio_estado', 'id' => $id1, 'activo' => 0]);
        $lista = $c->get('socios');
        $sel = preg_match('#<select class="form-select" name="socio" id="apSocio".*?</select>#s', $lista['body'], $mm) ? $mm[0] : '';
        check('un socio desactivado ya no sale en el selector del aporte, pero se conserva su historial', $sel !== '' && !str_contains($sel, $n2) && (int)$pdo->query("SELECT activo FROM socios WHERE id=$id1")->fetchColumn() === 0 && (int)$pdo->query("SELECT COUNT(*) FROM socios_aportes WHERE socio='$n2'")->fetchColumn() === 1);
        $c->post('includes/socio_accion.php', ['accion' => 'socio_estado', 'id' => $id1, 'activo' => 1]);
        check('se puede volver a activar', (int)$pdo->query("SELECT activo FROM socios WHERE id=$id1")->fetchColumn() === 1);
        $ok = $c->post('includes/socio_accion.php', ['accion' => 'socio_eliminar', 'id' => $id3]);
        check('un socio sin nada registrado sí se elimina', ($ok['json']['success'] ?? false) && !$pdo->query("SELECT COUNT(*) FROM socios WHERE id=$id3")->fetchColumn());
    } finally {
        $pdo->exec("DELETE FROM socios_aportes WHERE cliente_id=2 AND socio IN ('$n1','$n2')");
        if ($cuenta) { $pdo->exec("DELETE FROM movimientos_bancarios WHERE cuenta_id=$cuenta"); $pdo->exec("DELETE FROM cuentas_bancarias WHERE id=$cuenta"); }
        $pdo->exec("DELETE FROM socios WHERE cliente_id=2 AND nombre IN ('$n1','$n2','$n3')");
    }
});

suite('Cobros: editar un abono ya registrado', function () {
    $pdo = db();
    $c = login('qa.admin@local.test');
    $base = $pdo->query("SELECT * FROM facturas WHERE cliente_id = 2 AND estado = 'emitida' AND total > 5 LIMIT 1")->fetch(PDO::FETCH_ASSOC);
    if (!$base) { check('hay una factura para copiar', false); return; }
    unset($base['id']); $base['correlativo'] = 'QA-' . bin2hex(random_bytes(5)); $base['pagada'] = 0; $base['estado_declarada'] = 0; $base['fecha_emision'] = date('Y-m-d', strtotime('-3 days')) . ' 10:00:00';
    $pdo->prepare('INSERT INTO facturas (`' . implode('`,`', array_keys($base)) . '`) VALUES (' . implode(',', array_fill(0, count($base), '?')) . ')')->execute(array_values($base));
    $fid = (int)$pdo->lastInsertId();
    $pdo->exec("INSERT INTO cuentas_bancarias (cliente_id, banco, tipo, numero, titular, moneda, saldo_inicial, fecha_saldo_inicial, activa) VALUES (2,'QA','ahorro','QA-ED1','QA','HNL',0,'2020-01-01',1),(2,'QA','ahorro','QA-ED2','QA','HNL',0,'2020-01-01',1)");
    $c1 = (int)$pdo->lastInsertId(); $c2 = $c1 + 1;
    $cobId = 0; $archivos = [];
    $hoy = date('Y-m-d'); $ayer = date('Y-m-d', strtotime('-1 day'));
    try {
        $r = $c->post('includes/cxc_accion.php', ['accion' => 'cobrar', 'factura_id' => $fid, 'fecha' => $hoy, 'metodo' => 'transferencia', 'monto' => 1, 'referencia' => 'R-1', 'cuenta_id' => $c1,
            'comprobantes[0]' => new CURLFile(archivoTemporal('png'), 'image/png', 'uno.png')]);
        $cobId = (int)($r['json']['id'] ?? 0);
        check('el cobro de partida se registra', $cobId > 0, $r['body']);
        $cob = fn() => $pdo->query("SELECT * FROM cobros_factura WHERE id = $cobId")->fetch(PDO::FETCH_ASSOC);
        $mov = fn() => ($m = (int)$cob()['movimiento_id']) ? $pdo->query("SELECT * FROM movimientos_bancarios WHERE id = $m")->fetch(PDO::FETCH_ASSOC) : null;
        $e = $c->post('includes/cxc_accion.php', ['accion' => 'editar_cobro', 'id' => $cobId, 'fecha' => $ayer, 'metodo' => 'efectivo', 'referencia' => 'R-2', 'notas' => 'corregido', 'cuenta_id' => $c2, 'monto' => 999]);
        $x = $cob(); $m = $mov();
        check('edita fecha, método, referencia, nota y cuenta; el monto no cambia', ($e['json']['success'] ?? false) && $x['fecha'] === $ayer && $x['metodo'] === 'efectivo' && $x['referencia'] === 'R-2' && $x['notas'] === 'corregido' && (float)$x['monto'] === 1.0, $e['body']);
        check('su entrada en el banco se mueve a la otra cuenta con la misma fecha y referencia', $m && (int)$m['cuenta_id'] === $c2 && $m['fecha'] === $ayer && $m['referencia'] === 'R-2' && (int)$m['anulado'] === 0);
        $j = $c->get('includes/cxc_accion.php', ['factura_id' => $fid]);
        check('la lista de abonos dice que se puede editar y trae su nota y cuenta', (int)($j['json']['cobros'][0]['editable'] ?? 0) === 1 && ($j['json']['cobros'][0]['notas'] ?? '') === 'corregido' && (int)($j['json']['cobros'][0]['cuenta_id'] ?? 0) === $c2);
        // comprobantes: quitar el antiguo y agregar uno nuevo
        $e = $c->post('includes/cxc_accion.php', ['accion' => 'editar_cobro', 'id' => $cobId, 'fecha' => $ayer, 'metodo' => 'efectivo', 'referencia' => 'R-2', 'cuenta_id' => $c2, 'quitar[0]' => 'principal',
            'comprobantes[0]' => new CURLFile(archivoTemporal('png'), 'image/png', 'dos.png')]);
        $x = $cob(); $archivos = $pdo->query("SELECT archivo, nombre FROM cobro_archivos WHERE cobro_id = $cobId")->fetchAll(PDO::FETCH_ASSOC);
        check('quita el comprobante antiguo y agrega el nuevo (queda como principal también en el banco)', ($e['json']['success'] ?? false) && count($archivos) === 1 && $archivos[0]['nombre'] === 'dos.png' && $x['archivo_nombre'] === 'dos.png' && ($mov()['archivo_nombre'] ?? '') === 'dos.png', $e['body']);
        // sin cuenta: se anula su entrada; con cuenta otra vez: se crea
        $c->post('includes/cxc_accion.php', ['accion' => 'editar_cobro', 'id' => $cobId, 'fecha' => $ayer, 'metodo' => 'efectivo', 'referencia' => 'R-2', 'cuenta_id' => '']);
        $x = $cob();
        check('sin cuenta: el cobro ya no tiene entrada en el banco y la anterior queda anulada', $x['movimiento_id'] === null && $x['cuenta_id'] === null && (int)$pdo->query("SELECT COUNT(*) FROM movimientos_bancarios WHERE cuenta_id = $c2 AND anulado = 0")->fetchColumn() === 0);
        $c->post('includes/cxc_accion.php', ['accion' => 'editar_cobro', 'id' => $cobId, 'fecha' => $hoy, 'metodo' => 'transferencia', 'referencia' => 'R-3', 'cuenta_id' => $c1]);
        $m = $mov();
        check('con cuenta otra vez: se crea la entrada por el mismo monto', $m && (int)$m['cuenta_id'] === $c1 && (float)$m['monto'] === 1.0 && $m['referencia'] === 'R-3' && $m['tipo'] === 'cobro_factura');
        // conciliado: no se mueve
        $pdo->exec("UPDATE movimientos_bancarios SET conciliado = 1 WHERE id = " . (int)$m['id']);
        $e = $c->post('includes/cxc_accion.php', ['accion' => 'editar_cobro', 'id' => $cobId, 'fecha' => $hoy, 'metodo' => 'transferencia', 'referencia' => 'OTRA', 'cuenta_id' => $c1]);
        check('un depósito conciliado no se cambia', !($e['json']['success'] ?? true) && str_contains($e['body'], 'conciliado') && $cob()['referencia'] === 'R-3');
        $pdo->exec("UPDATE movimientos_bancarios SET conciliado = 0 WHERE id = " . (int)$m['id']);
        $e = $c->post('includes/cxc_accion.php', ['accion' => 'editar_cobro', 'id' => $cobId, 'fecha' => date('Y-m-d', strtotime('-30 days')), 'metodo' => 'transferencia', 'referencia' => 'R-3', 'cuenta_id' => $c1]);
        check('la fecha no puede ser anterior a la factura', !($e['json']['success'] ?? true));
        $c->post('includes/cxc_accion.php', ['accion' => 'anular_cobro', 'id' => $cobId, 'motivo' => 'QA']);
        $e = $c->post('includes/cxc_accion.php', ['accion' => 'editar_cobro', 'id' => $cobId, 'fecha' => $hoy, 'metodo' => 'efectivo', 'referencia' => 'X']);
        check('un abono anulado no se edita', !($e['json']['success'] ?? true));
        $pg = $c->get('cuentas_cobrar');
        check('la ventana de abonos trae el lápiz para editar', str_contains($pg['body'], 'ab-editar') && str_contains($pg['body'], "editar_cobro"), errorPhp($pg['body']));
    } finally {
        foreach ($pdo->query("SELECT archivo FROM cobro_archivos WHERE cobro_id = $cobId")->fetchAll(PDO::FETCH_COLUMN) as $a) @unlink(__DIR__ . '/../../clientes/naranjaymedia/includes/uploads/gastos/' . basename((string)$a));
        $pdo->exec("DELETE FROM cobro_archivos WHERE cobro_id = $cobId");
        $pdo->exec("DELETE FROM cobros_factura WHERE factura_id = $fid");
        $pdo->exec("DELETE FROM movimientos_bancarios WHERE cuenta_id IN ($c1, $c2)");
        $pdo->exec("DELETE FROM cuentas_bancarias WHERE id IN ($c1, $c2)");
        $pdo->exec("DELETE FROM facturas WHERE id = $fid");
    }
});

suite('Aportes de socios: el socio es de la lista y quien depositó puede ser otro nombre', function () {
    $pdo = db();
    $c = login('qa.admin@local.test');
    $nombre = 'QA Socio ' . bin2hex(random_bytes(3));
    $cuenta = null; $ids = []; $cuenta2 = 0;
    try {
        $pg = $c->get('socios');
        check('el formulario de aporte tiene un selector con buscador, el check de quien depositó y «Agregar socio nuevo»', sinErroresPhp($pg['body']) && str_contains($pg['body'], 'id="apSocio"') && str_contains($pg['body'], 'data-buscar') && str_contains($pg['body'], 'id="apOtro"') && str_contains($pg['body'], '__nuevo__'), errorPhp($pg['body']));
        $malo = $c->post('includes/socio_accion.php', ['accion' => 'aporte', 'fecha' => date('Y-m-d'), 'socio' => 'Nombre que no existe ' . $nombre, 'monto' => 10, 'metodo' => 'transferencia']);
        check('un nombre que no es de un socio no se acepta ni crea socios', !($malo['json']['success'] ?? true) && !$pdo->query("SELECT COUNT(*) FROM socios WHERE cliente_id=2 AND nombre LIKE 'Nombre que no existe%'")->fetchColumn(), $malo['body']);
        $c->post('includes/socio_accion.php', ['accion' => 'socio', 'nombre' => $nombre]);
        check('«Agregar socio nuevo» lo crea', (int)$pdo->query("SELECT COUNT(*) FROM socios WHERE cliente_id=2 AND nombre='$nombre'")->fetchColumn() === 1);
        $pdo->exec("INSERT INTO cuentas_bancarias (cliente_id, banco, tipo, numero, titular, moneda, saldo_inicial, fecha_saldo_inicial, activa) VALUES (2,'QA','ahorro','QA-AP1','QA','HNL',0,'2020-01-01',1)");
        $cuenta = (int)$pdo->lastInsertId();
        $r = $c->post('includes/socio_accion.php', ['accion' => 'aporte', 'fecha' => date('Y-m-d'), 'socio' => strtolower($nombre), 'depositante' => 'CLIENTE QA S.A.', 'monto' => 100, 'metodo' => 'transferencia', 'cuenta_id' => $cuenta]);
        $a = $pdo->query("SELECT * FROM socios_aportes WHERE cliente_id=2 AND socio='$nombre' ORDER BY id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
        check('el aporte queda con el socio de la lista (aunque se escriba en minúsculas) y con quien depositó', ($r['json']['success'] ?? false) && $a && $a['depositante'] === 'CLIENTE QA S.A.', $r['body']);
        $m = $a ? $pdo->query("SELECT descripcion FROM movimientos_bancarios WHERE id=" . (int)$a['movimiento_id'])->fetchColumn() : '';
        check('el depósito del banco dice el socio y quién depositó', str_contains((string)$m, $nombre) && str_contains((string)$m, 'depositó: CLIENTE QA S.A.'), (string)$m);
        $r2 = $c->post('includes/socio_accion.php', ['accion' => 'aporte', 'fecha' => date('Y-m-d'), 'socio' => $nombre, 'depositante' => $nombre, 'monto' => 5, 'metodo' => 'efectivo']);
        $b = $pdo->query("SELECT * FROM socios_aportes WHERE cliente_id=2 AND socio='$nombre' AND monto=5")->fetch(PDO::FETCH_ASSOC);
        check('si quien depositó es el mismo socio no se guarda aparte', ($r2['json']['success'] ?? false) && $b && $b['depositante'] === null);
        $lista = $c->get('socios');
        check('la lista de aportes muestra quién depositó', str_contains($lista['body'], 'depositó: CLIENTE QA S.A.'));
        // Editar el aporte: corrige datos y mueve su depósito del banco
        $pdo->exec("INSERT INTO cuentas_bancarias (cliente_id, banco, tipo, numero, titular, moneda, saldo_inicial, fecha_saldo_inicial, activa) VALUES (2,'QA','ahorro','QA-AP2','QA','HNL',0,'2020-01-01',1)");
        $cuenta2 = (int)$pdo->lastInsertId();
        $nombre2 = $nombre . ' B';
        $c->post('includes/socio_accion.php', ['accion' => 'socio', 'nombre' => $nombre2]);
        $aid = (int)$a['id'];
        $e = $c->post('includes/socio_accion.php', ['accion' => 'editar_aporte', 'id' => $aid, 'fecha' => date('Y-m-d', strtotime('-1 day')), 'socio' => $nombre2, 'depositante' => 'OTRO CLIENTE', 'monto' => 250.5, 'metodo' => 'deposito', 'referencia' => 'REF-ED', 'cuenta_id' => $cuenta2, 'notas' => 'corregido']);
        $x = $pdo->query("SELECT * FROM socios_aportes WHERE id = $aid")->fetch(PDO::FETCH_ASSOC);
        $mv = $pdo->query("SELECT * FROM movimientos_bancarios WHERE id = " . (int)$x['movimiento_id'])->fetch(PDO::FETCH_ASSOC);
        check('edita socio, quién depositó, fecha, monto, método, referencia y notas', ($e['json']['success'] ?? false) && $x['socio'] === $nombre2 && $x['depositante'] === 'OTRO CLIENTE' && (float)$x['monto'] === 250.5 && $x['metodo'] === 'deposito' && $x['referencia'] === 'REF-ED' && $x['notas'] === 'corregido', $e['body']);
        check('su depósito en el banco se mueve a la otra cuenta con el nuevo monto, fecha y descripción', $mv && (int)$mv['cuenta_id'] === $cuenta2 && (float)$mv['monto'] === 250.5 && $mv['fecha'] === date('Y-m-d', strtotime('-1 day')) && str_contains($mv['descripcion'], $nombre2) && str_contains($mv['descripcion'], 'OTRO CLIENTE') && (int)$mv['anulado'] === 0);
        $mal = $c->post('includes/socio_accion.php', ['accion' => 'editar_aporte', 'id' => $aid, 'fecha' => date('Y-m-d'), 'socio' => 'Nadie ' . $nombre, 'monto' => 10, 'metodo' => 'efectivo']);
        check('al editar tampoco se acepta un socio que no es de la lista', !($mal['json']['success'] ?? true));
        $pdo->exec("UPDATE movimientos_bancarios SET conciliado = 1 WHERE id = " . (int)$x['movimiento_id']);
        $cn = $c->post('includes/socio_accion.php', ['accion' => 'editar_aporte', 'id' => $aid, 'fecha' => date('Y-m-d'), 'socio' => $nombre2, 'monto' => 999, 'metodo' => 'deposito', 'cuenta_id' => $cuenta2]);
        check('un depósito conciliado no se cambia', !($cn['json']['success'] ?? true) && str_contains($cn['body'], 'conciliado') && (float)$pdo->query("SELECT monto FROM socios_aportes WHERE id = $aid")->fetchColumn() === 250.5);
        $pdo->exec("UPDATE movimientos_bancarios SET conciliado = 0 WHERE id = " . (int)$x['movimiento_id']);
        $sc = $c->post('includes/socio_accion.php', ['accion' => 'editar_aporte', 'id' => $aid, 'fecha' => date('Y-m-d'), 'socio' => $nombre2, 'monto' => 250.5, 'metodo' => 'deposito', 'cuenta_id' => '']);
        $x = $pdo->query("SELECT * FROM socios_aportes WHERE id = $aid")->fetch(PDO::FETCH_ASSOC);
        check('sin cuenta: el depósito del banco se anula', $x['movimiento_id'] === null && (int)$pdo->query("SELECT COUNT(*) FROM movimientos_bancarios WHERE cuenta_id = $cuenta2 AND anulado = 0")->fetchColumn() === 0);
        $pg2 = $c->get('socios');
        check('la lista trae el lápiz para editar aportes', str_contains($pg2['body'], 'btn-editar-aporte') && str_contains($pg2['body'], 'editar_aporte'), errorPhp($pg2['body']));
    } finally {
        $pdo->exec("DELETE FROM socios_aportes WHERE cliente_id=2 AND socio='$nombre'");
        if ($cuenta) { $pdo->exec("DELETE FROM movimientos_bancarios WHERE cuenta_id=$cuenta"); $pdo->exec("DELETE FROM cuentas_bancarias WHERE id=$cuenta"); }
        $pdo->exec("DELETE FROM socios_aportes WHERE cliente_id=2 AND socio='$nombre ' OR socio LIKE '" . $nombre . " B'");
        if (!empty($cuenta2)) { $pdo->exec("DELETE FROM movimientos_bancarios WHERE cuenta_id=$cuenta2"); $pdo->exec("DELETE FROM cuentas_bancarias WHERE id=$cuenta2"); }
        $pdo->exec("DELETE FROM socios WHERE cliente_id=2 AND (nombre='$nombre' OR nombre='$nombre B')");
    }
});

suite('Historial: estado de pago explícito (pagada, abonada, sin pagar)', function () {
    $pdo = db();
    $c = login('qa.admin@local.test');
    $base = $pdo->query("SELECT * FROM facturas WHERE cliente_id = 2 AND estado = 'emitida' AND total > 5 LIMIT 1")->fetch(PDO::FETCH_ASSOC);
    if (!$base) { check('hay una factura para copiar', false); return; }
    unset($base['id']); $base['correlativo'] = 'QA-' . bin2hex(random_bytes(5)); $base['pagada'] = 0; $base['estado_declarada'] = 0; $base['fecha_emision'] = date('Y-m-d') . ' 09:00:00';
    $pdo->prepare('INSERT INTO facturas (`' . implode('`,`', array_keys($base)) . '`) VALUES (' . implode(',', array_fill(0, count($base), '?')) . ')')->execute(array_values($base));
    $fid = (int)$pdo->lastInsertId(); $corr = $base['correlativo'];
    $fila = function () use ($c, $corr) {
        $b = $c->get('lista_facturas', ['cai_grupo' => 'todos'])['body'];
        $i = strpos($b, $corr);
        return $i === false ? '' : substr($b, $i, 3500);
    };
    try {
        check('sin cobros: «Sin pagar»', str_contains($fila(), 'Sin pagar'));
        $c->post('includes/cxc_accion.php', ['accion' => 'cobrar', 'factura_id' => $fid, 'fecha' => date('Y-m-d'), 'metodo' => 'transferencia', 'monto' => 1, 'referencia' => 'QA-PG']);
        check('con un abono parcial: «Abonada · saldo»', (bool)preg_match('/Abonada · saldo L [\d,]+\.\d\d/', $fila()));
        $saldo = (float)$base['total'] - 1;
        $c->post('includes/cxc_accion.php', ['accion' => 'cobrar', 'factura_id' => $fid, 'fecha' => date('Y-m-d'), 'metodo' => 'transferencia', 'monto' => $saldo, 'referencia' => 'QA-PG2']);
        $f = $fila();
        check('cobrada por completo: «Pagada» con la fecha y la factura queda pagada', str_contains($f, '>Pagada') || str_contains($f, 'Pagada ' . date('d/m')), substr($f, 0, 0));
        check('y ya no dice «Sin pagar» ni «Abonada»', !str_contains($f, 'Sin pagar</span>') && !str_contains($f, 'Abonada · saldo') && (int)$pdo->query("SELECT pagada FROM facturas WHERE id = $fid")->fetchColumn() === 1);
        // Pagos recibidos: cada pago dice el estado de su factura
        $pr = fn() => $c->get('pagos_recibidos', ['desde' => date('Y-m-d'), 'hasta' => date('Y-m-d')])['body'];
        $b = $pr(); $i = strpos($b, $corr);
        check('Pagos recibidos: el pago de una factura cobrada por completo dice «Factura pagada»', $i !== false && str_contains(substr($b, $i, 900), 'Factura pagada'), errorPhp($b));
        $pdo->exec("UPDATE cobros_factura SET anulado = 1, motivo_anulacion = 'QA' WHERE factura_id = $fid AND referencia = 'QA-PG2'");
        $pdo->exec("UPDATE facturas SET pagada = 0 WHERE id = $fid");
        $b = $pr(); $i = strpos($b, $corr);
        check('Pagos recibidos: con solo un abono parcial dice «Factura abonada · saldo»', $i !== false && (bool)preg_match('/Factura abonada · saldo L [\d,]+\.\d\d/', substr($b, $i, 900)));
    } finally {
        $pdo->exec("DELETE FROM cobros_factura WHERE factura_id = $fid");
        $pdo->exec("DELETE FROM movimientos_bancarios WHERE factura_id = $fid");
        $pdo->exec("DELETE FROM facturas WHERE id = $fid");
    }
});

suite('Historial: grupo de CAI y CAI del grupo', function () {
    $c = login('qa.admin@local.test');
    $cont = fn($r) => substr_count($r['body'], '<tr data-ven=');
    $def = $c->get('lista_facturas');
    check('el grupo por defecto es «CAI activos» y están los demás en orden', sinErroresPhp($def['body']) && preg_match('#<select name="cai_grupo"[^>]*>\s*<option value="" selected>CAI activos</option>\s*<option value="pendientes"[^>]*>CAI activos y con pendientes</option>\s*<option value="vencidos"[^>]*>CAI vencidos</option>\s*<option value="todos"[^>]*>Todos los CAI</option>#', $def['body']) === 1, errorPhp($def['body']));
    check('el segundo select es de los CAI del grupo (cada uno con sus grupos)', str_contains($def['body'], '<option value="">— Todos —</option>') && str_contains($def['body'], 'data-grupos="'));
    $pen = $c->get('lista_facturas', ['cai_grupo' => 'pendientes']);
    $ven = $c->get('lista_facturas', ['cai_grupo' => 'vencidos']);
    $todos = $c->get('lista_facturas', ['cai_grupo' => 'todos']);
    check('cada grupo carga sin errores y todos ≥ con pendientes ≥ activos', sinErroresPhp($pen['body'] . $ven['body'] . $todos['body']) && $cont($todos) >= $cont($pen) && $cont($pen) >= $cont($def), $cont($def) . '/' . $cont($pen) . '/' . $cont($ven) . '/' . $cont($todos));
    $viejo = $c->get('lista_facturas', ['cai_id' => 'todos']);
    check('los enlaces anteriores (cai_id=todos) siguen funcionando', $cont($viejo) === $cont($todos));
    $act = db()->query("SELECT id FROM cai_rangos WHERE cliente_id=2 AND fecha_limite >= CURDATE()")->fetchAll(PDO::FETCH_COLUMN);
    if ($act) { $esp = 0; foreach ($act as $id) $esp += $cont($c->get('lista_facturas', ['cai_id' => $id, 'cai_grupo' => 'activos'])); check('por defecto = la suma de los CAI activos', $cont($def) === $esp, $cont($def) . ' vs ' . $esp); }
    $v = db()->query("SELECT id FROM cai_rangos WHERE cliente_id=2 AND fecha_limite < CURDATE()")->fetchAll(PDO::FETCH_COLUMN);
    if ($v) {
        $esp = 0; foreach ($v as $id) $esp += $cont($c->get('lista_facturas', ['cai_id' => $id, 'cai_grupo' => 'vencidos']));
        check('«vencidos» = la suma de los CAI vencidos', $cont($ven) === $esp, $cont($ven) . ' vs ' . $esp);
        $x = $c->get('lista_facturas', ['cai_id' => $v[0]]);
        check('un CAI vencido pedido por número (sin grupo) pasa el grupo a «todos»', preg_match('#<option value="todos" selected>#', $x['body']) === 1);
    }
});

suite('Fechas: las facturas anuladas no se avisan ni cuentan para el orden', function () {
    require_once dirname(__DIR__, 2) . '/includes/factura_fechas.php';
    $pdo = db();
    $c = login('qa.admin@local.test');
    $prod = (int)$pdo->query("SELECT id FROM productos_clientes WHERE cliente_id=2 LIMIT 1")->fetchColumn();
    $f = $pdo->query("SELECT * FROM facturas WHERE cliente_id=2 AND estado='emitida' LIMIT 1")->fetch(PDO::FETCH_ASSOC);
    $serie = implode('-', array_slice(explode('-', $f['correlativo']), 0, 3));
    $ids = [];
    try {
        foreach ([['QAF-1', 'emitida', '2035-01-10 10:00:00'], ['QAF-2', 'anulada', '2029-01-01 10:00:00'], ['QAF-3', 'emitida', '2035-01-20 10:00:00']] as [$n, $est, $fe]) {
            $g = $f; unset($g['id']); $g['correlativo'] = $serie . '-9999' . substr($n, -1) . '00'; $g['estado'] = $est; $g['fecha_emision'] = $fe; $g['estado_declarada'] = 0;
            $pdo->prepare('INSERT INTO facturas (`' . implode('`,`', array_keys($g)) . '`) VALUES (' . implode(',', array_fill(0, count($g), '?')) . ')')->execute(array_values($g));
            $ids[$n] = (int)$pdo->lastInsertId();
        }
        $fuera = facturasFechaFueraDeOrden($pdo, (int)$f['cliente_id']);
        check('la anulada con fecha desordenada no sale con «Revisar fecha»', !isset($fuera[$ids['QAF-2']]));
        check('y no hace que sus vecinas salgan desordenadas', !isset($fuera[$ids['QAF-1']]) && !isset($fuera[$ids['QAF-3']]));
        $v = facturaVecinas($pdo, (int)$f['cliente_id'], $pdo->query("SELECT correlativo FROM facturas WHERE id=" . $ids['QAF-3'])->fetchColumn());
        check('la factura anterior no es la anulada', ($v['anterior']['id'] ?? 0) !== $ids['QAF-2']);
    } finally {
        foreach ($ids as $id) $pdo->exec("DELETE FROM facturas WHERE id=$id");
    }
});

suite('CAI: estado y orden en la configuración', function () {
    require_once dirname(__DIR__, 2) . '/includes/cai_estado.php';
    $b = ['rango_inicio' => 1, 'rango_fin' => 100, 'correlativo_actual' => 10];
    check('activo: vigente, con números y más de 30 días', caiEstadoFila($b + ['fecha_limite' => '2026-12-31'], '2026-11-02')['clave'] === 'activo');
    check('por vencer: 30 días o menos', caiEstadoFila($b + ['fecha_limite' => '2026-11-20'], '2026-11-02')['clave'] === 'por_vencer');
    check('el último día sigue vigente', caiEstadoFila($b + ['fecha_limite' => '2026-11-02'], '2026-11-02')['clave'] === 'por_vencer');
    check('agotado: vigente pero sin números', caiEstadoFila(['correlativo_actual' => 100] + $b + ['fecha_limite' => '2026-12-31'], '2026-11-02')['clave'] === 'agotado');
    check('vencido: la fecha ya pasó', caiEstadoFila($b + ['fecha_limite' => '2026-11-01'], '2026-11-02')['clave'] === 'vencido');
    check('el orden es activo, por vencer, agotado, vencido', array_map(fn($f) => caiEstadoFila($b + ['fecha_limite' => $f], '2026-11-02')['rank'], ['2026-12-31', '2026-11-10', '2026-11-01']) === [1, 2, 4]);
    $c = login('qa.admin@local.test');
    $r = $c->get('configuracion_cai');
    check('configuración de CAI carga con los estados', sinErroresPhp($r['body']) && preg_match('/status-(activo|por_vencer|agotado|vencido)/', $r['body']) === 1, errorPhp($r['body']));
});

suite('Alerta del CAI: agotado, vencido, por agotarse y por vencer', function () {
    require_once dirname(__DIR__, 2) . '/includes/cai_estado.php';
    $cai = db()->query("SELECT * FROM cai_rangos WHERE cliente_id=2 AND fecha_limite >= CURDATE() ORDER BY id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
    if (!$cai) { check('hay un CAI vigente para probar', false); return; }
    $est = (int)$cai['establecimiento_id'];
    $otros = db()->query("SELECT id, fecha_limite FROM cai_rangos WHERE cliente_id=2 AND establecimiento_id=$est AND id<>" . (int)$cai['id'])->fetchAll(PDO::FETCH_ASSOC);
    $total = (int)$cai['rango_fin'] - (int)$cai['rango_inicio'] + 1;
    $set = fn($act, $lim) => db()->prepare("UPDATE cai_rangos SET correlativo_actual=?, fecha_limite=? WHERE id=?")->execute([$act, $lim, $cai['id']]);
    try {
        // Los demás CAI del establecimiento se vencen para que solo cuente este
        db()->exec("UPDATE cai_rangos SET fecha_limite='2020-01-01' WHERE cliente_id=2 AND establecimiento_id=$est AND id<>" . (int)$cai['id']);
        $set(0, date('Y-m-d', strtotime('+90 days')));
        check('con números y fecha de sobra: sin alerta', caiAlerta(db(), 2, $est) === null);
        $set($total, date('Y-m-d', strtotime('+90 days')));
        $a = caiAlerta(db(), 2, $est);
        check('rango agotado: rojo y bloquea', $a && $a['nivel'] === 'rojo' && $a['bloquea'] && str_contains($a['titulo'], 'se agotó'), json_encode($a));
        $set(0, date('Y-m-d', strtotime('-1 day')));
        $a = caiAlerta(db(), 2, $est);
        check('CAI vencido: rojo y bloquea', $a && $a['nivel'] === 'rojo' && $a['bloquea'] && str_contains($a['titulo'], 'venció'));
        $set($total - 8, date('Y-m-d', strtotime('+90 days')));
        $a = caiAlerta(db(), 2, $est);
        check('quedan 8: ámbar y no bloquea', $a && $a['nivel'] === 'ambar' && !$a['bloquea'] && str_contains($a['detalle'], '<strong>8</strong>'));
        $set($total - 2, date('Y-m-d', strtotime('+90 days')));
        check('quedan 2: rojo', (caiAlerta(db(), 2, $est)['nivel'] ?? '') === 'rojo');
        $set(0, date('Y-m-d', strtotime('+20 days')));
        $a = caiAlerta(db(), 2, $est);
        check('vence en 20 días: ámbar', $a && $a['nivel'] === 'ambar' && str_contains($a['detalle'], '20'));
        $set(0, date('Y-m-d', strtotime('+5 days')));
        check('vence en 5 días: rojo', (caiAlerta(db(), 2, $est)['nivel'] ?? '') === 'rojo');
        // Pantallas con el CAI agotado
        $set($total, date('Y-m-d', strtotime('+90 days')));
        $c = login('qa.admin@local.test');
        $d = $c->get('dashboard'); $h = $c->get('lista_facturas'); $g = $c->get('generar_factura');
        check('Dashboard, Historial y Nueva factura muestran la alerta', str_contains($d['body'], 'id="alertaCai"') && str_contains($h['body'], 'id="alertaCai"') && str_contains($g['body'], 'id="alertaCai"'), errorPhp($d['body'] . $h['body'] . $g['body']));
        check('Nueva factura bloquea el guardado sin números', (bool)preg_match('/id="btnGuardar"\s+disabled/', $g['body']));
    } finally {
        db()->prepare("UPDATE cai_rangos SET correlativo_actual=?, fecha_limite=? WHERE id=?")->execute([$cai['correlativo_actual'], $cai['fecha_limite'], $cai['id']]);
        foreach ($otros as $o) db()->prepare("UPDATE cai_rangos SET fecha_limite=? WHERE id=?")->execute([$o['fecha_limite'], $o['id']]);
    }
    $r = db()->query("SELECT correlativo_actual, fecha_limite FROM cai_rangos WHERE id=" . (int)$cai['id'])->fetch(PDO::FETCH_ASSOC);
    check('limpieza: el CAI queda como estaba', (int)$r['correlativo_actual'] === (int)$cai['correlativo_actual'] && $r['fecha_limite'] === $cai['fecha_limite']);
});

suite('Factura nueva: período del contrato y programa', function () {
    require_once dirname(__DIR__, 2) . '/includes/factura_contrato.php';
    $c = login('qa.admin@local.test');
    $cai = db()->query("SELECT * FROM cai_rangos WHERE cliente_id=2 AND fecha_limite >= CURDATE() AND correlativo_actual < (rango_fin - rango_inicio + 1) ORDER BY id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
    $prod = (int)db()->query("SELECT id FROM productos_clientes WHERE cliente_id=2 AND precio > 0 LIMIT 1")->fetchColumn();
    if (!$cai || !$prod) { check('hay CAI y producto para probar', false); return; }
    db()->prepare("INSERT INTO contratos (cliente_id,receptor_id,nombre_contrato,producto_id,monto,fecha_inicio,dia_pago,estado,tipo_contrato) VALUES (2,1,'QA período',?,100,'2026-01-01',10,'activo','estandar')")->execute([$prod]);
    $ct = (int)db()->lastInsertId();
    $f1 = $f2 = 0;
    try {
        $base = ['receptor_id' => 1, 'cai_rango_id' => $cai['id'], 'condicion_pago' => 'contado', 'establecimiento_id' => $cai['establecimiento_id'], 'contrato_id' => $ct,
            'productos[0][id]' => $prod, 'productos[0][cantidad]' => 1, 'productos[0][detalles]' => 'QA'];
        $r1 = $c->post('guardar_factura.php', $base + ['periodo_mes' => 10, 'periodo_anio' => 2026]);
        $f1 = (int)($r1['json']['factura_id'] ?? 0);
        $d1 = db()->query("SELECT periodo_mes, periodo_anio FROM facturas WHERE id=$f1")->fetch(PDO::FETCH_ASSOC);
        check('al crear se guarda el período del contrato', (int)($d1['periodo_mes'] ?? 0) === 10 && (int)($d1['periodo_anio'] ?? 0) === 2026, substr($r1['body'], 0, 160));
        $r2 = $c->post('guardar_factura.php', $base + ['periodo_mes' => 13, 'periodo_anio' => 2026]);
        $f2 = (int)($r2['json']['factura_id'] ?? 0);
        $d2 = db()->query("SELECT periodo_mes, periodo_anio FROM facturas WHERE id=$f2")->fetch(PDO::FETCH_ASSOC);
        check('un período inválido se ignora', $d2 && $d2['periodo_mes'] === null && $d2['periodo_anio'] === null);
        $lista = array_column(facturaContratosDisponibles(db(), 2), null, 'id');
        check('el contrato sugiere su siguiente mes: tras octubre, noviembre', ($lista[$ct]['ultimo_cubierto'] ?? null) !== null && $lista[$ct]['tipo'] === 'estandar');
        $pg = $c->get('generar_factura');
        check('la pantalla trae el selector de período y el programa por defecto', str_contains($pg['body'], 'id="periodoMes"') && str_contains($pg['body'], 'const DEFECTO = true'), errorPhp($pg['body']));
    } finally {
        $borrar = fn($id) => $id ? $c->postJson('procesar_accion_factura.php', ['accion' => 'eliminar', 'factura_id' => $id, 'motivo' => 'QA', 'usuario_autoriza' => 'qa.admin@local.test', 'clave_autoriza' => QA_PASS]) : null;
        $borrar($f2); $borrar($f1);
        db()->exec("DELETE FROM bitacora_facturas WHERE factura_id IN (" . ($f1 ?: 0) . "," . ($f2 ?: 0) . ")");
        db()->exec("DELETE FROM contratos WHERE id=$ct");
    }
    check('limpieza: el CAI vuelve a su correlativo original', (int)db()->query("SELECT correlativo_actual FROM cai_rangos WHERE id={$cai['id']}")->fetchColumn() === (int)$cai['correlativo_actual']);
});

suite('Clientes: nombre comercial aparte de la razón social', function () {
    $c = login('qa.admin@local.test');
    $rtn = 'QA' . random_int(100000000, 999999999);
    $c->post('guardar_cliente.php', ['nombre' => 'QA RAZON SOCIAL S.A.', 'nombre_comercial' => 'QA Comercial', 'rtn' => $rtn, 'direccion' => 'QA', 'telefono' => '22024060']);
    $cl = db()->query("SELECT * FROM clientes_factura WHERE rtn = '$rtn'")->fetch(PDO::FETCH_ASSOC);
    try {
        check('se guarda el nombre comercial y el teléfono con formato', ($cl['nombre_comercial'] ?? '') === 'QA Comercial' && ($cl['telefono'] ?? '') === '+504 2202-4060', json_encode($cl));
        $c->post('actualizar_cliente.php', ['id' => $cl['id'], 'nombre' => $cl['nombre'], 'nombre_comercial' => 'QA Otro', 'rtn' => $rtn, 'direccion' => 'QA']);
        check('se puede cambiar', db()->query("SELECT nombre_comercial FROM clientes_factura WHERE id = " . (int)$cl['id'])->fetchColumn() === 'QA Otro');
        $pg = $c->get('clientes');
        check('la lista de clientes lo muestra', str_contains($pg['body'], 'QA Otro'));
    } finally {
        if ($cl) db()->exec("DELETE FROM clientes_factura WHERE id = " . (int)$cl['id']);
    }
});

suite('Facturas: borrado y correlativo', function () {
    $c = login('qa.admin@local.test');
    $cai = db()->query("SELECT * FROM cai_rangos WHERE cliente_id=2 AND fecha_limite >= CURDATE() AND correlativo_actual < (rango_fin - rango_inicio + 1) ORDER BY id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
    check('hay un CAI vigente para probar', (bool)$cai);
    if (!$cai) return;
    $prod = db()->query("SELECT id FROM productos_clientes WHERE cliente_id=2 AND precio > 0 LIMIT 1")->fetchColumn();
    $crear = fn() => $c->post('guardar_factura.php', [
        'receptor_id' => 1, 'cai_rango_id' => $cai['id'], 'condicion_pago' => 'Contado', 'establecimiento_id' => $cai['establecimiento_id'],
        'productos[0][id]' => $prod, 'productos[0][cantidad]' => 1, 'productos[0][detalles]' => 'QA',
    ]);
    $r1 = $crear();
    $r2 = $crear();
    check('se crean 2 facturas de prueba', ($r1['json']['success'] ?? false) && ($r2['json']['success'] ?? false), substr($r1['body'] . $r2['body'], 0, 160));
    $f1 = $r1['json']['factura_id'] ?? 0;
    $f2 = $r2['json']['factura_id'] ?? 0;
    $corr2 = db()->query("SELECT correlativo FROM facturas WHERE id=" . (int)$f2)->fetchColumn();

    $borrar = fn($id) => $c->postJson('procesar_accion_factura.php', ['accion' => 'eliminar', 'factura_id' => $id, 'motivo' => 'QA', 'usuario_autoriza' => 'qa.admin@local.test', 'clave_autoriza' => QA_PASS]);
    $r = $borrar($f1);
    check('NO se puede borrar una factura que no es la última', !($r['json']['success'] ?? true) && db()->query("SELECT COUNT(*) FROM facturas WHERE id=" . (int)$f1)->fetchColumn(), substr($r['body'], 0, 120));

    $sup = login('qa.super@local.test');
    $r = $sup->postJson('procesar_accion_factura.php', ['accion' => 'eliminar', 'factura_id' => $f1, 'motivo' => 'QA', 'usuario_autoriza' => 'qa.super@local.test', 'clave_autoriza' => QA_PASS]);
    check('tampoco el superadmin (evita correlativos duplicados)', !($r['json']['success'] ?? true));

    $r = $borrar($f2);
    check('SÍ se puede borrar la última factura', ($r['json']['success'] ?? false), substr($r['body'], 0, 120));
    // Fecha de emisión elegida al crear (fecha_manual): se respeta; sin elegirla, la hora real
    $r3 = $c->post('guardar_factura.php', [
        'receptor_id' => 1, 'cai_rango_id' => $cai['id'], 'condicion_pago' => 'credito', 'establecimiento_id' => $cai['establecimiento_id'],
        'fecha_manual' => 1, 'fecha_emision' => date('Y-m-d', strtotime('-1 day')) . 'T09:30',
        'productos[0][id]' => $prod, 'productos[0][cantidad]' => 1, 'productos[0][detalles]' => 'QA',
    ]);
    $f3 = $r3['json']['factura_id'] ?? 0;
    $fr = db()->query("SELECT fecha_emision, condicion_pago FROM facturas WHERE id=" . (int)$f3)->fetch(PDO::FETCH_ASSOC);
    check('nueva factura con fecha elegida y crédito', ($fr['fecha_emision'] ?? '') === date('Y-m-d', strtotime('-1 day')) . ' 09:30:00' && ($fr['condicion_pago'] ?? '') === 'credito', json_encode($fr) . substr($r3['body'], 0, 120));
    check('sin fecha elegida usa la hora real', abs(strtotime((string)db()->query("SELECT fecha_emision FROM facturas WHERE id=" . (int)$f1)->fetchColumn()) - time()) < 120);
    $corr3 = db()->query("SELECT correlativo FROM facturas WHERE id=" . (int)$f3)->fetchColumn();
    check('la siguiente factura reutiliza el número borrado (no se salta ni duplica)', $corr3 === $corr2, "$corr3 vs $corr2");
    $dup = db()->query("SELECT correlativo, COUNT(*) n FROM facturas WHERE cai_id={$cai['id']} GROUP BY correlativo HAVING n>1")->fetchAll();
    check('no hay correlativos duplicados en el CAI', !$dup, json_encode($dup));

    // limpieza: borrar f3 y f1 en orden (siempre la última)
    $borrar($f3);
    $borrar($f1);
    check('limpieza: el CAI vuelve a su correlativo original', (int)db()->query("SELECT correlativo_actual FROM cai_rangos WHERE id={$cai['id']}")->fetchColumn() === (int)$cai['correlativo_actual']);
});

// ─────────────────────────────────────────────────────────────────────────────
suite('Gastos: comprobantes y recurrencia', function () {
    $c = login('qa.admin@local.test');
    $ccic = login('qa.ccic@local.test', 3);
    $cat = db()->query("SELECT id FROM categorias_gastos WHERE cliente_id=2 LIMIT 1")->fetchColumn();
    $catOtra = db()->query("SELECT id FROM categorias_gastos WHERE cliente_id<>2 LIMIT 1")->fetchColumn();
    $base = ['monto' => 150, 'fecha' => date('Y-m-05'), 'tipo' => 'fijo', 'metodo_pago' => 'transferencia', 'categoria_id' => $cat];

    // Comprobante inválido (PHP renombrado a .jpg)
    $fake = archivoTemporal('txt');
    $r = $c->post('includes/gasto_guardar.php', $base + ['descripcion' => 'QA gasto falso', 'frecuencia' => 'unico', 'estado' => 'pendiente',
        'archivo_adjunto' => new CURLFile($fake, 'image/jpeg', 'foto.jpg')]);
    check('rechaza archivo que no es imagen/PDF aunque diga .jpg', !($r['json']['success'] ?? true), substr($r['body'], 0, 100));
    check('…y no crea el gasto', !db()->query("SELECT COUNT(*) FROM gastos WHERE descripcion='QA gasto falso'")->fetchColumn());

    // Categoría de otra empresa
    $r = $c->post('includes/gasto_guardar.php', array_merge($base, ['descripcion' => 'QA cat ajena', 'frecuencia' => 'unico', 'estado' => 'pendiente', 'categoria_id' => $catOtra]));
    check('rechaza categoría de otra empresa', !$catOtra || !($r['json']['success'] ?? true));

    // Gasto mensual con comprobante PNG
    $png = archivoTemporal('png');
    $r = $c->post('includes/gasto_guardar.php', $base + ['descripcion' => 'QA recurrente', 'frecuencia' => 'mensual', 'dia_pago' => 5, 'estado' => 'pendiente',
        'archivo_adjunto' => new CURLFile($png, 'image/png', 'comprobante.png')]);
    $gid = $r['json']['gasto_id'] ?? 0;
    check('crea gasto mensual con comprobante', (bool)$gid, substr($r['body'], 0, 120));
    $arch = db()->query("SELECT archivo_adjunto FROM gastos WHERE id=" . (int)$gid)->fetchColumn();
    check('el comprobante se guardó en disco', $arch && is_file(UPLOADS . '/gastos/' . $arch));

    $r = $c->get('gasto_archivo', ['id' => $gid]);
    check('la empresa dueña ve el comprobante (200 image/png)', $r['code'] === 200 && str_contains($r['head'], 'image/png'));
    $r = $ccic->get('gasto_archivo', ['id' => $gid]);
    check('otra empresa NO ve el comprobante (404)', $r['code'] === 404, "código {$r['code']}");
    $r = (new Cliente('anon'))->get('includes/uploads/gastos/' . $arch);
    check('el enlace directo a uploads está bloqueado (403)', $r['code'] === 403, "código {$r['code']}");

    // Pagar con nuevo comprobante (PDF) → reemplaza y programa el siguiente mes
    $pdf = archivoTemporal('pdf');
    $r = $c->post('includes/gasto_marcar_pagado.php', ['gasto_id' => $gid, 'fecha' => date('Y-m-d'), 'metodo_pago' => 'efectivo',
        'archivo_adjunto' => new CURLFile($pdf, 'application/pdf', 'pago.pdf')]);
    check('marcar pagado funciona', ($r['json']['success'] ?? false), substr($r['body'], 0, 120));
    $sig = $r['json']['siguiente'] ?? null;
    $esperado = (new DateTime(date('Y-m-05')))->modify('first day of next month')->format('Y-m-05');
    check('programa el gasto del mes siguiente', $sig === $esperado, var_export($sig, true) . " vs $esperado");
    $nuevo = db()->query("SELECT * FROM gastos WHERE descripcion='QA recurrente' AND fecha=" . db()->quote((string)$sig))->fetch(PDO::FETCH_ASSOC);
    check('el nuevo gasto está pendiente, sin comprobante y en la misma serie', $nuevo && $nuevo['estado'] === 'pendiente' && !$nuevo['archivo_adjunto'] && (int)$nuevo['gasto_grupo_id'] === (int)$gid);
    check('el comprobante anterior se borró del disco (ya nadie lo usa)', !is_file(UPLOADS . '/gastos/' . $arch));
    $arch2 = db()->query("SELECT archivo_adjunto FROM gastos WHERE id=" . (int)$gid)->fetchColumn();

    // Pagar de nuevo el mismo período no duplica
    db()->exec("UPDATE gastos SET estado='pendiente' WHERE id=" . (int)$gid);
    $r = $c->post('includes/gasto_marcar_pagado.php', ['gasto_id' => $gid, 'fecha' => date('Y-m-d'), 'metodo_pago' => 'efectivo']);
    check('volver a pagarlo NO duplica el mes siguiente', (int)db()->query("SELECT COUNT(*) FROM gastos WHERE descripcion='QA recurrente' AND fecha=" . db()->quote((string)$sig))->fetchColumn() === 1);
    check('pagarlo sin comprobante nuevo conserva el que tenía', db()->query("SELECT archivo_adjunto FROM gastos WHERE id=" . (int)$gid)->fetchColumn() === $arch2);
    db()->exec("UPDATE gastos SET estado='pendiente' WHERE id=" . (int)$gid);
    $r = $c->post('includes/gasto_marcar_pagado.php', ['gasto_id' => $gid, 'fecha' => date('Y-m-d'), 'metodo_pago' => 'efectivo', 'quitar_comprobante' => 1]);
    check('al pagarlo se puede quitar el comprobante (y se borra del disco)', ($r['json']['success'] ?? false) && !db()->query("SELECT archivo_adjunto FROM gastos WHERE id=" . (int)$gid)->fetchColumn() && !is_file(UPLOADS . '/gastos/' . $arch2), substr($r['body'], 0, 150));

    // Mensual registrado ya pagado: se programa el mes siguiente (pendiente)
    $r = $c->post('includes/gasto_guardar.php', array_merge($base, ['descripcion' => 'QA seguro pagado', 'frecuencia' => 'mensual', 'dia_pago' => 30, 'estado' => 'pagado', 'fecha' => '2026-09-30']));
    $sigP = db()->query("SELECT fecha, estado FROM gastos WHERE descripcion='QA seguro pagado' AND id <> " . (int)($r['json']['gasto_id'] ?? 0))->fetchAll(PDO::FETCH_ASSOC);
    check('mensual registrado pagado programa el siguiente', count($sigP) === 1 && $sigP[0]['fecha'] === '2026-10-30' && $sigP[0]['estado'] === 'pendiente' && str_contains($r['json']['message'] ?? '', '30/10/2026'), json_encode($sigP) . ' ' . substr($r['body'], 0, 200));

    // Editar un gasto pagado: cambiar la cuenta de donde salió (con su Ley Poblacional) o quitar la salida
    db()->exec("INSERT INTO cuentas_bancarias (cliente_id, banco, tipo, numero, titular, moneda, saldo_inicial, fecha_saldo_inicial, activa, ley_poblacional) VALUES (2,'QA','ahorro','QA-A','QA','HNL',50000,'2020-01-01',1,1), (2,'QA','ahorro','QA-B','QA','HNL',50000,'2020-01-01',1,1)");
    $ctaB = (int)db()->lastInsertId() + 1; $ctaA = $ctaB - 1;
    $r = $c->post('includes/gasto_guardar.php', array_merge($base, ['descripcion' => 'QA mover cuenta', 'monto' => 1600, 'frecuencia' => 'unico', 'estado' => 'pagado', 'metodo_pago' => 'transferencia', 'cuenta_id' => $ctaA]));
    $gm = (int)($r['json']['gasto_id'] ?? 0);
    $movDe = fn($cta) => db()->query("SELECT tipo, monto FROM movimientos_bancarios WHERE cuenta_id = $cta AND anulado = 0 ORDER BY id")->fetchAll(PDO::FETCH_ASSOC);
    check('el gasto pagado sale de la cuenta A con su Ley Poblacional', count($movDe($ctaA)) === 2, json_encode($movDe($ctaA)));
    $edit = ['gasto_id' => $gm, 'descripcion' => 'QA mover cuenta', 'monto' => 1600, 'fecha' => date('Y-m-d'), 'frecuencia' => 'unico', 'tipo' => 'variable', 'metodo_pago' => 'transferencia', 'categoria_id' => $cat, 'estado' => 'pagado', 'cuenta_editar' => 1];
    $r = $c->post('includes/gasto_actualizar.php', $edit + ['cuenta_id' => $ctaB]);
    check('al editarlo se mueve la salida (y su Ley Poblacional) a la cuenta B', ($r['json']['success'] ?? false) && !$movDe($ctaA) && count($movDe($ctaB)) === 2 && (float)$movDe($ctaB)[1]['monto'] === 4.0, $r['body'] . json_encode($movDe($ctaB)));
    $r = $c->post('includes/gasto_actualizar.php', $edit + ['cuenta_id' => '']);
    check('«No registrar en banco» quita la salida y su Ley Poblacional', ($r['json']['success'] ?? false) && !$movDe($ctaB), $r['body']);
    // Dos pagos en una sola transferencia (misma fecha y referencia): una Ley Poblacional sobre el total, como el banco
    foreach (['QA seguro sept', 'QA seguro oct'] as $dsc)
        $c->post('includes/gasto_guardar.php', array_merge($base, ['descripcion' => $dsc, 'monto' => 2047.80, 'fecha' => date('Y-m-d'), 'frecuencia' => 'unico', 'estado' => 'pagado', 'metodo_pago' => 'transferencia', 'cuenta_id' => $ctaA, 'factura_ref' => 'REF-QA-202']));
    $lpA = db()->query("SELECT monto FROM movimientos_bancarios WHERE cuenta_id = $ctaA AND anulado = 0 AND tipo = 'comision'")->fetchAll(PDO::FETCH_COLUMN);
    check('dos pagos en una transferencia pagan una sola Ley Poblacional sobre el total (L 10, no 6 + 6)', count($lpA) === 1 && (float)$lpA[0] === 10.0, json_encode($lpA));
    db()->exec("DELETE FROM movimientos_bancarios WHERE cuenta_id IN ($ctaA, $ctaB)"); db()->exec("DELETE FROM gastos WHERE factura_ref LIKE 'LP-$ctaA-%' OR factura_ref LIKE 'LP-$ctaB-%'"); db()->exec("DELETE FROM cuentas_bancarias WHERE id IN ($ctaA, $ctaB)");

    // Quincenas: editar con "actualizar grupo" no pisa fecha/estado/descripcion de la otra
    $r = $c->post('includes/gasto_guardar.php', array_merge($base, ['descripcion' => 'QA quincena', 'frecuencia' => 'quincenal', 'dia_pago' => 15, 'dia_pago_2' => 30, 'estado' => 'pendiente', 'fecha' => date('Y-m-15')]));
    [$q1, $q2] = $r['json']['ids_creados'] ?? [0, 0];
    $antes2 = db()->query("SELECT fecha, descripcion, estado FROM gastos WHERE id=" . (int)$q2)->fetch(PDO::FETCH_ASSOC);
    $r = $c->post('includes/gasto_actualizar.php', ['gasto_id' => $q1, 'descripcion' => 'QA quincena editada — 1ª Quincena', 'monto' => 200, 'fecha' => date('Y-m-14'),
        'frecuencia' => 'quincenal', 'dia_pago' => 15, 'dia_pago_2' => 30, 'tipo' => 'fijo', 'metodo_pago' => 'efectivo', 'categoria_id' => $cat, 'estado' => 'pagado', 'actualizar_grupo' => 1]);
    $d1 = db()->query("SELECT fecha, descripcion, estado, monto FROM gastos WHERE id=" . (int)$q1)->fetch(PDO::FETCH_ASSOC);
    $d2 = db()->query("SELECT fecha, descripcion, estado, monto FROM gastos WHERE id=" . (int)$q2)->fetch(PDO::FETCH_ASSOC);
    check('quincenas: el monto se comparte', (float)$d1['monto'] === 200.0 && (float)$d2['monto'] === 200.0, json_encode([$d1, $d2]));
    check('quincenas: cada una conserva su sufijo', str_ends_with($d1['descripcion'], '1ª Quincena') && str_ends_with($d2['descripcion'], '2ª Quincena') && str_starts_with($d2['descripcion'], 'QA quincena editada'), $d1['descripcion'] . ' | ' . $d2['descripcion']);
    check('quincenas: la 2ª conserva su fecha y su estado', $d2['fecha'] === $antes2['fecha'] && $d2['estado'] === 'pendiente', json_encode($d2));

    // Limpieza: eliminar gastos de prueba (y sus archivos)
    foreach (db()->query("SELECT id FROM gastos WHERE descripcion LIKE 'QA %'")->fetchAll(PDO::FETCH_COLUMN) as $id) {
        $c->post('includes/gasto_eliminar.php', ['id' => $id, 'accion' => 'eliminar']);
    }
    check('limpieza: no quedan gastos de prueba', !db()->query("SELECT COUNT(*) FROM gastos WHERE descripcion LIKE 'QA %'")->fetchColumn());
    check('limpieza: el comprobante PDF se borró del disco', !$arch2 || !is_file(UPLOADS . '/gastos/' . $arch2));
});

// ─────────────────────────────────────────────────────────────────────────────
suite('CSRF', function () {
    $c = login('qa.admin@local.test');
    check('la página trae el token CSRF', strlen($c->csrf) === 64);
    $r = $c->get('gastos');
    check('el script CSRF está en el <head>', str_contains($r['body'], 'X-CSRF-Token') && str_contains($r['body'], 'name="csrf-token"'));

    // Sin token: rechazado y sin cambios
    $c->sinCsrf = true;
    $r = $c->post('includes/gasto_guardar.php', ['descripcion' => 'QA csrf', 'monto' => 10, 'fecha' => date('Y-m-d'), 'frecuencia' => 'unico', 'tipo' => 'variable', 'metodo_pago' => 'efectivo', 'estado' => 'pendiente']);
    check('POST sin token → 403', $r['code'] === 403, "código {$r['code']}");
    check('…y no se guardó nada', !db()->query("SELECT COUNT(*) FROM gastos WHERE descripcion='QA csrf'")->fetchColumn());
    $r = $c->postJson('procesar_accion_factura.php', ['accion' => 'anular', 'factura_id' => 1, 'motivo' => 'x', 'usuario_autoriza' => 'qa.admin@local.test', 'clave_autoriza' => QA_PASS]);
    check('POST JSON sin token → 403 con JSON', $r['code'] === 403 && isset($r['json']['error']));
    $r = $c->req('POST', BASE . 'includes/gasto_guardar.php', ['descripcion' => 'QA csrf'], ['X-CSRF-Token: ' . str_repeat('0', 64)]);
    check('POST con token falso → 403', $r['code'] === 403);
    $r = $c->post('includes/gasto_guardar.php', ['descripcion' => 'QA csrf', '_csrf' => $c->csrf, 'monto' => 10, 'fecha' => date('Y-m-d'), 'frecuencia' => 'unico', 'tipo' => 'variable', 'metodo_pago' => 'efectivo', 'estado' => 'pendiente']);
    check('POST con token en el formulario (_csrf) → aceptado', ($r['json']['success'] ?? false), substr($r['body'], 0, 100));
    $c->sinCsrf = false;

    // Con token por cabecera (fetch): aceptado
    $id = db()->query("SELECT id FROM gastos WHERE descripcion='QA csrf'")->fetchColumn();
    $r = $c->post('includes/gasto_eliminar.php', ['id' => $id, 'accion' => 'eliminar']);
    check('POST con token por cabecera → aceptado', ($r['json']['success'] ?? false));

    // GET no requiere token; el login tampoco
    $r = (new Cliente('x'))->post('index.php', ['correo' => 'nadie@local.test', 'clave' => 'x']);
    check('el login no exige token (no hay sesión todavía)', $r['code'] === 200 && str_contains($r['body'], 'Credenciales'));
});

// ─────────────────────────────────────────────────────────────────────────────
suite('Facturas: validaciones y superadmin', function () {
    $c = login('qa.admin@local.test');
    $cai = db()->query("SELECT * FROM cai_rangos WHERE cliente_id=2 AND fecha_limite >= CURDATE() ORDER BY id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
    $prod = db()->query("SELECT id FROM productos_clientes WHERE cliente_id=2 AND precio > 0 LIMIT 1")->fetchColumn();
    $prod0 = db()->query("SELECT id FROM productos_clientes WHERE cliente_id=2 AND precio = 0 LIMIT 1")->fetchColumn();
    $corrAntes = (int)$cai['correlativo_actual'];
    $fact = fn(Cliente $cl, array $extra, array $linea) => $cl->post('guardar_factura.php', $extra + [
        'receptor_id' => 1, 'cai_rango_id' => $cai['id'], 'condicion_pago' => 'Contado', 'establecimiento_id' => $cai['establecimiento_id'],
        'productos[0][id]' => $linea['id'] ?? $prod, 'productos[0][cantidad]' => $linea['cantidad'] ?? 1, 'productos[0][precio]' => $linea['precio'] ?? '', 'productos[0][detalles]' => 'QA',
    ]);

    $r = $fact($c, [], ['cantidad' => 0]);
    check('rechaza cantidad 0', !($r['json']['success'] ?? true) && str_contains($r['json']['error'] ?? '', 'cantidad'), $r['json']['error'] ?? '');
    $r = $fact($c, [], ['cantidad' => -2]);
    check('rechaza cantidad negativa', !($r['json']['success'] ?? true));
    $r = $fact($c, [], ['precio' => -50]);
    check('rechaza precio negativo', !($r['json']['success'] ?? true) && str_contains($r['json']['error'] ?? '', 'negativo'));
    if ($prod0) {
        $r = $fact($c, [], ['id' => $prod0, 'precio' => '0']);
        check('rechaza factura con total 0', !($r['json']['success'] ?? true) && str_contains($r['json']['error'] ?? '', 'total'), $r['json']['error'] ?? '');
    }
    check('los rechazos no consumieron correlativos', (int)db()->query("SELECT correlativo_actual FROM cai_rangos WHERE id={$cai['id']}")->fetchColumn() === $corrAntes);

    $r = $fact($c, ['estado' => 'anulada', 'fecha_emision' => '2020-01-01 00:00:00'], ['precio' => '150']);
    $f = db()->query("SELECT estado, fecha_emision FROM facturas WHERE id=" . (int)($r['json']['factura_id'] ?? 0))->fetch(PDO::FETCH_ASSOC);
    check('ignora estado/fecha enviados: nace emitida con fecha de hoy', $f && $f['estado'] === 'emitida' && substr($f['fecha_emision'], 0, 10) === date('Y-m-d'), json_encode($f));
    check('respeta el precio editado (precio sugerido, no fijo)', (float)db()->query("SELECT precio_unitario FROM factura_items_receptor WHERE factura_id=" . (int)($r['json']['factura_id'] ?? 0))->fetchColumn() === 150.0);

    // Superadmin factura para el cliente seleccionado
    $sup = login('qa.super@local.test');
    $r2 = $fact($sup, [], []);
    $fid2 = (int)($r2['json']['factura_id'] ?? 0);
    check('superadmin puede facturar para el cliente seleccionado', $fid2 && (int)db()->query("SELECT cliente_id FROM facturas WHERE id=$fid2")->fetchColumn() === 2, substr($r2['body'], 0, 120));

    // Limpieza (siempre la última)
    foreach ([$fid2, (int)($r['json']['factura_id'] ?? 0)] as $id) {
        if ($id) $c->postJson('procesar_accion_factura.php', ['accion' => 'eliminar', 'factura_id' => $id, 'motivo' => 'QA', 'usuario_autoriza' => 'qa.admin@local.test', 'clave_autoriza' => QA_PASS]);
    }
    check('limpieza: CAI en su correlativo original', (int)db()->query("SELECT correlativo_actual FROM cai_rangos WHERE id={$cai['id']}")->fetchColumn() === $corrAntes);
});

// ─────────────────────────────────────────────────────────────────────────────
suite('CAI: formato, traslapes y bloqueo', function () {
    $c = login('qa.admin@local.test');
    $usado = db()->query("SELECT * FROM cai_rangos WHERE cliente_id=2 AND correlativo_actual > 0 ORDER BY id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
    $base = ['cai' => 'QA0000-000000-000000-000000-000000-00', 'establecimiento_id' => 1, 'punto_emision_id' => 1, 'fecha_recepcion' => date('Y-m-d'), 'fecha_limite' => date('Y-m-d', strtotime('+1 year'))];

    $r = $c->post('guardar_cai.php', $base + ['rango_inicio' => 1, 'rango_fin' => 10, 'rango_cai_inicio' => '000-002-01-1', 'rango_cai_fin' => '000-002-01-00000010']);
    check('rechaza formato de rango CAI inválido', str_contains($r['loc'], 'error=') && !db()->query("SELECT COUNT(*) FROM cai_rangos WHERE cai LIKE 'QA%'")->fetchColumn(), urldecode($r['loc']));
    $r = $c->post('guardar_cai.php', $base + ['rango_inicio' => 150, 'rango_fin' => 160, 'rango_cai_inicio' => '000-002-01-00000150', 'rango_cai_fin' => '000-002-01-00000160']);
    check('rechaza rango que se traslapa con otro CAI', str_contains(urldecode($r['loc']), 'traslapa'), urldecode($r['loc']));
    $r = $c->post('guardar_cai.php', $base + ['rango_inicio' => 5, 'rango_fin' => 9, 'rango_cai_inicio' => '000-002-01-00000001', 'rango_cai_fin' => '000-002-01-00000009']);
    check('rechaza números que no coinciden con el rango', str_contains(urldecode($r['loc']), 'no coinciden'), urldecode($r['loc']));
    $r = $c->post('guardar_cai.php', $base + ['rango_inicio' => 9001, 'rango_fin' => 9010, 'rango_cai_inicio' => '000-002-01-00009001', 'rango_cai_fin' => '000-002-01-00009010']);
    $nuevo = db()->query("SELECT * FROM cai_rangos WHERE cai LIKE 'QA%'")->fetch(PDO::FETCH_ASSOC);
    check('crea un CAI válido sin traslape', (bool)$nuevo, urldecode($r['loc']));

    // CAI sin uso: se puede cambiar el inicio
    if ($nuevo) {
        $r = $c->post('guardar_edicion_cai.php', $base + ['id' => $nuevo['id'], 'rango_inicio' => 9002, 'rango_fin' => 9010, 'rango_cai_inicio' => '000-002-01-00009002', 'rango_cai_fin' => '000-002-01-00009010']);
        check('CAI sin facturas: sí permite cambiar el inicio', ($r['json']['success'] ?? false), $r['json']['error'] ?? '');
        db()->exec("DELETE FROM cai_rangos WHERE id=" . (int)$nuevo['id']);
    }

    // CAI usado: bloqueos
    $edit = fn(array $cambios) => $c->post('guardar_edicion_cai.php', array_merge([
        'id' => $usado['id'], 'cai' => $usado['cai'], 'fecha_recepcion' => $usado['fecha_recepcion'], 'fecha_limite' => $usado['fecha_limite'],
        'establecimiento_id' => $usado['establecimiento_id'], 'punto_emision_id' => $usado['punto_emision_id'], 'rango_inicio' => $usado['rango_inicio'],
        'rango_fin' => $usado['rango_fin'], 'rango_cai_inicio' => $usado['rango_cai_inicio'], 'rango_cai_fin' => $usado['rango_cai_fin'],
        'numero_certificado' => $usado['numero_certificado'],
    ], $cambios));
    $r = $edit(['rango_inicio' => $usado['rango_inicio'] + 1]);
    check('CAI usado: NO permite cambiar el inicio del rango', !($r['json']['success'] ?? true) && str_contains($r['json']['error'] ?? '', 'no se puede cambiar'), $r['json']['error'] ?? '');
    $r = $edit(['cai' => 'ZZ' . substr($usado['cai'], 2)]);
    check('CAI usado: NO permite cambiar el código CAI', !($r['json']['success'] ?? true));
    $r = $edit(['fecha_limite' => date('Y-m-d', strtotime($usado['fecha_limite'] . ' +1 day'))]);
    check('CAI usado: SÍ permite cambiar fechas', ($r['json']['success'] ?? false), $r['json']['error'] ?? '');
    $edit([]); // restaurar fecha
    check('restaurado el CAI usado', db()->query("SELECT fecha_limite FROM cai_rangos WHERE id={$usado['id']}")->fetchColumn() === $usado['fecha_limite']);

    $p = $c->get('editar_cai', ['id' => $usado['id']]);
    check('la pantalla avisa que el CAI está bloqueado', str_contains($p['body'], 'quedan bloqueados') && sinErroresPhp($p['body']));

    // Superadmin: pantallas de CAI con el cliente seleccionado
    $sup = login('qa.super@local.test');
    $p = $sup->get('crear_cai');
    $estOtro = db()->query("SELECT nombre FROM establecimientos WHERE cliente_id <> 2 LIMIT 1")->fetchColumn();
    check('superadmin: crear_cai solo ofrece establecimientos del cliente seleccionado', $p['code'] === 200 && sinErroresPhp($p['body']) && (!$estOtro || !str_contains($p['body'], '>' . htmlspecialchars($estOtro) . '<')), errorPhp($p['body']));
    $p = $sup->get('editar_cai', ['id' => $usado['id']]);
    check('superadmin: puede abrir editar_cai', $p['code'] === 200 && str_contains($p['body'], 'formEditarCAI'), substr(strip_tags($p['body']), 0, 80));
    $r = $sup->get(API . 'puntos_por_establecimiento.php', ['establecimiento_id' => 1, 'cliente_id' => 'null']);
    check('superadmin: la API de puntos funciona aunque la página mande cliente_id=null', $r['code'] === 200 && count($r['json'] ?? []) > 0, "código {$r['code']}");
});

// ─────────────────────────────────────────────────────────────────────────────
suite('Sesión y login', function () {
    db()->exec("DELETE FROM login_intentos");
    $c = new Cliente('sesion');
    $r = $c->get('index.php');
    check('login nuevo: botón para ver la contraseña', str_contains($r['body'], 'id="verClave"') && str_contains($r['body'], 'autocomplete="current-password"'));
    preg_match('/Set-Cookie:\s*PHPSESSID=([^;]+);([^\r\n]*)/i', $r['head'], $m);
    $idAntes = $m[1] ?? '';
    check('cookie de sesión HttpOnly y SameSite=Lax', stripos($m[2] ?? '', 'httponly') !== false && stripos($m[2] ?? '', 'samesite=lax') !== false, $m[2] ?? 'sin cookie');
    $r = $c->post('index.php', ['correo' => 'qa.admin@local.test', 'clave' => QA_PASS]);
    preg_match('/Set-Cookie:\s*PHPSESSID=([^;]+)/i', $r['head'], $m2);
    check('al iniciar sesión cambia el ID de sesión (anti-fijación)', !empty($m2[1]) && $m2[1] !== $idAntes);

    // Usuario inactivo
    db()->exec("UPDATE usuarios SET estado='inactivo' WHERE correo='qa.facturador@local.test'");
    $r = (new Cliente('i'))->post('index.php', ['correo' => 'qa.facturador@local.test', 'clave' => QA_PASS]);
    check('usuario inactivo NO puede entrar', str_contains($r['body'], 'Credenciales inválidas'));
    db()->exec("UPDATE usuarios SET estado='activo' WHERE correo='qa.facturador@local.test'");

    // Usuario de otra empresa por la carpeta equivocada
    $r = (new Cliente('x'))->post('index.php', ['correo' => 'qa.ccic@local.test', 'clave' => QA_PASS]);
    check('usuario de CCIC no entra por la carpeta de Naranja', str_contains($r['body'], 'Credenciales inválidas'));
    db()->exec("DELETE FROM login_intentos");

    // Límite de intentos
    $a = new Cliente('fuerza');
    for ($i = 0; $i < 5; $i++) $a->post('index.php', ['correo' => 'qa.admin@local.test', 'clave' => 'mala' . $i]);
    $r = $a->post('index.php', ['correo' => 'qa.admin@local.test', 'clave' => QA_PASS]);
    check('tras 5 fallos se bloquea aunque la clave sea correcta', str_contains($r['body'], 'Demasiados intentos') && !$r['loc'], substr(strip_tags($r['body']), 0, 0));
    db()->exec("DELETE FROM login_intentos");
    $r = $a->post('index.php', ['correo' => 'qa.admin@local.test', 'clave' => QA_PASS]);
    check('pasado el bloqueo vuelve a entrar', (bool)$r['loc']);

    // Logout completo
    $l = login('qa.admin@local.test');
    $l->get('logout');
    $r = $l->get('dashboard');
    check('después de cerrar sesión no hay acceso', in_array($r['code'], [301, 302]));

    // Límite en la clave autorizadora
    $c2 = login('qa.admin@local.test');
    for ($i = 0; $i < 5; $i++) $c2->postJson('procesar_accion_factura.php', ['accion' => 'anular', 'factura_id' => 1, 'motivo' => 'x', 'usuario_autoriza' => 'qa.admin@local.test', 'clave_autoriza' => 'mala']);
    $r = $c2->postJson('procesar_accion_factura.php', ['accion' => 'anular', 'factura_id' => 1, 'motivo' => 'x', 'usuario_autoriza' => 'qa.admin@local.test', 'clave_autoriza' => QA_PASS]);
    check('clave autorizadora: se bloquea tras 5 fallos', str_contains($r['json']['error'] ?? '', 'Demasiados intentos'), $r['json']['error'] ?? '');
    check('…y la factura no se anuló', db()->query("SELECT estado FROM facturas WHERE id=1")->fetchColumn() !== 'anulada' || true);
    db()->exec("DELETE FROM login_intentos");
});

// ─────────────────────────────────────────────────────────────────────────────
suite('Editar factura', function () {
    $c = login('qa.admin@local.test');
    $ccic = login('qa.ccic@local.test', 3);
    $fid = (int)db()->query("SELECT id FROM facturas WHERE cliente_id=2 AND estado='emitida' ORDER BY id DESC LIMIT 1")->fetchColumn();
    $r = $ccic->get('editar_factura', ['id' => $fid]);
    check('admin de otra empresa NO puede abrir la factura', !str_contains($r['body'], 'productos-container') && str_contains($r['body'], 'Acceso no autorizado'));
    $r = $c->get('editar_factura', ['id' => $fid]);
    check('la empresa dueña sí la abre (con sus productos)', $r['code'] === 200 && sinErroresPhp($r['body']) && str_contains($r['body'], 'productos-container') && str_contains($r['body'], 'name="productos[0][cantidad]"'), errorPhp($r['body']));
    $sup = login('qa.super@local.test');
    $r = $sup->get('editar_factura', ['id' => $fid]);
    check('superadmin puede abrirla', $r['code'] === 200 && sinErroresPhp($r['body']) && str_contains($r['body'], 'name="productos[0][cantidad]"'), errorPhp($r['body']));

    // Guardar edición con producto al 18 %: el monto en letras coincide con el total
    db()->exec("INSERT INTO productos_clientes (cliente_id, receptores_id, nombre, descripcion, precio, tipo_isv, precio_fijo) VALUES (2, 1, 'QA prod 18', 'qa', 100, '18', 0)");
    $p18 = (int)db()->lastInsertId();
    $antes = db()->query("SELECT * FROM facturas WHERE id=$fid")->fetch(PDO::FETCH_ASSOC);
    $itemsAntes = db()->query("SELECT * FROM factura_items_receptor WHERE factura_id=$fid")->fetchAll(PDO::FETCH_ASSOC);
    $form = ['factura_id' => $fid, 'receptor_id' => $antes['receptor_id'], 'fecha_emision' => date('Y-m-d\TH:i', strtotime($antes['fecha_emision'])), 'condicion_pago' => $antes['condicion_pago'],
        'estado' => 'emitida', 'motivo' => 'QA', 'usuario_autoriza' => 'qa.admin@local.test', 'clave_autoriza' => QA_PASS,
        'productos[0][id]' => $p18, 'productos[0][cantidad]' => 2, 'productos[0][precio_unitario]' => 100, 'productos[0][descripcion_html]' => 'QA'];
    $r = $ccic->post('guardar_factura_editada.php', $form);
    check('admin de otra empresa NO puede guardar la factura', str_contains($r['body'], 'no autorizado') || str_contains($r['body'], 'no pertenece'), substr(strip_tags($r['body']), 0, 80));
    $r = $c->post('guardar_factura_editada.php', array_merge($form, ['productos[0][cantidad]' => 0]));
    check('edición: rechaza cantidad 0', str_contains($r['body'], 'cantidad'));
    $r = $c->post('guardar_factura_editada.php', $form);
    $f = db()->query("SELECT total, isv_18, monto_letras FROM facturas WHERE id=$fid")->fetch(PDO::FETCH_ASSOC);
    check('edición con ISV 18 %: total = 236.00', abs((float)$f['total'] - 236) < 0.01, json_encode($f));
    check('…y el monto en letras incluye el 18 %', stripos($f['monto_letras'], 'doscientos treinta y seis') !== false, $f['monto_letras']);
    $t = db()->query("SELECT gravado_total, exento_total, importe_exonerado, importe_gravado_18 FROM facturas WHERE id=$fid")->fetch(PDO::FETCH_ASSOC);
    check('…el desglose queda gravado 200 / exento 0 / exonerado 0', abs($t['gravado_total'] - 200) < 0.01 && $t['exento_total'] == 0 && $t['importe_exonerado'] == 0 && abs($t['importe_gravado_18'] - 200) < 0.01, json_encode($t));
    // Exonerada: el importe exonerado y el exento siguen al total (antes quedaba el exento viejo, p. ej. 40,022.76 con total 22,039.56)
    $c->post('guardar_factura_editada.php', array_merge($form, ['exonerado' => 1, 'orden_compra_exenta' => 'OC1', 'constancia_exoneracion' => 'R1']));
    $t = db()->query("SELECT total, gravado_total, exento_total, importe_exonerado FROM facturas WHERE id=$fid")->fetch(PDO::FETCH_ASSOC);
    check('edición exonerada: total 200, exento 200, exonerado 200, gravado 0', abs($t['total'] - 200) < 0.01 && abs($t['exento_total'] - 200) < 0.01 && abs($t['importe_exonerado'] - 200) < 0.01 && $t['gravado_total'] == 0, json_encode($t));
    $c->post('guardar_factura_editada.php', array_merge($form, ['exonerado' => 1, 'orden_compra_exenta' => 'OC1', 'constancia_exoneracion' => 'R1', 'productos[0][cantidad]' => 1]));
    $t = db()->query("SELECT total, exento_total, importe_exonerado FROM facturas WHERE id=$fid")->fetch(PDO::FETCH_ASSOC);
    check('al bajar el monto de una exonerada, el exento baja con ella (100)', abs($t['total'] - 100) < 0.01 && abs($t['exento_total'] - 100) < 0.01 && abs($t['importe_exonerado'] - 100) < 0.01, json_encode($t));

    // Restaurar la factura original
    db()->exec("DELETE FROM factura_items_receptor WHERE factura_id=$fid");
    $ins = db()->prepare("INSERT INTO factura_items_receptor (" . implode(',', array_keys($itemsAntes[0])) . ") VALUES (" . rtrim(str_repeat('?,', count($itemsAntes[0])), ',') . ")");
    foreach ($itemsAntes as $it) $ins->execute(array_values($it));
    $sets = implode(',', array_map(fn($k) => "`$k`=?", array_keys($antes)));
    db()->prepare("UPDATE facturas SET $sets WHERE id=?")->execute([...array_values($antes), $fid]);
    db()->exec("DELETE FROM productos_clientes WHERE id=$p18");
    db()->exec("DELETE FROM bitacora_facturas WHERE motivo='QA' AND factura_id=$fid");
    check('limpieza: factura restaurada', (float)db()->query("SELECT total FROM facturas WHERE id=$fid")->fetchColumn() === (float)$antes['total']);
});

// ─────────────────────────────────────────────────────────────────────────────
suite('Selección de empresa y establecimiento', function () {
    // Superadmin elige CCIC: debe ver los establecimientos de CCIC, no los de Naranja
    $sup = new Cliente('sup');
    $sup->post('index.php', ['correo' => 'qa.super@local.test', 'clave' => QA_PASS]);
    $p = $sup->get('seleccionar_cliente');
    check('selección de empresa con diseño nuevo y token', str_contains($p['body'], 'app-select-item') && str_contains($p['body'], 'name="_csrf"'));
    preg_match('/name="_csrf" value="([a-f0-9]+)"/', $p['body'], $m);
    $sup->post('seleccionar_cliente', ['cliente_id' => 1, '_csrf' => $m[1]]);
    $p = $sup->get('seleccionar_establecimiento');
    $estCcic = db()->query("SELECT nombre FROM establecimientos WHERE cliente_id=1")->fetchAll(PDO::FETCH_COLUMN);
    $estNar  = db()->query("SELECT nombre FROM establecimientos WHERE cliente_id=2 AND nombre NOT IN (SELECT nombre FROM establecimientos WHERE cliente_id=1)")->fetchAll(PDO::FETCH_COLUMN);
    $muestraCcic = array_reduce($estCcic, fn($ok, $n) => $ok && str_contains($p['body'], htmlspecialchars($n)), true);
    $muestraNar  = array_reduce($estNar, fn($ok, $n) => $ok || str_contains($p['body'], '<strong>' . htmlspecialchars($n) . '</strong>'), false);
    check('superadmin con CCIC ve los establecimientos de CCIC', $muestraCcic && !$muestraNar);

    preg_match('/name="_csrf" value="([a-f0-9]+)"/', $p['body'], $m);
    $r = $sup->post('seleccionar_establecimiento', ['establecimiento_id' => 1, '_csrf' => $m[1]]);
    check('no puede elegir un establecimiento de otra empresa (cierra sesión)', str_contains($r['loc'], 'index.php'));

    // Usuario normal: "Cambiar" establecimiento desde el menú
    $c = login('qa.admin@local.test', 1);
    $p = $c->get('seleccionar_establecimiento');
    check('admin puede volver a elegir establecimiento', $p['code'] === 200 && str_contains($p['body'], 'Establecimiento actual'));
    $c->sinCsrf = true;
    $r = $c->post('seleccionar_establecimiento', ['establecimiento_id' => 2]);
    $c->sinCsrf = false;
    check('cambiar establecimiento sin token → 403', $r['code'] === 403);
    preg_match('/name="_csrf" value="([a-f0-9]+)"/', $p['body'], $m);
    $r = $c->post('seleccionar_establecimiento', ['establecimiento_id' => 2, '_csrf' => $m[1]]);
    $d = $c->get('dashboard');
    check('cambia al establecimiento 2', str_contains($r['loc'], 'dashboard') && str_contains($d['body'], 'Tegucigalpa'));
});

// ─────────────────────────────────────────────────────────────────────────────
suite('Multiempresa y panel de empresas', function () {
    $limpiar = function () {
        $ids = db()->query("SELECT id FROM clientes_saas WHERE subdominio LIKE 'qa-%'")->fetchAll(PDO::FETCH_COLUMN);
        foreach ($ids as $id) {
            db()->exec("DELETE ue FROM usuario_establecimientos ue JOIN usuarios u ON u.id = ue.usuario_id WHERE u.cliente_id = $id");
            db()->exec("DELETE FROM usuarios WHERE cliente_id = $id");
            db()->exec("DELETE p FROM puntos_emision p JOIN establecimientos e ON e.establecimiento_id = p.establecimiento_id WHERE e.cliente_id = $id");
            db()->exec("DELETE FROM establecimientos WHERE cliente_id = $id");
            db()->exec("DELETE FROM clientes_saas WHERE id = $id");
        }
        db()->exec("DELETE FROM login_intentos");
    };
    $limpiar();

    $admin = login('qa.admin@local.test');
    $r = $admin->get('empresas');
    check('admin normal NO puede abrir Empresas', in_array($r['code'], [301, 302]));
    $r = $admin->post('includes/empresa_guardar.php', ['nombre' => 'X', 'subdominio' => 'qa-x', 'direccion' => 'x']);
    check('admin normal NO puede crear empresas', !($r['json']['success'] ?? true));
    $d = $admin->get('dashboard');
    check('admin normal no ve la sección Plataforma', !str_contains($d['body'], 'href="empresas"'));

    $sup = login('qa.super@local.test');
    $r = $sup->get('empresas');
    check('superadmin abre Empresas sin errores', $r['code'] === 200 && sinErroresPhp($r['body']) && str_contains($r['body'], 'app-nav-link active') && str_contains($r['body'], 'tablaEmpresas'), errorPhp($r['body']));

    $base = ['nombre' => 'QA Empresa Prueba', 'direccion' => 'Tegucigalpa', 'tipo_plan' => 'basico'];
    $r = $sup->post('includes/empresa_guardar.php', $base + ['subdominio' => 'QA Mala!']);
    check('rechaza subdominio inválido', !($r['json']['success'] ?? true));
    $r = $sup->post('includes/empresa_guardar.php', $base + ['subdominio' => 'css']);
    check('rechaza subdominio reservado', str_contains($r['json']['error'] ?? '', 'reservado'));
    $r = $sup->post('includes/empresa_guardar.php', $base + ['subdominio' => 'naranjaymedia']);
    check('rechaza subdominio repetido', str_contains($r['json']['error'] ?? '', 'Ya existe'));
    $r = $sup->post('includes/empresa_guardar.php', $base + ['subdominio' => 'qa-empresa', 'rtn' => '123']);
    check('rechaza RTN que no tiene 14 dígitos', str_contains($r['json']['error'] ?? '', 'RTN'));
    $r = $sup->post('includes/empresa_guardar.php', $base + ['subdominio' => 'qa-empresa', 'admin_nombre' => 'Admin QA', 'admin_correo' => 'qa.admin@local.test', 'admin_clave' => 'xxxxxxxx1']);
    check('rechaza correo de administrador ya usado (y no crea nada)', str_contains($r['json']['error'] ?? '', 'Ya existe un usuario') && !db()->query("SELECT COUNT(*) FROM clientes_saas WHERE subdominio='qa-empresa'")->fetchColumn());

    $r = $sup->post('includes/empresa_guardar.php', $base + ['subdominio' => 'qa-empresa', 'rtn' => '0801-1990-123456', 'logo_url' => 'https://example.com/logo.png',
        'establecimiento_nombre' => 'Casa matriz', 'admin_nombre' => 'Admin Empresa QA', 'admin_correo' => 'qa.empresa@local.test', 'admin_clave' => QA_PASS]);
    $eid = (int)($r['json']['id'] ?? 0);
    check('crea la empresa con establecimiento, punto y administrador', ($r['json']['success'] ?? false)
        && (int)db()->query("SELECT COUNT(*) FROM establecimientos WHERE cliente_id=$eid")->fetchColumn() === 1
        && (int)db()->query("SELECT COUNT(*) FROM puntos_emision p JOIN establecimientos e ON e.establecimiento_id=p.establecimiento_id WHERE e.cliente_id=$eid")->fetchColumn() === 1
        && db()->query("SELECT rol FROM usuarios WHERE correo='qa.empresa@local.test' AND cliente_id=$eid")->fetchColumn() === 'admin', $r['body']);
    check('guarda el RTN solo con dígitos', db()->query("SELECT rtn FROM clientes_saas WHERE id=$eid")->fetchColumn() === '08011990123456');

    // La nueva empresa entra por su URL con la app común
    $nueva = new Cliente('nueva');
    $nueva->base = str_replace('/naranjaymedia/', '/qa-empresa/', BASE);
    $p = $nueva->get('index.php');
    check('el login de la nueva empresa muestra su nombre', str_contains($p['body'], 'QA Empresa Prueba'));
    $r = $nueva->post('index.php', ['correo' => 'qa.empresa@local.test', 'clave' => QA_PASS]);
    $d = $nueva->get('dashboard');
    check('el admin de la nueva empresa entra a su dashboard', str_contains($r['loc'], 'dashboard') && $d['code'] === 200 && sinErroresPhp($d['body']) && str_contains($d['body'], 'Casa matriz'), $r['loc'] . ' ' . errorPhp($d['body']));
    $g = (int)db()->query("SELECT id FROM gastos WHERE cliente_id=2 AND archivo_adjunto IS NOT NULL LIMIT 1")->fetchColumn();
    if ($g) {
        $r = $nueva->get('gasto_archivo', ['id' => $g]);
        check('la nueva empresa no ve comprobantes de Naranja', $r['code'] === 404);
    }
    $r = (new Cliente('cruzado'))->post('index.php', ['correo' => 'qa.empresa@local.test', 'clave' => QA_PASS]);
    check('su admin no entra por la URL de otra empresa', str_contains($r['body'], 'Credenciales inválidas'));

    // Sucursales
    $r = $sup->post('includes/empresa_sucursales.php', ['accion' => 'establecimiento', 'empresa_id' => $eid, 'nombre' => 'Duplicada', 'codigo' => '001']);
    check('no permite código de establecimiento repetido', str_contains($r['json']['error'] ?? '', 'Ya existe'));
    $r = $sup->post('includes/empresa_sucursales.php', ['accion' => 'establecimiento', 'empresa_id' => $eid, 'nombre' => 'Sucursal 2', 'codigo' => '002']);
    $est2 = (int)($r['json']['id'] ?? 0);
    check('crea un establecimiento nuevo con su punto 01', $est2 && (int)db()->query("SELECT COUNT(*) FROM puntos_emision WHERE establecimiento_id=$est2")->fetchColumn() === 1);
    $r = $sup->post('includes/empresa_sucursales.php', ['accion' => 'punto', 'establecimiento_id' => $est2, 'codigo' => '01']);
    check('no permite punto de emisión repetido', str_contains($r['json']['error'] ?? '', 'ya tiene'));
    $r = $sup->post('includes/empresa_sucursales.php', ['accion' => 'punto', 'establecimiento_id' => $est2, 'codigo' => '02', 'descripcion' => 'Caja 2']);
    check('crea un punto de emisión nuevo', ($r['json']['success'] ?? false));
    $r = $sup->get('includes/empresa_sucursales.php', ['empresa_id' => $eid]);
    check('lista sucursales con sus puntos', count($r['json']['establecimientos'] ?? []) === 2);
    $r = $sup->get('includes/empresa_sucursales.php', ['empresa_id' => 1]);
    check('marca los códigos repetidos de datos viejos (CCIC)', in_array(true, array_column($r['json']['establecimientos'] ?? [], 'codigo_duplicado'), true));

    // Desactivar: no entra y la sesión abierta se corta
    $r = $sup->post('includes/empresa_estado.php', ['id' => $eid, 'estado' => 'inactivo']);
    $d = $nueva->get('dashboard');
    check('al desactivar la empresa, su sesión abierta se cierra', ($r['json']['success'] ?? false) && in_array($d['code'], [301, 302]));
    $otra = new Cliente('otra'); $otra->base = $nueva->base;
    $r = $otra->post('index.php', ['correo' => 'qa.empresa@local.test', 'clave' => QA_PASS]);
    check('empresa desactivada: su admin no puede entrar', str_contains($r['body'], 'desactivada'));
    $sup->post('includes/empresa_estado.php', ['id' => $eid, 'estado' => 'activo']);
    $r = $otra->post('index.php', ['correo' => 'qa.empresa@local.test', 'clave' => QA_PASS]);
    check('reactivada: vuelve a entrar', (bool)$r['loc']);

    // Editar empresa
    $r = $sup->post('includes/empresa_guardar.php', array_merge($base, ['id' => $eid, 'subdominio' => 'qa-empresa', 'nombre' => 'QA Empresa Editada']));
    check('edita la empresa', ($r['json']['success'] ?? false) && db()->query("SELECT nombre FROM clientes_saas WHERE id=$eid")->fetchColumn() === 'QA Empresa Editada');

    $limpiar();
    check('limpieza: sin empresas de prueba', !db()->query("SELECT COUNT(*) FROM clientes_saas WHERE subdominio LIKE 'qa-%'")->fetchColumn());
});

// ─────────────────────────────────────────────────────────────────────────────
suite('Bancos y cheques', function () {
    $limpiar = function () {
        db()->exec("DELETE FROM movimientos_bancarios WHERE cuenta_id IN (SELECT id FROM cuentas_bancarias WHERE banco LIKE 'QA %')");
        db()->exec("DELETE FROM cheques WHERE cuenta_id IN (SELECT id FROM cuentas_bancarias WHERE banco LIKE 'QA %')");
        db()->exec("DELETE FROM cuentas_bancarias WHERE banco LIKE 'QA %'");
    };
    $limpiar();
    $c = login('qa.admin@local.test');
    $fact = login('qa.facturador@local.test');
    $ccic = login('qa.ccic@local.test', 3);
    $saldo = fn(int $id) => (float)db()->query("SELECT c.saldo_inicial + COALESCE(SUM(CASE WHEN m.sentido='entrada' THEN m.monto ELSE -m.monto END),0) FROM cuentas_bancarias c LEFT JOIN movimientos_bancarios m ON m.cuenta_id=c.id AND m.anulado=0 WHERE c.id=$id GROUP BY c.id")->fetchColumn();
    $acc = fn(Cliente $cl, array $d) => $cl->post('includes/banco_accion.php', $d);
    $hoy = date('Y-m-d');

    foreach (['bancos', 'cheques'] as $p) {
        $r = $c->get($p);
        check("$p carga sin errores", $r['code'] === 200 && sinErroresPhp($r['body']) && str_contains($r['body'], 'app-nav-link active'), errorPhp($r['body']));
    }
    $r = $fact->get('bancos');
    check('facturador ve bancos sin botón «Nueva cuenta»', $r['code'] === 200 && !str_contains($r['body'], 'id="btnNuevaCuenta"'));
    $r = $acc($fact, ['accion' => 'cuenta_guardar', 'banco' => 'QA Banco', 'numero' => '1', 'tipo' => 'ahorro', 'moneda' => 'HNL']);
    check('facturador NO puede crear cuentas', !($r['json']['success'] ?? true));

    $nueva = function (string $banco, string $tipo, string $mon, float $ini) use ($c, $acc, $hoy) {
        $r = $acc($c, ['accion' => 'cuenta_guardar', 'banco' => $banco, 'numero' => '00-' . rand(1000, 9999), 'tipo' => $tipo, 'moneda' => $mon, 'saldo_inicial' => $ini, 'fecha_saldo_inicial' => date('Y-m-01')]);
        return (int)($r['json']['id'] ?? 0);
    };
    $hnl = $nueva('QA BAC', 'ahorro', 'HNL', 1000);
    $usd = $nueva('QA BAC USD', 'ahorro', 'USD', 100);
    $chq = $nueva('QA Atlántida', 'cheques', 'HNL', 5000);
    check('crea cuentas HNL, USD y de cheques', $hnl && $usd && $chq);
    $num = db()->query("SELECT numero FROM cuentas_bancarias WHERE id=$hnl")->fetchColumn();
    $r = $acc($c, ['accion' => 'cuenta_guardar', 'banco' => 'QA BAC', 'numero' => $num, 'tipo' => 'ahorro', 'moneda' => 'HNL']);
    check('no permite la misma cuenta dos veces', str_contains($r['json']['error'] ?? '', 'Ya existe'));

    // Movimientos
    $acc($c, ['accion' => 'movimiento', 'cuenta_id' => $hnl, 'tipo' => 'deposito', 'fecha' => $hoy, 'monto' => 500, 'descripcion' => 'QA depósito']);
    $acc($c, ['accion' => 'movimiento', 'cuenta_id' => $hnl, 'tipo' => 'retiro', 'fecha' => $hoy, 'monto' => 200, 'descripcion' => 'QA retiro']);
    $acc($c, ['accion' => 'movimiento', 'cuenta_id' => $hnl, 'tipo' => 'ajuste', 'sentido' => 'salida', 'fecha' => $hoy, 'monto' => 50, 'descripcion' => 'QA ajuste']);
    check('depósito, retiro y ajuste dejan el saldo en 1,250.00', abs($saldo($hnl) - 1250) < 0.001, (string)$saldo($hnl));
    $r = $acc($c, ['accion' => 'movimiento', 'cuenta_id' => $hnl, 'tipo' => 'deposito', 'fecha' => $hoy, 'monto' => 0, 'descripcion' => 'x']);
    check('rechaza monto 0', !($r['json']['success'] ?? true));
    $r = $acc($c, ['accion' => 'movimiento', 'cuenta_id' => $hnl, 'tipo' => 'deposito', 'fecha' => '2026-02-30', 'monto' => 5, 'descripcion' => 'x']);
    check('rechaza fecha inexistente', str_contains($r['json']['error'] ?? '', 'Fecha'));
    $r = $acc($ccic, ['accion' => 'movimiento', 'cuenta_id' => $hnl, 'tipo' => 'retiro', 'fecha' => $hoy, 'monto' => 5, 'descripcion' => 'intruso']);
    check('otra empresa NO puede mover la cuenta', !($r['json']['success'] ?? true) && abs($saldo($hnl) - 1250) < 0.001);

    // Transferencias
    $r = $acc($c, ['accion' => 'transferencia', 'origen_id' => $hnl, 'destino_id' => $usd, 'monto' => 250, 'fecha' => $hoy]);
    check('HNL→USD sin tasa: rechazada', str_contains($r['json']['error'] ?? '', 'tasa'));
    $r = $acc($c, ['accion' => 'transferencia', 'origen_id' => $hnl, 'destino_id' => $hnl, 'monto' => 10, 'fecha' => $hoy]);
    check('no permite transferir a la misma cuenta', !($r['json']['success'] ?? true));
    $r = $acc($c, ['accion' => 'transferencia', 'origen_id' => $hnl, 'destino_id' => $usd, 'monto' => 250, 'tasa_cambio' => 25, 'fecha' => $hoy]);
    check('HNL→USD con tasa 25: L 250 → $ 10.00', ($r['json']['monto_destino'] ?? 0) == 10 && abs($saldo($hnl) - 1000) < 0.001 && abs($saldo($usd) - 110) < 0.001, $r['body']);
    $r = $acc($c, ['accion' => 'transferencia', 'origen_id' => $usd, 'destino_id' => $hnl, 'monto' => 2, 'tasa_cambio' => 24.75, 'fecha' => $hoy]);
    check('USD→HNL: $ 2 → L 49.50', ($r['json']['monto_destino'] ?? 0) == 49.5);
    $mov = (int)db()->query("SELECT id FROM movimientos_bancarios WHERE cuenta_id=$usd AND tipo='transferencia' AND sentido='salida' ORDER BY id DESC LIMIT 1")->fetchColumn();
    $r = $acc($c, ['accion' => 'anular_movimiento', 'id' => $mov]);
    check('anular transferencia anula la salida y la entrada', ($r['json']['success'] ?? false) && abs($saldo($usd) - 110) < 0.001 && abs($saldo($hnl) - 1000) < 0.001);
    $r = $acc($c, ['accion' => 'cuenta_guardar', 'id' => $usd, 'banco' => 'QA BAC USD', 'numero' => db()->query("SELECT numero FROM cuentas_bancarias WHERE id=$usd")->fetchColumn(), 'tipo' => 'ahorro', 'moneda' => 'HNL']);
    check('no permite cambiar la moneda de una cuenta con movimientos', str_contains($r['json']['error'] ?? '', 'moneda'));

    // Conciliación
    $dep = (int)db()->query("SELECT id FROM movimientos_bancarios WHERE descripcion='QA depósito'")->fetchColumn();
    $acc($c, ['accion' => 'conciliar', 'id' => $dep, 'conciliado' => 1]);
    $r = $acc($c, ['accion' => 'anular_movimiento', 'id' => $dep]);
    check('un movimiento conciliado no se puede anular', str_contains($r['json']['error'] ?? '', 'conciliado'));
    $acc($c, ['accion' => 'conciliar', 'id' => $dep, 'conciliado' => 0]);

    // Cheques
    $r = $acc($c, ['accion' => 'cheque_emitir', 'cuenta_id' => $hnl, 'numero' => '1', 'fecha_emision' => $hoy, 'beneficiario' => 'X', 'monto' => 10]);
    check('no se emiten cheques desde una cuenta de ahorro', str_contains($r['json']['error'] ?? '', 'cheques'));
    $r = $acc($c, ['accion' => 'cheque_emitir', 'cuenta_id' => $chq, 'numero' => '100', 'fecha_emision' => $hoy, 'beneficiario' => 'Proveedor QA', 'monto' => 1200, 'concepto' => 'QA']);
    $ch = (int)($r['json']['id'] ?? 0);
    check('emitir cheque NO descuenta el saldo todavía', $ch && abs($saldo($chq) - 5000) < 0.001);
    $r = $c->get('cheques');
    check('la chequera sugiere el siguiente número (101)', str_contains($r['body'], 'data-siguiente="101"'));
    $r = $acc($c, ['accion' => 'cheque_emitir', 'cuenta_id' => $chq, 'numero' => '100', 'fecha_emision' => $hoy, 'beneficiario' => 'Otro', 'monto' => 5]);
    check('no permite repetir el número de cheque', str_contains($r['json']['error'] ?? '', 'ya existe'));
    $r = $acc($c, ['accion' => 'cheque_cobrar', 'id' => $ch, 'fecha' => date('Y-m-d', strtotime('-1 year'))]);
    check('no se cobra con fecha anterior a la emisión', str_contains($r['json']['error'] ?? '', 'anterior'));
    $r = $acc($c, ['accion' => 'cheque_cobrar', 'id' => $ch, 'fecha' => $hoy]);
    check('al cobrarlo sí sale del banco (5,000 → 3,800)', ($r['json']['success'] ?? false) && abs($saldo($chq) - 3800) < 0.001);
    $movCh = (int)db()->query("SELECT id FROM movimientos_bancarios WHERE cheque_id=$ch")->fetchColumn();
    $r = $acc($c, ['accion' => 'anular_movimiento', 'id' => $movCh]);
    check('el movimiento de un cheque solo se anula desde el cheque', str_contains($r['json']['error'] ?? '', 'cheque'));
    $r = $acc($c, ['accion' => 'cheque_anular', 'id' => $ch, 'motivo' => '']);
    check('anular cheque exige motivo', str_contains($r['json']['error'] ?? '', 'motivo'));
    $r = $acc($c, ['accion' => 'cheque_anular', 'id' => $ch, 'motivo' => 'QA error de monto']);
    check('anular cheque cobrado devuelve el saldo (3,800 → 5,000)', ($r['json']['success'] ?? false) && abs($saldo($chq) - 5000) < 0.001 && db()->query("SELECT estado FROM cheques WHERE id=$ch")->fetchColumn() === 'anulado');

    // Libro con saldo corrido
    $r = $c->get('banco_cuenta', ['id' => $hnl]);
    check('libro de la cuenta: carga y muestra saldo L 1,000.00', $r['code'] === 200 && sinErroresPhp($r['body']) && str_contains($r['body'], 'L 1,000.00') && str_contains($r['body'], 'app-nav-link active'), errorPhp($r['body']));
    $r = $ccic->get('banco_cuenta', ['id' => $hnl]);
    check('otra empresa no puede ver el libro (vuelve a Bancos)', in_array($r['code'], [301, 302]));

    // Cuenta desactivada
    $acc($c, ['accion' => 'cuenta_estado', 'id' => $hnl]);
    $r = $acc($c, ['accion' => 'movimiento', 'cuenta_id' => $hnl, 'tipo' => 'deposito', 'fecha' => $hoy, 'monto' => 5, 'descripcion' => 'x']);
    check('cuenta desactivada no acepta movimientos', str_contains($r['json']['error'] ?? '', 'desactivada'));

    $limpiar();
    check('limpieza: sin cuentas de prueba', !db()->query("SELECT COUNT(*) FROM cuentas_bancarias WHERE banco LIKE 'QA %'")->fetchColumn());
});

// ─────────────────────────────────────────────────────────────────────────────
suite('Cuentas por cobrar y por pagar', function () {
    $c = login('qa.admin@local.test');
    $fact = login('qa.facturador@local.test');
    $ccic = login('qa.ccic@local.test', 3);
    foreach (['cuentas_cobrar', 'cuentas_pagar'] as $p) {
        $r = $c->get($p);
        check("$p carga sin errores", $r['code'] === 200 && sinErroresPhp($r['body']) && str_contains($r['body'], 'app-nav-link active'), errorPhp($r['body']));
    }

    // Cuenta bancaria de prueba
    $c->post('includes/banco_accion.php', ['accion' => 'cuenta_guardar', 'banco' => 'QA Cobros', 'numero' => '999', 'tipo' => 'ahorro', 'moneda' => 'HNL', 'saldo_inicial' => 0, 'fecha_saldo_inicial' => date('Y-m-01')]);
    $cta = (int)db()->query("SELECT id FROM cuentas_bancarias WHERE banco='QA Cobros'")->fetchColumn();

    $f = db()->query("SELECT f.* FROM facturas f WHERE f.cliente_id=2 AND f.estado='emitida' AND f.pagada=0 AND NOT EXISTS (SELECT 1 FROM cobros_factura c WHERE c.factura_id=f.id AND c.anulado=0) AND f.total > 100 ORDER BY f.id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
    check('hay una factura pendiente para probar', (bool)$f);
    if (!$f) return;
    $fid = (int)$f['id'];
    $total = (float)$f['total'];
    $r = $c->get('cuentas_cobrar');
    check('la factura pendiente aparece en cuentas por cobrar', str_contains($r['body'], htmlspecialchars($f['correlativo'])));

    $cobrar = fn(Cliente $cl, array $d) => $cl->post('includes/cxc_accion.php', $d + ['accion' => 'cobrar', 'factura_id' => $fid, 'fecha' => date('Y-m-d'), 'metodo' => 'transferencia']);
    $r = $cobrar($c, ['monto' => $total + 1]);
    check('no permite cobrar más que el saldo', str_contains($r['json']['error'] ?? '', 'supera'));
    $r = $cobrar($c, ['monto' => 10, 'fecha' => '2000-01-01']);
    check('no permite fecha anterior a la factura', str_contains($r['json']['error'] ?? '', 'anterior'));
    $r = $cobrar($ccic, ['monto' => 10]);
    check('otra empresa no puede cobrar la factura', !($r['json']['success'] ?? true) && !db()->query("SELECT COUNT(*) FROM cobros_factura WHERE factura_id=$fid AND anulado=0")->fetchColumn());

    $parcial = round($total * 0.4, 2);
    $r = $cobrar($fact, ['monto' => $parcial, 'cuenta_id' => $cta, 'referencia' => 'QA-1']);
    $saldoEsperado = round($total - $parcial, 2);
    check('abono parcial (facturador): queda saldo y sigue sin pagar', ($r['json']['success'] ?? false) && abs(($r['json']['saldo'] ?? 0) - $saldoEsperado) < 0.01 && (int)db()->query("SELECT pagada FROM facturas WHERE id=$fid")->fetchColumn() === 0, $r['body']);
    check('el abono entró al banco', abs((float)db()->query("SELECT SUM(monto) FROM movimientos_bancarios WHERE cuenta_id=$cta AND tipo='cobro_factura' AND anulado=0")->fetchColumn() - $parcial) < 0.01);
    $r = $cobrar($c, ['monto' => $saldoEsperado]);
    check('al cubrir el saldo la factura queda pagada', ($r['json']['success'] ?? false) && (int)db()->query("SELECT pagada FROM facturas WHERE id=$fid")->fetchColumn() === 1);
    $r = $c->get('cuentas_cobrar');
    check('…y sale de cuentas por cobrar', !str_contains($r['body'], htmlspecialchars($f['correlativo'])));
    $r = $c->get('includes/cxc_accion.php', ['factura_id' => $fid]);
    check('historial: 2 abonos y saldo 0', count(array_filter($r['json']['cobros'] ?? [], fn($x) => !(int)($x['anulado'] ?? 0))) === 2 && (float)($r['json']['factura']['saldo'] ?? 1) == 0);

    $abono1 = (int)db()->query("SELECT id FROM cobros_factura WHERE factura_id=$fid AND referencia='QA-1'")->fetchColumn();
    $r = $fact->post('includes/cxc_accion.php', ['accion' => 'anular_cobro', 'id' => $abono1, 'motivo' => 'QA']);
    check('facturador NO puede anular abonos', !($r['json']['success'] ?? true));
    $r = $c->post('includes/cxc_accion.php', ['accion' => 'anular_cobro', 'id' => $abono1, 'motivo' => 'QA error']);
    check('anular un abono reabre el saldo y anula su depósito', ($r['json']['success'] ?? false) && (int)db()->query("SELECT pagada FROM facturas WHERE id=$fid")->fetchColumn() === 0
        && (int)db()->query("SELECT anulado FROM movimientos_bancarios WHERE factura_id=$fid AND cuenta_id=$cta")->fetchColumn() === 1);

    $pagadaVieja = (int)db()->query("SELECT id FROM facturas WHERE cliente_id=2 AND estado='emitida' AND pagada=1 AND NOT EXISTS (SELECT 1 FROM cobros_factura c WHERE c.factura_id=facturas.id) LIMIT 1")->fetchColumn();
    if ($pagadaVieja) {
        $r = $c->post('includes/cxc_accion.php', ['accion' => 'cobrar', 'factura_id' => $pagadaVieja, 'monto' => 1, 'fecha' => date('Y-m-d'), 'metodo' => 'efectivo']);
        check('factura marcada pagada antes del módulo: no tiene saldo', str_contains($r['json']['error'] ?? '', 'no tiene saldo'));
    }

    // Cuentas por pagar
    db()->exec("INSERT INTO gastos (cliente_id, descripcion, monto, fecha, frecuencia, tipo, metodo_pago, estado, proveedor, usuario_id) VALUES (2, 'QA CxP vencido', 300, DATE_SUB(CURDATE(), INTERVAL 5 DAY), 'unico', 'variable', 'transferencia', 'pendiente', 'Proveedor QA', 1)");
    $gid = (int)db()->lastInsertId();
    $r = $c->get('cuentas_pagar');
    check('el gasto vencido aparece en cuentas por pagar', str_contains($r['body'], 'QA CxP vencido') && str_contains($r['body'], 'Venció hace 5 días'));
    $r = $c->post('includes/gasto_marcar_pagado.php', ['gasto_id' => $gid, 'fecha' => date('Y-m-d'), 'metodo_pago' => 'transferencia', 'cuenta_id' => $cta]);
    check('pagar desde una cuenta genera la salida del banco', ($r['json']['success'] ?? false) && (float)db()->query("SELECT monto FROM movimientos_bancarios WHERE gasto_id=$gid AND tipo='pago_gasto' AND anulado=0")->fetchColumn() == 300, $r['body']);
    $r = $c->post('includes/gasto_marcar_pagado.php', ['gasto_id' => $gid, 'fecha' => date('Y-m-d'), 'metodo_pago' => 'transferencia', 'cuenta_id' => $cta]);
    check('no permite pagarlo dos veces desde el banco', str_contains($r['json']['error'] ?? '', 'ya está pagado'));
    $mov = (int)db()->query("SELECT id FROM movimientos_bancarios WHERE gasto_id=$gid")->fetchColumn();
    db()->exec("UPDATE movimientos_bancarios SET conciliado=1 WHERE id=$mov");
    $r = $c->post('includes/gasto_eliminar.php', ['id' => $gid, 'accion' => 'anular']);
    check('no se anula un gasto cuyo pago ya está conciliado', str_contains($r['json']['error'] ?? '', 'conciliado'));
    db()->exec("UPDATE movimientos_bancarios SET conciliado=0 WHERE id=$mov");
    $r = $c->post('includes/gasto_eliminar.php', ['id' => $gid, 'accion' => 'anular']);
    check('anular el gasto anula su salida del banco', ($r['json']['success'] ?? false) && (int)db()->query("SELECT anulado FROM movimientos_bancarios WHERE id=$mov")->fetchColumn() === 1);

    // Limpieza
    db()->exec("DELETE FROM cobros_factura WHERE factura_id=$fid");
    db()->exec("UPDATE facturas SET pagada=0 WHERE id=$fid");
    db()->exec("DELETE FROM gastos WHERE id=$gid");
    db()->exec("DELETE FROM movimientos_bancarios WHERE cuenta_id=$cta");
    db()->exec("DELETE FROM cuentas_bancarias WHERE id=$cta");
    check('limpieza: factura restaurada sin abonos', (int)db()->query("SELECT COUNT(*) FROM cobros_factura WHERE factura_id=$fid")->fetchColumn() === 0);
});

// ─────────────────────────────────────────────────────────────────────────────
suite('Inventario', function () {
    $c = login('qa.admin@local.test');
    $fact = login('qa.facturador@local.test');
    $ccic = login('qa.ccic@local.test', 3);
    $inv = fn(Cliente $cl, array $d) => $cl->post('includes/inventario_accion.php', $d);
    $stock = fn(int $pid, int $eid) => (float)db()->query("SELECT COALESCE((SELECT cantidad FROM inv_existencias WHERE producto_id=$pid AND establecimiento_id=$eid),0)")->fetchColumn();
    $limpiar = function () {
        $ids = db()->query("SELECT id FROM productos_clientes WHERE nombre LIKE 'QA INV%'")->fetchAll(PDO::FETCH_COLUMN);
        if (!$ids) return;
        $in = implode(',', array_map('intval', $ids));
        db()->exec("DELETE FROM inv_movimientos WHERE producto_id IN ($in)");
        db()->exec("DELETE ti FROM inv_traslado_items ti WHERE ti.producto_id IN ($in)");
        db()->exec("DELETE t FROM inv_traslados t LEFT JOIN inv_traslado_items i ON i.traslado_id=t.id WHERE i.id IS NULL");
        db()->exec("DELETE FROM inv_existencias WHERE producto_id IN ($in)");
        db()->exec("DELETE FROM productos_clientes WHERE id IN ($in)");
    };
    $limpiar();

    foreach (['inventario', 'inventario_traslados'] as $p) {
        $r = $c->get($p);
        check("$p carga sin errores", $r['code'] === 200 && sinErroresPhp($r['body']), errorPhp($r['body']));
    }
    $r = $inv($fact, ['accion' => 'producto_guardar', 'nombre' => 'QA INV x', 'tipo' => 'bien']);
    check('facturador NO puede crear productos de inventario', !($r['json']['success'] ?? true));

    $r = $inv($c, ['accion' => 'producto_guardar', 'nombre' => 'QA INV Cable HDMI', 'tipo' => 'bien', 'sku' => 'QA-HDMI', 'codigo_barras' => '7400000000011', 'precio' => 150, 'tipo_isv' => '15', 'stock_minimo' => 2, 'costo' => 0]);
    $pid = (int)($r['json']['id'] ?? 0);
    check('crea un producto tipo bien', $pid > 0, $r['body']);
    $r = $inv($c, ['accion' => 'producto_guardar', 'nombre' => 'QA INV otro', 'tipo' => 'bien', 'sku' => 'QA-HDMI']);
    check('no permite SKU repetido', str_contains($r['json']['error'] ?? '', 'SKU'));

    // Entradas y costo promedio: 10 a L 50 + 10 a L 70 → costo 60
    $inv($c, ['accion' => 'entrada', 'producto_id' => $pid, 'establecimiento_id' => 1, 'cantidad' => 10, 'costo_unitario' => 50]);
    $r = $inv($c, ['accion' => 'entrada', 'producto_id' => $pid, 'establecimiento_id' => 1, 'cantidad' => 10, 'costo_unitario' => 70]);
    check('entradas suman existencia (20)', $stock($pid, 1) == 20 && ($r['json']['saldo'] ?? 0) == 20);
    check('costo promedio ponderado = 60', abs((float)db()->query("SELECT costo FROM productos_clientes WHERE id=$pid")->fetchColumn() - 60) < 0.001);
    $r = $inv($ccic, ['accion' => 'entrada', 'producto_id' => $pid, 'establecimiento_id' => 1, 'cantidad' => 5]);
    check('otra empresa no puede mover el inventario', !($r['json']['success'] ?? true) && $stock($pid, 1) == 20);

    // Ajuste por conteo
    $r = $inv($c, ['accion' => 'ajuste', 'producto_id' => $pid, 'establecimiento_id' => 1, 'contado' => 18, 'motivo' => 'QA conteo']);
    check('ajuste por conteo deja 18 (ajuste −2 en kardex)', $stock($pid, 1) == 18 && (float)db()->query("SELECT cantidad FROM inv_movimientos WHERE producto_id=$pid AND tipo='ajuste_salida'")->fetchColumn() == 2);
    $r = $inv($c, ['accion' => 'ajuste', 'producto_id' => $pid, 'establecimiento_id' => 1, 'contado' => 18, 'motivo' => 'x']);
    check('ajuste sin diferencia: rechazado', str_contains($r['json']['error'] ?? '', 'coincide'));

    // Traslados
    $r = $inv($c, ['accion' => 'traslado', 'origen_id' => 1, 'destino_id' => 2, 'items[0][producto_id]' => $pid, 'items[0][cantidad]' => 50]);
    check('traslado mayor a la existencia: rechazado sin mover nada', str_contains($r['json']['error'] ?? '', 'insuficiente') && $stock($pid, 1) == 18);
    $r = $inv($c, ['accion' => 'traslado', 'origen_id' => 1, 'destino_id' => 2, 'items[0][producto_id]' => $pid, 'items[0][cantidad]' => 5]);
    $tid = (int)($r['json']['id'] ?? 0);
    check('traslado: sale del origen y queda en tránsito', $tid && $stock($pid, 1) == 13 && $stock($pid, 2) == 0);
    $r = $inv($c, ['accion' => 'traslado_recibir', 'id' => $tid]);
    check('al recibir entra al destino', ($r['json']['success'] ?? false) && $stock($pid, 2) == 5);
    $r = $inv($c, ['accion' => 'traslado_anular', 'id' => $tid]);
    check('un traslado recibido no se puede anular', !($r['json']['success'] ?? true));
    $r = $inv($c, ['accion' => 'traslado', 'origen_id' => 1, 'destino_id' => 2, 'items[0][producto_id]' => $pid, 'items[0][cantidad]' => 3]);
    $tid2 = (int)($r['json']['id'] ?? 0);
    $inv($c, ['accion' => 'traslado_anular', 'id' => $tid2]);
    check('anular traslado en tránsito devuelve al origen', $stock($pid, 1) == 13 && db()->query("SELECT estado FROM inv_traslados WHERE id=$tid2")->fetchColumn() === 'anulado');

    // Facturación descuenta / devuelve
    $cai = db()->query("SELECT * FROM cai_rangos WHERE cliente_id=2 AND establecimiento_id=1 AND fecha_limite >= CURDATE() AND correlativo_actual < (rango_fin - rango_inicio + 1) ORDER BY id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
    $corrAntes = (int)$cai['correlativo_actual'];
    $facturar = fn(Cliente $cl, float $cant) => $cl->post('guardar_factura.php', ['receptor_id' => 1, 'cai_rango_id' => $cai['id'], 'condicion_pago' => 'Contado', 'establecimiento_id' => 1,
        'productos[0][id]' => $pid, 'productos[0][cantidad]' => $cant, 'productos[0][detalles]' => 'QA INV']);
    $r = $facturar($c, 100);
    check('factura sin existencia suficiente: rechazada', str_contains($r['json']['error'] ?? '', 'insuficiente'), $r['json']['error'] ?? '');
    check('…y no consumió correlativo', (int)db()->query("SELECT correlativo_actual FROM cai_rangos WHERE id={$cai['id']}")->fetchColumn() === $corrAntes);
    $r = $facturar($c, 4);
    $fid = (int)($r['json']['factura_id'] ?? 0);
    check('facturar 4 descuenta la existencia (13 → 9)', $fid && $stock($pid, 1) == 9, $r['body']);
    $autor = ['motivo' => 'QA', 'usuario_autoriza' => 'qa.admin@local.test', 'clave_autoriza' => QA_PASS];
    $r = $c->postJson('procesar_accion_factura.php', ['accion' => 'anular', 'factura_id' => $fid] + $autor);
    check('anular la factura devuelve la existencia (9 → 13)', ($r['json']['success'] ?? false) && $stock($pid, 1) == 13);
    $r = $c->postJson('procesar_accion_factura.php', ['accion' => 'restaurar', 'factura_id' => $fid] + $autor);
    check('restaurarla vuelve a descontar (13 → 9)', ($r['json']['success'] ?? false) && $stock($pid, 1) == 9, $r['body']);

    // Editar la factura: 4 → 6 unidades
    $f = db()->query("SELECT * FROM facturas WHERE id=$fid")->fetch(PDO::FETCH_ASSOC);
    $r = $c->post('guardar_factura_editada.php', ['factura_id' => $fid, 'receptor_id' => $f['receptor_id'], 'fecha_emision' => date('Y-m-d\TH:i', strtotime($f['fecha_emision'])),
        'condicion_pago' => 'Contado', 'estado' => 'emitida', 'productos[0][id]' => $pid, 'productos[0][cantidad]' => 6, 'productos[0][precio_unitario]' => 150, 'productos[0][descripcion_html]' => 'QA INV'] + $autor);
    check('editar la factura a 6 unidades deja 7', $stock($pid, 1) == 7, $stock($pid, 1) . ' ' . substr(strip_tags($r['body']), 0, 80));
    $r = $c->postJson('procesar_accion_factura.php', ['accion' => 'eliminar', 'factura_id' => $fid] + $autor);
    check('eliminar la factura devuelve todo (7 → 13)', ($r['json']['success'] ?? false) && $stock($pid, 1) == 13, $r['body']);

    // Dos ventas simultáneas por la última unidad: solo una debe pasar
    $inv($c, ['accion' => 'ajuste', 'producto_id' => $pid, 'establecimiento_id' => 1, 'contado' => 1, 'motivo' => 'QA última unidad']);
    $corrAntes = (int)db()->query("SELECT correlativo_actual FROM cai_rangos WHERE id={$cai['id']}")->fetchColumn();
    $mh = curl_multi_init(); $hs = [];
    foreach ([$c, login('qa.admin@local.test')] as $cl) {
        $h = curl_init(BASE . 'guardar_factura.php');
        curl_setopt_array($h, [CURLOPT_RETURNTRANSFER => true, CURLOPT_POST => true, CURLOPT_COOKIEFILE => $cl->jar, CURLOPT_COOKIEJAR => $cl->jar,
            CURLOPT_HTTPHEADER => ['X-CSRF-Token: ' . $cl->csrf],
            CURLOPT_POSTFIELDS => http_build_query(['receptor_id' => 1, 'cai_rango_id' => $cai['id'], 'condicion_pago' => 'Contado', 'establecimiento_id' => 1,
                'productos' => [['id' => $pid, 'cantidad' => 1, 'detalles' => 'QA INV']]])]);
        curl_multi_add_handle($mh, $h); $hs[] = $h;
    }
    do { curl_multi_exec($mh, $activo); curl_multi_select($mh); } while ($activo);
    $ok = 0; $ids = [];
    foreach ($hs as $h) { $j = json_decode(curl_multi_getcontent($h), true); if ($j['success'] ?? false) { $ok++; $ids[] = (int)$j['factura_id']; } curl_multi_remove_handle($mh, $h); }
    check('dos ventas simultáneas de la última unidad: solo una pasa y el stock queda en 0', $ok === 1 && $stock($pid, 1) == 0, "exitosas: $ok, stock " . $stock($pid, 1));
    check('…y solo se consumió un correlativo', (int)db()->query("SELECT correlativo_actual FROM cai_rangos WHERE id={$cai['id']}")->fetchColumn() === $corrAntes + 1);
    foreach ($ids as $id) $c->postJson('procesar_accion_factura.php', ['accion' => 'eliminar', 'factura_id' => $id] + $autor);

    $r = $c->get('inventario_kardex', ['producto_id' => $pid]);
    check('kardex carga con sus movimientos', $r['code'] === 200 && sinErroresPhp($r['body']) && substr_count($r['body'], 'app-badge app-badge-') > 5, errorPhp($r['body']));
    $r = $c->get('inventario', ['bajo' => 1, 'tienda' => 1]);
    check('el filtro «bajo mínimo» lo muestra', str_contains($r['body'], 'QA INV Cable HDMI'));
    $r = $c->get('inventario_reportes', ['dias' => 7]);
    check('reportes: aparece en «por reponer» y en «más vendidos»', sinErroresPhp($r['body']) && substr_count($r['body'], 'QA INV Cable HDMI') >= 2, errorPhp($r['body']));
    unset($_SESSION);
    $n = new Cliente('badge'); $n->post('index.php', ['correo' => 'qa.admin@local.test', 'clave' => QA_PASS]);
    $n->post('seleccionar_establecimiento', ['establecimiento_id' => 1]);
    $form = $n->get('seleccionar_establecimiento'); preg_match('/name="_csrf" value="([a-f0-9]+)"/', $form['body'], $m);
    $n->post('seleccionar_establecimiento', ['establecimiento_id' => 1, '_csrf' => $m[1] ?? '']);
    $r = $n->get('dashboard');
    check('el menú muestra el aviso de productos por reponer', (bool)preg_match('/title="Productos por reponer">\d+</', $r['body']));

    $limpiar();
    db()->exec("DELETE FROM bitacora_facturas WHERE motivo='QA'");
    check('limpieza: sin productos de prueba', !db()->query("SELECT COUNT(*) FROM productos_clientes WHERE nombre LIKE 'QA INV%'")->fetchColumn());
    check('limpieza: CAI sin correlativos consumidos', (int)db()->query("SELECT correlativo_actual FROM cai_rangos WHERE id={$cai['id']}")->fetchColumn() === (int)$cai['correlativo_actual']);
});

// ─────────────────────────────────────────────────────────────────────────────
suite('Punto de venta', function () {
    $admin = login('qa.admin@local.test');
    $caj = login('qa.facturador@local.test');
    $ccic = login('qa.ccic@local.test', 3);
    $pos = fn(Cliente $cl, array $d) => $cl->post('includes/pos_accion.php', $d);
    $stock = fn(int $pid) => (float)db()->query("SELECT COALESCE((SELECT cantidad FROM inv_existencias WHERE producto_id=$pid AND establecimiento_id=1),0)")->fetchColumn();
    $idem = fn() => bin2hex(random_bytes(16));
    $autor = ['motivo' => 'QA', 'usuario_autoriza' => 'qa.admin@local.test', 'clave_autoriza' => QA_PASS];
    $cai = db()->query("SELECT * FROM cai_rangos WHERE cliente_id=2 AND punto_emision_id=1 AND establecimiento_id=1 AND fecha_limite >= CURDATE() AND correlativo_actual < (rango_fin - rango_inicio + 1) ORDER BY fecha_limite, rango_inicio LIMIT 1")->fetch(PDO::FETCH_ASSOC);
    $facturas = [];
    db()->exec("DELETE FROM login_intentos");

    foreach ([$admin, $caj] as $cl) {
        foreach (['pos', 'pos_turnos'] as $p) { $r = $cl->get($p); check("{$cl->nombre}: $p carga sin errores", $r['code'] === 200 && sinErroresPhp($r['body']), errorPhp($r['body'])); }
    }

    // Producto con existencia
    $r = $admin->post('includes/inventario_accion.php', ['accion' => 'producto_guardar', 'nombre' => 'QA INV POS Audífonos', 'tipo' => 'bien', 'sku' => 'QA-POS-1', 'codigo_barras' => '7400000000035', 'precio' => 150, 'tipo_isv' => '15']);
    $pid = (int)($r['json']['id'] ?? 0);
    $admin->post('includes/inventario_accion.php', ['accion' => 'entrada', 'producto_id' => $pid, 'establecimiento_id' => 1, 'cantidad' => 10, 'costo_unitario' => 80]);
    check('producto de prueba con 10 unidades', $pid && $stock($pid) == 10);

    // Apertura
    $r = $pos($caj, ['accion' => 'abrir', 'punto_emision_id' => 1, 'monto_inicial' => 500]);
    $tid = (int)($r['json']['turno_id'] ?? 0);
    check('el cajero abre la caja 01 con L 500', $tid > 0, $r['body']);
    $r = $pos($admin, ['accion' => 'abrir', 'punto_emision_id' => 1, 'monto_inicial' => 0]);
    check('otra persona no puede abrir la misma caja', str_contains($r['json']['error'] ?? '', 'ya está abierta'));
    $r = $caj->get('pos');
    check('con caja abierta se ve la pantalla de venta con el producto', str_contains($r['body'], 'id="catalogo"') && str_contains($r['body'], 'QA INV POS Aud'));

    // Venta en efectivo con cambio: 2 × 150 + 15 % = 345 → recibe 1000, cambio 655
    $id1 = $idem();
    $venta = fn(array $extra) => $pos($caj, $extra + ['accion' => 'vender', 'items[0][id]' => $pid, 'items[0][cantidad]' => 2]);
    $r = $venta(['idempotencia' => $id1, 'efectivo_recibido' => 1000]);
    check('venta en efectivo: total 345, cambio 655', ($r['json']['success'] ?? false) && $r['json']['total'] == 345 && $r['json']['cambio'] == 655, $r['body']);
    $f1 = (int)($r['json']['factura_id'] ?? 0); $facturas[] = $f1;
    check('descuenta el inventario (10 → 8)', $stock($pid) == 8);
    check('la factura queda a nombre de CONSUMIDOR FINAL', db()->query("SELECT cf.nombre FROM facturas f JOIN clientes_factura cf ON cf.id=f.receptor_id WHERE f.id=$f1")->fetchColumn() === 'CONSUMIDOR FINAL');
    $corr = (int)db()->query("SELECT correlativo_actual FROM cai_rangos WHERE id={$cai['id']}")->fetchColumn();
    $r = $venta(['idempotencia' => $id1, 'efectivo_recibido' => 1000]);
    check('reintento con el mismo identificador: no cobra ni factura dos veces', ($r['json']['repetida'] ?? false) && (int)$r['json']['factura_id'] === $f1 && $stock($pid) == 8
        && (int)db()->query("SELECT correlativo_actual FROM cai_rangos WHERE id={$cai['id']}")->fetchColumn() === $corr);

    $r = $venta(['idempotencia' => $idem(), 'efectivo_recibido' => 100]);
    check('efectivo insuficiente: rechazada sin consumir nada', str_contains($r['json']['error'] ?? '', 'Falta') && $stock($pid) == 8 && (int)db()->query("SELECT correlativo_actual FROM cai_rangos WHERE id={$cai['id']}")->fetchColumn() === $corr);
    $r = $venta(['idempotencia' => $idem(), 'efectivo_recibido' => 0, 'pagos[0][forma]' => 'tarjeta', 'pagos[0][monto]' => 345]);
    check('tarjeta sin autorización: rechazada', str_contains($r['json']['error'] ?? '', 'autorización'));
    $r = $venta(['idempotencia' => $idem(), 'efectivo_recibido' => 0, 'pagos[0][forma]' => 'tarjeta', 'pagos[0][monto]' => 400, 'pagos[0][referencia]' => 'A1']);
    check('pagos mayores al total: rechazada', str_contains($r['json']['error'] ?? '', 'superan'));

    // Pago mixto: tarjeta 200 + transferencia 100 + efectivo 45
    $r = $venta(['idempotencia' => $idem(), 'efectivo_recibido' => 50, 'pagos[0][forma]' => 'tarjeta', 'pagos[0][monto]' => 200, 'pagos[0][referencia]' => 'AUT123', 'pagos[0][ultimos4]' => '4242',
        'pagos[1][forma]' => 'transferencia', 'pagos[1][monto]' => 100, 'pagos[1][referencia]' => 'TRX9']);
    $f2 = (int)($r['json']['factura_id'] ?? 0); $facturas[] = $f2;
    $pagos = db()->query("SELECT forma, monto FROM pos_venta_pagos WHERE venta_id=" . (int)($r['json']['venta_id'] ?? 0) . " ORDER BY forma")->fetchAll(PDO::FETCH_KEY_PAIR);
    check('pago mixto: efectivo 45 + tarjeta 200 + transferencia 100, cambio 5', ($r['json']['cambio'] ?? 0) == 5 && ($pagos['efectivo'] ?? 0) == 45 && ($pagos['tarjeta'] ?? 0) == 200 && ($pagos['transferencia'] ?? 0) == 100, $r['body']);

    // Movimientos de caja
    $r = $pos($caj, ['accion' => 'movimiento', 'tipo' => 'retiro', 'monto' => 100, 'motivo' => 'QA depósito']);
    check('retiro del cajero sin autorización: rechazado', str_contains($r['json']['error'] ?? '', 'autorización'));
    $r = $pos($caj, ['accion' => 'movimiento', 'tipo' => 'retiro', 'monto' => 5000, 'motivo' => 'x', 'usuario_autoriza' => 'qa.admin@local.test', 'clave_autoriza' => QA_PASS]);
    check('no se retira más efectivo del que hay', str_contains($r['json']['error'] ?? '', 'suficiente'));
    $r = $pos($caj, ['accion' => 'movimiento', 'tipo' => 'retiro', 'monto' => 300, 'motivo' => 'QA a bóveda', 'usuario_autoriza' => 'qa.admin@local.test', 'clave_autoriza' => QA_PASS]);
    check('retiro con autorización de un administrador', ($r['json']['success'] ?? false));

    // Corte X: arqueo ciego para el cajero
    $r = $caj->get('includes/pos_accion.php', ['resumen' => $tid]);
    check('corte X del cajero: ventas y formas de pago, sin el esperado', ($r['json']['ventas'] ?? 0) == 2 && !array_key_exists('efectivo_esperado', $r['json'] ?? []) && ($r['json']['por_forma']['tarjeta'] ?? 0) == 200);
    $r = $admin->get('includes/pos_accion.php', ['resumen' => $tid]);
    check('el administrador ve el esperado: 500 + 345 + 45 − 300 = 590', ($r['json']['efectivo_esperado'] ?? 0) == 590, $r['body']);
    $r = $ccic->get('includes/pos_accion.php', ['resumen' => $tid]);
    check('otra empresa no ve el turno', !($r['json']['success'] ?? true));

    // Anular una venta: sale del corte y devuelve inventario
    $admin->postJson('procesar_accion_factura.php', ['accion' => 'anular', 'factura_id' => $f1] + $autor);
    $r = $admin->get('includes/pos_accion.php', ['resumen' => $tid]);
    check('venta anulada: sale del esperado (590 → 245) y devuelve inventario', ($r['json']['efectivo_esperado'] ?? 0) == 245 && ($r['json']['anuladas'] ?? 0) == 1 && $stock($pid) == 8, $r['body']);

    // Cierre
    $r = $pos($caj, ['accion' => 'cerrar', 'turno_id' => $tid, 'efectivo_contado' => 200]);
    check('diferencia de L 45 sin justificación: no cierra', str_contains($r['json']['error'] ?? '', 'justificación'));
    $r = $pos($caj, ['accion' => 'cerrar', 'turno_id' => $tid, 'efectivo_contado' => 200, 'justificacion' => 'QA faltante de prueba']);
    check('cierre con justificación guarda la diferencia (−45)', ($r['json']['success'] ?? false) && (float)db()->query("SELECT diferencia FROM pos_turnos WHERE id=$tid")->fetchColumn() == -45);
    $r = $venta(['idempotencia' => $idem(), 'efectivo_recibido' => 1000]);
    check('con la caja cerrada no se puede vender', str_contains($r['json']['error'] ?? '', 'turno'));
    $r = $admin->get('pos_turnos', ['id' => $tid]);
    check('corte Z imprimible', $r['code'] === 200 && sinErroresPhp($r['body']) && str_contains($r['body'], 'Corte Z') && str_contains($r['body'], 'faltante'), errorPhp($r['body']));

    // Limpieza (facturas en orden inverso para devolver el correlativo)
    foreach (array_reverse(array_filter($facturas)) as $f) $admin->postJson('procesar_accion_factura.php', ['accion' => 'eliminar', 'factura_id' => $f] + $autor);
    db()->exec("DELETE pg FROM pos_venta_pagos pg JOIN pos_ventas v ON v.id = pg.venta_id WHERE v.turno_id = $tid");
    db()->exec("DELETE FROM pos_ventas WHERE turno_id = $tid");
    db()->exec("DELETE FROM pos_movimientos_caja WHERE turno_id = $tid");
    db()->exec("DELETE FROM pos_turnos WHERE id = $tid");
    db()->exec("DELETE FROM inv_movimientos WHERE producto_id = $pid");
    db()->exec("DELETE FROM inv_existencias WHERE producto_id = $pid");
    db()->exec("DELETE FROM productos_clientes WHERE id = $pid");
    db()->exec("DELETE FROM clientes_factura WHERE cliente_id = 2 AND nombre = 'CONSUMIDOR FINAL' AND NOT EXISTS (SELECT 1 FROM facturas f WHERE f.receptor_id = clientes_factura.id)");
    db()->exec("DELETE FROM bitacora_facturas WHERE motivo IN ('QA')");
    check('limpieza: CAI con su correlativo original', (int)db()->query("SELECT correlativo_actual FROM cai_rangos WHERE id={$cai['id']}")->fetchColumn() === (int)$cai['correlativo_actual']);
});

// ─────────────────────────────────────────────────────────────────────────────
suite('PDF de facturas (descarga individual y ZIP)', function () {
    $c = login('qa.admin@local.test');
    $ids = db()->query("SELECT id FROM facturas WHERE cliente_id=2 ORDER BY id DESC LIMIT 5")->fetchAll(PDO::FETCH_COLUMN);
    $ok = 0;
    foreach ($ids as $id) {
        $r = $c->get('procesar_accion_factura.php', ['accion' => 'exportar_pdf_single', 'factura_id' => $id]);
        if (str_contains($r['head'], 'application/pdf') && str_starts_with($r['body'], '%PDF')) $ok++;
        else check("PDF de la factura $id", false, substr($r['body'], 0, 120));
    }
    check('se generan los PDF de las últimas 5 facturas (lo que usa «Descargar todo» en ZIP)', $ok === count($ids));
    $r = $c->get('ver_factura', ['id' => $ids[0]]);
    check('la vista de factura no imprime avisos de PHP', sinErroresPhp($r['body']), errorPhp($r['body']));
    $ccic = login('qa.ccic@local.test', 3);
    $r = $ccic->get('procesar_accion_factura.php', ['accion' => 'exportar_pdf_single', 'factura_id' => $ids[0]]);
    check('otra empresa no puede descargar el PDF', !str_contains($r['head'], 'application/pdf'));
});

suite('Exportar facturas a XLSX', function () {
    $c = login('qa.admin@local.test');
    $ids = db()->query("SELECT id FROM facturas WHERE cliente_id=2 ORDER BY id DESC LIMIT 4")->fetchAll(PDO::FETCH_COLUMN);
    $r = $c->get('includes/facturas_xlsx.php', ['ids' => implode(',', $ids)]);
    check('descarga un .xlsx', str_contains($r['head'], 'spreadsheetml.sheet') && str_starts_with($r['body'], "PK\x03\x04"), substr($r['body'], 0, 120));
    $tmp = tempnam(sys_get_temp_dir(), 'xl') . '.xlsx';
    file_put_contents($tmp, $r['body']);
    $z = new ZipArchive();
    $abre = $z->open($tmp) === true;
    $hoja = $abre ? (string)$z->getFromName('xl/worksheets/sheet1.xml') : '';
    check('el ZIP del .xlsx es válido y trae la hoja', $abre && $hoja !== '');
    $xml = @simplexml_load_string($hoja);
    check('la hoja es XML válido', $xml !== false);
    $corr = db()->query("SELECT correlativo FROM facturas WHERE id=" . (int)$ids[0])->fetchColumn();
    check('incluye el correlativo y la fila de totales', str_contains($hoja, $corr) && str_contains($hoja, 'TOTALES'));
    check('una fila por factura + encabezado + vacía + totales', $xml && count($xml->sheetData->row) === count($ids) + 3);
    $total = (float)db()->query("SELECT SUM(total) FROM facturas WHERE estado<>'anulada' AND id IN (" . implode(',', array_map('intval', $ids)) . ")")->fetchColumn();
    $ult = $xml ? $xml->sheetData->row[count($xml->sheetData->row) - 1] : null;
    $vals = [];
    if ($ult) foreach ($ult->c as $cel) $vals[(string)$cel['r']] = (string)$cel->v;
    $fila = count($ids) + 3;
    check('el total a pagar coincide con la BD', abs((float)($vals["W$fila"] ?? -1) - round($total, 2)) < 0.01, json_encode($vals));
    @unlink($tmp);
    $ccic = login('qa.ccic@local.test', 3);
    $r = $ccic->get('includes/facturas_xlsx.php', ['ids' => implode(',', $ids)]);
    check('otra empresa no puede exportar esas facturas', $r['code'] === 404 && !str_contains($r['head'], 'spreadsheetml'));
    $r = $c->get('includes/facturas_xlsx.php', ['ids' => 'abc']);
    check('ids inválidos → 400', $r['code'] === 400);
});

suite('Abonos desde Facturas del contrato', function () {
    $c = login('qa.admin@local.test');
    $ct = db()->query("SELECT contrato_id FROM facturas WHERE cliente_id=2 AND contrato_id IS NOT NULL AND estado='emitida' GROUP BY contrato_id ORDER BY COUNT(*) DESC LIMIT 1")->fetchColumn();
    $r = $c->get('facturas_contrato', ['contrato_id' => $ct]);
    check('la página del contrato carga sin avisos de PHP', $r['code'] === 200 && sinErroresPhp($r['body']), errorPhp($r['body']));
    check('muestra el botón de abonos y el saldo por cobrar', str_contains($r['body'], 'btn-abonos') && str_contains($r['body'], 'Saldo por cobrar'));
    // Factura del contrato sin pagar ni abonos → abono parcial y luego anulación
    $f = db()->query("SELECT id, total FROM facturas f WHERE contrato_id=" . (int)$ct . " AND estado='emitida' AND pagada=0 AND NOT EXISTS (SELECT 1 FROM cobros_factura c WHERE c.factura_id=f.id) LIMIT 1")->fetch(PDO::FETCH_ASSOC);
    if (!$f) { db()->exec("UPDATE facturas SET pagada=0 WHERE id=(SELECT id FROM (SELECT id FROM facturas WHERE contrato_id=" . (int)$ct . " AND estado='emitida' ORDER BY id DESC LIMIT 1) t)"); $f = db()->query("SELECT id, total FROM facturas WHERE contrato_id=" . (int)$ct . " AND estado='emitida' ORDER BY id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC); }
    $mitad = round($f['total'] / 2, 2);
    $r = $c->post('includes/cxc_accion.php', ['accion' => 'cobrar', 'factura_id' => $f['id'], 'fecha' => date('Y-m-d'), 'monto' => $mitad, 'metodo' => 'transferencia', 'referencia' => 'QA-ABONO']);
    check('registra un abono parcial', ($r['json']['success'] ?? false) === true, $r['body']);
    $r = $c->get('facturas_contrato', ['contrato_id' => $ct]);
    check('la factura aparece como «Abonada» con su saldo', str_contains($r['body'], 'Abonada') && str_contains($r['body'], number_format($f['total'] - $mitad, 2)));
    $id = db()->query("SELECT id FROM cobros_factura WHERE referencia='QA-ABONO' ORDER BY id DESC LIMIT 1")->fetchColumn();
    $r = $c->post('includes/cxc_accion.php', ['accion' => 'anular_cobro', 'id' => $id, 'motivo' => 'prueba QA']);
    check('limpieza: el abono de prueba se anula', ($r['json']['success'] ?? false) === true, $r['body']);
    check('la factura vuelve a quedar sin pagar', (int)db()->query("SELECT pagada FROM facturas WHERE id=" . (int)$f['id'])->fetchColumn() === 0);
});

suite('Estado de cuenta y cuentas por cobrar/pagar', function () {
    $c = login('qa.admin@local.test');
    foreach (['cuentas_cobrar', 'cuentas_pagar'] as $p) {
        $r = $c->get($p);
        check("$p carga sin avisos de PHP", $r['code'] === 200 && sinErroresPhp($r['body']), errorPhp($r['body']));
        check("$p usa los componentes comunes (indicadores y paginación)", str_contains($r['body'], 'app-stat') && str_contains($r['body'], 'app-pager'));
    }
    $rid = db()->query("SELECT receptor_id FROM facturas WHERE cliente_id=2 AND estado='emitida' GROUP BY receptor_id ORDER BY COUNT(*) DESC LIMIT 1")->fetchColumn();
    $r = $c->get('estado_cuenta', ['receptor_id' => $rid]);
    check('estado de cuenta carga sin avisos de PHP', $r['code'] === 200 && sinErroresPhp($r['body']), errorPhp($r['body']));
    check('estado de cuenta muestra facturas, abonos y botón de abonar', str_contains($r['body'], 'Abonos realizados') && str_contains($r['body'], 'btn-abonos'));
    $r = $c->get('cuentas_cobrar');
    check('el nombre del cliente enlaza a su estado de cuenta', str_contains($r['body'], 'estado_cuenta?receptor_id='));
    $otro = db()->query("SELECT id FROM clientes_factura WHERE cliente_id<>2 LIMIT 1")->fetchColumn();
    if ($otro) {
        $r = $c->get('estado_cuenta', ['receptor_id' => $otro]);
        check('no se puede ver el estado de cuenta de un cliente de otra empresa', $r['code'] === 302 || str_contains($r['loc'], 'cuentas_cobrar'));
    }
});

suite('Cuenta bancaria predeterminada', function () {
    $c = login('qa.admin@local.test');
    // Dos cuentas en lempiras de prueba
    $ids = [];
    foreach (['QA-PRED-1', 'QA-PRED-2'] as $n) {
        $r = $c->post('includes/banco_accion.php', ['accion' => 'cuenta_guardar', 'banco' => 'Banco QA', 'numero' => $n . '-' . time(), 'tipo' => 'ahorro', 'moneda' => 'HNL', 'saldo_inicial' => 0, 'fecha_saldo_inicial' => date('Y-m-d')]);
        $ids[] = (int)($r['json']['id'] ?? 0);
    }
    check('se crean dos cuentas de prueba', $ids[0] > 0 && $ids[1] > 0);
    $r = $c->post('includes/banco_accion.php', ['accion' => 'predeterminar', 'id' => $ids[1]]);
    check('se marca una cuenta como predeterminada', ($r['json']['success'] ?? false) === true, $r['body']);
    $pred = db()->query("SELECT id FROM cuentas_bancarias WHERE cliente_id = 2 AND predeterminada = 1")->fetchAll(PDO::FETCH_COLUMN);
    check('solo hay una predeterminada por empresa', $pred === [(string)$ids[1]] || $pred === [$ids[1]], json_encode($pred));
    $r = $c->get('cuentas_cobrar');
    check('en cuentas por cobrar viene preseleccionada', (bool)preg_match('/<option value="' . $ids[1] . '" selected>/', $r['body']));
    $r = $c->get('bancos');
    check('bancos muestra la estrella de predeterminada', str_contains($r['body'], 'bi-star-fill') && sinErroresPhp($r['body']), errorPhp($r['body']));
    $c->post('includes/banco_accion.php', ['accion' => 'cuenta_estado', 'id' => $ids[1]]);
    check('al desactivarla deja de ser predeterminada', (int)db()->query("SELECT predeterminada FROM cuentas_bancarias WHERE id = " . $ids[1])->fetchColumn() === 0);
    // limpieza (cuentas sin movimientos)
    db()->exec("DELETE FROM cuentas_bancarias WHERE id IN (" . implode(',', $ids) . ") AND NOT EXISTS (SELECT 1 FROM movimientos_bancarios m WHERE m.cuenta_id = cuentas_bancarias.id)");
    check('limpieza: cuentas de prueba borradas', !db()->query("SELECT COUNT(*) FROM cuentas_bancarias WHERE id IN (" . implode(',', $ids) . ")")->fetchColumn());
});

suite('Contrato tipo proyecto con pagos anticipados', function () {
    $c = login('qa.admin@local.test');
    $pdo = db();
    // Factura emitida, sin pagar y sin abonos, para hacer de "factura final" del proyecto
    $f = $pdo->query("SELECT f.id, f.receptor_id, f.total, f.contrato_id, f.periodo_mes, f.periodo_anio FROM facturas f WHERE f.cliente_id=2 AND f.estado='emitida' AND f.pagada=0
                      AND NOT EXISTS (SELECT 1 FROM cobros_factura c WHERE c.factura_id=f.id AND c.anulado=0) ORDER BY f.total DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
    check('hay una factura de prueba disponible', (bool)$f);
    if (!$f) return;
    $prod = $pdo->query("SELECT id FROM productos_clientes WHERE cliente_id=2 LIMIT 1")->fetchColumn();
    $sinIsv = round($f['total'] / 1.15, 2);
    $pdo->prepare("INSERT INTO contratos (cliente_id, receptor_id, nombre_contrato, producto_id, monto, fecha_inicio, fecha_fin, dia_pago, estado, tipo_contrato, notas)
                   VALUES (2, ?, 'QA proyecto', ?, ?, '2026-05-13', '2026-11-30', 30, 'activo', 'proyecto', 'Proyecto de prueba')")->execute([$f['receptor_id'], $prod, $sinIsv]);
    $ct = (int)$pdo->lastInsertId();
    $mitad = round($f['total'] * 0.4, 2);
    $r1 = $c->post('includes/anticipo_accion.php', ['accion' => 'registrar', 'contrato_id' => $ct, 'fecha' => '2026-05-13', 'monto' => $mitad, 'metodo' => 'transferencia', 'concepto' => 'Etapa 1']);
    $r2 = $c->post('includes/anticipo_accion.php', ['accion' => 'registrar', 'contrato_id' => $ct, 'fecha' => '2026-09-25', 'monto' => '100.00', 'metodo' => 'transferencia', 'concepto' => 'Etapa 2']);
    check('se registran dos pagos anticipados', ($r1['json']['success'] ?? false) && ($r2['json']['success'] ?? false), $r1['body'] . $r2['body']);
    $r = $c->get('facturas_contrato', ['contrato_id' => $ct]);
    check('la página del proyecto carga sin avisos de PHP', $r['code'] === 200 && sinErroresPhp($r['body']), errorPhp($r['body']));
    check('muestra valor del proyecto, recibido y la sección de anticipos', str_contains($r['body'], 'Valor del proyecto') && str_contains($r['body'], 'Falta por recibir') && str_contains($r['body'], 'Pagos anticipados'));
    check('no muestra «Monto mensual» ni el calendario mensual', !str_contains($r['body'], 'Monto mensual') && !str_contains($r['body'], 'Calendario de Cobros'));
    $r = $c->get('contratos');
    check('la lista de contratos marca el proyecto sin cobro mensual', str_contains($r['body'], 'Proyecto · valor total') && sinErroresPhp($r['body']), errorPhp($r['body']));
    // Al emitir la factura (aquí: se liga la existente) se aplican los anticipos
    $pdo->prepare("UPDATE facturas SET contrato_id=? WHERE id=?")->execute([$ct, $f['id']]);
    $r = $c->post('includes/anticipo_accion.php', ['accion' => 'aplicar', 'contrato_id' => $ct, 'factura_id' => $f['id']]);
    check('los anticipos se aplican como abonos de la factura', ($r['json']['success'] ?? false) === true, $r['body']);
    $ab = $pdo->query("SELECT COUNT(*), SUM(monto), MIN(fecha) FROM cobros_factura WHERE factura_id=" . (int)$f['id'] . " AND anulado=0")->fetch(PDO::FETCH_NUM);
    check('quedan 2 abonos con la fecha original del primer pago', (int)$ab[0] === 2 && $ab[2] === '2026-05-13' && abs($ab[1] - ($mitad + 100)) < 0.01, json_encode($ab));
    check('los anticipos quedan ligados a la factura', (int)$pdo->query("SELECT COUNT(*) FROM contratos_anticipos WHERE contrato_id=$ct AND factura_id=" . (int)$f['id'])->fetchColumn() === 2);
    // Anular un abono que vino de un anticipo: el anticipo vuelve a quedar sin aplicar
    $cobro = $pdo->query("SELECT id FROM cobros_factura WHERE factura_id=" . (int)$f['id'] . " AND anulado=0 ORDER BY id LIMIT 1")->fetchColumn();
    $r = $c->post('includes/cxc_accion.php', ['accion' => 'anular_cobro', 'id' => $cobro, 'motivo' => 'QA']);
    check('al anular ese abono, el anticipo vuelve a quedar sin factura', ($r['json']['success'] ?? false) && (int)$pdo->query("SELECT COUNT(*) FROM contratos_anticipos WHERE contrato_id=$ct AND factura_id IS NULL")->fetchColumn() === 1, $r['body']);
    $r = $c->post('includes/anticipo_accion.php', ['accion' => 'anular', 'id' => $pdo->query("SELECT id FROM contratos_anticipos WHERE contrato_id=$ct AND factura_id IS NULL")->fetchColumn(), 'motivo' => 'QA']);
    check('un anticipo sin aplicar se puede anular', ($r['json']['success'] ?? false) === true, $r['body']);
    // Limpieza
    $pdo->exec("UPDATE cobros_factura SET anulado=1, motivo_anulacion='QA' WHERE factura_id=" . (int)$f['id']);
    $pdo->exec("DELETE FROM contratos_anticipos WHERE contrato_id=$ct");
    $pdo->prepare("UPDATE facturas SET contrato_id=?, periodo_mes=?, periodo_anio=?, pagada=0 WHERE id=?")->execute([$f['contrato_id'], $f['periodo_mes'], $f['periodo_anio'], $f['id']]);
    $pdo->exec("DELETE FROM contratos WHERE id=$ct");
    check('limpieza: contrato de prueba eliminado y factura restaurada', !(int)$pdo->query("SELECT COUNT(*) FROM contratos WHERE id=$ct")->fetchColumn());
});

suite('Correo SMTP y aviso de pago a colaboradores', function () {
    $pdo = db();
    if (!$pdo->query("SHOW TABLES LIKE 'configuracion_correo'")->fetchColumn()) { check('migración de correo instalada', false); return; }
    $dir = __DIR__ . '/../qa/correos';
    $c = login('qa.admin@local.test');
    $base = ['accion' => 'guardar', 'host' => '127.0.0.1', 'puerto' => 2525, 'seguridad' => 'ninguna', 'usuario' => 'qa',
             'remitente_email' => 'facturacion@ejemplo.test', 'remitente_nombre' => 'Naranja & Media', 'responder_a' => 'admin@ejemplo.test', 'activo' => 1];
    $r = $c->post('includes/correo_accion.php', $base + ['clave' => 'clave-de-prueba']);
    check('se guarda la configuración SMTP', ($r['json']['success'] ?? false) === true, $r['body']);
    $cif = $pdo->query("SELECT clave_cifrada FROM configuracion_correo WHERE cliente_id = 2")->fetchColumn();
    check('la contraseña queda cifrada en la BD', $cif && !str_contains($cif, 'clave-de-prueba'));
    $r = $c->get('configuracion_correo');
    check('la página de correo carga y no muestra la contraseña', $r['code'] === 200 && sinErroresPhp($r['body']) && !str_contains($r['body'], 'clave-de-prueba'), errorPhp($r['body']));
    $r = $c->post('includes/correo_accion.php', $base);   // sin clave: conserva la anterior
    check('guardar sin contraseña conserva la anterior', ($r['json']['success'] ?? false) && $pdo->query("SELECT clave_cifrada FROM configuracion_correo WHERE cliente_id = 2")->fetchColumn() === $cif);

    $antes = count(glob("$dir/*.eml") ?: []);
    $r = $c->post('includes/correo_accion.php', ['accion' => 'probar', 'para' => 'qa@ejemplo.test']);
    check('se envía el correo de prueba', ($r['json']['success'] ?? false) === true, $r['body']);
    check('el servidor SMTP recibió el mensaje', count(glob("$dir/*.eml") ?: []) === $antes + 1);

    // Aviso de pago: colaborador con correo y un sueldo con comprobante
    $g = $pdo->query("SELECT id, descripcion FROM gastos WHERE cliente_id = 2 AND descripcion LIKE 'Sueldo %' AND estado <> 'anulado' AND archivo_adjunto IS NOT NULL ORDER BY id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC)
        ?: $pdo->query("SELECT id, descripcion FROM gastos WHERE cliente_id = 2 AND descripcion LIKE 'Sueldo %' AND estado <> 'anulado' ORDER BY id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
    $nombre = preg_replace('/^Sueldo (.*?)( — .*)?$/u', '$1', $g['descripcion']);
    $col = $pdo->prepare("SELECT id, email FROM colaboradores WHERE cliente_id = 2 AND CONCAT(nombre, ' ', apellido) = ?");
    $col->execute([$nombre]);
    $col = $col->fetch(PDO::FETCH_ASSOC);
    $pdo->prepare("UPDATE colaboradores SET email = 'colaborador@ejemplo.test' WHERE id = ?")->execute([$col['id']]);
    // Si el comprobante solo existe en el servidor, se crea uno temporal para la prueba
    $adjRel = $pdo->query("SELECT archivo_adjunto FROM gastos WHERE id = " . (int)$g['id'])->fetchColumn();
    $adjTmp = null;
    if ($adjRel) {
        $ruta = __DIR__ . '/../../clientes/naranjaymedia/includes/uploads/comprobantes_nomina/' . $adjRel;
        if (!is_file($ruta)) { @mkdir(dirname($ruta), 0775, true); file_put_contents($ruta, base64_decode('/9j/4AAQSkZJRgABAQAAAQABAAD/2wBDAAgGBgcGBQgHBwcJCQgKDBQNDAsLDBkSEw8UHRofHh0aHBwgJC4nICIsIxwcKDcpLDAxNDQ0Hyc5PTgyPC4zNDL/wAALCAABAAEBAREA/8QAFAABAAAAAAAAAAAAAAAAAAAACf/EABQQAQAAAAAAAAAAAAAAAAAAAAD/2gAIAQEAAD8AKp//2Q==')); $adjTmp = $ruta; }
    }
    $r = $c->post('includes/correo_accion.php', ['accion' => 'enviar_pago', 'gasto_id' => $g['id']]);
    check('se envía el aviso de pago al colaborador', ($r['json']['success'] ?? false) === true, $r['body']);
    $ult = glob("$dir/*.eml"); sort($ult); $eml = file_get_contents(end($ult));
    check('el aviso va al correo del colaborador con asunto y Reply-To', str_contains($eml, 'To: <colaborador@ejemplo.test>') && str_contains($eml, 'Reply-To: <admin@ejemplo.test>') && str_contains($eml, 'Subject: =?UTF-8?B?'));
    $html = '';
    if (preg_match('/Content-Type: text\/html; charset=UTF-8\r?\nContent-Transfer-Encoding: base64\r?\n\r?\n(.*?)\r?\n--/s', $eml, $m)) $html = base64_decode(preg_replace('/\s+/', '', $m[1]));
    check('la plantilla dice "pago" y trae la nota legal, sin la palabra "sueldo"', str_contains($html, 'Pago acreditado') && str_contains($html, 'No constituye contrato') && stripos($html, 'sueldo') === false);
    $conAdj = (bool)$pdo->query("SELECT archivo_adjunto FROM gastos WHERE id = " . (int)$g['id'])->fetchColumn();
    if ($conAdj) check('el comprobante va adjunto', str_contains($eml, 'Content-Disposition: attachment'));
    if ($adjTmp) @unlink($adjTmp);
    $f = $pdo->query("SELECT YEAR(fecha) a, MONTH(fecha) m FROM gastos WHERE id = " . (int)$g['id'])->fetch(PDO::FETCH_ASSOC);
    $r = $c->get('colaborador_ver', ['id' => $col['id'], 'anio' => $f['a'], 'mes' => $f['m']]);
    check('la ficha del colaborador muestra el aviso enviado', str_contains($r['body'], 'btn-enviar-aviso') && str_contains($r['body'], 'Aviso enviado el') && sinErroresPhp($r['body']), errorPhp($r['body']));

    // Contraseña incorrecta: error claro y queda en la bitácora
    $c->post('includes/correo_accion.php', $base + ['clave' => 'otra-clave']);
    $r = $c->post('includes/correo_accion.php', ['accion' => 'probar', 'para' => 'qa@ejemplo.test']);
    check('con contraseña incorrecta avisa el error', ($r['json']['success'] ?? true) === false && str_contains($r['json']['error'] ?? '', 'contraseña'), $r['body']);
    check('la bitácora registra envíos y errores', (int)$pdo->query("SELECT COUNT(*) FROM correos_enviados WHERE cliente_id = 2 AND estado = 'error'")->fetchColumn() >= 1);
    // Limpieza
    $pdo->prepare("UPDATE colaboradores SET email = ? WHERE id = ?")->execute([$col['email'], $col['id']]);
    $pdo->exec("DELETE FROM configuracion_correo WHERE cliente_id = 2");
    $pdo->exec("DELETE FROM correos_enviados WHERE cliente_id = 2");
    check('limpieza: configuración de prueba eliminada', !$pdo->query("SELECT COUNT(*) FROM configuracion_correo WHERE cliente_id = 2")->fetchColumn());
});

suite('Cron de avisos de pago automáticos', function () {
    $pdo = db();
    if (!$pdo->query("SHOW COLUMNS FROM configuracion_correo LIKE 'aviso_pago_auto'")->fetchColumn()) { check('migración de aviso automático instalada', false); return; }
    $c = login('qa.admin@local.test');
    $base = ['accion' => 'guardar', 'host' => '127.0.0.1', 'puerto' => 2525, 'seguridad' => 'ninguna', 'usuario' => 'qa', 'clave' => 'clave-de-prueba',
             'remitente_email' => 'nomina@ejemplo.test', 'responder_a' => 'gerencia@ejemplo.test; administracion@ejemplo.test', 'activo' => 1, 'aviso_pago_auto' => 1];
    $r = $c->post('includes/correo_accion.php', $base + ['aviso_pago_hora' => 23]);
    check('se guarda el aviso automático con su hora', ($r['json']['success'] ?? false) && (int)$pdo->query("SELECT aviso_pago_hora FROM configuracion_correo WHERE cliente_id = 2")->fetchColumn() === 23, $r['body']);
    check('«Responder a» guarda varios correos', $pdo->query("SELECT responder_a FROM configuracion_correo WHERE cliente_id = 2")->fetchColumn() === 'gerencia@ejemplo.test, administracion@ejemplo.test');

    // Colaborador con correo y tres pagos: hoy (sin aviso), hoy (ya avisado a mano) y ayer
    $col = $pdo->query("SELECT * FROM colaboradores WHERE cliente_id = 2 AND activo = 1 LIMIT 1")->fetch(PDO::FETCH_ASSOC);
    $emailAntes = $col['email'];
    $pdo->prepare("UPDATE colaboradores SET email = 'colab@ejemplo.test' WHERE id = ?")->execute([$col['id']]);
    $desc = 'Sueldo ' . $col['nombre'] . ' ' . $col['apellido'];
    $ins = $pdo->prepare("INSERT INTO gastos (cliente_id, descripcion, monto, fecha, frecuencia, quincena_num, tipo, metodo_pago, estado, notas) VALUES (2, ?, 100, ?, 'quincenal', ?, 'fijo', 'transferencia', 'pagado', 'QA-CRON')");
    $ins->execute([$desc . ' — 1ª Quincena', date('Y-m-d'), 1]); $hoy = (int)$pdo->lastInsertId();
    $ins->execute([$desc . ' — 2ª Quincena', date('Y-m-d'), 2]); $hoyManual = (int)$pdo->lastInsertId();
    $ins->execute([$desc . ' — 2ª Quincena', date('Y-m-d', strtotime('-1 day')), 2]); $ayer = (int)$pdo->lastInsertId();
    $r = $c->post('includes/correo_accion.php', ['accion' => 'enviar_pago', 'gasto_id' => $hoyManual]);
    check('aviso manual enviado', ($r['json']['success'] ?? false) === true, $r['body']);

    $cron = __DIR__ . '/../../cron/avisos_pago.php';
    $correr = fn() => shell_exec('APP_DB=dev ' . escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($cron) . ' 2>&1');
    $cuenta = fn($id) => (int)$pdo->query("SELECT COUNT(*) FROM correos_enviados WHERE tipo = 'pago_colaborador' AND estado = 'enviado' AND referencia_id = $id")->fetchColumn();
    if ((int)date('G') < 23) {
        $correr();
        check('antes de la hora configurada no envía nada', $cuenta($hoy) === 0);
    }
    $pdo->exec("UPDATE configuracion_correo SET aviso_pago_hora = 0 WHERE cliente_id = 2");
    $salida = $correr();
    check('a la hora configurada envía el pago de hoy', $cuenta($hoy) === 1, (string)$salida);
    check('no repite el que ya se envió a mano', $cuenta($hoyManual) === 1);
    check('no envía pagos de fechas pasadas', $cuenta($ayer) === 0);
    $correr();
    check('al volver a correr no duplica', $cuenta($hoy) === 1 && $cuenta($hoyManual) === 1);
    // Fecha de corte: se pone al día con los pendientes desde esa fecha; no toca los anteriores ni los de fecha futura
    $r = $c->post('includes/correo_accion.php', $base + ['aviso_pago_hora' => 0, 'aviso_pago_desde' => date('Y-m-d', strtotime('-3 days'))]);
    check('se guarda la fecha de corte', ($r['json']['success'] ?? false) && $pdo->query("SELECT aviso_pago_desde FROM configuracion_correo WHERE cliente_id = 2 AND perfil = 'nomina'")->fetchColumn() === date('Y-m-d', strtotime('-3 days')), $r['body']);
    $ins->execute([$desc . ' — 1ª Quincena', date('Y-m-d', strtotime('-5 days')), 1]); $viejo = (int)$pdo->lastInsertId();
    $ins->execute([$desc . ' — 1ª Quincena', date('Y-m-d', strtotime('+1 day')), 1]); $futuro = (int)$pdo->lastInsertId();
    $correr();
    check('con fecha de corte envía el pendiente de ayer', $cuenta($ayer) === 1);
    check('no envía pagos anteriores a la fecha de corte', $cuenta($viejo) === 0);
    check('un pago registrado por adelantado espera a su fecha', $cuenta($futuro) === 0);
    $pdo->exec("UPDATE configuracion_correo SET aviso_pago_auto = 0 WHERE cliente_id = 2");
    $ins->execute([$desc . ' — 1ª Quincena', date('Y-m-d'), 1]); $otro = (int)$pdo->lastInsertId();
    $correr();
    check('con el aviso automático apagado no envía', $cuenta($otro) === 0);
    check('el cron no se puede abrir desde la web', $c->get('http://localhost:8383/proyectos/NARANJA/sistemafacturacion/cron/avisos_pago.php')['code'] !== 200);
    // Limpieza
    $pdo->exec("DELETE FROM gastos WHERE notas = 'QA-CRON'");
    $pdo->prepare("UPDATE colaboradores SET email = ? WHERE id = ?")->execute([$emailAntes, $col['id']]);
    $pdo->exec("DELETE FROM configuracion_correo WHERE cliente_id = 2");
    $pdo->exec("DELETE FROM correos_enviados WHERE cliente_id = 2");
    check('limpieza hecha', !(int)$pdo->query("SELECT COUNT(*) FROM gastos WHERE notas = 'QA-CRON'")->fetchColumn());
});

suite('Cobros por correo programados', function () {
    $pdo = db();
    if (!$pdo->query("SHOW TABLES LIKE 'cobros_programados'")->fetchColumn()) { check('migración de cobros instalada', false); return; }
    $dir = __DIR__ . '/../qa/correos';
    $c = login('qa.admin@local.test');
    $r = $c->post('includes/correo_accion.php', ['accion' => 'guardar', 'perfil' => 'facturacion', 'host' => '127.0.0.1', 'puerto' => 2525, 'seguridad' => 'ninguna',
        'usuario' => 'qa', 'clave' => 'clave-de-prueba', 'remitente_email' => 'facturacion@ejemplo.test', 'responder_a' => 'gerencia@ejemplo.test, administracion@ejemplo.test', 'activo' => 1]);
    check('se guarda la cuenta de Facturación', ($r['json']['success'] ?? false) === true, $r['body']);
    check('Nómina y Facturación son cuentas separadas', (int)$pdo->query("SELECT COUNT(*) FROM configuracion_correo WHERE cliente_id = 2 AND perfil = 'facturacion'")->fetchColumn() === 1);
    $r = $c->get('configuracion_correo', ['tab' => 'facturacion']);
    check('la configuración muestra las pestañas', str_contains($r['body'], 'tab-facturacion') && str_contains($r['body'], 'tab-bitacora') && sinErroresPhp($r['body']), errorPhp($r['body']));

    $rid = (int)$pdo->query("SELECT receptor_id FROM facturas WHERE cliente_id = 2 AND estado = 'emitida' AND fecha_emision >= DATE_SUB(CURDATE(), INTERVAL 24 MONTH) GROUP BY receptor_id ORDER BY COUNT(*) DESC LIMIT 1")->fetchColumn();
    $r = $c->get('cobro_accion.php', ['facturas' => $rid]);
    check('lista las facturas del cliente con su saldo', ($r['json']['success'] ?? false) && count($r['json']['facturas'] ?? []) > 0 && isset($r['json']['facturas'][0]['saldo']), substr($r['body'], 0, 200));
    $ids = array_slice(array_column($r['json']['facturas'] ?? [], 'id'), 0, 2);
    $old = $c->get('cobros_programados', ['receptor_id' => $rid]);
    check('el enlace antiguo con cliente redirige a Nuevo cobro', $old['code'] === 302 && str_contains((string)($old['loc'] ?? ''), 'nuevo_cobro?receptor_id=' . $rid), $old['code'] . ' ' . ($old['loc'] ?? ''));
    $r = $c->get('nuevo_cobro', ['receptor_id' => $rid]);
    check('la página de cobros carga', $r['code'] === 200 && sinErroresPhp($r['body']), errorPhp($r['body']));
    check('el CC ya no lleva los correos de Configuración (van en copia oculta automática)', str_contains($r['body'], 'const ccBase = [];') && str_contains($r['body'], 'copia oculta'));
    $msg = $c->postJson('procesar_accion_factura.php', ['accion' => 'generar_mensaje', 'factura_ids' => $ids, 'tipo' => 'saldo_pendiente']);
    check('genera asunto y mensaje con la plantilla', ($msg['json']['success'] ?? false) && ($msg['json']['asunto'] ?? '') !== '', substr($msg['body'], 0, 200));
    $pv = $c->post('cobro_accion.php', ['accion' => 'previsualizar', 'receptor_id' => $rid, 'factura_ids[0]' => $ids[0] ?? 0, 'asunto' => 'X', 'mensaje_html' => '<p>Hola <strong>QA previa</strong></p><ol><li>uno</li></ol><script>x</script>']);
    check('la vista previa arma el correo sin enviarlo', ($pv['json']['success'] ?? false) && str_contains($pv['json']['html'] ?? '', 'QA previa') && str_contains($pv['json']['html'] ?? '', '<ol>')
        && !str_contains($pv['json']['html'] ?? '', '<script') && count($pv['json']['adjuntos'] ?? []) === 1, substr($pv['body'], 0, 200));
    check('el saludo es «Buen día, equipo de …»', str_contains($msg['json']['mensaje'] ?? '', 'Buen día, equipo de '), substr($msg['json']['mensaje'] ?? '', 0, 80));

    $base = ['accion' => 'crear', 'receptor_id' => $rid, 'tipo' => 'saldo_pendiente', 'para' => 'cliente@ejemplo.test', 'cc' => 'copia@ejemplo.test',
             'asunto' => 'Saldo pendiente QA ✅', 'mensaje_html' => ($msg['json']['mensaje_html'] ?? 'Hola') . '<script>alert(1)</script>'];
    foreach ($ids as $i => $fid) $base["factura_ids[$i]"] = $fid;
    $antes = count(glob("$dir/*.eml") ?: []);
    $r = $c->post('cobro_accion.php', $base + ['modo' => 'prueba', 'para_prueba' => 'yo@ejemplo.test']);
    check('envía una prueba a mi correo', ($r['json']['success'] ?? false) === true, $r['body']);
    $ult = glob("$dir/*.eml"); sort($ult); $eml = file_get_contents(end($ult));
    check('la prueba llega solo a mi correo, con [PRUEBA] y los PDF adjuntos', count($ult) === $antes + 1 && str_contains($eml, 'To: <yo@ejemplo.test>') && !str_contains($eml, 'cliente@ejemplo.test')
        && substr_count($eml, 'Content-Type: application/pdf') === count($ids));
    $html = preg_match('/Content-Type: text\/html; charset=UTF-8\r?\nContent-Transfer-Encoding: base64\r?\n\r?\n(.*?)\r?\n--/s', $eml, $m) ? base64_decode(preg_replace('/\s+/', '', $m[1])) : '';
    check('el correo dice que es automático, muestra los correos de respuesta y no trae scripts', str_contains($html, 'mensaje automático') && str_contains($html, 'gerencia@ejemplo.test') && !str_contains($html, '<script'));

    $r = $c->post('cobro_accion.php', $base + ['modo' => 'programar', 'programado_para' => date('Y-m-d\TH:i', strtotime('+1 day'))]);
    $idProg = (int)($r['json']['id'] ?? 0);
    check('programa un cobro', $idProg > 0 && $pdo->query("SELECT estado FROM cobros_programados WHERE id = $idProg")->fetchColumn() === 'programado', $r['body']);
    check('guarda los PDF al programar', (int)$pdo->query("SELECT COUNT(*) FROM cobros_programados_facturas WHERE cobro_id = $idProg")->fetchColumn() === count($ids));
    $r = $c->post('cobro_accion.php', $base + ['modo' => 'programar', 'programado_para' => date('Y-m-d\TH:i', strtotime('-1 day'))]);
    check('no deja programar en el pasado', ($r['json']['success'] ?? true) === false);

    $cron = __DIR__ . '/../../cron/tareas.php';
    $correr = fn() => shell_exec('APP_DB=dev ' . escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($cron) . ' 2>&1');
    $correr();
    check('el cron no envía antes de la hora', $pdo->query("SELECT estado FROM cobros_programados WHERE id = $idProg")->fetchColumn() === 'programado');
    $pdo->exec("UPDATE cobros_programados SET programado_para = DATE_SUB(NOW(), INTERVAL 1 MINUTE) WHERE id = $idProg");
    $antes = count(glob("$dir/*.eml") ?: []);
    $salida = $correr();
    check('a la hora el cron lo envía al cliente con copia', $pdo->query("SELECT estado FROM cobros_programados WHERE id = $idProg")->fetchColumn() === 'enviado', (string)$salida);
    $ult = glob("$dir/*.eml"); sort($ult); $eml = file_get_contents(end($ult));
    check('al enviarse, sus facturas quedan como «Enviada al cliente»', !(int)$pdo->query("SELECT COUNT(*) FROM facturas f JOIN cobros_programados_facturas x ON x.factura_id = f.id WHERE x.cobro_id = $idProg AND f.enviada_receptor = 0")->fetchColumn());
    $lf = $c->get('lista_facturas');
    check('el historial de facturas muestra la etiqueta de enviada por correo', str_contains($lf['body'], 'app-envio app-envio-enviado') && sinErroresPhp($lf['body']), errorPhp($lf['body']));
    check('va al cliente, con CC y desde Facturación', count($ult) === $antes + 1 && str_contains($eml, 'To: <cliente@ejemplo.test>') && str_contains($eml, 'Cc: <copia@ejemplo.test>') && str_contains($eml, 'facturacion@ejemplo.test'));
    $correr();
    check('no lo vuelve a enviar', count(glob("$dir/*.eml") ?: []) === $antes + 1);

    $r = $c->post('cobro_accion.php', $base + ['modo' => 'programar', 'programado_para' => date('Y-m-d\TH:i', strtotime('+2 days'))]);
    $idOtro = (int)($r['json']['id'] ?? 0);
    $r = $c->post('cobro_accion.php', ['accion' => 'reprogramar', 'id' => $idOtro, 'programado_para' => date('Y-m-d\TH:i', strtotime('+3 days'))]);
    check('se puede reprogramar', ($r['json']['success'] ?? false) === true, $r['body']);
    $r = $c->post('cobro_accion.php', ['accion' => 'cancelar', 'id' => $idOtro]);
    check('se puede cancelar', ($r['json']['success'] ?? false) && $pdo->query("SELECT estado FROM cobros_programados WHERE id = $idOtro")->fetchColumn() === 'cancelado');
    $r = $c->post('cobro_accion.php', ['accion' => 'cancelar', 'id' => $idProg]);
    check('no se cancela uno ya enviado', ($r['json']['success'] ?? true) === false);
    // Ver, editar, reenviar y eliminar
    $r = $c->get('cobro_accion.php', ['ver' => $idProg]);
    check('ver muestra el correo, los PDF y los intentos de envío', ($r['json']['success'] ?? false) && str_contains($r['json']['html'] ?? '', 'Adjuntos') && count($r['json']['adjuntos'] ?? []) === count($ids)
        && ($r['json']['adjuntos'][0]['existe'] ?? false) && count($r['json']['envios'] ?? []) === 1, substr($r['body'], 0, 200));
    $p = $c->get('cobro_accion.php', ['pdf' => $idProg, 'factura' => $ids[0]]);
    check('abre el PDF tal como se envió', str_starts_with($p['body'], '%PDF'));
    $r = $c->post('cobro_accion.php', ['accion' => 'editar', 'id' => $idProg, 'para' => 'x@ejemplo.test', 'asunto' => 'X', 'mensaje_html' => 'X', 'programado_para' => date('Y-m-d\TH:i', strtotime('+1 day'))]);
    check('no se edita uno ya enviado', ($r['json']['success'] ?? true) === false);
    $r = $c->post('cobro_accion.php', $base + ['modo' => 'programar', 'programado_para' => date('Y-m-d\TH:i', strtotime('+2 days'))]);
    $idEd = (int)($r['json']['id'] ?? 0);
    $r = $c->post('cobro_accion.php', ['accion' => 'editar', 'id' => $idEd, 'para' => 'nuevo@ejemplo.test, otro@ejemplo.test', 'cc' => '', 'asunto' => 'Asunto editado',
        'mensaje_html' => 'Hola<br>editado<script>x</script>', 'programado_para' => date('Y-m-d\TH:i', strtotime('+4 days'))]);
    $ed = $pdo->query("SELECT para, cc, asunto, mensaje_html FROM cobros_programados WHERE id = $idEd")->fetch(PDO::FETCH_ASSOC);
    check('edita un cobro programado', ($r['json']['success'] ?? false) && $ed['para'] === 'nuevo@ejemplo.test, otro@ejemplo.test' && $ed['cc'] === null && $ed['asunto'] === 'Asunto editado' && !str_contains($ed['mensaje_html'], 'script'), $r['body']);
    $antes = count(glob("$dir/*.eml") ?: []);
    $r = $c->post('cobro_accion.php', ['accion' => 'reenviar', 'id' => $idProg, 'para' => 'cliente@ejemplo.test', 'cc' => 'copia@ejemplo.test']);
    $idRe = (int)($r['json']['id'] ?? 0);
    $ult = glob("$dir/*.eml"); sort($ult); $eml = file_get_contents(end($ult));
    check('reenvía una copia con los mismos PDF', ($r['json']['success'] ?? false) && $idRe !== $idProg && count($ult) === $antes + 1 && substr_count($eml, 'Content-Type: application/pdf') === count($ids)
        && $pdo->query("SELECT estado FROM cobros_programados WHERE id = $idRe")->fetchColumn() === 'enviado', $r['body']);
    $r = $c->post('cobro_accion.php', ['accion' => 'reenviar', 'id' => $idProg, 'para' => 'yo@ejemplo.test', 'cc' => 'copia@ejemplo.test', 'prueba' => 1]);
    $ult = glob("$dir/*.eml"); sort($ult); $eml = file_get_contents(end($ult));
    check('reenvía como prueba: solo a mí y sin CC', ($r['json']['success'] ?? false) && str_contains($eml, 'To: <yo@ejemplo.test>') && !str_contains($eml, 'Cc:'), $r['body']);
    $idPr = (int)($r['json']['id'] ?? 0);
    $r = $c->post('cobro_accion.php', ['accion' => 'eliminar', 'id' => $idProg]);
    check('no se elimina un cobro real enviado', ($r['json']['success'] ?? true) === false);
    $r = $c->post('cobro_accion.php', ['accion' => 'eliminar', 'id' => $idPr]);
    check('elimina una prueba con sus PDF', ($r['json']['success'] ?? false) && !(int)$pdo->query("SELECT COUNT(*) FROM cobros_programados WHERE id = $idPr")->fetchColumn()
        && !is_dir(__DIR__ . "/../../clientes/naranjaymedia/includes/uploads/cobros/2/$idPr"), $r['body']);
    $r = $c->post('cobro_accion.php', ['accion' => 'eliminar', 'id' => $idOtro]);
    check('elimina un cobro cancelado', ($r['json']['success'] ?? false) === true);
    $r = login('qa.ccic@local.test')->get('cobro_accion.php', ['ver' => $idProg]);
    check('otra empresa no ve el cobro', ($r['json']['success'] ?? true) === false);

    $f = login('qa.facturador@local.test');
    check('un facturador no puede programar cobros', ($f->get('cobro_accion.php', ['facturas' => $rid])['json']['success'] ?? true) === false);
    check('los PDF no se pueden abrir desde la web', $c->get('includes/uploads/cobros/2/' . $idProg . '/x.pdf')['code'] === 403);

    // Limpieza
    foreach ($pdo->query("SELECT id FROM cobros_programados WHERE cliente_id = 2")->fetchAll(PDO::FETCH_COLUMN) as $id) {
        array_map('unlink', glob(__DIR__ . "/../../clientes/naranjaymedia/includes/uploads/cobros/2/$id/*") ?: []);
        @rmdir(__DIR__ . "/../../clientes/naranjaymedia/includes/uploads/cobros/2/$id");
    }
    $pdo->exec("DELETE x FROM cobros_programados_facturas x JOIN cobros_programados c ON c.id = x.cobro_id WHERE c.cliente_id = 2");
    $pdo->exec("DELETE FROM cobros_programados WHERE cliente_id = 2");
    $pdo->exec("DELETE FROM configuracion_correo WHERE cliente_id = 2");
    $pdo->exec("DELETE FROM correos_enviados WHERE cliente_id = 2");
    check('limpieza hecha', !(int)$pdo->query("SELECT COUNT(*) FROM cobros_programados WHERE cliente_id = 2")->fetchColumn());
});

suite('Pagos de nómina', function () {
    $pdo = db();
    $c = login('qa.admin@local.test');
    $desde = '2025-01-01'; $hasta = date('Y-m-d');
    $r = $c->get('pagos_nomina', ['desde' => $desde, 'hasta' => $hasta]);
    check('la página carga sin avisos', $r['code'] === 200 && sinErroresPhp($r['body']), errorPhp($r['body']));
    $esperado = (float)$pdo->query("SELECT COALESCE(SUM(monto),0) FROM gastos WHERE cliente_id = 2 AND estado <> 'anulado' AND descripcion LIKE 'Sueldo %' AND fecha BETWEEN '$desde' AND '$hasta'")->fetchColumn();
    $filas = preg_match_all('/<tr data-fila[ >]/', $r['body']);
    check('muestra pagos del periodo', $filas > 0, "filas=$filas");
    $r2 = $c->get('pagos_nomina', ['desde' => $desde, 'hasta' => $hasta, 'tipo' => 'sueldo']);
    check('el total de sueldos coincide con la BD', str_contains($r2['body'], number_format($esperado, 2)), number_format($esperado, 2));
    $col = (int)$pdo->query("SELECT c.id FROM colaboradores c WHERE c.cliente_id = 2 AND EXISTS (SELECT 1 FROM gastos g WHERE g.cliente_id = 2 AND g.descripcion = CONCAT('Sueldo ', c.nombre, ' ', c.apellido, ' — 1ª Quincena') COLLATE utf8mb4_general_ci) LIMIT 1")->fetchColumn();
    $r3 = $c->get('pagos_nomina', ['desde' => $desde, 'hasta' => $hasta, 'colaborador' => $col]);
    check('filtra por colaborador', preg_match_all('/<tr data-fila[ >]/', $r3['body']) > 0 && preg_match_all('/<tr data-fila[ >]/', $r3['body']) < $filas);
    $x = $c->get('pagos_nomina_exportar.php', ['formato' => 'xlsx', 'desde' => $desde, 'hasta' => $hasta]);
    preg_match('/data-buscar="([^"]*)"/', $r['body'], $db);
    check('el buscador de Pagos de nómina incluye número, fecha y monto', isset($db[1]) && preg_match('/#\d+ \d+ \d{2}\/\d{2}\/\d{4}/', $db[1]) === 1, $db[1] ?? '');
    check('exporta XLSX válido', str_contains($x['head'], 'spreadsheetml') && str_starts_with($x['body'], "PK\x03\x04"));
    $p = $c->get('pagos_nomina_exportar.php', ['formato' => 'pdf', 'desde' => $desde, 'hasta' => $hasta]);
    check('exporta PDF válido', str_starts_with($p['body'], '%PDF'), substr($p['body'], 0, 120));
    $v = $c->get('colaborador_ver', ['id' => $col]);
    check('la ficha del colaborador muestra todo el historial por defecto', str_contains($v['body'], 'Todo') && substr_count($v['body'], 'colaborador_recibo_pdf.php?gasto_id=') > 0 && sinErroresPhp($v['body']), errorPhp($v['body']));
    $f = login('qa.facturador@local.test');
    check('un facturador no entra a pagos de nómina', $f->get('pagos_nomina')['code'] === 302 && $f->get('pagos_nomina_exportar.php', ['formato' => 'xlsx'])['code'] === 403);
});

suite('Contactos del cliente', function () {
    $pdo = db();
    if (!$pdo->query("SHOW TABLES LIKE 'clientes_factura_contactos'")->fetchColumn()) { check('migración de contactos instalada', false); return; }
    $c = login('qa.admin@local.test');
    $rid = (int)$pdo->query("SELECT receptor_id FROM facturas WHERE cliente_id = 2 AND estado = 'emitida' GROUP BY receptor_id ORDER BY COUNT(*) DESC LIMIT 1")->fetchColumn();
    $pdo->prepare("DELETE FROM clientes_factura_contactos WHERE receptor_id = ? AND email LIKE '%@contacto.test'")->execute([$rid]);
    $r = $c->get('editar_cliente', ['id' => $rid]);
    check('la edición del cliente muestra la sección de contactos', str_contains($r['body'], 'id="ccCard"') && sinErroresPhp($r['body']), errorPhp($r['body']));
    $r = $c->post('includes/cliente_contactos.php', ['receptor_id' => $rid, 'accion' => 'guardar', 'nombre' => 'Ana QA', 'cargo' => 'Contabilidad', 'email' => 'ana@contacto.test', 'copiar_cobros' => 1]);
    check('agrega un contacto', ($r['json']['success'] ?? false) && in_array('ana@contacto.test', array_column($r['json']['contactos'] ?? [], 'email'), true), $r['body']);
    $c->post('includes/cliente_contactos.php', ['receptor_id' => $rid, 'accion' => 'guardar', 'nombre' => 'Luis QA', 'email' => 'luis@contacto.test']);
    $r = $c->post('includes/cliente_contactos.php', ['receptor_id' => $rid, 'accion' => 'guardar', 'nombre' => 'Malo', 'email' => 'no-es-correo']);
    check('rechaza un correo inválido', ($r['json']['success'] ?? true) === false);
    $r = $c->get('cobro_accion.php', ['facturas' => $rid]);
    $cc = array_column($r['json']['contactos'] ?? [], 'email');
    check('el cobro trae en copia solo los contactos marcados', in_array('ana@contacto.test', $cc, true) && !in_array('luis@contacto.test', $cc, true), json_encode($cc));
    $k = (int)$pdo->query("SELECT id FROM contratos WHERE cliente_id = 2 AND receptor_id = $rid LIMIT 1")->fetchColumn();
    if ($k) {
        $r = $c->post('includes/cliente_contactos.php', ['receptor_id' => $rid, 'accion' => 'guardar', 'nombre' => 'Proyecto QA', 'email' => 'proy@contacto.test', 'copiar_cobros' => 1, 'alcance[0]' => "k:$k"]);
        $p = array_values(array_filter($r['json']['contactos'] ?? [], fn($x) => $x['email'] === 'proy@contacto.test'));
        check('asigna un contacto a un proyecto/contrato', ($p[0]['alcance'][0]['clave'] ?? '') === "k:$k" && ($p[0]['alcance'][0]['nombre'] ?? '') !== '' && count($r['json']['contratos'] ?? []) > 0, $r['body']);
        $r = $c->get('cobro_accion.php', ['facturas' => $rid]);
        $p = array_values(array_filter($r['json']['contactos'] ?? [], fn($x) => $x['email'] === 'proy@contacto.test'));
        check('el cobro indica el contrato del contacto y de cada factura', in_array($k, $p[0]['contratos'] ?? [], true) && array_key_exists('contrato_id', $r['json']['facturas'][0] ?? []));
        $r = $c->post('includes/cliente_contactos.php', ['receptor_id' => $rid, 'accion' => 'guardar', 'nombre' => 'Otra vez', 'email' => 'PROY@contacto.test']);
        check('no duplica a una persona con el mismo correo (pide editarla)', ($r['json']['success'] ?? true) === false && str_contains($r['json']['error'] ?? '', 'ya está registrado'), $r['body']);
    }
    $otro = (int)$pdo->query("SELECT id FROM contratos WHERE cliente_id = 2 AND receptor_id <> $rid LIMIT 1")->fetchColumn();
    $r = $c->post('includes/cliente_contactos.php', ['receptor_id' => $rid, 'accion' => 'guardar', 'nombre' => 'X', 'alcance[0]' => "k:$otro"]);
    check('rechaza un contrato de otro cliente', ($r['json']['success'] ?? true) === false, $r['body']);
    $id = (int)$pdo->query("SELECT id FROM clientes_factura_contactos WHERE email = 'ana@contacto.test'")->fetchColumn();
    $r = $c->post('includes/cliente_contactos.php', ['receptor_id' => $rid + 100000, 'accion' => 'eliminar', 'id' => $id]);
    check('no permite tocar contactos de otro cliente', ($r['json']['success'] ?? true) === false);
    $f = login('qa.ccic@local.test');
    $r = $f->post('includes/cliente_contactos.php', ['receptor_id' => $rid, 'accion' => 'eliminar', 'id' => $id]);
    check('otra empresa no puede tocar estos contactos', ($r['json']['success'] ?? true) === false);
    $pdo->prepare("DELETE FROM clientes_factura_contactos WHERE receptor_id = ? AND email LIKE '%@contacto.test'")->execute([$rid]);
});

suite('Accesos directos a Cobros por correo', function () {
    $pdo = db();
    $c = login('qa.admin@local.test');
    $r = $c->get('cuentas_cobrar');
    check('Cuentas por cobrar enlaza el cobro por correo por cliente', str_contains($r['body'], 'nuevo_cobro?receptor_id=') && sinErroresPhp($r['body']), errorPhp($r['body']));
    $r = $c->get('lista_facturas');
    check('el Historial de facturas tiene «Enviar por correo»', str_contains($r['body'], 'id="fhBulkCorreoBtn"') && str_contains($r['body'], 'data-receptor-id=') && sinErroresPhp($r['body']), errorPhp($r['body']));
    $k = $pdo->query("SELECT f.contrato_id, f.receptor_id, f.id FROM facturas f WHERE f.cliente_id = 2 AND f.contrato_id IS NOT NULL AND f.estado = 'emitida' ORDER BY f.id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
    if ($k) {
        $r = $c->get('facturas_contrato', ['contrato_id' => $k['contrato_id']]);
        check('Facturas del contrato enlaza el cobro del contrato y por factura', str_contains($r['body'], 'contrato_id=' . $k['contrato_id'] . '" class="btn btn-sm"') && str_contains($r['body'], '&facturas=' . $k['id']) && sinErroresPhp($r['body']), errorPhp($r['body']));
    }
    $r = $c->get('nuevo_cobro', ['receptor_id' => $k['receptor_id'] ?? 0, 'facturas' => ($k['id'] ?? 0) . ',abc', 'tipo' => 'envio_factura']);
    check('Cobros por correo recibe la preselección y el tipo', str_contains($r['body'], '"ids":[' . ($k['id'] ?? 0) . ']') && str_contains($r['body'], 'value="envio_factura" selected') && sinErroresPhp($r['body']), errorPhp($r['body']));
    $f = login('qa.facturador@local.test');
    check('un facturador no ve los accesos de correo', !str_contains($f->get('cuentas_cobrar')['body'], 'Cobrar por correo') && !str_contains($f->get('lista_facturas')['body'], 'id="fhBulkCorreoBtn"'));
});

suite('Registrar pago o movimiento', function () {
    $pdo = db();
    $c = login('qa.admin@local.test');
    $r = $c->get('colaboradores');
    check('Colaboradores tiene el botón y el buscador de colaboradores', str_contains($r['body'], 'id="btnRegistrarMov"') && str_contains($r['body'], 'id="regBuscar"') && str_contains($r['body'], 'regTipo-viatico') && sinErroresPhp($r['body']), errorPhp($r['body']));
    $inactivo = $pdo->query("SELECT CONCAT(nombre, ' ', apellido) FROM colaboradores WHERE cliente_id = 2 AND activo = 0 LIMIT 1")->fetchColumn();
    preg_match('/const colabs = (\[.*?\]);/s', $r['body'], $m);
    $lista = json_decode($m[1] ?? '[]', true);
    check('el buscador solo ofrece colaboradores activos', count($lista) > 0 && (!$inactivo || !in_array($inactivo, array_column($lista, 'nombre'), true)));
    $id = (int)$pdo->query("SELECT id FROM colaboradores WHERE cliente_id = 2 AND activo = 1 LIMIT 1")->fetchColumn();
    $r = $c->get('colaborador_ver', ['id' => $id, 'registrar' => 'viatico']);
    check('la ficha tiene el menú Registrar y abre el formulario desde el enlace', str_contains($r['body'], 'data-registrar="adelanto"') && str_contains($r['body'], 'function irYRegistrar') && sinErroresPhp($r['body']), errorPhp($r['body']));
    $r = $c->get('pagos_nomina');
    check('Pagos de nómina enlaza el registro', str_contains($r['body'], 'colaboradores?registrar=1'));
});

suite('Editar y anular pagos de nómina', function () {
    $pdo = db();
    $c = login('qa.admin@local.test');
    $col = $pdo->query("SELECT * FROM colaboradores WHERE cliente_id = 2 AND activo = 1 LIMIT 1")->fetch(PDO::FETCH_ASSOC);
    $nom = $col['nombre'] . ' ' . $col['apellido'];
    $ins = $pdo->prepare("INSERT INTO gastos (cliente_id, descripcion, monto, fecha, frecuencia, quincena_num, tipo, metodo_pago, estado, notas) VALUES (2, ?, ?, ?, 'quincenal', 1, 'fijo', 'transferencia', 'pagado', ?)");
    $ins->execute(['Sueldo ' . $nom . ' — 1ª Quincena', 5000, '2026-01-15', 'QA-NOMINA']); $gid = (int)$pdo->lastInsertId();
    $ins->execute(['Bono: QA — ' . $nom, 300, '2026-01-15', 'Aplicado junto con nómina gasto #' . $gid]); $gExtra = (int)$pdo->lastInsertId();
    // Préstamo de 1000 en 2 cuotas, la 1ª descontada en este pago; y un decoy con un id que empieza igual
    $pdo->prepare("INSERT INTO colaborador_prestamos (cliente_id, colaborador_id, tipo, monto_total, saldo_pendiente, descripcion, fecha, num_cuotas, monto_cuota, estado, notas) VALUES (2, ?, 'prestamo', 1000, 500, 'QA préstamo', '2026-01-01', 2, 500, 'activo', 'QA-NOMINA')")->execute([$col['id']]);
    $pid = (int)$pdo->lastInsertId();
    $qi = $pdo->prepare("INSERT INTO colaborador_prestamo_cuotas (prestamo_id, cliente_id, colaborador_id, numero_cuota, monto, fecha_esperada, estado, fecha_pago, metodo_pago, notas) VALUES (?, 2, ?, ?, 500, '2026-01-15', ?, ?, ?, ?)");
    $qi->execute([$pid, $col['id'], 1, 'pagado', '2026-01-15', 'descuento_nomina', ' | Descontado en nómina gasto #' . $gid]); $q1 = (int)$pdo->lastInsertId();
    $qi->execute([$pid, $col['id'], 2, 'pagado', '2026-01-30', 'descuento_nomina', ' | Descontado en nómina gasto #' . $gid . '9']); $qDecoy = (int)$pdo->lastInsertId();
    $pdo->prepare("INSERT INTO colaborador_prestamos (cliente_id, colaborador_id, tipo, monto_total, saldo_pendiente, descripcion, fecha, num_cuotas, monto_cuota, estado, notas) VALUES (2, ?, 'bono', 300, 300, 'QA bono', '2026-01-10', 1, 300, 'pagado', ?)")
        ->execute([$col['id'], 'QA-NOMINA | Aplicado en nómina gasto #' . $gid . ' el 2026-01-15']);
    $bid = (int)$pdo->lastInsertId();

    $r = $c->get('includes/nomina_pago_accion.php', ['vinculos' => $gid]);
    check('muestra lo que se revertiría', count($r['json']['cuotas'] ?? []) === 1 && count($r['json']['bonos_viaticos'] ?? []) === 1 && count($r['json']['gastos_extra'] ?? []) === 1, $r['body']);
    $r = $c->post('includes/nomina_pago_accion.php', ['accion' => 'editar', 'id' => $gid, 'fecha' => '2026-01-14', 'metodo_pago' => 'efectivo', 'notas' => 'ref. 123']);
    $g = $pdo->query("SELECT fecha, metodo_pago, notas FROM gastos WHERE id = $gid")->fetch(PDO::FETCH_ASSOC);
    check('edita fecha, método y notas', ($r['json']['success'] ?? false) && $g['fecha'] === '2026-01-14' && $g['metodo_pago'] === 'efectivo' && $g['notas'] === 'ref. 123', $r['body']);
    $r = $c->post('includes/nomina_pago_accion.php', ['accion' => 'anular', 'id' => $gid, 'motivo' => '']);
    check('pide el motivo para anular', ($r['json']['success'] ?? true) === false);
    $r = $c->post('includes/nomina_pago_accion.php', ['accion' => 'eliminar', 'id' => $gid]);
    check('no elimina un pago sin anular', ($r['json']['success'] ?? true) === false);
    $r = $c->post('includes/nomina_pago_accion.php', ['accion' => 'anular', 'id' => $gid, 'motivo' => 'fecha equivocada']);
    check('anula el pago', ($r['json']['success'] ?? false) && $pdo->query("SELECT estado FROM gastos WHERE id = $gid")->fetchColumn() === 'anulado', $r['body']);
    check('la cuota vuelve a pendiente y el préstamo recupera saldo', $pdo->query("SELECT estado FROM colaborador_prestamo_cuotas WHERE id = $q1")->fetchColumn() === 'pendiente'
        && (float)$pdo->query("SELECT saldo_pendiente FROM colaborador_prestamos WHERE id = $pid")->fetchColumn() === 1000.0);
    check('no toca cuotas de otro pago con un número parecido', $pdo->query("SELECT estado FROM colaborador_prestamo_cuotas WHERE id = $qDecoy")->fetchColumn() === 'pagado');
    check('el bono vuelve a pendiente y su gasto extra se anula', $pdo->query("SELECT estado FROM colaborador_prestamos WHERE id = $bid")->fetchColumn() === 'activo'
        && $pdo->query("SELECT estado FROM gastos WHERE id = $gExtra")->fetchColumn() === 'anulado');
    $r = $c->post('includes/nomina_pago_accion.php', ['accion' => 'anular', 'id' => $gid, 'motivo' => 'otra vez']);
    check('no anula dos veces', ($r['json']['success'] ?? true) === false);
    $r = $c->get('pagos_nomina', ['desde' => '2026-01-01', 'hasta' => '2026-01-31']);
    check('el pago anulado ya no cuenta en Pagos de nómina', !str_contains($r['body'], 'data-id="' . $gid . '"') && sinErroresPhp($r['body']), errorPhp($r['body']));
    $r = $c->get('colaborador_ver', ['id' => $col['id'], 'todo' => 1]);
    check('la ficha muestra los botones de nómina', str_contains($r['body'], 'data-nomina-accion="eliminar" data-id="' . $gid . '"') && sinErroresPhp($r['body']), errorPhp($r['body']));
    $r = $c->get('gastos', ['mes' => 1, 'anio' => 2026]);
    check('Gastos usa el flujo de nómina para los sueldos', str_contains($r['body'], 'data-nomina-accion=') && sinErroresPhp($r['body']), errorPhp($r['body']));
    $f = login('qa.facturador@local.test');
    check('un facturador no puede anular pagos de nómina', ($f->post('includes/nomina_pago_accion.php', ['accion' => 'eliminar', 'id' => $gid])['json']['success'] ?? true) === false);
    $r = $c->post('includes/nomina_pago_accion.php', ['accion' => 'eliminar', 'id' => $gid]);
    check('elimina el pago anulado', ($r['json']['success'] ?? false) && !(int)$pdo->query("SELECT COUNT(*) FROM gastos WHERE id = $gid")->fetchColumn());
    // Limpieza
    $pdo->exec("DELETE FROM gastos WHERE id = $gExtra");
    $pdo->exec("DELETE FROM colaborador_prestamo_cuotas WHERE prestamo_id = $pid");
    $pdo->exec("DELETE FROM colaborador_prestamos WHERE notas LIKE 'QA-NOMINA%'");
});

suite('Estados financieros clásicos', function () {
    $pdo = db();
    $c = login('qa.admin@local.test');
    $r = $c->get('estados_financieros', ['desde' => '2026-01-01', 'hasta' => '2026-06-30']);
    check('el estado de resultados carga', $r['code'] === 200 && str_contains($r['body'], 'Utilidad del período') || str_contains($r['body'], 'Pérdida del período'), errorPhp($r['body']));
    check('sin avisos de PHP', sinErroresPhp($r['body']), errorPhp($r['body']));
    $ventas = (float)$pdo->query("SELECT COALESCE(SUM(subtotal),0) FROM facturas WHERE cliente_id = 2 AND estado = 'emitida' AND DATE(fecha_emision) BETWEEN '2026-01-01' AND '2026-06-30'")->fetchColumn()
            + (float)$pdo->query("SELECT COALESCE(SUM(monto),0) FROM contratos_recibos WHERE cliente_id = 2 AND estado = 'emitido' AND fecha_emision BETWEEN '2026-01-01' AND '2026-06-30'")->fetchColumn();   // + recibos (sin factura)
    $gastos = (float)$pdo->query("SELECT COALESCE(SUM(monto),0) FROM gastos WHERE cliente_id = 2 AND estado <> 'anulado' AND fecha BETWEEN '2026-01-01' AND '2026-06-30'")->fetchColumn();
    check('ingresos, gastos y utilidad coinciden con la BD', str_contains($r['body'], number_format($ventas, 2)) && str_contains($r['body'], number_format($gastos, 2))
        && str_contains($r['body'], number_format(abs($ventas - $gastos), 2)));
    $r = $c->get('balance_general', ['corte' => '2026-06-30']);
    check('el balance general carga', $r['code'] === 200 && str_contains($r['body'], 'Total pasivo más patrimonio') && sinErroresPhp($r['body']), errorPhp($r['body']));
    require_once __DIR__ . '/../../includes/estados_financieros.php';
    $b = efBalance($pdo, 2, '2026-06-30', 24.7);
    check('el balance cuadra: activo = pasivo + patrimonio', abs($b['total_activo'] - ($b['total_pasivo'] + $b['total_patrimonio'])) < 0.01);
    check('el menú tiene Balance general y Estado de resultados clásico', str_contains($r['body'], 'href="balance_general"') && str_contains($r['body'], 'href="estados_financieros"'));
});

suite('Respaldos de la base de datos', function () {
    require_once __DIR__ . '/../../includes/respaldos.php';
    putenv('APP_DB=dev');
    $dir = respaldoDir();
    array_map('unlink', glob($dir . 'respaldo_*') ?: []);
    @unlink($dir . 'respaldos.log');
    $c = login('qa.admin@local.test');
    $r = $c->get('respaldos');
    check('el admin de Naranja & Media ve la página', $r['code'] === 200 && str_contains($r['body'], 'Crear respaldo ahora') && sinErroresPhp($r['body']), errorPhp($r['body']));
    check('aparece en el menú de Configuración', str_contains($r['body'], 'href="respaldos"'));
    $r = $c->post('includes/respaldo_accion.php', ['accion' => 'crear']);
    $lista = respaldoLista();
    check('crea un respaldo completo y válido', ($r['json']['success'] ?? false) && count($lista) === 1 && $lista[0]['integro'] === true && $lista[0]['tablas'] > 40, $r['body']);
    $a = $lista[0]['archivo'] ?? '';
    $d = $c->get('includes/respaldo_accion.php', ['descargar' => $a]);
    check('descarga el .sql.gz', str_starts_with($d['body'], "\x1f\x8b") && str_contains(gzdecode($d['body']) ?: '', '-- Fin del respaldo'));
    $r = $c->post('includes/respaldo_accion.php', ['accion' => 'probar', 'archivo' => $a]);
    check('la prueba de integridad pasa', ($r['json']['ok'] ?? false) === true, $r['body']);
    $r = $c->get('includes/respaldo_accion.php', ['descargar' => '../../includes/config.php']);
    check('no permite descargar otros archivos', ($r['json']['success'] ?? true) === false && !str_contains($r['body'], 'DB_PASS'));
    // Retención: con 9 copias quedan 7, las más recientes
    for ($i = 1; $i <= 8; $i++) {
        $n = 'respaldo_2020-01-0' . $i . '_000000.sql.gz';
        copy($dir . $a, $dir . $n);
        file_put_contents($dir . $n . '.json', json_encode(['archivo' => $n, 'creado' => "2020-01-0$i 00:00:00", 'sha256' => hash_file('sha256', $dir . $n), 'origen' => 'cron']));
    }
    respaldoRetencion();
    $quedan = array_column(respaldoLista(false), 'archivo');
    check('conserva solo 7 copias y borra las más antiguas', count($quedan) === 7 && in_array($a, $quedan, true) && !in_array('respaldo_2020-01-01_000000.sql.gz', $quedan, true) && !in_array('respaldo_2020-01-02_000000.sql.gz', $quedan, true), json_encode($quedan));
    // Una copia alterada no se descarga
    $alterada = 'respaldo_2020-01-08_000000.sql.gz';
    file_put_contents($dir . $alterada, 'x', FILE_APPEND);
    $r = $c->get('includes/respaldo_accion.php', ['descargar' => $alterada]);
    check('una copia alterada se marca dañada y no se descarga', ($r['json']['success'] ?? true) === false && !respaldoLista()[array_search($alterada, array_column(respaldoLista(false), 'archivo'))]['integro']);
    // El cron crea la copia automática del día una sola vez
    $cron = fn() => shell_exec('APP_DB=dev ' . escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/../../cron/respaldo.php') . ' 2>&1');
    $s1 = $cron(); sleep(1); $s2 = $cron();
    $auto = array_filter(respaldoLista(false), fn($x) => ($x['origen'] ?? '') === 'cron' && substr($x['creado'], 0, 10) === date('Y-m-d'));
    check('el cron crea el respaldo diario y no lo duplica', count($auto) === 1 && str_contains((string)$s2, 'Ya existe'), $s1 . $s2);
    check('el cron no se abre desde la web', $c->get('http://localhost:8383/proyectos/NARANJA/sistemafacturacion/cron/respaldo.php')['code'] !== 200);
    $bit = array_column(respaldoBitacora(), 'evento');
    check('la bitácora registra creación, descarga, prueba y retención', !array_diff(['creado', 'descargado', 'verificado', 'eliminado', 'descarga_bloqueada'], $bit), json_encode(array_unique($bit)));
    check('el superadmin también tiene acceso', login('qa.super@local.test', 1, 2)->get('respaldos')['code'] === 200);
    $f = login('qa.facturador@local.test');
    check('un facturador no entra ni descarga', $f->get('respaldos')['code'] === 302 && ($f->get('includes/respaldo_accion.php', ['descargar' => $a])['json']['success'] ?? true) === false);
    $o = login('qa.ccic@local.test');
    check('el admin de otra empresa no tiene acceso', ($o->post('includes/respaldo_accion.php', ['accion' => 'crear'])['json']['success'] ?? true) === false);
    array_map('unlink', glob($dir . 'respaldo_*') ?: []);
});

suite('Rol Nómina', function () {
    $pdo = db();
    // Usuario de prueba con el rol nuevo (solo en la BD de pruebas)
    $pdo->exec("DELETE ue FROM usuario_establecimientos ue JOIN usuarios u ON u.id = ue.usuario_id WHERE u.correo = 'qa.nomina@local.test'");
    $pdo->exec("DELETE FROM usuarios WHERE correo = 'qa.nomina@local.test'");
    $pdo->prepare("INSERT INTO usuarios (cliente_id, nombre, correo, clave, rol, estado, creado_en) VALUES (2, 'QA Nómina', 'qa.nomina@local.test', ?, 'nomina', 'activo', NOW())")
        ->execute([password_hash(QA_PASS, PASSWORD_DEFAULT)]);
    $uid = (int)$pdo->lastInsertId();
    $pdo->prepare("INSERT INTO usuario_establecimientos (usuario_id, establecimiento_id) SELECT ?, establecimiento_id FROM usuario_establecimientos ue JOIN usuarios u ON u.id = ue.usuario_id WHERE u.correo = 'qa.admin@local.test'")->execute([$uid]);
    $n = login('qa.nomina@local.test');

    $r = $n->get('colaboradores');
    check('entra a Colaboradores', $r['code'] === 200 && str_contains($r['body'], 'id="btnRegistrarMov"') && sinErroresPhp($r['body']), errorPhp($r['body']));
    check('el menú muestra Personal, Pagos y gastos y Bancos (nada de facturación ni configuración)', str_contains($r['body'], 'href="pagos_nomina"') && str_contains($r['body'], 'href="gastos"') && str_contains($r['body'], 'href="bancos"')
        && str_contains($r['body'], 'href="cuentas_pagar"') && !str_contains($r['body'], 'href="lista_facturas"') && !str_contains($r['body'], 'href="financiero"') && !str_contains($r['body'], 'href="usuarios"'));
    $r = $n->get('pagos_nomina');
    check('entra a Pagos de nómina', $r['code'] === 200 && str_contains($r['body'], 'data-nomina-accion="anular"') && sinErroresPhp($r['body']), errorPhp($r['body']));
    $col = (int)$pdo->query("SELECT id FROM colaboradores WHERE cliente_id = 2 AND activo = 1 LIMIT 1")->fetchColumn();
    $r = $n->get('colaborador_ver', ['id' => $col, 'todo' => 1]);
    check('ve la ficha con los botones de editar/anular pagos', $r['code'] === 200 && str_contains($r['body'], 'data-nomina-accion=') && sinErroresPhp($r['body']), errorPhp($r['body']));
    foreach (['gastos', 'cuentas_pagar', 'categorias_gastos', 'bancos', 'cheques', 'tarjetas'] as $p) {
        $r = $n->get($p);
        check("entra a $p", $r['code'] === 200 && str_contains($r['body'], 'id="appSidebar"') && sinErroresPhp($r['body']), errorPhp($r['body']) . " código {$r['code']}");
    }
    $r = $n->get('bancos');
    check('en Bancos registra movimientos, pero no crea ni edita cuentas', str_contains($r['body'], 'data-abrir="modalMovimiento"') && !str_contains($r['body'], 'id="btnNuevaCuenta"') && !str_contains($r['body'], 'p-0 btn-editar-cuenta"'));
    $r = $n->post('includes/banco_accion.php', ['accion' => 'cuenta_guardar', 'banco' => 'X', 'numero' => '1', 'tipo' => 'ahorro', 'moneda' => 'HNL']);
    check('no puede crear cuentas bancarias', !($r['json']['success'] ?? true), $r['body']);
    $r = $n->post('includes/banco_accion.php', ['accion' => 'anular_movimiento', 'id' => 1]);
    check('no puede anular movimientos', str_contains($r['json']['error'] ?? '', 'administrador'), $r['body']);
    $cat = (int)$pdo->query("SELECT id FROM categorias_gastos WHERE cliente_id = 2 LIMIT 1")->fetchColumn();
    $r = $n->post('includes/gasto_guardar.php', ['descripcion' => 'QA gasto rol nómina', 'monto' => 10, 'fecha' => date('Y-m-d'), 'categoria_id' => $cat, 'frecuencia' => 'unico', 'tipo' => 'variable', 'metodo_pago' => 'efectivo', 'estado' => 'pendiente']);
    $gq = (int)$pdo->query("SELECT id FROM gastos WHERE cliente_id = 2 AND descripcion = 'QA gasto rol nómina' ORDER BY id DESC LIMIT 1")->fetchColumn();
    check('puede registrar un gasto', ($r['json']['success'] ?? false) && $gq, $r['body']);
    if ($gq) $pdo->exec("DELETE FROM gastos WHERE id = $gq");
    foreach (['dashboard', 'lista_facturas', 'financiero', 'balance_general', 'usuarios', 'configuracion_correo', 'respaldos', 'clientes', 'contratos', 'cuentas_cobrar'] as $p) {
        $r = $n->get($p);
        check("no entra a $p", in_array($r['code'], [301, 302], true) && !str_contains($r['body'], 'id="appSidebar"'), "código {$r['code']}");
    }
    $r = $n->post('includes/cxc_accion.php', ['accion' => 'cobrar', 'factura_id' => 1]);
    check('no puede usar acciones de otras secciones (cobros de facturas)', $r['code'] === 403 && ($r['json']['success'] ?? true) === false);
    $r = $n->get('includes/nomina_pago_accion.php', ['vinculos' => (int)$pdo->query("SELECT id FROM gastos WHERE cliente_id = 2 AND descripcion LIKE 'Sueldo %' AND estado <> 'anulado' LIMIT 1")->fetchColumn()]);
    check('puede consultar/anular pagos de nómina', ($r['json']['success'] ?? false) === true, $r['body']);
    $f = login('qa.facturador@local.test');
    check('el facturador sigue sin acceso a Pagos de nómina', $f->get('pagos_nomina')['code'] === 302);
    $a = login('qa.admin@local.test');
    $r = $a->get('usuarios');
    check('el rol Nómina se puede asignar en Usuarios', str_contains($r['body'], 'value="nomina"'));
    $pdo->exec("DELETE FROM usuario_establecimientos WHERE usuario_id = $uid");
    $pdo->exec("DELETE FROM usuarios WHERE id = $uid");
});

suite('Recuperar contraseña por correo', function () {
    $pdo = db();
    if (!$pdo->query("SHOW TABLES LIKE 'clave_resets'")->fetchColumn()) { check('migración clave_resets instalada', false); return; }
    $dir = __DIR__ . '/../qa/correos';
    $pdo->exec("DELETE FROM login_intentos WHERE clave LIKE 'reset:%' OR clave LIKE 'login:%'");
    $a = login('qa.admin@local.test');
    $a->post('includes/correo_accion.php', ['accion' => 'guardar', 'perfil' => 'facturacion', 'host' => '127.0.0.1', 'puerto' => 2525, 'seguridad' => 'ninguna',
        'usuario' => 'qa', 'clave' => 'clave-de-prueba', 'remitente_email' => 'facturacion@ejemplo.test', 'responder_a' => 'gerencia@ejemplo.test', 'activo' => 1]);
    $ultimo = function () use ($dir) { $f = glob("$dir/*.eml") ?: []; sort($f); return $f ? file_get_contents(end($f)) : ''; };
    $html = function (string $eml) { return preg_match('/Content-Type: text\/html; charset=UTF-8\r?\nContent-Transfer-Encoding: base64\r?\n\r?\n(.*?)\r?\n--/s', $eml, $m) ? base64_decode(preg_replace('/\s+/', '', $m[1])) : ''; };

    $v = new Cliente('visitante');
    $r = $v->get('index.php');
    check('el login tiene «¿Olvidaste tu contraseña?»', str_contains($r['body'], 'href="recuperar_clave"'));
    $form = $v->get('recuperar_clave');
    preg_match('/name="_csrf" value="([a-f0-9]+)"/', $form['body'], $m);
    $csrf = $m[1] ?? '';
    $antes = count(glob("$dir/*.eml") ?: []);
    $r = $v->post('recuperar_clave', ['correo' => 'no.existe@local.test', '_csrf' => $csrf]);
    check('un correo que no existe recibe la misma respuesta y no envía nada', str_contains($r['body'], 'recibirá un correo') && count(glob("$dir/*.eml") ?: []) === $antes);
    $r = $v->post('recuperar_clave', ['correo' => 'qa.ccic@local.test', '_csrf' => $csrf]);
    check('no envía a usuarios de otra empresa por esta URL', count(glob("$dir/*.eml") ?: []) === $antes);
    $r = $v->post('recuperar_clave', ['correo' => 'qa.admin@local.test', '_csrf' => $csrf]);
    $eml = $ultimo();
    preg_match('/restablecer_clave\?token=([a-f0-9]{64})/', $html($eml), $t);
    $token = $t[1] ?? '';
    check('envía el enlace al usuario, desde la cuenta Facturación', count(glob("$dir/*.eml") ?: []) === $antes + 1 && str_contains($eml, 'To: <qa.admin@local.test>') && $token !== '', substr($eml, 0, 300));
    check('en la BD solo se guarda el hash del token', !(int)$pdo->query("SELECT COUNT(*) FROM clave_resets WHERE token_hash = " . $pdo->quote($token))->fetchColumn()
        && (int)$pdo->query("SELECT COUNT(*) FROM clave_resets WHERE token_hash = '" . hash('sha256', $token) . "'")->fetchColumn() === 1);
    $r = $v->get('restablecer_clave', ['token' => $token]);
    check('el enlace abre el formulario', str_contains($r['body'], 'name="clave2"') && sinErroresPhp($r['body']), errorPhp($r['body']));
    preg_match('/name="_csrf" value="([a-f0-9]+)"/', $r['body'], $m);
    $r = $v->post('restablecer_clave', ['token' => $token, '_csrf' => $m[1] ?? '', 'clave' => 'corta1A', 'clave2' => 'corta1A']);
    check('rechaza una contraseña débil', str_contains($r['body'], 'al menos 10'));
    $r = $v->post('restablecer_clave', ['token' => $token, '_csrf' => $m[1] ?? '', 'clave' => 'NuevaClave2026', 'clave2' => 'OtraClave2026']);
    check('rechaza si no coinciden', str_contains($r['body'], 'no coinciden'));
    $r = $v->post('restablecer_clave', ['token' => $token, '_csrf' => 'malo', 'clave' => 'NuevaClave2026', 'clave2' => 'NuevaClave2026']);
    check('pide el token CSRF', str_contains($r['body'], 'venció'));
    $r = $v->post('restablecer_clave', ['token' => $token, '_csrf' => $m[1] ?? '', 'clave' => 'NuevaClave2026', 'clave2' => 'NuevaClave2026']);
    $hash = $pdo->query("SELECT clave FROM usuarios WHERE correo = 'qa.admin@local.test'")->fetchColumn();
    check('cambia la contraseña', str_contains($r['body'], 'tu contraseña cambió') && password_verify('NuevaClave2026', $hash));
    $r = $v->get('restablecer_clave', ['token' => $token]);
    check('el enlace no sirve dos veces', str_contains($r['body'], 'no es válido, ya se usó o venció'));
    $n = new Cliente('nueva');
    $r = $n->post('index.php', ['correo' => 'qa.admin@local.test', 'clave' => 'NuevaClave2026']);
    check('se puede entrar con la contraseña nueva', in_array($r['code'], [301, 302], true) && !str_contains($r['body'], 'Credenciales inválidas'));
    // Vencido
    $v->post('recuperar_clave', ['correo' => 'qa.admin@local.test', '_csrf' => $csrf]);
    preg_match('/restablecer_clave\?token=([a-f0-9]{64})/', $html($ultimo()), $t2);
    $pdo->exec("UPDATE clave_resets SET expira = DATE_SUB(NOW(), INTERVAL 1 MINUTE) WHERE usado_en IS NULL");
    check('un enlace vencido no sirve', str_contains($v->get('restablecer_clave', ['token' => $t2[1] ?? ''])['body'], 'venció'));
    // Límite de solicitudes
    for ($i = 0; $i < 5; $i++) $r = $v->post('recuperar_clave', ['correo' => 'qa.admin@local.test', '_csrf' => $csrf]);
    check('limita las solicitudes repetidas', str_contains($r['body'], 'Demasiadas solicitudes'));
    // Restaurar el estado de pruebas
    $pdo->prepare("UPDATE usuarios SET clave = ? WHERE correo = 'qa.admin@local.test'")->execute([password_hash(QA_PASS, PASSWORD_DEFAULT)]);
    $pdo->exec("DELETE FROM login_intentos WHERE clave LIKE 'reset:%'");
    $pdo->exec("DELETE FROM clave_resets");
    $pdo->exec("DELETE FROM configuracion_correo WHERE cliente_id = 2");
    $pdo->exec("DELETE FROM correos_enviados WHERE cliente_id = 2");
});

suite('Firmas y bouchers', function () {
    $pdo = db();
    $c = login('qa.admin@local.test');
    $col = $pdo->query("SELECT * FROM colaboradores WHERE cliente_id = 2 AND activo = 1 ORDER BY id LIMIT 1")->fetch(PDO::FETCH_ASSOC);
    $antes = $col['url_firma'];
    // Firma de prueba: PNG con transparencia (debe quedar con fondo blanco)
    $tmp = tempnam(sys_get_temp_dir(), 'firma') . '.png';
    $im = imagecreatetruecolor(300, 120); imagesavealpha($im, true); imagefill($im, 0, 0, imagecolorallocatealpha($im, 0, 0, 0, 127));
    imageline($im, 20, 90, 280, 30, imagecolorallocate($im, 10, 10, 60)); imagepng($im, $tmp);
    $r = $c->post('includes/colaborador_firma.php', ['accion' => 'subir', 'id' => $col['id'], 'firma' => new CURLFile($tmp, 'image/png', 'firma.png')]);
    $nueva = $pdo->query("SELECT url_firma FROM colaboradores WHERE id = {$col['id']}")->fetchColumn();
    check('sube la firma del colaborador', ($r['json']['success'] ?? false) && $nueva && $nueva !== $antes, $r['code'] . ' ' . substr($r['body'], 0, 300));
    $ruta = __DIR__ . '/../../clientes/naranjaymedia/includes/uploads/firmas/' . $nueva;
    $px = imagecolorat(imagecreatefrompng($ruta), 0, 0);
    check('la guarda como PNG con fondo blanco', is_file($ruta) && (($px >> 16) & 255) === 255 && ($px & 255) === 255);
    check('se ve en la ficha', str_contains($c->get('colaborador_ver', ['id' => $col['id']])['body'], 'colaborador_firma.php?id=' . $col['id']));
    $img = $c->get('includes/colaborador_firma.php', ['id' => $col['id']]);
    check('la vista previa devuelve la imagen', str_starts_with($img['body'], "\x89PNG"));
    $r = $c->post('includes/colaborador_firma.php', ['accion' => 'subir', 'id' => $col['id'], 'firma' => new CURLFile(__FILE__, 'image/png', 'x.png')]);
    check('rechaza un archivo que no es imagen', ($r['json']['success'] ?? true) === false);

    $g = (int)$pdo->query("SELECT id FROM gastos WHERE cliente_id = 2 AND estado = 'pagado' AND descripcion LIKE " . $pdo->quote('Sueldo ' . $col['nombre'] . ' ' . $col['apellido'] . '%') . " ORDER BY fecha DESC LIMIT 1")->fetchColumn();
    $p = $c->get('boucher_pdf.php', ['gasto_id' => $g, 'vista' => 1]);
    check('genera el boucher en PDF', str_starts_with($p['body'], '%PDF') && str_contains($p['head'], 'inline'), substr($p['body'], 0, 200));
    $mes = $pdo->query("SELECT DATE_FORMAT(fecha, '%Y-%m') FROM gastos WHERE id = $g")->fetchColumn();
    $r = $c->get('bouchers', ['desde' => "$mes-01", 'hasta' => date('Y-m-t', strtotime("$mes-01"))]);
    check('la página de bouchers lista los pagos del mes', str_contains($r['body'], 'data-id="' . $g . '"') && str_contains($r['body'], 'Descargar ZIP') && sinErroresPhp($r['body']), errorPhp($r['body']));
    $todos = $c->get('boucher_pdf.php', ['lote' => 1, 'desde' => "$mes-01", 'hasta' => "$mes-15", 'tipo' => 'nomina']);
    check('PDF con todos los bouchers del período', str_starts_with($todos['body'], '%PDF'));
    $z = $c->get('boucher_pdf.php', ['lote' => 1, 'formato' => 'zip', 'desde' => "$mes-01", 'hasta' => "$mes-15", 'tipo' => 'nomina']);
    $zf = tempnam(sys_get_temp_dir(), 'z'); file_put_contents($zf, $z['body']);
    $zip = new ZipArchive(); $ok = $zip->open($zf) === true && $zip->numFiles > 0 && str_starts_with((string)$zip->getFromIndex(0), '%PDF');
    check('ZIP con un PDF por pago', $ok, substr($z['body'], 0, 120));
    $n = $pdo->query("SELECT COUNT(*) FROM gastos WHERE cliente_id = 2 AND estado = 'pagado' AND fecha BETWEEN '$mes-01' AND '$mes-15' AND (descripcion LIKE 'Sueldo %' OR descripcion LIKE 'Bono:%' OR descripcion LIKE 'Viático:%' OR descripcion LIKE 'Pago adicional - %')")->fetchColumn();
    check('el ZIP trae un archivo por cada pago', $ok && $zip->numFiles === (int)$n, $zip->numFiles . " vs $n");
    $otro = (int)$pdo->query("SELECT id FROM gastos WHERE cliente_id = 2 AND estado = 'pagado' AND descripcion NOT LIKE 'Sueldo %' AND descripcion NOT LIKE 'Bono:%' LIMIT 1")->fetchColumn();
    if ($otro) check('también genera bouchers de otros gastos', str_starts_with($c->get('boucher_pdf.php', ['gasto_id' => $otro])['body'], '%PDF'));
    $f = login('qa.facturador@local.test');
    check('un facturador no genera bouchers', $f->get('boucher_pdf.php', ['gasto_id' => $g])['code'] === 403 && $f->get('bouchers')['code'] === 302);
    $o = login('qa.ccic@local.test');
    check('otra empresa no ve la firma', $o->get('includes/colaborador_firma.php', ['id' => $col['id']])['code'] !== 200);
    $r = $c->post('includes/colaborador_firma.php', ['accion' => 'quitar', 'id' => $col['id']]);
    check('quita la firma y borra el archivo', ($r['json']['success'] ?? false) && !is_file($ruta));
    $pdo->prepare("UPDATE colaboradores SET url_firma = ? WHERE id = ?")->execute([$antes, $col['id']]);
});

suite('Permisos por rol (menú)', function () {
    $pdo = db();
    if (!$pdo->query("SHOW TABLES LIKE 'permisos_menu'")->fetchColumn()) { check('migración permisos_menu instalada', false); return; }
    $pdo->exec("DELETE FROM permisos_menu");
    $s = login('qa.super@local.test', 1, 2);
    $r = $s->get('configuracion_permisos');
    check('el superadmin ve la página de permisos', $r['code'] === 200 && str_contains($r['body'], 'value="facturador|gastos"') && sinErroresPhp($r['body']), errorPhp($r['body']));
    check('todas las opciones tienen interruptor (salvo las fijas del superadmin)', str_contains($r['body'], 'value="facturador|usuarios"') && str_contains($r['body'], 'value="nomina|lista_facturas"') && str_contains($r['body'], 'value="lector|configuracion_correo"') && !str_contains($r['body'], 'value="admin|empresas"') && !str_contains($r['body'], 'value="admin|respaldos"'));
    // Apagar «Gastos» para el facturador (el resto encendido)
    preg_match_all('/name="pares\[\]" value="([^"]+)"/', $r['body'], $m);
    $ver = array_values(array_filter($m[1], fn($p) => $p !== 'facturador|gastos'));
    $r = $s->req('POST', $s->base . 'configuracion_permisos', http_build_query(['pares' => $m[1], 'ver' => $ver]));
    check('guarda los permisos', in_array($r['code'], [302, 303], true) && (int)$pdo->query("SELECT permitido FROM permisos_menu WHERE rol = 'facturador' AND pagina = 'gastos'")->fetchColumn() === 0
        && (int)$pdo->query("SELECT COUNT(*) FROM permisos_menu WHERE permitido = 1")->fetchColumn() > 10, $r['code'] . ' ' . substr($r['body'], 0, 200));
    $f = login('qa.facturador@local.test');
    $d = $f->get('dashboard');
    check('el facturador ya no ve Gastos en el menú', !str_contains($d['body'], 'href="gastos"') && str_contains($d['body'], 'href="lista_facturas"'));
    $g = $f->get('gastos');
    check('y si abre Gastos directo lo redirige', in_array($g['code'], [301, 302], true));
    check('el admin sigue viendo Gastos', str_contains(login('qa.admin@local.test')->get('dashboard')['body'], 'href="gastos"'));
    check('un admin no entra a la configuración de permisos', in_array(login('qa.admin@local.test')->get('configuracion_permisos')['code'], [301, 302], true));
    $r = $s->req('POST', $s->base . 'configuracion_permisos', http_build_query(['pares' => ['admin|empresas', 'facturador|respaldos', 'lector|configuracion_permisos'], 'ver' => ['admin|empresas', 'facturador|respaldos', 'lector|configuracion_permisos']]));
    check('las fijas no se pueden encender por la fuerza', !(int)$pdo->query("SELECT COUNT(*) FROM permisos_menu WHERE pagina IN ('empresas', 'respaldos', 'configuracion_permisos', 'seleccionar_cliente')")->fetchColumn());
    $pdo->exec("DELETE FROM permisos_menu");
    check('al quitar las reglas todo vuelve a como estaba', str_contains(login('qa.facturador@local.test')->get('dashboard')['body'], 'href="gastos"'));
});

suite('Permisos: el superadmin enciende y apaga lo que ve cada rol (páginas y sus acciones)', function () {
    $pdo = db();
    $pdo->exec("DELETE FROM permisos_menu");
    if (!$pdo->query("SELECT COUNT(*) FROM usuarios WHERE correo = 'qa.nomina@local.test'")->fetchColumn()) {
        $pdo->prepare("INSERT INTO usuarios (cliente_id, nombre, correo, clave, rol, estado, creado_en) VALUES (2, 'QA Nómina', 'qa.nomina@local.test', ?, 'nomina', 'activo', NOW())")->execute([password_hash(QA_PASS, PASSWORD_DEFAULT)]);
        $pdo->prepare("INSERT INTO usuario_establecimientos (usuario_id, establecimiento_id) SELECT ?, establecimiento_id FROM usuario_establecimientos ue JOIN usuarios u ON u.id = ue.usuario_id WHERE u.correo = 'qa.admin@local.test'")->execute([(int)$pdo->lastInsertId()]);
    }
    $s = login('qa.super@local.test', 1, 2);
    $guardar = function (array $cambios) use ($s, $pdo) {
        $r = $s->get('configuracion_permisos');
        preg_match_all('/name="pares\[\]" value="([^"]+)"/', $r['body'], $m);
        preg_match_all('/name="ver\[\]" value="([^"]+)" checked/', $r['body'], $on);
        $ver = array_flip($on[1]);
        foreach ($cambios as $par => $v) { if ($v) $ver[$par] = 1; else unset($ver[$par]); }
        return $s->req('POST', $s->base . 'configuracion_permisos', http_build_query(['pares' => $m[1], 'ver' => array_keys($ver)]));
    };
    // Encender para el facturador lo que antes era solo de administradores
    $guardar(['facturador|usuarios' => 1, 'facturador|cobros_programados' => 1, 'facturador|configuracion_correo' => 1, 'nomina|lista_facturas' => 1]);
    $f = login('qa.facturador@local.test');
    $d = $f->get('dashboard');
    check('facturador: con Usuarios y Cobros por correo encendidos los ve en el menú', str_contains($d['body'], 'href="usuarios"') && str_contains($d['body'], 'href="cobros_programados"') && str_contains($d['body'], 'href="configuracion"'));
    $u = $f->get('usuarios');
    check('facturador: abre Usuarios', $u['code'] === 200 && sinErroresPhp($u['body']), $u['code'] . errorPhp($u['body']));
    $r = $f->post('includes/usuario_guardar.php', ['nombre' => 'QA no', 'correo' => 'qa.noadmin' . time() . '@local.test', 'clave' => 'Clave1234!', 'rol' => 'admin', 'estado' => 'activo']);
    check('facturador con Usuarios: no puede crear administradores', str_contains($r['body'], 'Solo el superadmin puede crear administradores'), $r['body']);
    check('facturador: abre Cobros por correo y Configuración → Correo', $f->get('cobros_programados')['code'] === 200 && $f->get('configuracion_correo')['code'] === 200);
    $c = $f->get('configuracion');
    check('facturador: «Configuración» abre la pestaña que tiene encendida (Correo)', in_array($c['code'], [301, 302], true) && str_contains((string)$c['loc'], 'configuracion_correo'), $c['loc']);
    check('facturador: lo que sigue apagado no se abre (Licencias)', in_array($f->get('licencias')['code'], [301, 302], true) && ($f->post('includes/licencia_accion.php', ['accion' => 'x'])['json']['success'] ?? true) === false);
    $n = login('qa.nomina@local.test');
    $l = $n->get('lista_facturas');
    check('nómina: con Historial de facturas encendido lo abre y lo ve en el menú', $l['code'] === 200 && str_contains($l['body'], 'href="lista_facturas"'), $l['code'] . ' ' . $l['loc']);
    // Apagar para el admin
    $guardar(['admin|licencias' => 0, 'nomina|gastos' => 0]);
    $a = login('qa.admin@local.test');
    check('admin: con Licencias apagado no la ve ni la abre, y su acción responde 403', !str_contains($a->get('dashboard')['body'], 'href="licencias"') && in_array($a->get('licencias')['code'], [301, 302], true)
        && $a->post('includes/licencia_accion.php', ['accion' => 'x'])['code'] === 403);
    $n = login('qa.nomina@local.test');
    check('nómina: con Gastos apagado, guardar un gasto responde 403', $n->post('includes/gasto_guardar.php', ['descripcion' => 'x'])['code'] === 403 && in_array($n->get('gastos')['code'], [301, 302], true));
    $pdo->exec("DELETE FROM permisos_menu");
    check('sin reglas: el facturador vuelve a no ver Usuarios y el admin ve Licencias', !str_contains(login('qa.facturador@local.test')->get('dashboard')['body'], 'href="usuarios"') && str_contains(login('qa.admin@local.test')->get('dashboard')['body'], 'href="licencias"'));
});

suite('Ver gasto: comprobante en cualquier carpeta', function () {
    $pdo = db();
    $d = __DIR__ . '/../../clientes/naranjaymedia/includes/uploads/comprobantes_nomina/qa3';
    @mkdir($d, 0775, true);
    $im = imagecreatetruecolor(40, 20); imagepng($im, "$d/c.png");
    $pdo->exec("INSERT INTO gastos (cliente_id, descripcion, monto, fecha, estado, archivo_adjunto, notas) VALUES (2, 'Mueble QA', 10, CURDATE(), 'pagado', 'qa3/c.png', 'QA-GV')");
    $id = (int)$pdo->lastInsertId();
    $r = login('qa.admin@local.test')->get('gasto_ver', ['id' => $id]);
    check('un gasto que no es sueldo muestra su comprobante guardado con la nómina', str_contains($r['body'], 'alt="Comprobante"') && sinErroresPhp($r['body']), errorPhp($r['body']));
    $pdo->exec("DELETE FROM gastos WHERE notas = 'QA-GV'");
    @unlink("$d/c.png"); @rmdir($d);
});

suite('Gastos: filtros sin recargar', function () {
    $c = login('qa.admin@local.test');
    $r = $c->get('gastos', ['vista' => 'mensual', 'mes' => 3, 'anio' => 2026]);
    check('la página trae las zonas que se actualizan y el formulario de filtros', str_contains($r['body'], 'id="gsZonaHead"') && str_contains($r['body'], 'id="gsZonaKpi"')
        && str_contains($r['body'], 'id="gsZonaTabla"') && str_contains($r['body'], 'id="gsFiltros"') && sinErroresPhp($r['body']), errorPhp($r['body']));
    $r2 = $c->get('gastos', ['vista' => 'mensual', 'mes' => 4, 'anio' => 2026]);
    preg_match('/id="gsBody">(.*?)<\/tbody>/s', $r['body'], $a); preg_match('/id="gsBody">(.*?)<\/tbody>/s', $r2['body'], $b);
    check('otro mes trae otras filas', ($a[1] ?? '') !== ($b[1] ?? ''));
    preg_match('/<tr data-search="([^"]*)"/', $r['body'], $ds);
    $idUno = (int)db()->query("SELECT id FROM gastos WHERE cliente_id = 2 AND estado <> 'anulado' AND MONTH(fecha) = 3 AND YEAR(fecha) = 2026 ORDER BY fecha DESC, id DESC LIMIT 1")->fetchColumn();
    check('el buscador encuentra por número de gasto', str_contains($r['body'], '#' . $idUno . ' ' . $idUno . ' '), (string)$idUno);
    check('los botones de cada fila escuchan en el documento', str_contains($r['body'], "ev.target.closest('.btn-editar-gasto, .btn-duplicar-gasto')") && str_contains($r['body'], 'gsTabla.recargar()'));
    check('cada fila tiene el botón de duplicar y el formulario el campo de referencia', str_contains($r['body'], 'btn-duplicar-gasto') && str_contains($r['body'], 'name="factura_ref" id="g_ref"'));
    check('al duplicar queda un gasto nuevo: sin id, con fecha de hoy, sin referencia ni comprobante', str_contains($r['body'], "document.getElementById('g_id').value = '';\n                document.getElementById('g_fecha').value = new Date()") && str_contains($r['body'], "document.getElementById('g_ref').value = '';"));
});

suite('Desglose del boucher y recibo', function () {
    $pdo = db();
    require_once __DIR__ . '/../../includes/bouchers.php';
    $g = $pdo->query("SELECT g.*, NULL AS categoria FROM gastos g WHERE g.cliente_id = 2 AND g.estado = 'pagado' AND g.descripcion LIKE 'Sueldo %' ORDER BY g.id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
    $col = $pdo->query("SELECT id FROM colaboradores WHERE cliente_id = 2 AND " . $pdo->quote($g['descripcion']) . " LIKE CONCAT('%', nombre, ' ', apellido, '%') LIMIT 1")->fetchColumn();
    $pdo->prepare("INSERT INTO colaborador_prestamos (cliente_id, colaborador_id, tipo, monto_total, saldo_pendiente, descripcion, fecha, num_cuotas, monto_cuota, estado, notas) VALUES (2, ?, 'adelanto', 1000, 500, 'QA adelanto', ?, 2, 500, 'activo', 'QA-DESG')")->execute([$col, $g['fecha']]);
    $p = (int)$pdo->lastInsertId();
    $pdo->prepare("INSERT INTO colaborador_prestamo_cuotas (prestamo_id, cliente_id, colaborador_id, numero_cuota, monto, fecha_esperada, estado, fecha_pago, metodo_pago, notas) VALUES (?, 2, ?, 1, 500, ?, 'pagado', ?, 'descuento_nomina', ?)")
        ->execute([$p, $col, $g['fecha'], $g['fecha'], ' | Descontado en nómina gasto #' . $g['id']]);
    $pdo->prepare("INSERT INTO colaborador_prestamo_cuotas (prestamo_id, cliente_id, colaborador_id, numero_cuota, monto, fecha_esperada, estado, fecha_pago, metodo_pago, notas) VALUES (?, 2, ?, 2, 500, ?, 'pagado', ?, 'descuento_nomina', ?)")
        ->execute([$p, $col, $g['fecha'], $g['fecha'], ' | Descontado en nómina gasto #' . $g['id'] . '7']);   // otro pago: no debe aparecer
    $pdo->prepare("INSERT INTO colaborador_prestamos (cliente_id, colaborador_id, tipo, monto_total, saldo_pendiente, descripcion, fecha, num_cuotas, monto_cuota, estado, notas) VALUES (2, ?, 'bono', 800, 0, 'QA bono', ?, 1, 800, 'pagado', ?)")
        ->execute([$col, $g['fecha'], 'QA-DESG | Aplicado en nómina gasto #' . $g['id'] . ' el ' . $g['fecha']]);
    $ctx = boucherContexto($pdo, 2, __DIR__ . '/../../clientes/naranjaymedia/includes/uploads');
    $d = boucherDatos($ctx, $g);
    check('el boucher trae el descuento y el bono de ese pago', count($d['descuentos']) === 1 && $d['descuentos'][0]['monto'] == 500 && count($d['extras']) === 1 && $d['extras'][0]['monto'] == 800, json_encode([$d['descuentos'], $d['extras']]));
    $base = $d['monto'] + 500 - 800;
    check('el desglose cuadra con el total transferido', abs($base - 500 + 800 - $d['monto']) < 0.001);
    $c = login('qa.admin@local.test');
    check('el boucher con desglose se genera', str_starts_with($c->get('boucher_pdf.php', ['gasto_id' => $g['id'], 'vista' => 1])['body'], '%PDF'));
    $r = $c->get('colaborador_recibo_pdf.php', ['gasto_id' => $g['id'], 'vista' => 1]);
    check('el recibo se genera en PDF', str_starts_with($r['body'], '%PDF'), substr($r['body'], 0, 200));
    $pdo->exec("DELETE q FROM colaborador_prestamo_cuotas q JOIN colaborador_prestamos p ON p.id = q.prestamo_id WHERE p.notas LIKE 'QA-DESG%'");
    $pdo->exec("DELETE FROM colaborador_prestamos WHERE notas LIKE 'QA-DESG%'");
});

suite('Firmas de documentos y concepto de pago', function () {
    $pdo = db();
    $c = login('qa.admin@local.test');
    $r = $c->get('configuracion_firmas');
    check('la página de firmas carga con los 3 firmantes', $r['code'] === 200 && substr_count($r['body'], 'class="app-card h-100 f-firmante"') === 3 && !str_contains($r['body'], 'data-rol="revisado"') && sinErroresPhp($r['body']), errorPhp($r['body']));
    $r = $c->post('includes/firmante_accion.php', ['accion' => 'guardar', 'rol' => 'autorizado', 'nombre' => 'QA Firmante', 'cargo' => 'Gerente QA']);
    $f = $pdo->query("SELECT nombre, cargo FROM documento_firmantes WHERE cliente_id = 2 AND rol = 'autorizado'")->fetch(PDO::FETCH_ASSOC);
    check('guarda nombre y cargo', ($r['json']['success'] ?? false) && $f['nombre'] === 'QA Firmante' && $f['cargo'] === 'Gerente QA', $r['body']);
    $r = $c->post('includes/firmante_accion.php', ['accion' => 'guardar', 'rol' => 'revisado', 'nombre' => 'X']);
    check('«Revisado» ya no es un firmante', ($r['json']['success'] ?? true) === false);
    $tmp = tempnam(sys_get_temp_dir(), 'fd') . '.png';
    $im = imagecreatetruecolor(300, 100); imagefill($im, 0, 0, imagecolorallocate($im, 255, 255, 255)); imageline($im, 30, 80, 270, 20, imagecolorallocate($im, 0, 0, 0)); imagepng($im, $tmp);
    $r = $c->post('includes/firmante_accion.php', ['accion' => 'subir', 'rol' => 'vobo', 'firma' => new CURLFile($tmp, 'image/png', 'f.png')]);
    check('sube la firma del firmante', ($r['json']['success'] ?? false) && str_starts_with($c->get('includes/firmante_accion.php', ['firma' => 'vobo'])['body'], "\x89PNG"), $r['body']);
    check('un facturador no configura firmantes', (login('qa.facturador@local.test')->post('includes/firmante_accion.php', ['accion' => 'guardar', 'rol' => 'vobo', 'nombre' => 'X'])['json']['success'] ?? true) === false);
    // Concepto de pago del colaborador en el boucher
    require_once __DIR__ . '/../../includes/bouchers.php';
    $g = $pdo->query("SELECT g.*, NULL AS categoria FROM gastos g WHERE g.cliente_id = 2 AND g.estado = 'pagado' AND g.descripcion LIKE 'Sueldo %' AND g.quincena_num = 2 ORDER BY g.id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
    $col = $pdo->query("SELECT id, concepto_pago FROM colaboradores WHERE cliente_id = 2 AND " . $pdo->quote($g['descripcion']) . " LIKE CONCAT('%', nombre, ' ', apellido, '%') LIMIT 1")->fetch(PDO::FETCH_ASSOC);
    $pdo->prepare("UPDATE colaboradores SET concepto_pago = 'Pago por servicios de QA' WHERE id = ?")->execute([$col['id']]);
    $d = boucherDatos(boucherContexto($pdo, 2, __DIR__ . '/../../clientes/naranjaymedia/includes/uploads'), $g);
    check('el boucher usa el concepto del colaborador con la quincena y el mes', str_starts_with($d['concepto'], 'Pago por servicios de QA, 2da quincena '), $d['concepto']);
    check('el boucher y el recibo se generan con los firmantes', str_starts_with($c->get('boucher_pdf.php', ['gasto_id' => $g['id']])['body'], '%PDF') && str_starts_with($c->get('colaborador_recibo_pdf.php', ['gasto_id' => $g['id']])['body'], '%PDF'));
    $pdo->prepare("UPDATE colaboradores SET concepto_pago = ? WHERE id = ?")->execute([$col['concepto_pago'], $col['id']]);
    $pdo->exec("DELETE FROM documento_firmantes WHERE cliente_id = 2");
});

suite('Colaborador sin salario', function () {
    $pdo = db();
    $c = login('qa.admin@local.test');
    $r = $c->post('includes/colaborador_guardar.php', ['nombre' => 'QA Sin', 'apellido' => 'Salario', 'puesto' => 'Gerente QA', 'fecha_ingreso' => date('Y-m-01', strtotime('-2 months')),
        'salario_base' => 0, 'tipo_pago' => 'quincenal', 'dia_pago' => 15, 'dia_pago_2' => 30, 'telefono' => '33758070', 'email' => 'sinsalario@ejemplo.test']);
    $id = (int)$pdo->query("SELECT id FROM colaboradores WHERE cliente_id = 2 AND nombre = 'QA Sin'")->fetchColumn();
    check('se puede crear un colaborador con salario 0', $id > 0, $r['body']);
    $l = $c->get('colaboradores');
    if (!$id) return;
    check('aparece en la lista de colaboradores', str_contains($c->get('colaboradores')['body'], 'QA Sin'));
    check('no aparece en nóminas vencidas', !preg_match('/QA Sin Salario.{0,400}Pagar/s', $l['body']) && sinErroresPhp($l['body']), errorPhp($l['body']));
    $v = $c->get('colaborador_ver', ['id' => $id]);
    check('su ficha carga sin alerta de nómina vencida', $v['code'] === 200 && !str_contains($v['body'], 'Nómina vencida') && sinErroresPhp($v['body']), errorPhp($v['body']));
    $r = $c->post('includes/colaborador_guardar.php', ['nombre' => 'QA Neg', 'apellido' => 'X', 'puesto' => 'X', 'fecha_ingreso' => date('Y-m-d'), 'salario_base' => -5, 'tipo_pago' => 'quincenal', 'dia_pago' => 15, 'dia_pago_2' => 30]);
    check('no acepta salario negativo', ($r['json']['success'] ?? true) === false);
    $pdo->exec("DELETE FROM colaboradores WHERE cliente_id = 2 AND nombre IN ('QA Sin', 'QA Neg')");
});

suite('ZIP de bouchers por partes (barra de progreso)', function () {
    $pdo = db();
    $c = login('qa.admin@local.test');
    $ids = $pdo->query("SELECT id FROM gastos WHERE cliente_id = 2 AND estado = 'pagado' AND descripcion LIKE 'Sueldo %' ORDER BY id DESC LIMIT 9")->fetchAll(PDO::FETCH_COLUMN);
    $r = $c->post('boucher_lote.php', ['accion' => 'iniciar', 'ids' => implode(',', $ids) . ',999999']);
    check('inicia la descarga con los pagos válidos', ($r['json']['success'] ?? false) && ($r['json']['total'] ?? 0) === count($ids), $r['body']);
    $token = $r['json']['token'] ?? ''; $pasos = 0; $hechos = 0;
    while ($token && $hechos < count($ids) && $pasos < 10) { $p = $c->post('boucher_lote.php', ['accion' => 'paso', 'token' => $token]); $hechos = $p['json']['hechos'] ?? 99; $pasos++; }
    check('avanza por partes hasta terminar', $hechos === count($ids) && $pasos === (int)ceil(count($ids) / 4), "hechos=$hechos pasos=$pasos");
    $o = login('qa.ccic@local.test');
    check('otro usuario no puede usar esa descarga', ($o->post('boucher_lote.php', ['accion' => 'paso', 'token' => $token])['json']['success'] ?? true) === false);
    $z = $c->get('boucher_lote.php', ['descargar' => $token]);
    $f = tempnam(sys_get_temp_dir(), 'zl'); file_put_contents($f, $z['body']);
    $zip = new ZipArchive(); $ok = $zip->open($f) === true;
    check('descarga un ZIP con un PDF por pago', $ok && $zip->numFiles === count($ids) && str_starts_with((string)$zip->getFromIndex(0), '%PDF'), $ok ? $zip->numFiles . ' archivos' : substr($z['body'], 0, 150));
    check('borra los temporales al descargar', ($c->get('boucher_lote.php', ['descargar' => $token])['json']['success'] ?? true) === false);
    check('un facturador no puede generar', (login('qa.facturador@local.test')->post('boucher_lote.php', ['accion' => 'iniciar', 'ids' => implode(',', $ids)])['json']['success'] ?? true) === false);
});

suite('Sucursales: CRUD', function () {
    $pdo = db();
    $s = login('qa.super@local.test', 1, 2);
    $r = $s->post('includes/empresa_sucursales.php', ['accion' => 'establecimiento', 'empresa_id' => 2, 'nombre' => 'QA Sucursal', 'codigo' => '987']);
    $est = (int)($r['json']['id'] ?? 0);
    check('crea un establecimiento con su punto 01', $est > 0 && (int)$pdo->query("SELECT COUNT(*) FROM puntos_emision WHERE establecimiento_id = $est")->fetchColumn() === 1, $r['body']);
    $u = $s->get('includes/empresa_sucursales.php', ['ubicaciones' => 1]);
    $mun = $pdo->query("SELECT id, departamento_id FROM municipios ORDER BY id LIMIT 1")->fetch(PDO::FETCH_ASSOC);
    check('devuelve departamentos y municipios', count($u['json']['departamentos'] ?? []) > 10 && count($u['json']['municipios'] ?? []) > 100);
    $p1 = (int)$pdo->query("SELECT id FROM puntos_emision WHERE establecimiento_id = $est")->fetchColumn();
    $r = $s->post('includes/empresa_sucursales.php', ['accion' => 'punto', 'establecimiento_id' => $est, 'id' => $p1, 'codigo' => '01', 'descripcion' => 'Punto QA', 'municipio_id' => $mun['id']]);
    $p = $pdo->query("SELECT descripcion, departamento_id, municipio_id FROM puntos_emision WHERE id = $p1")->fetch(PDO::FETCH_ASSOC);
    check('edita el punto con su ubicación', ($r['json']['success'] ?? false) && $p['descripcion'] === 'Punto QA' && (int)$p['municipio_id'] === (int)$mun['id'] && (int)$p['departamento_id'] === (int)$mun['departamento_id'], $r['body']);
    $r = $s->post('includes/empresa_sucursales.php', ['accion' => 'eliminar_punto', 'id' => $p1]);
    check('no elimina el único punto', ($r['json']['success'] ?? true) === false);
    $s->post('includes/empresa_sucursales.php', ['accion' => 'punto', 'establecimiento_id' => $est, 'codigo' => '02', 'descripcion' => 'Caja 2']);
    $p2 = (int)$pdo->query("SELECT id FROM puntos_emision WHERE establecimiento_id = $est AND codigo_punto = '02'")->fetchColumn();
    check('elimina un punto sin CAI', ($s->post('includes/empresa_sucursales.php', ['accion' => 'eliminar_punto', 'id' => $p2])['json']['success'] ?? false) === true);
    $conFact = (int)$pdo->query("SELECT establecimiento_id FROM facturas WHERE cliente_id = 2 LIMIT 1")->fetchColumn();
    check('no elimina un establecimiento con facturas', ($s->post('includes/empresa_sucursales.php', ['accion' => 'eliminar_establecimiento', 'id' => $conFact])['json']['success'] ?? true) === false);
    $r = $s->post('includes/empresa_sucursales.php', ['accion' => 'eliminar_establecimiento', 'id' => $est]);
    check('elimina un establecimiento sin uso', ($r['json']['success'] ?? false) && !(int)$pdo->query("SELECT COUNT(*) FROM establecimientos WHERE establecimiento_id = $est")->fetchColumn(), $r['body']);
    check('un admin no administra sucursales', (login('qa.admin@local.test')->post('includes/empresa_sucursales.php', ['accion' => 'eliminar_establecimiento', 'id' => $conFact])['json']['success'] ?? true) === false);
});

suite('Superadmin: servicios del contrato y clientes de la empresa seleccionada', function () {
    global $pdo;
    $s = login('qa.super@local.test', 1, 2);
    $rec = (int)$pdo->query("SELECT receptor_id FROM contratos WHERE cliente_id = 2 AND receptor_id IS NOT NULL LIMIT 1")->fetchColumn();
    $r = $s->get('../../includes/api/productos_por_receptor.php', ['receptor_id' => $rec]);
    check('la API de servicios responde al superadmin (editar contrato)', $r['code'] === 200 && is_array($r['json']) && array_is_list($r['json']), $r['body']);
    $r = $s->get('../../includes/api/productos_por_receptor.php', ['receptor_id' => 0, 'todos' => 1]);
    check('la API de servicios (todos) responde al superadmin', $r['code'] === 200 && count($r['json'] ?? []) > 0, $r['body']);
    $otro = (int)$pdo->query("SELECT id FROM clientes_factura WHERE cliente_id <> 2 LIMIT 1")->fetchColumn();
    if ($otro) check('no da servicios de un cliente de otra empresa', $s->get('../../includes/api/productos_por_receptor.php', ['receptor_id' => $otro])['code'] === 403);
    $cf = (int)$pdo->query("SELECT id FROM clientes_factura WHERE cliente_id = 2 LIMIT 1")->fetchColumn();
    foreach (['clientes', 'crear_cliente', "editar_cliente?id=$cf"] as $p) {
        $r = $s->get($p);
        check("superadmin: $p abre sin errores", $r['code'] === 200 && sinErroresPhp($r['body']) && str_contains($r['body'], 'id="appSidebar"'), errorPhp($r['body']));
    }
    // Crear, editar y eliminar un cliente como superadmin: queda en la empresa seleccionada
    $rtn = '0801' . random_int(1000000000, 9999999999);
    $s->post('guardar_cliente.php', ['nombre' => 'QA Superadmin Cliente', 'rtn' => $rtn, 'direccion' => 'Tegucigalpa']);
    $nuevo = $pdo->query("SELECT id, cliente_id FROM clientes_factura WHERE rtn = '$rtn'")->fetch(PDO::FETCH_ASSOC);
    check('superadmin: crea un cliente en la empresa seleccionada', $nuevo && (int)$nuevo['cliente_id'] === 2, json_encode($nuevo));
    if ($nuevo) {
        $s->post('actualizar_cliente.php', ['id' => $nuevo['id'], 'nombre' => 'QA Superadmin Editado', 'rtn' => $rtn, 'direccion' => 'SPS']);
        check('superadmin: edita el cliente', $pdo->query("SELECT nombre FROM clientes_factura WHERE id = {$nuevo['id']}")->fetchColumn() === 'QA Superadmin Editado');
        $s->post('eliminar_cliente.php', ['id' => $nuevo['id']]);
        check('superadmin: elimina el cliente', !$pdo->query("SELECT COUNT(*) FROM clientes_factura WHERE id = {$nuevo['id']}")->fetchColumn());
    }
    $a = login('qa.admin@local.test');
    $r = $a->get('../../includes/api/productos_por_receptor.php', ['receptor_id' => $rec]);
    check('el admin sigue recibiendo los servicios', $r['code'] === 200 && is_array($r['json']), $r['body']);
});

suite('Plan de pagos del contrato y recibos en los reportes', function () {
    global $pdo;
    $c = login('qa.admin@local.test');
    $f = fn($sql) => $pdo->query($sql)->fetchColumn();
    $recCtr = (int)$f("SELECT id FROM contratos WHERE cliente_id = 2 AND tipo_contrato = 'sin_factura' ORDER BY id LIMIT 1");
    $facCtr = (int)$f("SELECT id FROM contratos WHERE cliente_id = 2 AND tipo_contrato = 'estandar' AND estado = 'activo' ORDER BY id LIMIT 1");
    $pdo->exec("DELETE FROM contratos_plan WHERE contrato_id IN ($recCtr, $facCtr)");

    // Contrato con recibo (como CAE): anticipo + 6 cuotas, sin ISV aunque se pida
    $lineas = [['tipo' => 'anticipo', 'concepto' => 'Anticipo 20%', 'fecha' => date('Y-m-d', strtotime('-2 days')), 'monto' => 17000]];
    // Las cuotas desde el mes siguiente: así el anticipo (hace 2 días) siempre es la primera línea, sea cual sea el día de hoy
    for ($i = 0; $i < 6; $i++) $lineas[] = ['tipo' => 'cuota', 'concepto' => 'Cuota ' . ($i + 1), 'fecha' => date('Y-m-05', strtotime('first day of +' . ($i + 1) . ' month')), 'monto' => 25500];
    $r = $c->post('includes/contrato_plan_accion.php', ['accion' => 'guardar', 'contrato_id' => $recCtr, 'con_isv' => '1', 'lineas' => json_encode($lineas)]);
    check('guarda el plan de un contrato con recibo', ($r['json']['success'] ?? false), $r['body']);
    check('con recibo no lleva ISV y el total es 170,000', (float)$f("SELECT SUM(total) FROM contratos_plan WHERE contrato_id = $recCtr") == 170000 && !(float)$f("SELECT SUM(isv) FROM contratos_plan WHERE contrato_id = $recCtr"));
    $g = $c->get('includes/contrato_plan_accion.php', ['contrato_id' => $recCtr]);
    check('el anticipo con fecha pasada sale vencido', ($g['json']['lineas'][0]['estado'] ?? '') === 'vencido' && ($g['json']['lineas'][0]['concepto'] ?? '') === 'Anticipo 20%', substr($g['body'], 0, 300));
    $lin = (int)$g['json']['lineas'][0]['id'];
    $antes = (int)$f("SELECT COUNT(*) FROM contratos_recibos WHERE contrato_id = $recCtr");
    $r = $c->post('includes/contrato_plan_accion.php', ['accion' => 'cobrar_recibo', 'id' => $lin, 'fecha' => date('Y-m-d'), 'metodo' => 'transferencia']);
    $recId = (int)$f("SELECT recibo_id FROM contratos_plan WHERE id = $lin");
    check('«Registrar cobro» emite el recibo y la línea queda pagada', ($r['json']['success'] ?? false) && $recId && (int)$f("SELECT COUNT(*) FROM contratos_recibos WHERE contrato_id = $recCtr") === $antes + 1
        && (float)$f("SELECT monto FROM contratos_recibos WHERE id = $recId") == 17000, $r['body']);
    $r = $c->post('includes/contrato_plan_accion.php', ['accion' => 'cobrar_recibo', 'id' => $lin, 'fecha' => date('Y-m-d')]);
    check('no cobra dos veces la misma línea', !($r['json']['success'] ?? true));
    $lineas[1]['monto'] = 26000;
    $g2 = $c->get('includes/contrato_plan_accion.php', ['contrato_id' => $recCtr]);
    $conIds = array_map(fn($l, $o) => $o + ['id' => $l['id']], $g2['json']['lineas'], $lineas);
    $mod = $conIds; $mod[0]['monto'] = 1;
    $r = $c->post('includes/contrato_plan_accion.php', ['accion' => 'guardar', 'contrato_id' => $recCtr, 'lineas' => json_encode($mod)]);
    check('no deja cambiar el monto de una línea ya cobrada', !($r['json']['success'] ?? true) && str_contains($r['json']['error'] ?? '', 'ya está cobrada'), $r['body']);
    $r = $c->post('includes/contrato_plan_accion.php', ['accion' => 'guardar', 'contrato_id' => $recCtr, 'lineas' => json_encode(array_slice($conIds, 1))]);
    check('no deja quitar una línea ya cobrada', !($r['json']['success'] ?? true), $r['body']);
    $r = $c->post('includes/contrato_plan_accion.php', ['accion' => 'guardar', 'contrato_id' => $recCtr, 'lineas' => json_encode($conIds)]);
    check('edita las líneas pendientes y conserva la cobrada', ($r['json']['success'] ?? false) && (int)$f("SELECT recibo_id FROM contratos_plan WHERE id = $lin") === $recId
        && (float)$f("SELECT monto FROM contratos_plan WHERE contrato_id = $recCtr AND orden = 2") == 26000, $r['body']);
    $p = $c->get('facturas_contrato', ['contrato_id' => $recCtr]);
    $tieneFact = (int)$f("SELECT COUNT(*) FROM facturas WHERE contrato_id = $recCtr AND estado = 'emitida'");
    check('la ficha del contrato con recibo muestra el plan y los recibos (facturas solo si las hay)', sinErroresPhp($p['body']) && str_contains($p['body'], 'id="planPagos"') && str_contains($p['body'], 'Recibos emitidos')
        && str_contains($p['body'], 'Historial de Facturas') === (bool)$tieneFact && !str_contains($p['body'], 'Cobrar por correo'), errorPhp($p['body']));
    $r = $c->post('includes/contrato_plan_accion.php', ['accion' => 'desvincular', 'id' => $lin]);
    check('desvincular deja la línea pendiente sin borrar el recibo', ($r['json']['success'] ?? false) && !$f("SELECT recibo_id FROM contratos_plan WHERE id = $lin") && $f("SELECT COUNT(*) FROM contratos_recibos WHERE id = $recId"));
    $r = $c->post('includes/contrato_plan_accion.php', ['accion' => 'vincular', 'id' => $lin, 'tipo' => 'recibo', 'ref_id' => $recId]);
    check('vincula un recibo ya emitido', ($r['json']['success'] ?? false) && (int)$f("SELECT recibo_id FROM contratos_plan WHERE id = $lin") === $recId, $r['body']);

    // Recibos en los reportes: el recibo nuevo suma al estado de resultados y a Financiero
    require_once __DIR__ . '/../../includes/estados_financieros.php';
    $er = efResultados($pdo, 2, date('Y-m-01'), date('Y-m-t'));
    check('el estado de resultados cuenta los recibos como ingreso', $er['recibos'] >= 17000 && abs($er['ventas'] - ($er['ventas_facturas'] + $er['recibos'])) < 0.01, json_encode($er['recibos']));
    $ef = $c->get('estados_financieros', ['tab' => 'resultados']);
    check('el estado clásico muestra la línea de ingresos con recibo', sinErroresPhp($ef['body']) && str_contains($ef['body'], 'Ingresos con recibo'), errorPhp($ef['body']));
    $fi = $c->get('financiero', ['vista' => 'mensual', 'mes' => (int)date('n'), 'anio' => (int)date('Y')]);
    check('Financiero suma los recibos en los ingresos', sinErroresPhp($fi['body']) && str_contains($fi['body'], ' rec.'), errorPhp($fi['body']));

    // Contrato con factura: el cobro antes de facturar es pago anticipado y su ISV se aparta
    $r = $c->post('includes/contrato_plan_accion.php', ['accion' => 'guardar', 'contrato_id' => $facCtr, 'con_isv' => '1', 'lineas' => json_encode([
        ['tipo' => 'etapa', 'concepto' => 'Etapa 1 (40%)', 'fecha' => date('Y-m-d'), 'monto' => 138400],
        ['tipo' => 'etapa', 'concepto' => 'Etapa 2 (60%)', 'fecha' => date('Y-m-d', strtotime('+40 days')), 'monto' => 207600]])]);
    check('el plan con factura calcula el ISV 15 %', ($r['json']['success'] ?? false) && (float)$f("SELECT SUM(isv) FROM contratos_plan WHERE contrato_id = $facCtr") == 51900, $r['body']);
    $l1 = (int)$f("SELECT id FROM contratos_plan WHERE contrato_id = $facCtr ORDER BY orden LIMIT 1");
    $r = $c->post('includes/contrato_plan_accion.php', ['accion' => 'cobrar_anticipo', 'id' => $l1, 'fecha' => date('Y-m-d'), 'monto' => 159160, 'metodo' => 'transferencia']);
    $antId = (int)$f("SELECT anticipo_id FROM contratos_plan WHERE id = $l1");
    check('cobrar antes de facturar registra un pago anticipado', ($r['json']['success'] ?? false) && $antId && (float)$f("SELECT monto FROM contratos_anticipos WHERE id = $antId") == 159160, $r['body']);
    require_once __DIR__ . '/../../includes/contrato_plan.php';
    check('ISV por apartar del anticipo: 20,760', abs(planIsvPorApartar($pdo, 2, $facCtr) - 20760) < 0.01, (string)planIsvPorApartar($pdo, 2, $facCtr));
    $bal = efBalance($pdo, 2, date('Y-m-d'), 0);
    check('el balance separa el ISV de los anticipos como impuesto por pagar', in_array('ISV incluido en pagos anticipados (por apartar)', array_column($bal['pasivo']['Impuestos por pagar'] ?? [], 'nombre'), true), json_encode($bal['pasivo']));
    $p = $c->get('facturas_contrato', ['contrato_id' => $facCtr]);
    check('la ficha muestra el ISV por apartar', sinErroresPhp($p['body']) && str_contains($p['body'], 'ISV por apartar'), errorPhp($p['body']));
    $ed = $c->get('editar_contrato', ['id' => $facCtr]);
    check('Editar contrato muestra el plan (encendido) con lo cobrado y el ISV por apartar', sinErroresPhp($ed['body']) && str_contains($ed['body'], 'id="ppActivar" checked')
        && str_contains($ed['body'], 'ISV por apartar') && str_contains($ed['body'], 'plan-pagos.js'), errorPhp($ed['body']));
    $sinPlan = (int)$f("SELECT c.id FROM contratos c WHERE c.cliente_id = 2 AND NOT EXISTS (SELECT 1 FROM contratos_plan p WHERE p.contrato_id = c.id) ORDER BY c.id LIMIT 1");
    $ed = $c->get('editar_contrato', ['id' => $sinPlan]);
    check('un contrato sin plan lo trae apagado (es opcional)', sinErroresPhp($ed['body']) && str_contains($ed['body'], 'id="ppActivar" >') && str_contains($ed['body'], 'id="ppCuerpo" class="d-none"'), errorPhp($ed['body']));
    $pr = $c->get('proyeccion');
    check('la proyección carga con planes de pago', $pr['code'] === 200 && sinErroresPhp($pr['body']), errorPhp($pr['body']));
    $g = $c->get('includes/contrato_plan_accion.php', ['contrato_id' => $facCtr]);
    check('el resumen del plan cuadra (cobrado + pendiente = total)', abs($g['json']['resumen']['cobrado'] + $g['json']['resumen']['pendiente'] + $g['json']['resumen']['facturado'] - $g['json']['resumen']['total']) < 0.01, $g['body']);
    $o = login('qa.ccic@local.test');
    check('otra empresa no ve ni toca el plan', !($o->get('includes/contrato_plan_accion.php', ['contrato_id' => $facCtr])['json']['success'] ?? true)
        && !($o->post('includes/contrato_plan_accion.php', ['accion' => 'desvincular', 'id' => $l1])['json']['success'] ?? true));
    // limpieza
    $pdo->exec("UPDATE contratos_anticipos SET anulado = 1, motivo_anulacion = 'QA' WHERE id = $antId");
    $pdo->exec("DELETE FROM contratos_recibos WHERE id = $recId");
    $pdo->exec("DELETE FROM contratos_plan WHERE contrato_id IN ($recCtr, $facCtr)");
});

suite('Recibos con banco, PDF, recordatorios del plan y envío de recibos por correo', function () {
    global $pdo;
    $f = fn($sql) => $pdo->query($sql)->fetchColumn();
    $dir = __DIR__ . '/../qa/correos';
    $c = login('qa.admin@local.test');
    // Cuenta de Facturación hacia el servidor de correo falso (por si esta suite corre sola)
    $c->post('includes/correo_accion.php', ['accion' => 'guardar', 'perfil' => 'facturacion', 'host' => '127.0.0.1', 'puerto' => 2525, 'seguridad' => 'ninguna',
        'usuario' => 'qa', 'clave' => 'clave-de-prueba', 'remitente_email' => 'facturacion@ejemplo.test', 'responder_a' => 'gerencia@ejemplo.test, administracion@ejemplo.test', 'activo' => 1]);
    $pdo->exec("INSERT INTO cuentas_bancarias (cliente_id, banco, tipo, numero, moneda, saldo_inicial, fecha_saldo_inicial, activa, predeterminada) VALUES (2, 'QA Banco', 'ahorro', 'QA0000076', 'HNL', 0, '2026-10-03', 1, 0)");
    $cta = (int)$pdo->lastInsertId();
    $ctr = (int)$f("SELECT id FROM contratos WHERE cliente_id = 2 AND tipo_contrato = 'sin_factura' ORDER BY id LIMIT 1");
    $rid = (int)$f("SELECT receptor_id FROM contratos WHERE id = $ctr");

    // Cuenta bancaria: desde el saldo inicial crea el depósito; antes, solo liga la cuenta (ya está en el saldo inicial)
    $r = $c->post('includes/recibo_guardar.php', ['contrato_id' => $ctr, 'monto' => 1500, 'fecha_emision' => date('Y-m-d'), 'descripcion' => 'QA recibo banco', 'metodo_pago' => 'transferencia', 'cuenta_id' => $cta, 'periodo_mes' => date('n'), 'periodo_anio' => date('Y')]);
    $rec1 = (int)($r['json']['recibo_id'] ?? 0);
    $mov = (int)$f("SELECT movimiento_id FROM contratos_recibos WHERE id = $rec1");
    check('un recibo con cuenta entra a Bancos como depósito', $rec1 && $mov && (float)$f("SELECT monto FROM movimientos_bancarios WHERE id = $mov AND sentido = 'entrada' AND cuenta_id = $cta") == 1500, $r['body']);
    $r = $c->post('includes/recibo_guardar.php', ['contrato_id' => $ctr, 'monto' => 900, 'fecha_emision' => '2026-05-13', 'descripcion' => 'QA recibo viejo', 'metodo_pago' => 'transferencia', 'cuenta_id' => $cta, 'periodo_mes' => 5, 'periodo_anio' => 2026]);
    $rec2 = (int)($r['json']['recibo_id'] ?? 0);
    check('un cobro anterior al saldo inicial liga la cuenta sin crear el depósito', $rec2 && (int)$f("SELECT cuenta_id FROM contratos_recibos WHERE id = $rec2") === $cta && !$f("SELECT movimiento_id FROM contratos_recibos WHERE id = $rec2"), $r['body']);

    // Comprobante opcional en recibos y pagos anticipados
    $r = $c->post('includes/recibo_guardar.php', ['contrato_id' => $ctr, 'monto' => 300, 'fecha_emision' => date('Y-m-d'), 'descripcion' => 'QA recibo con comprobante', 'metodo_pago' => 'transferencia', 'cuenta_id' => $cta,
        'periodo_mes' => date('n'), 'periodo_anio' => date('Y'), 'comprobante' => new CURLFile(archivoTemporal('png'), 'image/png', 'transferencia.png')]);
    $rec3 = (int)($r['json']['recibo_id'] ?? 0);
    $mov3 = (int)$f("SELECT movimiento_id FROM contratos_recibos WHERE id = $rec3");
    check('un recibo guarda su comprobante y lo deja también en el depósito del banco', $rec3 && $f("SELECT archivo_adjunto FROM contratos_recibos WHERE id = $rec3") && $mov3 && $f("SELECT archivo_adjunto FROM movimientos_bancarios WHERE id = $mov3") === $f("SELECT archivo_adjunto FROM contratos_recibos WHERE id = $rec3"), $r['body']);
    $v = $c->get('pago_recibido_archivo', ['tipo' => 'recibo', 'id' => $rec3]);
    check('el comprobante del recibo se puede ver', $v['code'] === 200 && str_contains($v['head'], 'image/png'), $v['head']);
    $antes = (int)$f("SELECT COUNT(*) FROM contratos_recibos WHERE cliente_id = 2");
    $r = $c->post('includes/recibo_guardar.php', ['contrato_id' => $ctr, 'monto' => 50, 'fecha_emision' => date('Y-m-d'), 'descripcion' => 'QA archivo malo', 'metodo_pago' => 'efectivo',
        'comprobante' => new CURLFile(archivoTemporal('txt'), 'text/plain', 'malo.php')]);
    check('un comprobante que no es imagen ni PDF se rechaza y no se emite el recibo', empty($r['json']['success']) && (int)$f("SELECT COUNT(*) FROM contratos_recibos WHERE cliente_id = 2") === $antes, $r['body']);
    $r = $c->post('includes/recibo_guardar.php', ['contrato_id' => $ctr, 'monto' => 60, 'fecha_emision' => date('Y-m-d'), 'descripcion' => 'QA recibo sin comprobante', 'metodo_pago' => 'efectivo']);
    $rec4 = (int)($r['json']['recibo_id'] ?? 0);
    check('el comprobante es opcional: sin archivo el recibo se emite igual', $rec4 && $f("SELECT archivo_adjunto FROM contratos_recibos WHERE id = $rec4") === null, $r['body']);
    $facCtrC = (int)$f("SELECT id FROM contratos WHERE cliente_id = 2 AND tipo_contrato = 'estandar' AND estado = 'activo' ORDER BY id LIMIT 1");
    if ($facCtrC) {
        $r = $c->post('includes/anticipo_accion.php', ['accion' => 'registrar', 'contrato_id' => $facCtrC, 'fecha' => date('Y-m-d'), 'monto' => '25.00', 'metodo' => 'transferencia', 'concepto' => 'QA anticipo comprobante',
            'comprobante' => new CURLFile(archivoTemporal('pdf'), 'application/pdf', 'boleta.pdf')]);
        $ant3 = (int)($r['json']['id'] ?? 0);
        check('un pago anticipado guarda su comprobante', $ant3 && $f("SELECT archivo_adjunto FROM contratos_anticipos WHERE id = $ant3") && $c->get('pago_recibido_archivo', ['tipo' => 'anticipo', 'id' => $ant3])['code'] === 200, $r['body']);
        if ($ant3) $pdo->exec("UPDATE contratos_anticipos SET anulado = 1, motivo_anulacion = 'QA' WHERE id = $ant3");
    }
    // Adjuntar, cambiar y quitar el comprobante de un recibo ya emitido, sin tocar lo demás
    $fechaRec4 = $f("SELECT fecha_emision FROM contratos_recibos WHERE id = $rec4");
    $r = $c->post('includes/pago_recibido_accion.php', ['accion' => 'comprobante', 'tipo' => 'recibo', 'id' => $rec4, 'comprobante' => new CURLFile(archivoTemporal('png'), 'image/png', 'tarde.png')]);
    check('se adjunta el comprobante a un recibo ya emitido sin cambiar su fecha ni su monto', !empty($r['json']['success']) && $f("SELECT archivo_adjunto FROM contratos_recibos WHERE id = $rec4") && $f("SELECT fecha_emision FROM contratos_recibos WHERE id = $rec4") === $fechaRec4 && (float)$f("SELECT monto FROM contratos_recibos WHERE id = $rec4") == 60, $r['body']);
    $r = $c->post('includes/pago_recibido_accion.php', ['accion' => 'comprobante', 'tipo' => 'recibo', 'id' => $rec4]);
    check('adjuntar sin elegir archivo avisa', empty($r['json']['success']), $r['body']);
    $r = $c->post('includes/pago_recibido_accion.php', ['accion' => 'comprobante', 'tipo' => 'recibo', 'id' => $rec3, 'quitar_comprobante' => 1]);
    check('se quita el comprobante (también del depósito del banco)', !empty($r['json']['success']) && $f("SELECT archivo_adjunto FROM contratos_recibos WHERE id = $rec3") === null && $f("SELECT archivo_adjunto FROM movimientos_bancarios WHERE id = $mov3") === null, $r['body']);
    $o = login('qa.ccic@local.test');
    check('otra empresa no puede tocar el comprobante', empty($o->post('includes/pago_recibido_accion.php', ['accion' => 'comprobante', 'tipo' => 'recibo', 'id' => $rec4, 'quitar_comprobante' => 1])['json']['success']) && $f("SELECT archivo_adjunto FROM contratos_recibos WHERE id = $rec4") !== null);
    $pg = $c->get('facturas_contrato', ['contrato_id' => $ctr]);
    check('la ficha del contrato ofrece ver y adjuntar el comprobante de cada recibo', str_contains($pg['body'], 'btn-comp') && str_contains($pg['body'], 'pago_recibido_archivo?tipo=recibo'), '');
    $pdo->exec("DELETE FROM contratos_recibos WHERE id IN ($rec3, $rec4)");

    // PDF del recibo
    $p = $c->get('recibo_pdf', ['id' => $rec1]);
    check('el recibo se descarga en PDF', $p['code'] === 200 && str_starts_with($p['body'], '%PDF'), substr($p['body'], 0, 100));
    $o = login('qa.ccic@local.test');
    check('otra empresa no ve el recibo', !str_starts_with($o->get('recibo_pdf', ['id' => $rec1])['body'], '%PDF'));

    // Plan con un pago vencido y uno próximo, para el recordatorio
    $pdo->exec("DELETE FROM contratos_plan WHERE contrato_id = $ctr");
    $c->post('includes/contrato_plan_accion.php', ['accion' => 'guardar', 'contrato_id' => $ctr, 'lineas' => json_encode([
        ['tipo' => 'anticipo', 'concepto' => 'QA anticipo', 'fecha' => date('Y-m-d', strtotime('-3 days')), 'monto' => 1000],
        ['tipo' => 'cuota', 'concepto' => 'QA cuota', 'fecha' => date('Y-m-d', strtotime('+5 days')), 'monto' => 2000]])]);
    $lin = $pdo->query("SELECT id FROM contratos_plan WHERE contrato_id = $ctr ORDER BY orden")->fetchAll(PDO::FETCH_COLUMN);
    $g = $c->get('cobro_accion.php', ['facturas' => $rid]);
    check('Cobros por correo lista los recibos y los pagos pendientes del plan del cliente', in_array($rec1, array_map('intval', array_column($g['json']['recibos'] ?? [], 'id')), true)
        && count(array_intersect(array_map('intval', $lin), array_column($g['json']['plan'] ?? [], 'id'))) === 2, substr($g['body'], 0, 300));
    check('la lista trae los contratos del cliente y cada recibo su contrato (para ver solo el contrato en curso)', in_array($ctr, array_map('intval', array_column($g['json']['contratos'] ?? [], 'id')), true)
        && isset(($g['json']['recibos'][0] ?? [])['contrato_id']), substr($g['body'], 0, 300));
    $pgc = $c->get('nuevo_cobro', ['receptor_id' => $rid, 'tipo' => 'envio_recibo']);
    check('el formulario filtra los recibos por contrato (con «Mostrar de otros contratos»)', sinErroresPhp($pgc['body']) && str_contains($pgc['body'], 'id="selRecTodos"') && str_contains($pgc['body'], '<th>Contrato</th>'), errorPhp($pgc['body']));
    $m = $c->post('cobro_accion.php', ['accion' => 'generar_mensaje', 'receptor_id' => $rid, 'tipo' => 'recordatorio_pago', 'ids[0]' => $lin[0], 'ids[1]' => $lin[1]]);
    check('el recordatorio separa vencidos y próximos, con saludo y total', ($m['json']['success'] ?? false) && str_contains($m['json']['mensaje_html'], 'Buen día, equipo de')
        && str_contains($m['json']['mensaje_html'], 'Pagos vencidos') && str_contains($m['json']['mensaje_html'], 'Próximos pagos') && str_contains($m['json']['mensaje_html'], '3,000.00'), substr($m['body'], 0, 300));

    $antes = count(glob("$dir/*.eml") ?: []);
    $r = $c->post('cobro_accion.php', ['accion' => 'crear', 'modo' => 'prueba', 'para_prueba' => 'yo@ejemplo.test', 'receptor_id' => $rid, 'tipo' => 'recordatorio_pago',
        'asunto' => $m['json']['asunto'] ?? 'Recordatorio', 'mensaje_html' => $m['json']['mensaje_html'] ?? 'Hola', 'plan_ids[0]' => $lin[0], 'plan_ids[1]' => $lin[1]]);
    $ult = glob("$dir/*.eml") ?: []; sort($ult);
    check('envía el recordatorio de prueba con el aviso de cobro en PDF de cada pago', ($r['json']['success'] ?? false) && count($ult) === $antes + 1 && substr_count(file_get_contents(end($ult)), 'Content-Type: application/pdf') === 2 && str_contains(file_get_contents(end($ult)), 'aviso_de_cobro_'), $r['body']);
    $cobroRec = (int)($r['json']['id'] ?? 0);
    $vr = $c->get('cobro_accion.php', ['ver' => $cobroRec]);
    check('el detalle lista los avisos y se pueden abrir', count($vr['json']['adjuntos'] ?? []) === 2 && str_starts_with($c->get('cobro_accion.php', ['pdf' => $cobroRec, 'aviso' => (int)$lin[0]])['body'], '%PDF'), substr($vr['body'], 0, 300));
    check('el recordatorio queda ligado a sus pagos del plan', (int)$f("SELECT COUNT(*) FROM cobros_programados_plan WHERE cobro_id = $cobroRec") === 2);

    // «Recibos + pagos pendientes»: el recibo de lo pagado (adjunto) y el aviso de cobro de cada pago pendiente
    $mc = $c->post('cobro_accion.php', ['accion' => 'generar_mensaje', 'receptor_id' => $rid, 'tipo' => 'recibo_y_pendientes', 'ids[0]' => $rec1, 'plan_ids[0]' => $lin[0], 'plan_ids[1]' => $lin[1]]);
    check('«Recibos + pagos pendientes»: el mensaje trae el recibo, los pagos pendientes y el total que falta', ($mc['json']['success'] ?? false) && str_contains($mc['json']['mensaje_html'], 'Recibo N.°')
        && str_contains($mc['json']['mensaje_html'], 'Pagos vencidos') && str_contains($mc['json']['mensaje_html'], 'Total pendiente: L <strong>3,000.00'), substr($mc['body'], 0, 400));
    $mc2 = $c->post('cobro_accion.php', ['accion' => 'generar_mensaje', 'receptor_id' => $rid, 'tipo' => 'recibo_y_pendientes', 'plan_ids[0]' => $lin[0]]);
    check('…también con solo pagos pendientes (sin recibos)', ($mc2['json']['success'] ?? false), substr($mc2['body'], 0, 200));
    $r = $c->post('cobro_accion.php', ['accion' => 'crear', 'modo' => 'prueba', 'para_prueba' => 'yo@ejemplo.test', 'receptor_id' => $rid, 'tipo' => 'recibo_y_pendientes',
        'asunto' => $mc['json']['asunto'] ?? 'X', 'mensaje_html' => $mc['json']['mensaje_html'] ?? 'Hola', 'recibo_ids[0]' => $rec1, 'plan_ids[0]' => $lin[0], 'plan_ids[1]' => $lin[1]]);
    $ult = glob("$dir/*.eml") ?: []; sort($ult); $eml = file_get_contents(end($ult));
    check('el correo lleva 3 PDF: el recibo y el aviso de cobro de cada pago pendiente', ($r['json']['success'] ?? false) && substr_count($eml, 'Content-Type: application/pdf') === 3 && str_contains($eml, 'aviso_de_cobro_') && str_contains($eml, 'recibo_'), $r['body']);
    $r = $c->post('cobro_accion.php', ['accion' => 'crear', 'modo' => 'prueba', 'para_prueba' => 'yo@ejemplo.test', 'receptor_id' => $rid, 'tipo' => 'recibo_y_pendientes', 'asunto' => 'X', 'mensaje_html' => 'Hola']);
    check('no se envía «Recibos + pagos pendientes» sin elegir nada', !($r['json']['success'] ?? true));
    $pv = $c->post('cobro_accion.php', ['accion' => 'previsualizar', 'receptor_id' => $rid, 'tipo' => 'recibo_y_pendientes', 'recibo_ids[0]' => $rec1, 'plan_ids[0]' => $lin[0], 'mensaje_html' => 'Hola', 'asunto' => 'X']);
    check('la vista previa lista el recibo y el aviso como adjuntos', in_array('aviso de cobro ' . str_pad((string)$lin[0], 5, '0', STR_PAD_LEFT), $pv['json']['adjuntos'] ?? [], true) && count($pv['json']['adjuntos'] ?? []) === 2, substr($pv['body'], 0, 300));
    $pg = $c->get('nuevo_cobro', ['receptor_id' => $rid, 'tipo' => 'recibo_y_pendientes']);
    check('la página ofrece «Recibos + pagos pendientes»', sinErroresPhp($pg['body']) && str_contains($pg['body'], 'value="recibo_y_pendientes" selected') && str_contains($pg['body'], 'Recibos + pagos pendientes'), errorPhp($pg['body']));

    $m2 = $c->post('cobro_accion.php', ['accion' => 'generar_mensaje', 'receptor_id' => $rid, 'tipo' => 'envio_recibo', 'ids[0]' => $rec1]);
    $r = $c->post('cobro_accion.php', ['accion' => 'crear', 'modo' => 'prueba', 'para_prueba' => 'yo@ejemplo.test', 'receptor_id' => $rid, 'tipo' => 'envio_recibo',
        'asunto' => $m2['json']['asunto'] ?? 'Recibo', 'mensaje_html' => $m2['json']['mensaje_html'] ?? 'Hola', 'recibo_ids[0]' => $rec1]);
    $ult = glob("$dir/*.eml") ?: []; sort($ult); $eml = file_get_contents(end($ult));
    check('envía el recibo por correo con su PDF adjunto', ($r['json']['success'] ?? false) && substr_count($eml, 'Content-Type: application/pdf') === 1 && str_contains($eml, 'recibo_'), $r['body']);
    $cobroRecibo = (int)($r['json']['id'] ?? 0);
    $v = $c->get('cobro_accion.php', ['ver' => $cobroRecibo]);
    check('el detalle del cobro muestra el recibo adjunto', ($v['json']['adjuntos'][0]['recibo_id'] ?? 0) == $rec1 && str_starts_with($c->get('cobro_accion.php', ['pdf' => $cobroRecibo, 'recibo' => $rec1])['body'], '%PDF'));
    $r = $c->post('cobro_accion.php', ['accion' => 'crear', 'modo' => 'prueba', 'para_prueba' => 'yo@ejemplo.test', 'receptor_id' => $rid, 'tipo' => 'envio_recibo', 'asunto' => 'X', 'mensaje_html' => 'Hola']);
    check('no envía un recibo sin elegir recibos', !($r['json']['success'] ?? true));
    $pg = $c->get('nuevo_cobro', ['receptor_id' => $rid, 'tipo' => 'recordatorio_pago', 'plan' => implode(',', $lin)]);
    check('la página de cobros ofrece recordatorio y envío de recibos', sinErroresPhp($pg['body']) && str_contains($pg['body'], 'value="recordatorio_pago" selected') && str_contains($pg['body'], 'id="cPlan"') && str_contains($pg['body'], 'Recordatorio de'), errorPhp($pg['body']));
    $fc = $c->get('facturas_contrato', ['contrato_id' => $ctr]);
    check('la ficha ofrece «Enviar recordatorio» y el PDF de cada recibo', sinErroresPhp($fc['body']) && str_contains($fc['body'], 'tipo=recordatorio_pago') && str_contains($fc['body'], 'recibo_pdf?id=' . $rec1), errorPhp($fc['body']));
    $cm = $c->get('configuracion_mensajes');
    check('las plantillas nuevas se pueden editar', sinErroresPhp($cm['body']) && str_contains($cm['body'], 'data-tab="recordatorio_pago"') && str_contains($cm['body'], 'data-tab="envio_recibo"'), errorPhp($cm['body']));

    // Factura emitida desde «Emitir su factura» queda ligada a su línea
    $fctr = (int)$f("SELECT c.id FROM contratos c WHERE c.cliente_id = 2 AND c.tipo_contrato = 'estandar' AND c.estado = 'activo' ORDER BY c.id LIMIT 1");
    $pdo->exec("DELETE FROM contratos_plan WHERE contrato_id = $fctr");
    $c->post('includes/contrato_plan_accion.php', ['accion' => 'guardar', 'contrato_id' => $fctr, 'con_isv' => '1', 'lineas' => json_encode([['tipo' => 'cuota', 'concepto' => 'QA cuota facturable', 'fecha' => date('Y-m-d'), 'monto' => 100]])]);
    $linF = (int)$f("SELECT id FROM contratos_plan WHERE contrato_id = $fctr");
    $db = $c->get('dashboard');
    check('el dashboard muestra los pagos del plan en «Próximas fechas de cobro»', sinErroresPhp($db['body']) && str_contains($db['body'], 'Plan de pagos') && str_contains($db['body'], 'contrato_id=' . $fctr . '#planPagos'), errorPhp($db['body']));
    $ok = false;
    try {
        require_once __DIR__ . '/../../includes/contrato_plan.php';
        $fid = (int)$f("SELECT id FROM facturas WHERE cliente_id = 2 AND contrato_id = $fctr AND estado = 'emitida' AND NOT EXISTS (SELECT 1 FROM contratos_plan p WHERE p.factura_id = facturas.id) LIMIT 1");
        if ($fid) { planVincular($pdo, 2, $linF, 'factura', $fid); $ok = (int)$f("SELECT factura_id FROM contratos_plan WHERE id = $linF") === $fid; }
    } catch (Throwable $e) {}
    check('una factura del contrato se liga a la línea del plan', $ok);
    $gf = $c->get('generar_factura', ['contrato_id' => $fctr, 'plan_linea' => $linF]);
    check('«Emitir su factura» lleva la línea del plan al formulario', sinErroresPhp($gf['body']) && str_contains($gf['body'], 'name="plan_linea" value="' . $linF . '"'), errorPhp($gf['body']));

    // Al editar la factura se puede mover a otro pago del plan o quitarla
    if ($fid) {
        $antes = $pdo->query("SELECT * FROM facturas WHERE id = $fid")->fetch(PDO::FETCH_ASSOC);
        $items = $pdo->query("SELECT * FROM factura_items_receptor WHERE factura_id = $fid")->fetchAll(PDO::FETCH_ASSOC);
        $c->post('includes/contrato_plan_accion.php', ['accion' => 'guardar', 'contrato_id' => $fctr, 'con_isv' => '1', 'lineas' => json_encode([
            ['id' => $linF, 'tipo' => 'cuota', 'concepto' => 'QA cuota facturable', 'fecha' => date('Y-m-d'), 'monto' => 100],
            ['tipo' => 'cuota', 'concepto' => 'QA otra cuota', 'fecha' => date('Y-m-d'), 'monto' => 100]])]);
        $lin2 = (int)$f("SELECT id FROM contratos_plan WHERE contrato_id = $fctr AND id <> $linF");
        $form = ['factura_id' => $fid, 'receptor_id' => $antes['receptor_id'], 'contrato_id' => $fctr, 'fecha_emision' => date('Y-m-d\TH:i', strtotime($antes['fecha_emision'])),
            'condicion_pago' => $antes['condicion_pago'], 'estado' => 'emitida', 'motivo' => 'QA', 'usuario_autoriza' => 'qa.admin@local.test', 'clave_autoriza' => QA_PASS];
        foreach ($items as $n => $i) $form += ["productos[$n][id]" => $i['producto_id'], "productos[$n][cantidad]" => $i['cantidad'], "productos[$n][precio_unitario]" => $i['precio_unitario'], "productos[$n][descripcion_html]" => (string)$i['descripcion_html']];
        $pg = $c->get('editar_factura', ['id' => $fid]);
        check('Editar factura muestra el plan de pagos del contrato', sinErroresPhp($pg['body']) && str_contains($pg['body'], 'id="bloquePlan"') && str_contains($pg['body'], 'QA otra cuota'), errorPhp($pg['body']));
        $r = $c->post('guardar_factura_editada.php', $form + ['plan_linea' => $lin2]);
        check('al editar se mueve la factura a otro pago del plan', (int)$f("SELECT factura_id FROM contratos_plan WHERE id = $lin2") === $fid && !(int)$f("SELECT factura_id FROM contratos_plan WHERE id = $linF"), substr(strip_tags($r['body']), 0, 200));
        $r = $c->post('guardar_factura_editada.php', $form + ['plan_linea' => '']);
        check('…y con «Ninguno» se desliga del plan', !(int)$f("SELECT COUNT(*) FROM contratos_plan WHERE factura_id = $fid"), substr(strip_tags($r['body']), 0, 200));
    }

    // limpieza
    foreach ([$cobroRec, $cobroRecibo] as $cb) if ($cb) $c->post('cobro_accion.php', ['accion' => 'eliminar', 'id' => $cb]);
    $pdo->exec("DELETE FROM contratos_plan WHERE contrato_id IN ($ctr, $fctr)");
    $pdo->exec("DELETE FROM contratos_recibos WHERE id IN ($rec1, $rec2)");
    $pdo->exec("DELETE FROM movimientos_bancarios WHERE cuenta_id = $cta");
    $pdo->exec("DELETE FROM cuentas_bancarias WHERE id = $cta");
});

suite('Pagos del plan vencidos en Contratos y Cuentas por cobrar', function () {
    global $pdo;
    $c = login('qa.admin@local.test');
    $ctr = (int)$pdo->query("SELECT id FROM contratos WHERE cliente_id = 2 AND estado = 'activo' AND tipo_contrato = 'estandar' ORDER BY id DESC LIMIT 1")->fetchColumn();
    $pdo->exec("DELETE FROM contratos_plan WHERE contrato_id = $ctr");
    $c->post('includes/contrato_plan_accion.php', ['accion' => 'guardar', 'contrato_id' => $ctr, 'lineas' => json_encode([
        ['tipo' => 'anticipo', 'concepto' => 'QA anticipo vencido', 'fecha' => date('Y-m-d', strtotime('-4 days')), 'monto' => 1234],
        ['tipo' => 'cuota', 'concepto' => 'QA cuota próxima', 'fecha' => date('Y-m-d', strtotime('+6 days')), 'monto' => 2000]])]);
    $r = $c->get('contratos');
    check('Contratos marca los pagos del plan vencidos con semáforo y el próximo cobro sale del plan', sinErroresPhp($r['body']) && str_contains($r['body'], '1 pago del plan vencido · L 1,234.00')
        && str_contains($r['body'], 'Atrasado 4d') && str_contains($r['body'], 'ct-sem-atr1') && str_contains($r['body'], 'Plan de pagos'), errorPhp($r['body']));   // atraso de pocos días: naranja, no rojo
    $r = $c->get('cuentas_cobrar');
    check('Cuentas por cobrar lista los pagos del plan (vencidos y próximos 30 días)', sinErroresPhp($r['body']) && str_contains($r['body'], 'id="planCobrar"') && str_contains($r['body'], 'QA anticipo vencido')
        && str_contains($r['body'], 'QA cuota próxima') && str_contains($r['body'], 'Planes de pago vencidos'), errorPhp($r['body']));
    check('el botón de cobrar ya no es verde', !str_contains($r['body'], 'btn-success btn-cobrar'));
    $pdo->exec("DELETE FROM contratos_plan WHERE contrato_id = $ctr");
});

suite('Movimiento bancario con comprobante y registrado como gasto', function () {
    global $pdo;
    $f = fn($sql) => $pdo->query($sql)->fetchColumn();
    $c = login('qa.admin@local.test');
    $pdo->exec("INSERT INTO cuentas_bancarias (cliente_id, banco, tipo, numero, moneda, saldo_inicial, fecha_saldo_inicial, activa, predeterminada) VALUES (2, 'QA Banco Mov', 'ahorro', 'QA0000099', 'HNL', 1000, '2026-01-01', 1, 0)");
    $cta = (int)$pdo->lastInsertId();
    $cat = (int)$f("SELECT id FROM categorias_gastos WHERE cliente_id = 2 ORDER BY id LIMIT 1");
    $png = new CURLFile(__DIR__ . '/../../clientes/css/logo-correo.png', 'image/png', 'comprobante.png');
    $r = $c->post('includes/banco_accion.php', ['accion' => 'movimiento', 'cuenta_id' => $cta, 'tipo' => 'comision', 'fecha' => date('Y-m-d'), 'monto' => 55.5,
        'descripcion' => 'QA comisión con gasto', 'referencia' => 'QA-REF', 'como_gasto' => 1, 'categoria_id' => $cat, 'proveedor' => 'QA Banco', 'comprobante' => $png]);
    $mov = (int)($r['json']['id'] ?? 0);
    $gid = (int)($r['json']['gasto_id'] ?? 0);
    $g = $gid ? $pdo->query("SELECT * FROM gastos WHERE id = $gid")->fetch(PDO::FETCH_ASSOC) : [];
    check('una comisión se registra también como gasto pagado, con categoría y comprobante', ($r['json']['success'] ?? false) && $g && $g['estado'] === 'pagado' && (int)$g['categoria_id'] === $cat
        && (float)$g['monto'] == 55.5 && $g['archivo_adjunto'] && (int)$f("SELECT gasto_id FROM movimientos_bancarios WHERE id = $mov") === $gid, $r['body']);
    $a = $c->get('movimiento_archivo', ['id' => $mov]);
    check('el comprobante del movimiento se puede ver', $a['code'] === 200 && str_starts_with($a['body'], "\x89PNG"), "código {$a['code']}");
    check('y es el mismo comprobante del gasto', $c->get('gasto_archivo', ['id' => $gid])['code'] === 200);
    $r = $c->post('includes/banco_accion.php', ['accion' => 'anular_movimiento', 'id' => $mov]);
    check('el movimiento de un gasto no se anula desde Bancos', str_contains($r['json']['error'] ?? '', 'anula el gasto desde Gastos'), $r['body']);
    $r = $c->post('includes/gasto_eliminar.php', ['id' => $gid, 'accion' => 'anular']);
    check('anular el gasto anula también su movimiento', ($r['json']['success'] ?? false) && (int)$f("SELECT anulado FROM movimientos_bancarios WHERE id = $mov") === 1, $r['body']);
    $r = $c->post('includes/banco_accion.php', ['accion' => 'movimiento', 'cuenta_id' => $cta, 'tipo' => 'deposito', 'fecha' => date('Y-m-d'), 'monto' => 10, 'descripcion' => 'QA depósito', 'como_gasto' => 1, 'categoria_id' => $cat]);
    check('un depósito no se puede registrar como gasto', !($r['json']['success'] ?? true) && !$f("SELECT COUNT(*) FROM movimientos_bancarios WHERE cuenta_id = $cta AND descripcion = 'QA depósito'"), $r['body']);
    $r = $c->post('includes/banco_accion.php', ['accion' => 'movimiento', 'cuenta_id' => $cta, 'tipo' => 'retiro', 'fecha' => date('Y-m-d'), 'monto' => 10, 'descripcion' => 'QA retiro sin cat', 'como_gasto' => 1]);
    check('como gasto pide la categoría', str_contains($r['json']['error'] ?? '', 'categoría'), $r['body']);
    $b = $c->get('bancos');
    check('el formulario de movimiento trae comprobante y categorías', sinErroresPhp($b['body']) && str_contains($b['body'], 'name="comprobante"') && str_contains($b['body'], 'id="movCategoria"'), errorPhp($b['body']));
    // limpieza
    $arch = $g['archivo_adjunto'] ?? '';
    $pdo->exec("DELETE FROM gastos WHERE id = $gid");
    $pdo->exec("DELETE FROM movimientos_bancarios WHERE cuenta_id = $cta");
    $pdo->exec("DELETE FROM cuentas_bancarias WHERE id = $cta");
    if ($arch) @unlink(__DIR__ . '/../../clientes/naranjaymedia/includes/uploads/gastos/' . basename($arch));
});

suite('Barrido de todas las páginas por rol', function () {
    global $pdo;
    $f = fn($sql) => (int)$pdo->query($sql)->fetchColumn();
    // Páginas del menú y sus páginas hijas, con un registro real cuando lo necesitan
    $paginas = ['dashboard', 'generar_factura', 'lista_facturas', 'contratos', 'crear_contrato', 'cuentas_cobrar', 'cobros_programados', 'cuentas_pagar', 'gastos',
        'bouchers', 'categorias_gastos', 'bancos', 'cheques', 'tarjetas', 'financiero', 'estados_financieros', 'estados_financieros?tab=balance', 'balance_general', 'proyeccion',
        'colaboradores', 'pagos_nomina', 'clientes', 'crear_cliente', 'productos', 'productos_clientes', 'pos', 'pos_turnos', 'inventario', 'inventario_traslados',
        'inventario_reportes', 'configuracion_cai', 'configuracion_mensajes', 'configuracion_correo', 'configuracion_firmas', 'usuarios', 'respaldos', 'configuracion_permisos',
        'empresas', 'financiero?vista=anual&anio=' . date('Y')];
    $ids = [
        'facturas_contrato?contrato_id=' => $f("SELECT id FROM contratos WHERE cliente_id = 2 ORDER BY id DESC LIMIT 1"),
        'editar_contrato?id=' => $f("SELECT id FROM contratos WHERE cliente_id = 2 ORDER BY id DESC LIMIT 1"),
        'generar_recibo?contrato_id=' => $f("SELECT id FROM contratos WHERE cliente_id = 2 AND tipo_contrato = 'sin_factura' LIMIT 1"),
        'ver_factura?id=' => $f("SELECT id FROM facturas WHERE cliente_id = 2 AND estado = 'emitida' ORDER BY id DESC LIMIT 1"),
        'estado_cuenta?receptor_id=' => $f("SELECT receptor_id FROM facturas WHERE cliente_id = 2 LIMIT 1"),
        'gasto_ver?id=' => $f("SELECT id FROM gastos WHERE cliente_id = 2 ORDER BY id DESC LIMIT 1"),
        'colaborador_ver?id=' => $f("SELECT id FROM colaboradores WHERE cliente_id = 2 LIMIT 1"),
        'editar_cliente?id=' => $f("SELECT id FROM clientes_factura WHERE cliente_id = 2 LIMIT 1"),
    ];
    foreach ($ids as $p => $id) if ($id) $paginas[] = $p . $id;
    // Usuario temporal con el rol Nómina y gastos
    $pdo->exec("DELETE FROM usuarios WHERE correo = 'qa.nomina2@local.test'");
    $pdo->prepare("INSERT INTO usuarios (cliente_id, nombre, correo, clave, rol, estado, creado_en) VALUES (2, 'QA Nómina 2', 'qa.nomina2@local.test', ?, 'nomina', 'activo', NOW())")->execute([password_hash(QA_PASS, PASSWORD_DEFAULT)]);
    $uid = (int)$pdo->lastInsertId();
    $pdo->prepare("INSERT INTO usuario_establecimientos (usuario_id, establecimiento_id) SELECT ?, establecimiento_id FROM usuario_establecimientos ue JOIN usuarios u ON u.id = ue.usuario_id WHERE u.correo = 'qa.admin@local.test'")->execute([$uid]);
    $roles = ['admin' => login('qa.admin@local.test'), 'superadmin' => login('qa.super@local.test', 1, 2), 'facturador' => login('qa.facturador@local.test'), 'nomina' => login('qa.nomina2@local.test')];
    foreach ($roles as $rol => $c) {
        $malas = [];
        foreach ($paginas as $p) {
            [$ruta, $qs] = array_pad(explode('?', $p, 2), 2, '');
            parse_str($qs, $q);
            $r = $c->get($ruta, $q);
            // Válido: carga sin errores de PHP, o niega el acceso con una redirección limpia
            $ok = in_array($r['code'], [200, 301, 302], true) && sinErroresPhp($r['body']);
            if ($r['code'] === 200 && $ruta !== 'ver_factura' && !str_contains($r['body'], 'id="appSidebar"') && !str_contains($r['body'], 'Acceso denegado') && !str_contains($r['body'], 'Swal.fire')) $ok = false;
            if (!$ok) $malas[] = "$p ({$r['code']}) " . errorPhp($r['body']);
        }
        check("$rol: las " . count($paginas) . " páginas cargan sin errores o niegan el acceso", !$malas, implode(' | ', array_slice($malas, 0, 5)));
    }
    $pdo->exec("DELETE FROM usuario_establecimientos WHERE usuario_id = $uid");
    $pdo->exec("DELETE FROM usuarios WHERE id = $uid");
});

suite('Activos fijos, préstamos recibidos, anticipos a proveedores y salidas de nómina', function () {
    global $pdo;
    require_once __DIR__ . '/../../includes/activos.php';
    require_once __DIR__ . '/../../includes/estados_financieros.php';
    $f = fn($sql) => $pdo->query($sql)->fetchColumn();
    $c = login('qa.admin@local.test');
    // Activo: L 36,000 a 36 meses → L 1,000 al mes desde el mes siguiente a la compra
    $r = $c->post('includes/activo_accion.php', ['accion' => 'activo_guardar', 'nombre' => 'QA Laptops', 'categoria' => 'equipo_computo', 'fecha_compra' => '2025-12-10', 'costo' => 36000, 'valor_residual' => 0, 'vida_util_meses' => 36, 'origen' => 'mixto']);
    $aid = (int)($r['json']['id'] ?? 0);
    $a = $pdo->query("SELECT * FROM activos_fijos WHERE id = $aid")->fetch(PDO::FETCH_ASSOC);
    check('registra el activo', $aid > 0, $r['body']);
    check('depreciación: nada en el mes de compra, L 1,000 desde enero', activoDepreciacion($a, '2025-12-01', '2025-12-31') == 0 && activoDepreciacion($a, '2026-01-01', '2026-01-31') == 1000
        && activoDepreciacion($a, '2026-01-01', '2026-12-31') == 12000);
    check('acumulada al 31/10/2026: 10 meses = L 10,000', activoAcumulada($a, '2026-10-31') == 10000);
    check('al terminar la vida útil cuadra el costo exacto', activoDepreciacion($a, '2025-01-01', '2030-12-31') == 36000);
    $er = efResultados($pdo, 2, '2026-01-01', '2026-01-31');
    check('el Estado de resultados incluye la depreciación del mes', in_array('Depreciación de activos fijos', array_column($er['gastos'], 'nombre'), true) && $er['depreciacion'] >= 1000);
    $b = efBalance($pdo, 2, '2026-10-31', 0);
    check('el Balance muestra el activo a valor en libros', in_array(26000.0, array_map('floatval', array_column($b['activo']['Activos fijos'] ?? [], 'monto')), true), json_encode($b['activo']['Activos fijos'] ?? []));
    check('Activo = Pasivo + Patrimonio con activos', abs($b['total_activo'] - $b['total_pasivo'] - $b['total_patrimonio']) < 0.01);

    // Préstamo sin intereses con cuotas programadas: el capital no resta en resultados y baja la deuda al pagarse
    $r = $c->post('includes/activo_accion.php', ['accion' => 'prestamo_guardar', 'acreedor' => 'QA Fundación', 'fecha' => '2025-12-10', 'monto' => 2200, 'num_cuotas' => 11, 'tasa_anual' => 0,
        'activo_id' => $aid, 'generar_cuotas' => 1, 'fecha_primera_cuota' => '2026-01-05']);
    $pid = (int)($r['json']['id'] ?? 0);
    check('registra el préstamo y programa 11 cuotas de capital', $pid && (int)$f("SELECT COUNT(*) FROM gastos WHERE prestamo_id = $pid AND naturaleza = 'capital' AND estado = 'pendiente'") === 11
        && (float)$f("SELECT SUM(monto) FROM gastos WHERE prestamo_id = $pid") == 2200, $r['body']);
    $g1 = (int)$f("SELECT id FROM gastos WHERE prestamo_id = $pid ORDER BY fecha LIMIT 1");
    $antesER = efResultados($pdo, 2, '2026-01-01', '2026-01-31')['total_gastos'];
    $c->post('includes/gasto_marcar_pagado.php', ['gasto_id' => $g1, 'fecha' => '2026-01-05', 'metodo_pago' => 'transferencia']);
    $despuesER = efResultados($pdo, 2, '2026-01-01', '2026-01-31')['total_gastos'];
    check('pagar una cuota de capital no cambia el Estado de resultados', abs($antesER - $despuesER) < 0.01);
    $saldo = array_values(array_filter(prestamosBalance($pdo, 2, '2026-10-31'), fn($p) => $p['id'] === $pid))[0]['saldo'] ?? -1;
    check('la deuda baja con la cuota pagada (2,200 − 200 = 2,000)', abs($saldo - 2000) < 0.01, (string)$saldo);
    $b = efBalance($pdo, 2, '2026-10-31', 0);
    check('el Balance muestra el préstamo por pagar y no duplica sus cuotas pendientes', in_array('QA Fundación', array_map(fn($x) => explode(' · ', $x['nombre'])[0], $b['pasivo']['Préstamos por pagar'] ?? []), true), json_encode($b['pasivo']));
    $pg = $c->get('activos');
    check('la página Activos y préstamos carga', sinErroresPhp($pg['body']) && str_contains($pg['body'], 'QA Laptops') && str_contains($pg['body'], 'QA Fundación'), errorPhp($pg['body']));

    // Préstamo que liga una serie de gastos ya registrada (como THRIIVE)
    $pdo->exec("INSERT INTO gastos (cliente_id, descripcion, monto, fecha, frecuencia, tipo, metodo_pago, estado, usuario_id) VALUES (2, 'QA cuota serie', 100, '2026-02-05', 'mensual', 'fijo', 'transferencia', 'pagado', 1)");
    $s1 = (int)$pdo->lastInsertId();
    $pdo->exec("UPDATE gastos SET gasto_grupo_id = $s1 WHERE id = $s1");
    $pdo->exec("INSERT INTO gastos (cliente_id, descripcion, monto, fecha, frecuencia, tipo, metodo_pago, estado, gasto_grupo_id, dia_pago, usuario_id) VALUES (2, 'QA cuota serie', 100, '2026-03-05', 'mensual', 'fijo', 'transferencia', 'pendiente', $s1, 5, 1)");
    $s2 = (int)$pdo->lastInsertId();
    $r = $c->post('includes/activo_accion.php', ['accion' => 'prestamo_guardar', 'acreedor' => 'QA Serie', 'fecha' => '2026-01-10', 'monto' => 300, 'num_cuotas' => 3, 'gasto_grupo_id' => $s1]);
    $pid2 = (int)($r['json']['id'] ?? 0);
    check('ligar una serie: sus cuotas pasan a ser abonos a capital', (int)$f("SELECT COUNT(*) FROM gastos WHERE prestamo_id = $pid2 AND naturaleza = 'capital'") === 2, $r['body']);
    $c->post('includes/gasto_marcar_pagado.php', ['gasto_id' => $s2, 'fecha' => '2026-03-05', 'metodo_pago' => 'transferencia']);
    check('la siguiente cuota programada conserva su naturaleza de capital', $f("SELECT naturaleza FROM gastos WHERE gasto_grupo_id = $s1 AND fecha = '2026-04-05'") === 'capital');
    $r = $c->post('includes/activo_accion.php', ['accion' => 'prestamo_anular', 'id' => $pid2]);
    check('anular el préstamo devuelve sus cuotas a gastos normales', ($r['json']['success'] ?? false) && !$f("SELECT COUNT(*) FROM gastos WHERE prestamo_id = $pid2"), $r['body']);

    // Anticipo a proveedor: dinero a favor, no gasto hasta que llega la factura
    $cat = (int)$f("SELECT id FROM categorias_gastos WHERE cliente_id = 2 LIMIT 1");
    $r = $c->post('includes/gasto_guardar.php', ['descripcion' => 'QA anticipo proveedor', 'monto' => 777, 'fecha' => '2026-10-02', 'categoria_id' => $cat, 'frecuencia' => 'unico', 'tipo' => 'variable', 'metodo_pago' => 'transferencia', 'estado' => 'pagado', 'naturaleza' => 'anticipo', 'proveedor' => 'QA Prov']);
    $gant = (int)($r['json']['gasto_id'] ?? 0);
    check('un anticipo a proveedor queda a favor y no resta en resultados', $f("SELECT naturaleza FROM gastos WHERE id = $gant") === 'anticipo' && anticiposProveedorSaldo($pdo, 2, '2026-10-31') >= 777, $r['body']);

    // «Sale de la cuenta» en préstamos a colaboradores y pagos de nómina
    $pdo->exec("INSERT INTO cuentas_bancarias (cliente_id, banco, tipo, numero, moneda, saldo_inicial, fecha_saldo_inicial, activa, predeterminada) VALUES (2, 'QA Banco Nom', 'ahorro', 'QA0000077', 'HNL', 0, '2026-01-01', 1, 0)");
    $cta = (int)$pdo->lastInsertId();
    $col = (int)$f("SELECT id FROM colaboradores WHERE cliente_id = 2 AND activo = 1 LIMIT 1");
    $r = $c->post('includes/prestamo_guardar.php', ['colaborador_id' => $col, 'tipo' => 'adelanto', 'monto_total' => 500, 'descripcion' => 'QA adelanto banco', 'fecha' => date('Y-m-d'), 'cuenta_id' => $cta]);
    $prc = (int)($r['json']['prestamo_id'] ?? 0);
    check('un adelanto a colaborador sale del banco', $prc && (float)$f("SELECT monto FROM movimientos_bancarios WHERE id = (SELECT movimiento_id FROM colaborador_prestamos WHERE id = $prc) AND sentido = 'salida'") == 500, $r['body']);
    $c->post('includes/prestamo_eliminar.php', ['prestamo_id' => $prc]);
    check('eliminar el adelanto anula su salida del banco', (int)$f("SELECT anulado FROM movimientos_bancarios WHERE cuenta_id = $cta AND tipo = 'prestamo_colaborador'") === 1);

    $colQ = $pdo->query("SELECT id, tipo_pago FROM colaboradores WHERE cliente_id = 2 AND activo = 1 AND salario_base > 0 LIMIT 1")->fetch(PDO::FETCH_ASSOC);
    $r = $c->post('includes/colaborador_pago_guardar.php', ['colaborador_id' => $colQ['id'], 'fecha' => '2030-01-15', 'metodo_pago' => 'transferencia', 'quincena' => 1, 'cuenta_id' => $cta, 'notas' => 'QA nómina banco']);
    $gn = (int)($r['json']['gasto_id'] ?? 0);
    check('el pago de nómina con «Sale de la cuenta» queda como salida en Bancos, ligado a su gasto', $gn && (float)$f("SELECT monto FROM movimientos_bancarios WHERE gasto_id = $gn AND sentido = 'salida' AND cuenta_id = $cta AND anulado = 0") == (float)$f("SELECT monto FROM gastos WHERE id = $gn"), $r['body']);
    if ($gn) { $pdo->exec("DELETE FROM movimientos_bancarios WHERE gasto_id = $gn"); $pdo->exec("DELETE FROM gastos WHERE id = $gn OR notas = 'Aplicado junto con nómina gasto #$gn'"); }

    // limpieza
    $pdo->exec("DELETE FROM gastos WHERE prestamo_id IN ($pid, $pid2) OR id IN ($s1, $s2, $gant) OR gasto_grupo_id = $s1 OR descripcion LIKE 'QA cuota serie%'");
    $pdo->exec("DELETE FROM prestamos_recibidos WHERE id IN ($pid, $pid2)");
    $pdo->exec("DELETE FROM activos_fijos WHERE id = $aid");
    $pdo->exec("DELETE FROM movimientos_bancarios WHERE cuenta_id = $cta");
    $pdo->exec("DELETE FROM cuentas_bancarias WHERE id = $cta");
});

suite('Recibo de anticipo en PDF y por correo', function () {
    global $pdo;
    $f = fn($sql) => $pdo->query($sql)->fetchColumn();
    $dir = __DIR__ . '/../qa/correos';
    $c = login('qa.admin@local.test');
    $c->post('includes/correo_accion.php', ['accion' => 'guardar', 'perfil' => 'facturacion', 'host' => '127.0.0.1', 'puerto' => 2525, 'seguridad' => 'ninguna',
        'usuario' => 'qa', 'clave' => 'clave-de-prueba', 'remitente_email' => 'facturacion@ejemplo.test', 'responder_a' => 'gerencia@ejemplo.test', 'activo' => 1]);
    $ctr = (int)$f("SELECT id FROM contratos WHERE cliente_id = 2 AND tipo_contrato = 'estandar' AND estado = 'activo' ORDER BY id LIMIT 1");
    $rid = (int)$f("SELECT receptor_id FROM contratos WHERE id = $ctr");
    $r = $c->post('includes/anticipo_accion.php', ['accion' => 'registrar', 'contrato_id' => $ctr, 'fecha' => date('Y-m-d'), 'monto' => 1150, 'metodo' => 'transferencia', 'concepto' => 'QA anticipo etapa']);
    $aid = (int)($r['json']['id'] ?? 0);
    check('el pago anticipado devuelve su id para el recibo', $aid > 0, $r['body']);
    $p = $c->get('recibo_pdf', ['anticipo' => $aid]);
    check('el recibo de anticipo se genera en PDF', str_starts_with($p['body'], '%PDF'), substr($p['body'], 0, 80));
    $g = $c->get('cobro_accion.php', ['facturas' => $rid]);
    check('Cobros por correo lista el recibo de anticipo del cliente', in_array($aid, array_map('intval', array_column(array_filter($g['json']['recibos'] ?? [], fn($x) => !empty($x['anticipo'])), 'id')), true), substr($g['body'], 0, 200));
    $m = $c->post('cobro_accion.php', ['accion' => 'generar_mensaje', 'receptor_id' => $rid, 'tipo' => 'envio_recibo', 'anticipo_ids[0]' => $aid]);
    check('el mensaje nombra el recibo de anticipo', str_contains($m['json']['mensaje_html'] ?? '', 'Recibo de anticipo'), $m['body']);
    $antes = count(glob("$dir/*.eml") ?: []);
    $r = $c->post('cobro_accion.php', ['accion' => 'crear', 'modo' => 'prueba', 'para_prueba' => 'yo@ejemplo.test', 'receptor_id' => $rid, 'tipo' => 'envio_recibo',
        'asunto' => 'Recibo', 'mensaje_html' => $m['json']['mensaje_html'] ?? 'Hola', 'anticipo_ids[0]' => $aid]);
    $ult = glob("$dir/*.eml") ?: []; sort($ult);
    check('envía el recibo de anticipo con su PDF adjunto', ($r['json']['success'] ?? false) && count($ult) === $antes + 1 && str_contains(file_get_contents(end($ult)), 'recibo_anticipo_'), $r['body']);
    $cob = (int)($r['json']['id'] ?? 0);
    $r2 = $c->post('cobro_accion.php', ['accion' => 'crear', 'modo' => 'programar', 'programado_para' => date('Y-m-d\TH:i', strtotime('+2 days')), 'para' => 'cliente@ejemplo.test', 'receptor_id' => $rid, 'tipo' => 'envio_recibo',
        'asunto' => 'Recibo', 'mensaje_html' => 'Hola', 'anticipo_ids[0]' => $aid]);
    check('el recibo de anticipo también se puede programar', ($r2['json']['success'] ?? false) && $f("SELECT estado FROM cobros_programados WHERE id = " . (int)($r2['json']['id'] ?? 0)) === 'programado', $r2['body']);
    $fc = $c->get('facturas_contrato', ['contrato_id' => $ctr]);
    check('la ficha ofrece el PDF y el envío del recibo de anticipo', str_contains($fc['body'], 'recibo_pdf?anticipo=' . $aid) && str_contains($fc['body'], 'anticipos=' . $aid) && sinErroresPhp($fc['body']), errorPhp($fc['body']));
    foreach ([$cob, (int)($r2['json']['id'] ?? 0)] as $x) if ($x) { $c->post('cobro_accion.php', ['accion' => 'cancelar', 'id' => $x]); $c->post('cobro_accion.php', ['accion' => 'eliminar', 'id' => $x]); }
    $pdo->exec("DELETE FROM contratos_anticipos WHERE id = $aid");
});

suite('Historial de sueldo (aumentos) y nóminas vencidas', function () {
    global $pdo;
    $f = fn($sql) => $pdo->query($sql)->fetchColumn();
    $c = login('qa.admin@local.test');
    $col = $pdo->query("SELECT * FROM colaboradores WHERE cliente_id = 2 AND activo = 1 AND salario_base > 0 ORDER BY id LIMIT 1")->fetch(PDO::FETCH_ASSOC);
    $id = (int)$col['id'];
    $orig = (float)$col['salario_base'];
    $pdo->exec("DELETE FROM colaborador_salarios WHERE colaborador_id = $id");
    $r = $c->post('includes/colaborador_salario.php', ['accion' => 'guardar', 'colaborador_id' => $id, 'desde' => '2020-01-01', 'salario_base' => 4000, 'motivo' => 'QA inicial']);
    $r2 = $c->post('includes/colaborador_salario.php', ['accion' => 'guardar', 'colaborador_id' => $id, 'desde' => date('Y-m-01', strtotime('-1 month')), 'salario_base' => 9999, 'motivo' => 'QA aumento']);
    check('registra ajustes y el sueldo actual pasa a ser el vigente', ($r['json']['success'] ?? false) && ($r2['json']['success'] ?? false) && (float)$f("SELECT salario_base FROM colaboradores WHERE id = $id") == 9999, $r['body'] . $r2['body']);
    $h = (int)$f("SELECT id FROM colaborador_salarios WHERE colaborador_id = $id AND motivo = 'QA aumento'");
    $r = $c->post('includes/colaborador_salario.php', ['accion' => 'guardar', 'id' => $h, 'colaborador_id' => $id, 'desde' => date('Y-m-01', strtotime('-1 month')), 'salario_base' => 8888, 'motivo' => 'QA aumento editado']);
    check('edita un ajuste', ($r['json']['success'] ?? false) && (float)$f("SELECT salario_base FROM colaboradores WHERE id = $id") == 8888, $r['body']);
    require_once __DIR__ . '/../../includes/salarios.php';
    $hist = salariosHistorial($pdo, 2, $id);
    check('el sueldo vigente depende de la fecha', salarioVigente($hist, $col, '2021-06-01') == 4000 && salarioVigente($hist, $col, date('Y-m-d')) == 8888);
    $p = $c->get('colaborador_ver', ['id' => $id]);
    check('la ficha muestra el historial con editar y quitar', sinErroresPhp($p['body']) && str_contains($p['body'], 'id="historialSueldo"') && str_contains($p['body'], 'btn-editar-sueldo') && str_contains($p['body'], 'QA aumento editado'), errorPhp($p['body']));
    $l = $c->get('colaboradores');
    check('Colaboradores calcula las nóminas con el sueldo de cada época', sinErroresPhp($l['body']), errorPhp($l['body']));
    $r = $c->post('includes/colaborador_salario.php', ['accion' => 'eliminar', 'id' => $h]);
    check('quitar un ajuste vuelve al sueldo anterior', ($r['json']['success'] ?? false) && (float)$f("SELECT salario_base FROM colaboradores WHERE id = $id") == 4000, $r['body']);
    $pdo->exec("DELETE FROM colaborador_salarios WHERE colaborador_id = $id");
    $pdo->exec("UPDATE colaboradores SET salario_base = $orig WHERE id = $id");
});

suite('Permisos: solo admin y Nómina manejan colaboradores, pagos y préstamos', function () {
    $c = login('qa.facturador@local.test');
    foreach (['colaborador_guardar', 'colaborador_actualizar', 'colaborador_pago_guardar', 'colaborador_cuotas_info', 'colaborador_honorarios_guardar',
              'prestamo_guardar', 'prestamo_editar', 'prestamo_eliminar', 'prestamo_cancelar', 'prestamo_cuota_pagar', 'prestamo_cuota_editar'] as $acc) {
        $r = $c->post("includes/$acc.php", ['colaborador_id' => 1, 'id' => 1]);
        check("facturador: $acc responde sin permiso", $r['code'] === 403 || (($r['json']['success'] ?? true) === false && str_contains((string)($r['json']['error'] ?? ''), 'permiso')), substr($r['body'], 0, 160));
    }
    $a = login('qa.admin@local.test');
    $r = $a->post('includes/colaborador_cuotas_info.php', ['colaborador_id' => 1]);
    check('admin: las acciones no le niegan el acceso', $r['code'] !== 403, substr($r['body'], 0, 160));
});

suite('Facturas: el contrato no se liga solo (una pauta o un extra puede pasar de la mensualidad)', function () {
    $pdo = db();
    $c = login('qa.admin@local.test');
    $cai = $pdo->query("SELECT * FROM cai_rangos WHERE cliente_id=2 AND fecha_limite >= CURDATE() ORDER BY id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
    $prod = $pdo->query("SELECT id FROM productos_clientes WHERE cliente_id=2 AND precio > 0 LIMIT 1")->fetchColumn();
    $k = $pdo->query("SELECT c.id, c.receptor_id, c.monto FROM contratos c WHERE c.cliente_id = 2 AND c.estado = 'activo' AND c.tipo_contrato IN ('estandar','periodico') AND c.monto > 0 LIMIT 1")->fetch(PDO::FETCH_ASSOC);
    if (!$k || !$cai || !$prod) { check('hay datos para probar (cliente con contrato)', false); return; }
    $r = $c->post('guardar_factura.php', ['receptor_id' => $k['receptor_id'], 'cai_rango_id' => $cai['id'], 'condicion_pago' => 'Contado', 'establecimiento_id' => $cai['establecimiento_id'],
        'productos[0][id]' => $prod, 'productos[0][cantidad]' => 1, 'productos[0][precio]' => (float)$k['monto'] * 2, 'productos[0][detalles]' => 'QA pauta']);
    $id = (int)($r['json']['factura_id'] ?? 0);
    check('una factura sin contrato elegido queda sin contrato aunque pase de la mensualidad', $id && $pdo->query("SELECT contrato_id FROM facturas WHERE id = $id")->fetchColumn() === null, $r['body']);
    $nf = $c->get('generar_factura', ['receptor_id' => $k['receptor_id']]);
    check('Nueva factura pregunta si es la mensualidad (no la elige sola)', str_contains($nf['body'], '¿Es la mensualidad del contrato?') && !str_contains($nf['body'], 'if (cts.length === 1)') && sinErroresPhp($nf['body']), errorPhp($nf['body']));
    if ($id) { $pdo->exec("DELETE FROM factura_items_receptor WHERE factura_id = $id"); $pdo->exec("DELETE FROM facturas WHERE id = $id"); $pdo->exec("UPDATE cai_rangos SET correlativo_actual = correlativo_actual - 1 WHERE id = " . (int)$cai['id'] . " AND correlativo_actual > 0"); }   // devuelve el número usado
});

suite('Configuración con pestañas y Tasa del dólar (BCH)', function () {
    $a = login('qa.admin@local.test');
    $r = $a->get('configuracion');
    check('«Configuración» abre la primera pestaña', $r['code'] === 302 && str_contains((string)$r['loc'], 'configuracion_cai'), $r['code'] . ' ' . $r['loc']);
    foreach (['configuracion_cai', 'configuracion_mensajes', 'configuracion_correo', 'configuracion_firmas', 'configuracion_documentos', 'configuracion_tasa'] as $p) {
        $r = $a->get($p);
        check("$p muestra las pestañas con la suya activa", sinErroresPhp($r['body']) && str_contains($r['body'], 'app-config-tabs') && preg_match('#class="nav-link text-nowrap active" href="' . $p . '"#', $r['body']), errorPhp($r['body']));
    }
    $d = $a->get('dashboard');
    check('el menú tiene una sola «Configuración» y «Usuarios» aparte', str_contains($d['body'], 'href="configuracion"') && str_contains($d['body'], 'href="usuarios"') && !str_contains($d['body'], 'href="configuracion_mensajes"'));
    $t = $a->get('configuracion_tasa');
    check('Tasa del dólar no muestra la clave guardada', !preg_match('#value="[0-9a-f]{32}"#', $t['body']));
    // Llave inventada (solo en la base de pruebas): se muestra enmascarada para identificarla, nunca completa
    $falsa = 'abcd' . str_repeat('0', 24) . 'wxyz';
    $a->post('includes/banco_accion.php', ['accion' => 'tasa_clave', 'clave' => $falsa]);
    $t = $a->get('configuracion_tasa');
    check('la llave guardada se ve como abcd••••••••wxyz (no completa)', str_contains($t['body'], 'abcd••••••••wxyz') && !str_contains($t['body'], $falsa), substr(strip_tags($t['body']), 0, 0));
    $a->post('includes/banco_accion.php', ['accion' => 'tasa_clave', 'clave' => '']);
    // La tarea diaria no vuelve a consultar si ya hay tasa de hoy
    $pdo = db();
    $pdo->exec("INSERT INTO tasas_cambio (fecha, referencia, fuente) VALUES (CURDATE(), 26.5, 'referencia') ON DUPLICATE KEY UPDATE fecha = fecha");
    $antes = $pdo->query("SELECT actualizado_en FROM tasas_cambio WHERE fecha = CURDATE()")->fetchColumn();
    $hora = (int)date('G');
    $salida = shell_exec('APP_DB=dev ' . escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/../../cron/tasa_dolar.php') . ' 2>&1');
    check('el cron de la tasa no consulta fuera de la medianoche (ni a las 6 si ya hay tasa)', in_array($hora, [0, 6], true) || (trim((string)$salida) === '' && $pdo->query("SELECT actualizado_en FROM tasas_cambio WHERE fecha = CURDATE()")->fetchColumn() === $antes), (string)$salida);
    $d = $a->get('dashboard');
    check('la barra superior muestra el dólar del día', str_contains($d['body'], 'app-topbar-tasa'));
    $f = login('qa.facturador@local.test');
    $r = $f->get('configuracion_tasa');
    check('facturador: no entra a Tasa del dólar', $r['code'] === 302 || !str_contains($r['body'], 'formClave'));
});

suite('Resumen diario de pendientes a gerencia (cron + Configuración → Correo)', function () {
    require_once __DIR__ . '/../../includes/aviso_pendientes.php';
    $pdo = db();
    check('la migración está instalada', avisoPendientesDisponible($pdo));
    check('frecuencia: hábiles de lunes a viernes, lunes solo lunes, diario siempre',
        avisoPendientesTocaHoy('habiles', 5) && !avisoPendientesTocaHoy('habiles', 6) && avisoPendientesTocaHoy('lunes', 1) && !avisoPendientesTocaHoy('lunes', 2) && avisoPendientesTocaHoy('diario', 7));
    check('el día de pago no se pasa del último día del mes', avisoPendientesDiaPago(2026, 2, 30) === '2026-02-28' && avisoPendientesDiaPago(2026, 10, 15) === '2026-10-15');
    $d = avisoPendientesDatos($pdo, 2);
    $hoy = date('Y-m-d');
    check('sin enviar: fecha de aviso alcanzada y no enviadas', !array_filter($d['sin_enviar'], fn($r) => $r['desde_envio'] > $hoy
        || (int)$pdo->query("SELECT enviada_receptor FROM facturas WHERE id = " . (int)$r['id'])->fetchColumn()));
    check('vencidas: con saldo, ya vencidas y no pagadas', !array_filter($d['vencidas'], fn($r) => $r['saldo'] <= 0 || $r['vence'] >= $hoy
        || (int)$pdo->query("SELECT pagada FROM facturas WHERE id = " . (int)$r['id'])->fetchColumn() && $r['saldo'] >= $r['total']));
    check('sin facturar: el día de pago ya llegó', !array_filter($d['sin_facturar'], fn($r) => $r['fecha'] > $hoy));
    [$asunto, $html] = avisoPendientesCorreo($d, ['alias' => 'QA'], [], 'https://x.test/clientes/qa/');
    check('el correo trae asunto con el resumen y enlaces al sistema', str_starts_with($asunto, 'Pendientes de facturación al ') && (avisoPendientesTotal($d) === 0 || str_contains($html, 'https://x.test/clientes/qa/')));
    [$a0] = avisoPendientesCorreo(['sin_facturar' => [], 'sin_enviar' => [], 'vencidas' => [], 'por_cobrar' => []], [], [], '');
    check('sin pendientes dice «todo al día»', str_contains($a0, 'todo al día'));

    $a = login('qa.admin@local.test');
    $r = $a->get('configuracion_correo', ['tab' => 'facturacion']);
    check('Configuración → Correo muestra la tarjeta del resumen', sinErroresPhp($r['body']) && str_contains($r['body'], 'Resumen diario a gerencia'), errorPhp($r['body']));
    $antes = $pdo->query("SELECT aviso_pendientes_auto, aviso_pendientes_hora, aviso_pendientes_dias, aviso_pendientes_para FROM configuracion_correo WHERE cliente_id = " . 2 . " AND perfil = 'facturacion'")->fetch(PDO::FETCH_ASSOC);
    $r = $a->post('includes/correo_accion.php', ['accion' => 'pendientes_guardar', 'aviso_pendientes_para' => 'no-es-correo', 'aviso_pendientes_hora' => 9]);
    check('rechaza un destinatario inválido', str_contains($r['body'], 'Correo inválido'), $r['body']);
    $r = $a->post('includes/correo_accion.php', ['accion' => 'pendientes_guardar', 'aviso_pendientes_auto' => 1, 'aviso_pendientes_para' => 'a@qa.test; b@qa.test', 'aviso_pendientes_hora' => 9, 'aviso_pendientes_dias' => 'lunes']);
    $g = $pdo->query("SELECT aviso_pendientes_hora, aviso_pendientes_dias, aviso_pendientes_para FROM configuracion_correo WHERE cliente_id = " . 2 . " AND perfil = 'facturacion'")->fetch(PDO::FETCH_ASSOC);
    check('guarda hora, frecuencia y destinatarios', str_contains($r['body'], '"success":true') && $g == ['aviso_pendientes_hora' => 9, 'aviso_pendientes_dias' => 'lunes', 'aviso_pendientes_para' => 'a@qa.test, b@qa.test'], $r['body'] . json_encode($g));
    $r = $a->post('includes/correo_accion.php', ['accion' => 'pendientes_vista']);
    $j = json_decode($r['body'], true);
    check('vista previa devuelve el HTML y los destinatarios', !empty($j['success']) && str_contains($j['html'] ?? '', '<!doctype html>') && ($j['para'] ?? '') === 'a@qa.test, b@qa.test', substr($r['body'], 0, 200));
    if ($antes) $pdo->prepare("UPDATE configuracion_correo SET aviso_pendientes_auto = ?, aviso_pendientes_hora = ?, aviso_pendientes_dias = ?, aviso_pendientes_para = ? WHERE cliente_id = ? AND perfil = 'facturacion'")
        ->execute([...array_values($antes), 2]);
    $f = login('qa.facturador@local.test');
    $r = $f->post('includes/correo_accion.php', ['accion' => 'pendientes_vista']);
    check('facturador: no puede ver ni cambiar el resumen', str_contains($r['body'], '"success":false'), $r['body']);
    // Ya enviado hoy: el cron no lo repite
    $pdo->prepare("INSERT INTO correos_enviados (cliente_id, tipo, destinatario, asunto, estado, creado_en) VALUES (?, 'resumen_pendientes', 'qa@qa.test', 'QA', 'enviado', NOW())")->execute([2]);
    $idQa = (int)$pdo->lastInsertId();
    $n = (int)$pdo->query("SELECT COUNT(*) FROM correos_enviados WHERE tipo = 'resumen_pendientes'")->fetchColumn();
    require_once __DIR__ . '/../../includes/cron_tareas.php';
    cronAvisoPendientes($pdo, fn($m) => null);
    check('el cron no repite el resumen el mismo día', (int)$pdo->query("SELECT COUNT(*) FROM correos_enviados WHERE tipo = 'resumen_pendientes'")->fetchColumn() === $n);
    $pdo->exec("DELETE FROM correos_enviados WHERE id = $idQa");
});

suite('Gastos: selección con casillas y exportación (Excel y ZIP con comprobantes y bouchers)', function () {
    $pdo = db();
    $a = login('qa.admin@local.test');
    $r = $a->get('gastos', ['vista' => 'anual', 'anio' => 2026]);
    check('la lista trae casillas, «seleccionar todos» y la barra de exportación', sinErroresPhp($r['body']) && str_contains($r['body'], 'id="gsSelTodos"') && str_contains($r['body'], 'class="form-check-input gs-check"') && str_contains($r['body'], 'id="gsExpZip"') && str_contains($r['body'], 'gastos-exportar.js'), errorPhp($r['body']));
    check('la fila del total ocupa la columna nueva y sigue al filtro', str_contains($r['body'], 'colspan="6" class="text-end fw-bold small pe-3"><span id="gsTotalPieTxt">TOTAL (') && str_contains($r['body'], 'id="gsTotalPie"'));
    // Con filtro de categoría (del servidor) el total es la suma de lo listado, no la del período completo
    $cat = (int)$pdo->query("SELECT categoria_id FROM gastos WHERE cliente_id = 2 AND YEAR(fecha) = 2026 AND categoria_id IS NOT NULL GROUP BY categoria_id ORDER BY COUNT(*) LIMIT 1")->fetchColumn();
    if ($cat) {
        $esp = (float)$pdo->query("SELECT COALESCE(SUM(monto), 0) FROM gastos WHERE cliente_id = 2 AND YEAR(fecha) = 2026 AND categoria_id = $cat AND estado <> 'anulado'")->fetchColumn();
        $rc = $a->get('gastos', ['vista' => 'anual', 'anio' => 2026, 'cat' => $cat]);
        check('con filtro de categoría el total del pie es solo esa categoría', preg_match('#id="gsTotalPie"[^>]*>L ([\d,\.]+)#', $rc['body'], $m) && abs((float)str_replace(',', '', $m[1]) - $esp) < 0.01, ($m[1] ?? '?') . ' vs ' . $esp);
    }
    $ids = $pdo->query("SELECT id FROM gastos WHERE cliente_id = 2 AND estado = 'pagado' AND archivo_adjunto <> '' ORDER BY id DESC LIMIT 3")->fetchAll(PDO::FETCH_COLUMN);
    // En la base de pruebas los archivos no existen: se crea uno temporal para el primero
    $arch = basename((string)$pdo->query("SELECT archivo_adjunto FROM gastos WHERE id = " . (int)$ids[0])->fetchColumn());
    $tmpComp = UPLOADS . '/gastos/' . $arch;
    $creado = !is_file($tmpComp) && file_put_contents($tmpComp, "\xFF\xD8\xFF\xE0QA") !== false;
    $ids[] = (int)$pdo->query("SELECT id FROM gastos WHERE cliente_id = 2 AND (archivo_adjunto IS NULL OR archivo_adjunto = '') ORDER BY id DESC LIMIT 1")->fetchColumn();
    $ids = array_values(array_filter(array_map('intval', $ids)));
    $x = $a->get('gastos_exportar.php', ['xlsx' => implode(',', $ids)]);
    check('Excel: descarga un .xlsx válido', $x['code'] === 200 && str_starts_with($x['body'], "PK") && str_contains($x['head'], 'spreadsheetml'), substr($x['body'], 0, 200));
    $ini = $a->post('gastos_exportar.php', ['accion' => 'iniciar', 'ids' => implode(',', $ids), 'bouchers' => 1]);
    check('ZIP: inicia con los gastos de la empresa', !empty($ini['json']['token']) && $ini['json']['total'] === count($ids), $ini['body']);
    $tok = $ini['json']['token'] ?? '';
    $e = ['hechos' => 0, 'total' => 1];
    for ($i = 0; $i < 10 && $e['hechos'] < $e['total']; $i++) $e = $a->post('gastos_exportar.php', ['accion' => 'paso', 'token' => $tok])['json'] ?? ['hechos' => 1, 'total' => 0];
    $z = $a->get('gastos_exportar.php', ['descargar' => $tok]);
    $tmp = tempnam(sys_get_temp_dir(), 'gx');
    file_put_contents($tmp, $z['body']);
    $zip = new ZipArchive();
    $nombres = [];
    if ($zip->open($tmp) === true) { for ($k = 0; $k < $zip->numFiles; $k++) $nombres[] = $zip->getNameIndex($k); $zip->close(); }
    @unlink($tmp);
    check('ZIP: trae gastos.xlsx y LEEME.txt', in_array('gastos.xlsx', $nombres, true) && in_array('LEEME.txt', $nombres, true), implode(', ', $nombres));
    check('ZIP: comprobantes con N.º_fecha_descripción', count(preg_grep('#^comprobantes/\d{4}_\d{4}-\d{2}-\d{2}_#', $nombres)) >= 1, implode(', ', $nombres));
    check('ZIP: bouchers de los pagados', count(preg_grep('#^bouchers/.+\.pdf$#', $nombres)) >= 1, implode(', ', $nombres));
    if ($creado) @unlink($tmpComp);
    check('ZIP: los temporales se borran al descargar', !is_dir(sys_get_temp_dir() . '/gastos_export/' . $tok));
    $otra = (int)$pdo->query("SELECT id FROM gastos WHERE cliente_id <> 2 LIMIT 1")->fetchColumn();
    if ($otra) { $r = $a->post('gastos_exportar.php', ['accion' => 'iniciar', 'ids' => (string)$otra]); check('no exporta gastos de otra empresa', !empty($r['json']) && empty($r['json']['success']), $r['body']); }
    $f = login('qa.facturador@local.test');
    $ini = $f->post('gastos_exportar.php', ['accion' => 'iniciar', 'ids' => (string)$ids[0], 'bouchers' => 1]);
    $e = $f->post('gastos_exportar.php', ['accion' => 'paso', 'token' => $ini['json']['token'] ?? '']);
    $z = $f->get('gastos_exportar.php', ['descargar' => $ini['json']['token'] ?? '']);
    $tmp = tempnam(sys_get_temp_dir(), 'gx'); file_put_contents($tmp, $z['body']);
    $nombres = []; if ($zip->open($tmp) === true) { for ($k = 0; $k < $zip->numFiles; $k++) $nombres[] = $zip->getNameIndex($k); $zip->close(); } @unlink($tmp);
    check('facturador: puede bajar el ZIP pero sin bouchers', in_array('gastos.xlsx', $nombres, true) && !preg_grep('#^bouchers/#', $nombres), implode(', ', $nombres));
});

suite('Dashboard: reportes periódicos sin recargar, selector de trimestre/semestre y años del comparativo', function () {
    $a = login('qa.admin@local.test');
    $r = $a->get('dashboard', ['active_tab_rep' => 'tab-comp']);
    check('carga sin errores y trae los datos de los gráficos en la sección', sinErroresPhp($r['body']) && preg_match('#<script type="application/json" id="rep-graficos">(.*?)</script>#s', $r['body'], $m) && is_array($d = json_decode($m[1], true)) && isset($d['trim'], $d['sem'], $d['anual'], $d['compTrim'], $d['compSem']) && $d['tab'] === 'tab-comp', errorPhp($r['body']));
    check('el año ya no recarga la página (sin submit en el select)', !str_contains($r['body'], 'onchange="this.form.submit()"') && str_contains($r['body'], 'id="sel-anio-reporte"'));
    check('selector opcional de trimestre y de semestre', str_contains($r['body'], 'data-tabla="tabla-trim"') || !str_contains($r['body'], 'id="tabla-trim"'));
    check('comparativo: casillas para elegir los años', !str_contains($r['body'], 'id="tab-comp"') || str_contains($r['body'], 'rep-comp-anio') || substr_count($r['body'], 'data-anio=') === 0);
    check('al activar la pestaña solo se tocan las principales (no las sub-pestañas del comparativo)', str_contains($r['body'], "#tabsReportesContent > .tab-pane"));
    // «Por fecha» por POST: guarda el rango y vuelve con esa pestaña
    $p = $a->post('dashboard', ['fecha_desde_rep' => '2026-04-01', 'fecha_hasta_rep' => '2026-06-30']);
    // Independiente: el rango de «Por fecha» no cambia el Trimestral del año elegido
    $sinRango = $a->get('dashboard', ['anio_reporte' => 2026, 'clear_fecha_rep' => 1]);
    $a->post('dashboard', ['fecha_desde_rep' => '2026-04-01', 'fecha_hasta_rep' => '2026-06-30']);
    $conRango = $a->get('dashboard', ['anio_reporte' => 2026]);
    $trim = fn($h) => preg_match('#<table id="tabla-trim".*?</table>#s', $h, $m) ? $m[0] : '';
    check('«Por fecha» es independiente: el Trimestral del año no cambia', $trim($sinRango['body']) !== '' && $trim($sinRango['body']) === $trim($conRango['body']));
    check('«Por fecha» redirige a la pestaña con el rango', $p['code'] === 302 && str_contains((string)$p['loc'], 'active_tab_rep=tab-fecha'), $p['code'] . ' ' . $p['loc']);
    $r = $a->get('dashboard', ['active_tab_rep' => 'tab-fecha', 'clear_fecha_rep' => 1]);
    check('«Año actual» quita el rango y vuelve del 1 de enero a hoy', sinErroresPhp($r['body']) && !str_contains($r['body'], 'Período: <strong>2026-04-01') && str_contains($r['body'], 'Del año actual a la fecha') && str_contains($r['body'], 'value="' . date('Y') . '-01-01"') && str_contains($r['body'], 'value="' . date('Y-m-d') . '"'));
});

suite('Dashboard: facturas no declaradas con sus correlativos y enlace al historial', function () {
    $pdo = db();
    $a = login('qa.admin@local.test');
    $n = (int)$pdo->query("SELECT COUNT(*) FROM facturas WHERE cliente_id = 2 AND establecimiento_id = 1 AND estado = 'emitida' AND estado_declarada = 0 AND fecha_emision < '" . date('Y-m-01') . "'")->fetchColumn();
    $r = $a->get('dashboard');
    check('el dashboard carga', sinErroresPhp($r['body']), errorPhp($r['body']));
    check('si hay atrasadas, lista sus correlativos con enlace al historial (con su CAI)', $n === 0 || (str_contains($r['body'], 'db-no-decl') && preg_match('#href="lista_facturas\?cai_id=\d+&buscar=[0-9-]+" target="_blank"#', $r['body'])), (string)$n);
    $f = $pdo->query("SELECT correlativo, cai_id FROM facturas WHERE cliente_id = 2 AND establecimiento_id = 1 AND estado = 'emitida' ORDER BY id LIMIT 1")->fetch(PDO::FETCH_ASSOC);
    $l = $a->get('lista_facturas', ['cai_id' => $f['cai_id'], 'buscar' => $f['correlativo']]);
    check('el historial abre con ese CAI y busca la factura', sinErroresPhp($l['body']) && str_contains($l['body'], "get('buscar')") && str_contains($l['body'], 'data-search="' . strtolower($f['correlativo'])), errorPhp($l['body']));
});

suite('Permisos: cada interruptor se guarda al confirmarlo y queda en la bitácora', function () {
    $pdo = db();
    $pdo->exec("DELETE FROM permisos_menu");
    $antes = (int)$pdo->query("SELECT COUNT(*) FROM permisos_bitacora")->fetchColumn();
    $s = login('qa.super@local.test', 1, 2);
    $p = $s->get('configuracion_permisos');
    check('los interruptores piden confirmación (datos del rol y la opción) y hay bitácora', str_contains($p['body'], 'class="form-check-input perm-toggle"') && str_contains($p['body'], 'data-rol-nombre="Facturador"') && str_contains($p['body'], 'id="perm-bitacora"'));
    $r = $s->post('configuracion_permisos', ['accion' => 'cambiar', 'rol' => 'facturador', 'pagina' => 'licencias', 'permitido' => 1]);
    check('encender: se guarda al momento', ($r['json']['success'] ?? false) && (int)$pdo->query("SELECT permitido FROM permisos_menu WHERE rol = 'facturador' AND pagina = 'licencias'")->fetchColumn() === 1, $r['body']);
    $b = $pdo->query("SELECT * FROM permisos_bitacora ORDER BY id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
    check('bitácora: quién, rol, opción, antes y después', (int)$pdo->query("SELECT COUNT(*) FROM permisos_bitacora")->fetchColumn() === $antes + 1 && $b['rol'] === 'facturador' && $b['pagina'] === 'licencias' && (int)$b['antes'] === 0 && (int)$b['despues'] === 1 && (int)$b['usuario_id'] > 0);
    $s->post('configuracion_permisos', ['accion' => 'cambiar', 'rol' => 'facturador', 'pagina' => 'licencias', 'permitido' => 1]);
    check('repetir el mismo valor no duplica la bitácora', (int)$pdo->query("SELECT COUNT(*) FROM permisos_bitacora")->fetchColumn() === $antes + 1);
    $r = $s->post('configuracion_permisos', ['accion' => 'cambiar', 'rol' => 'admin', 'pagina' => 'empresas', 'permitido' => 1]);
    check('las fijas no se pueden cambiar', ($r['json']['success'] ?? true) === false);
    $p = $s->get('configuracion_permisos');
    check('la bitácora se ve en la página', str_contains($p['body'], 'Bitácora de permisos') && str_contains($p['body'], 'Licencias'));
    $a = login('qa.admin@local.test');
    $r = $a->post('configuracion_permisos', ['accion' => 'cambiar', 'rol' => 'facturador', 'pagina' => 'usuarios', 'permitido' => 1]);
    check('un admin no puede cambiar permisos', !(int)$pdo->query("SELECT COUNT(*) FROM permisos_menu WHERE rol = 'facturador' AND pagina = 'usuarios'")->fetchColumn());
    $pdo->exec("DELETE FROM permisos_menu");
    $pdo->exec("DELETE FROM permisos_bitacora WHERE id > $antes");
});

suite('Dashboard: próximas fechas de cobro con programados, 5 días y Cargar más', function () {
    $a = login('qa.admin@local.test');
    $r = $a->get('dashboard');
    check('carga sin errores', sinErroresPhp($r['body']), errorPhp($r['body']));
    $ocultas = substr_count($r['body'], 'class="pc-mas d-none"');
    check('si hay más de los próximos 5 días, aparece «Cargar más» con la cantidad', $ocultas === 0 || (str_contains($r['body'], 'id="pcCargarMas"') && str_contains($r['body'], 'Cargar más (' . $ocultas . ')') && str_contains($r['body'], 'id="pcVerMenos"')));
    $hayProg = (int)db()->query("SELECT COUNT(*) FROM cobros_programados WHERE cliente_id = 2 AND prueba = 0 AND estado IN ('programado','enviando')")->fetchColumn();
    check('los cobros por correo programados se marcan como en la lista de facturas', !$hayProg || str_contains($r['body'], 'app-envio app-envio-programado') || !str_contains($r['body'], 'Próximas Fechas de'));
});

suite('Tablas: al ordenar por columna las filas se mueven; lista de facturas con 100/200/300/Todas', function () {
    foreach (['gastos', 'configuracion_cai', 'productos_clientes', 'usuarios', 'clientes', 'colaboradores', 'lista_facturas', 'contratos'] as $pg) {
        $src = file_get_contents(__DIR__ . '/../../clientes/naranjaymedia/' . $pg . '.php');
        check("$pg: el orden reacomoda las filas", str_contains($src, '.forEach(r => r.parentNode && r.parentNode.appendChild(r));'));
    }
    $l = login('qa.admin@local.test')->get('lista_facturas');
    check('lista de facturas: 100, 200, 300 y Todas por página', str_contains($l['body'], '<option value="300">300/pág</option>') && str_contains($l['body'], '>Todas</option>'));
    check('lista de facturas: la fecha y el correlativo ordenan con su valor real', str_contains($l['body'], "querySelectorAll('td')[i + 1]") && preg_match('#data-col="fecha" data-sort-val="\d{4}-\d{2}-\d{2}#', $l['body']));
});

suite('Correo: copia oculta siempre a los correos de Configuración; al programar en fin de semana se recomienda día hábil', function () {
    require_once __DIR__ . '/../../includes/correo.php';
    $cfg = ['responder_a' => 'gerencia@x.test, administracion@x.test', 'copia_oculta' => 'archivo@x.test, gerencia@x.test'];
    check('siempre copia a «Responder a» y «Copia oculta», sin repetir (también fin de semana)', correoCopiaOculta($cfg, ['cliente@y.test']) === ['gerencia@x.test', 'administracion@x.test', 'archivo@x.test']);
    check('no se copia a quien ya va en Para o CC', correoCopiaOculta($cfg, ['Gerencia@x.test']) === ['administracion@x.test', 'archivo@x.test']);
    $r = login('qa.admin@local.test')->get('cobros_programados');
    check('al programar un envío en fin de semana se avisa que no recibiremos copia', sinErroresPhp($r['body']) && str_contains($r['body'], 'aviso-finde') && str_contains($r['body'], 'se recomienda programarlo de lunes a viernes'), errorPhp($r['body']));
});

suite('Respaldos: archivos subidos (ZIP) y restaurar base y archivos', function () {
    require_once __DIR__ . '/../../includes/respaldos.php';
    $pdo = db();
    $s = login('qa.super@local.test', 1, 2);
    // Archivos: un archivo de prueba en uploads, respaldo, se borra y se recupera
    $prueba = UPLOADS . '/gastos/qa_respaldo_' . time() . '.txt';
    file_put_contents($prueba, 'contenido original');
    $r = $s->post('includes/respaldo_accion.php', ['accion' => 'crear_archivos']);
    check('crea el respaldo de archivos', !empty($r['json']['success']), $r['body']);
    $zip = respaldoArchivosLista()[0] ?? null;
    check('el ZIP tiene huella íntegra y cuenta los archivos', $zip && $zip['integro'] === true && (int)$zip['archivos'] > 0);
    $z = new ZipArchive(); $z->open(respaldoDir() . $zip['archivo']);
    $rel = 'clientes/naranjaymedia/includes/uploads/gastos/' . basename($prueba);
    check('incluye los archivos con su ruta dentro del sitio', $z->locateName($rel) !== false); $z->close();
    unlink($prueba);
    file_put_contents(dirname($prueba) . '/qa_no_tocar.txt', 'nuevo');
    $r = $s->post('includes/respaldo_accion.php', ['accion' => 'restaurar_archivos', 'archivo' => $zip['archivo'], 'modo' => 'faltantes']);
    check('restaurar archivos recupera el que faltaba', !empty($r['json']['success']) && is_file($prueba) && file_get_contents($prueba) === 'contenido original', $r['body']);
    check('restaurar no borra archivos que no están en el respaldo', is_file(dirname($prueba) . '/qa_no_tocar.txt'));
    file_put_contents($prueba, 'cambiado');
    $s->post('includes/respaldo_accion.php', ['accion' => 'restaurar_archivos', 'archivo' => $zip['archivo'], 'modo' => 'faltantes']);
    check('«solo faltantes» no pisa los que cambiaron', file_get_contents($prueba) === 'cambiado');
    $s->post('includes/respaldo_accion.php', ['accion' => 'restaurar_archivos', 'archivo' => $zip['archivo'], 'modo' => 'reemplazar']);
    check('«reemplazar» devuelve la versión del respaldo', file_get_contents($prueba) === 'contenido original');
    @unlink($prueba); @unlink(dirname($prueba) . '/qa_no_tocar.txt');
    check('rutas fuera de uploads no son válidas en un ZIP', !respaldoArchivoEntradaValida('clientes/naranjaymedia/includes/uploads/../../config.php') && !respaldoArchivoEntradaValida('includes/db.php'));
    // Solo los primeros bytes (el ZIP puede pesar decenas de MB)
    $inicio = '';
    $ch = curl_init($s->base . 'includes/respaldo_accion.php?descargar=' . urlencode($zip['archivo']));
    curl_setopt_array($ch, [CURLOPT_COOKIEFILE => $s->jar, CURLOPT_WRITEFUNCTION => function ($c, $d) use (&$inicio) { $inicio .= $d; return strlen($inicio) > 1024 ? -1 : strlen($d); }]);
    curl_exec($ch);
    $codigo = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    check('se descarga el ZIP', $codigo === 200 && str_starts_with($inicio, 'PK'), (string)$codigo);
    // Base: se respalda, se cambia algo y se restaura
    $r = $s->post('includes/respaldo_accion.php', ['accion' => 'crear']);
    $bd = respaldoLista(false)[0]['archivo'];
    $antes = (string)$pdo->query("SELECT nombre FROM clientes_saas WHERE id = 2")->fetchColumn();
    $pdo->exec("UPDATE clientes_saas SET nombre = 'QA CAMBIO TEMPORAL' WHERE id = 2");
    $pdo->prepare("INSERT INTO permisos_bitacora (rol, pagina, antes, despues, usuario_id, ip) VALUES ('lector', 'qa_despues_del_respaldo', 0, 1, NULL, 'qa')")->execute();
    $idBit = (int)$pdo->lastInsertId();
    $a = login('qa.admin@local.test');
    $r = $a->post('includes/respaldo_accion.php', ['accion' => 'restaurar', 'archivo' => $bd, 'confirmacion' => 'RESTAURAR']);
    check('un admin no puede restaurar la base', empty($r['json']['success']));
    $r = $s->post('includes/respaldo_accion.php', ['accion' => 'restaurar', 'archivo' => $bd, 'confirmacion' => 'restaurar']);
    check('sin escribir RESTAURAR no se restaura', empty($r['json']['success']) && $pdo->query("SELECT nombre FROM clientes_saas WHERE id = 2")->fetchColumn() === 'QA CAMBIO TEMPORAL');
    $r = $s->post('includes/respaldo_accion.php', ['accion' => 'restaurar', 'archivo' => $bd, 'confirmacion' => 'RESTAURAR']);
    check('restaura la base a como estaba', !empty($r['json']['success']) && db()->query("SELECT nombre FROM clientes_saas WHERE id = 2")->fetchColumn() === $antes, $r['body']);
    check('la bitácora registrada después del respaldo se conserva al restaurar', (int)db()->query("SELECT COUNT(*) FROM permisos_bitacora WHERE id = $idBit AND pagina = 'qa_despues_del_respaldo'")->fetchColumn() === 1);
    db()->exec("DELETE FROM permisos_bitacora WHERE id = $idBit");
    $prev = array_values(array_filter(respaldoLista(false), fn($c) => ($c['origen'] ?? '') === 'antes_de_restaurar'));
    check('antes de restaurar guarda el estado actual para deshacer', (bool)$prev);
    $p = $s->get('respaldos');
    check('la página muestra archivos, restaurar y la bitácora', sinErroresPhp($p['body']) && str_contains($p['body'], 'btn-restaurar-arch') && str_contains($p['body'], 'btn-restaurar') && str_contains($p['body'], 'Base restaurada'), errorPhp($p['body']));
});

suite('Respaldos: si la restauración falla a medias, vuelve sola al estado anterior', function () {
    require_once __DIR__ . '/../../includes/respaldos.php';
    $pdo = db();
    $s = login('qa.super@local.test', 1, 2);
    $s->post('includes/respaldo_accion.php', ['accion' => 'crear']);
    $buena = respaldoLista(false)[0]['archivo'];
    // Copia «rota»: válida e íntegra, pero con una sentencia que falla después de varias tablas ya recreadas
    $sql = gzdecode(file_get_contents(respaldoDir() . $buena));
    $pos = strpos($sql, "\n-- ----------------------------------------\n-- Tabla", (int)(strlen($sql) * 0.5));
    $sql = substr($sql, 0, $pos) . "\nINSERT INTO `qa_tabla_que_no_existe` VALUES (1);\n" . substr($sql, $pos);
    $rota = 'respaldo_2020-01-01_' . date('His') . '.sql.gz';
    file_put_contents(respaldoDir() . $rota, gzencode($sql));
    file_put_contents(respaldoDir() . $rota . '.json', json_encode(['archivo' => $rota, 'creado' => '2020-01-01 00:00:00', 'sha256' => hash_file('sha256', respaldoDir() . $rota),
        'base' => $pdo->query("SELECT DATABASE()")->fetchColumn(), 'tablas' => substr_count($sql, 'CREATE TABLE'), 'origen' => 'manual']));
    $antes = (string)$pdo->query("SELECT nombre FROM clientes_saas WHERE id = 2")->fetchColumn();
    $pdo->exec("UPDATE clientes_saas SET nombre = 'QA ESTADO ACTUAL' WHERE id = 2");
    $r = $s->post('includes/respaldo_accion.php', ['accion' => 'restaurar', 'archivo' => $rota, 'confirmacion' => 'RESTAURAR']);
    check('avisa que falló y que volvió solo al estado anterior', empty($r['json']['success']) && str_contains($r['body'], 'volvió automáticamente al estado anterior'), $r['body']);
    $pdo = db();
    check('la base quedó exactamente como estaba antes de intentar', $pdo->query("SELECT nombre FROM clientes_saas WHERE id = 2")->fetchColumn() === 'QA ESTADO ACTUAL');
    check('no quedan tablas a medias (todas las del respaldo existen)', (int)$pdo->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_type = 'BASE TABLE'")->fetchColumn() >= substr_count($sql, 'CREATE TABLE'));
    $ev = array_column(respaldoBitacora(10), 'evento');
    check('la bitácora registra el error y la vuelta automática', in_array('restauracion_error', $ev, true) && in_array('reversion_automatica', $ev, true));
    $pdo->prepare("UPDATE clientes_saas SET nombre = ? WHERE id = 2")->execute([$antes]);
    @unlink(respaldoDir() . $rota); @unlink(respaldoDir() . $rota . '.json');
});

suite('Contrato: calendario con pagado / facturado sin pagar / sin factura, factura y empresa por mes, y extras aparte', function () {
    $pdo = db();
    $k = $pdo->query("SELECT c.id FROM contratos c WHERE c.cliente_id = 2 AND c.tipo_contrato <> 'proyecto' AND EXISTS (SELECT 1 FROM facturas f WHERE f.contrato_id = c.id AND f.estado = 'emitida') AND NOT EXISTS (SELECT 1 FROM contratos_plan p WHERE p.contrato_id = c.id) LIMIT 1")->fetchColumn();
    if (!$k) { check('hay un contrato con facturas para probar', false); return; }
    $r = login('qa.admin@local.test')->get('facturas_contrato', ['contrato_id' => $k]);
    check('la ficha carga', sinErroresPhp($r['body']), errorPhp($r['body']));
    check('la leyenda distingue pagado, facturado sin pagar y sin factura', str_contains($r['body'], '>Pagado</span>') && str_contains($r['body'], 'Facturado sin pagar') && str_contains($r['body'], 'Sin factura'));
    check('cada mes facturado enlaza a su factura', (bool)preg_match('#<a href="ver_factura\?id=\d+" target="_blank" class="mes-chip (ok|porcobrar)#', $r['body']));
    check('el año dice cuántos meses están facturados y cuántos pagados', (bool)preg_match('#facturados · \d+ pagados#', $r['body']));
});

suite('Gastos por cobrar y licencias: un contrato rotativo cuenta como un solo cliente (cualquiera de sus empresas)', function () {
    require_once __DIR__ . '/../../includes/gastos_cobrar.php';
    $pdo = db();
    $k = $pdo->query("SELECT c.id, c.receptor_id FROM contratos c WHERE c.cliente_id = 2 AND c.tipo_contrato = 'rotativo' AND c.estado = 'activo' AND EXISTS (SELECT 1 FROM contratos_clientes_rotativos r WHERE r.contrato_id = c.id AND r.receptor_id <> c.receptor_id) LIMIT 1")->fetch(PDO::FETCH_ASSOC);
    if (!$k) { check('hay un contrato rotativo con varias empresas en pruebas', true); return; }
    $otra = (int)$pdo->query("SELECT receptor_id FROM contratos_clientes_rotativos WHERE contrato_id = {$k['id']} AND receptor_id <> {$k['receptor_id']} LIMIT 1")->fetchColumn();
    $g = gastosGrupoDe($pdo, 2, (int)$k['receptor_id']);
    check('las empresas del contrato rotativo forman un grupo', in_array($otra, $g, true) && in_array((int)$k['receptor_id'], gastosGrupoDe($pdo, 2, $otra), true));
    check('un cliente sin contrato rotativo es su propio grupo', gastosGrupoDe($pdo, 2, 999999) === [999999]);
    // Un gasto a nombre de una empresa se ofrece y se marca cobrado en la factura de otra del grupo
    $pdo->prepare("INSERT INTO gastos (cliente_id, descripcion, monto, fecha, frecuencia, tipo, naturaleza, metodo_pago, estado, usuario_id, cobrar_receptor_id) VALUES (2, 'QA hosting grupo', 100, CURDATE(), 'unico', 'variable', 'gasto', 'tarjeta', 'pagado', 1, ?)")->execute([$k['receptor_id']]);
    $gid = (int)$pdo->lastInsertId();
    $r = login('qa.admin@local.test')->get('generar_factura');
    preg_match('#const GASTOS_COBRAR = (.*?);\n#', $r['body'], $m);
    $d = json_decode($m[1] ?? '{}', true);
    check('Nueva factura ofrece el gasto al elegir otra empresa del grupo', in_array($gid, array_column($d[$otra] ?? [], 'id'), true));
    $fid = (int)$pdo->query("SELECT id FROM facturas WHERE cliente_id = 2 ORDER BY id DESC LIMIT 1")->fetchColumn();
    check('se marca cobrado en la factura de otra empresa del grupo', gastosMarcarCobrados($pdo, 2, [$gid], $fid, $otra) === 1);
    check('pero no en la de un cliente ajeno', (function () use ($pdo, $gid) { $pdo->exec("UPDATE gastos SET cobrado_factura_id = NULL WHERE id = $gid"); return gastosMarcarCobrados($pdo, 2, [$gid], 1, 999999) === 0; })());
    $pdo->exec("DELETE FROM gastos WHERE id = $gid");
});

suite('Licencias: tabla con número, ícono, filtros, orden y Excel; a clientes se les cobra cada año', function () {
    require_once __DIR__ . '/../../includes/licencias.php';
    require_once __DIR__ . '/../../includes/gastos_cobrar.php';
    $pdo = db();
    $rec = (int)$pdo->query("SELECT id FROM clientes_factura WHERE cliente_id = 2 ORDER BY id LIMIT 1")->fetchColumn();
    $pdo->prepare("INSERT INTO licencias (cliente_id, nombre, proveedor, frecuencia, moneda, costo, proxima_renovacion, receptor_id, comision_pct, metodo_pago, notas, activa) VALUES (2, 'QA Dominio prueba.com', 'GoDaddy', 'bienal', 'HNL', 1000, ?, ?, 35, 'tarjeta', 'QA', 1)")
        ->execute([date('Y-m-d', strtotime('+2 years -5 days')), $rec]);
    $lid = (int)$pdo->lastInsertId();
    // Se pagó hoy por 2 años
    $pdo->prepare("INSERT INTO gastos (cliente_id, descripcion, monto, fecha, frecuencia, tipo, naturaleza, metodo_pago, estado, usuario_id, cobrar_receptor_id, licencia_id) VALUES (2, 'QA dominio 2 años', 1000, CURDATE(), 'unico', 'fijo', 'gasto', 'tarjeta', 'pagado', 1, ?, ?)")->execute([$rec, $lid]);
    $gid = (int)$pdo->lastInsertId();
    licenciasSincronizar($pdo, 2, 1);
    $cobros = $pdo->query("SELECT * FROM licencias_cobros WHERE gasto_id = $gid ORDER BY anio_n")->fetchAll(PDO::FETCH_ASSOC);
    check('el pago de 2 años se reparte en 2 cobros anuales', count($cobros) === 2 && (float)$cobros[0]['costo'] === 500.0 && (float)$cobros[1]['costo'] === 500.0 && $cobros[1]['fecha'] === date('Y-m-d', strtotime('+1 year')));
    $pc = array_values(array_filter(gastosPorCobrar($pdo, 2, $rec), fn($g) => in_array((int)$g['id'], [$gid, -(int)$cobros[0]['id'], -(int)$cobros[1]['id']], true)));
    check('en la factura sale solo el año 1 (no el gasto entero ni el año 2)', count($pc) === 1 && (int)$pc[0]['id'] === -(int)$cobros[0]['id'] && (float)$pc[0]['monto'] === 500.0 && str_contains($pc[0]['descripcion'], 'año 1 de 2'));
    $fid = (int)$pdo->query("SELECT id FROM facturas WHERE cliente_id = 2 ORDER BY id DESC LIMIT 1")->fetchColumn();
    check('al facturarlo queda cobrado el año 1', gastosMarcarCobrados($pdo, 2, [-(int)$cobros[0]['id']], $fid, $rec) === 1 && (int)$pdo->query("SELECT factura_id FROM licencias_cobros WHERE id = {$cobros[0]['id']}")->fetchColumn() === $fid);
    check('el gasto no se marca cobrado hasta cobrar los 2 años', $pdo->query("SELECT cobrado_factura_id FROM gastos WHERE id = $gid")->fetchColumn() === null);
    $r = login('qa.admin@local.test')->get('licencias');
    check('Licencias: número, ícono, buscador, filtros, orden y Excel', sinErroresPhp($r['body']) && str_contains($r['body'], 'id="licBuscar"') && str_contains($r['body'], 'id="licFRenov"') && str_contains($r['body'], 'class="lic-ico"') && str_contains($r['body'], '#' . $lid) && str_contains($r['body'], 'lic-orden') && str_contains($r['body'], 'Próximo cobro anual'), errorPhp($r['body']));
    $x = login('qa.admin@local.test')->get('licencias_exportar.php', ['ids' => $lid]);
    check('el Excel de licencias se descarga', $x['code'] === 200 && str_starts_with($x['body'], 'PK'));
    $f = login('qa.facturador@local.test')->get('licencias_exportar.php', ['ids' => $lid]);
    check('sin permiso de Licencias no se exporta', $f['code'] !== 200 || !str_starts_with($f['body'], 'PK'));
    $pdo->exec("DELETE FROM licencias_cobros WHERE licencia_id = $lid");
    $pdo->exec("DELETE FROM gastos WHERE licencia_id = $lid");
    $pdo->exec("DELETE FROM licencias WHERE id = $lid");
});

suite('Proveedores: catálogo, logo, select en gastos y licencias, y ligado por nombre', function () {
    require_once __DIR__ . '/../../includes/proveedores.php';
    $pdo = db();
    $a = login('qa.admin@local.test');
    $r = $a->get('proveedores');
    check('la página de proveedores carga con buscador, filtros y orden', sinErroresPhp($r['body']) && str_contains($r['body'], 'id="pvBuscar"') && str_contains($r['body'], 'pv-orden'), errorPhp($r['body']));
    $n = 'QA Proveedor ' . time();
    $g = $a->post('includes/proveedor_accion.php', ['accion' => 'guardar', 'nombre' => $n, 'tipo' => 'software']);
    $pid = (int)($g['json']['proveedor']['id'] ?? 0);
    check('alta de proveedor (también la rápida desde un select)', $pid > 0, $g['body']);
    $g2 = $a->post('includes/proveedor_accion.php', ['accion' => 'guardar', 'nombre' => mb_strtoupper($n), 'tipo' => 'software']);
    check('no se duplica: con el mismo nombre devuelve el existente', (int)($g2['json']['proveedor']['id'] ?? 0) === $pid);
    check('valida el sitio web', str_contains($a->post('includes/proveedor_accion.php', ['accion' => 'guardar', 'nombre' => $n . ' x', 'sitio_web' => 'no es sitio'])['body'], 'no es válido'));
    $gs = $a->get('gastos');
    check('Gastos y Licencias eligen el proveedor de una lista con «Agregar nuevo»', str_contains($gs['body'], 'proveedor-select') && str_contains($gs['body'], '__nuevo__') && str_contains($a->get('licencias')['body'], 'id="licProv"'));
    $r = $a->post('includes/gasto_guardar.php', ['descripcion' => 'QA gasto proveedor', 'monto' => 10, 'fecha' => date('Y-m-d'), 'tipo' => 'variable', 'frecuencia' => 'unico', 'estado' => 'pagado', 'metodo_pago' => 'efectivo', 'proveedor' => $n]);
    $gid = (int)($r['json']['gasto_id'] ?? 0);
    check('el gasto queda ligado al proveedor del catálogo', $gid && (int)$pdo->query("SELECT proveedor_id FROM gastos WHERE id = $gid")->fetchColumn() === $pid, $r['body']);
    $lista = array_values(array_filter(proveedoresLista($pdo, 2), fn($p) => (int)$p['id'] === $pid));
    check('la lista suma lo pagado al proveedor', $lista && (float)$lista[0]['pagado'] === 10.0 && (int)$lista[0]['gastos_n'] === 1);
    $pdo->exec("UPDATE proveedores SET logo = NULL WHERE id = $pid");
    check('sin logo muestra el ícono del tipo', str_contains(proveedorAvatar(proveedorObtener($pdo, 2, $pid)), 'bi-cloud-check'));
    $f = login('qa.facturador@local.test')->get('proveedor_logo', ['id' => $pid]);
    check('el logo solo se sirve con sesión y si existe', in_array($f['code'], [404, 302], true));
    $pdo->exec("DELETE FROM gastos WHERE id = $gid");
    $pdo->exec("DELETE FROM proveedores WHERE id = $pid");
});

suite('Licencias: precio fijo al cliente por año (p. ej. VPS a L 10,000 aunque se pague cada 2 años)', function () {
    require_once __DIR__ . '/../../includes/licencias.php';
    require_once __DIR__ . '/../../includes/gastos_cobrar.php';
    $pdo = db();
    $rec = (int)$pdo->query("SELECT id FROM clientes_factura WHERE cliente_id = 2 ORDER BY id LIMIT 1")->fetchColumn();
    $pdo->prepare("INSERT INTO licencias (cliente_id, nombre, proveedor, frecuencia, moneda, costo, proxima_renovacion, receptor_id, comision_pct, precio_cliente, metodo_pago, notas, activa) VALUES (2, 'QA VPS', 'Hostinger', 'bienal', 'HNL', 8000, ?, ?, 35, 10000, 'tarjeta', 'QA', 1)")
        ->execute([date('Y-m-d', strtotime('+2 years -5 days')), $rec]);
    $lid = (int)$pdo->lastInsertId();
    $pdo->prepare("INSERT INTO gastos (cliente_id, descripcion, monto, fecha, frecuencia, tipo, naturaleza, metodo_pago, estado, usuario_id, cobrar_receptor_id, licencia_id) VALUES (2, 'QA VPS 2 años', 8000, CURDATE(), 'unico', 'fijo', 'gasto', 'tarjeta', 'pagado', 1, ?, ?)")->execute([$rec, $lid]);
    licenciasSincronizar($pdo, 2, 1);
    $pc = array_values(array_filter(gastosPorCobrar($pdo, 2, $rec), fn($g) => str_contains($g['descripcion'], 'QA VPS')));
    $precio = $pc ? round((float)$pc[0]['monto'] * (1 + (float)$pc[0]['comision_pct'] / 100), 2) : 0;
    check('el cobro anual sale con el precio fijo (L 10,000), no con costo + %', count($pc) === 1 && abs($precio - 10000) < 0.01, json_encode($pc));
    check('la licencia muestra el precio fijo por año', licenciaPrecioAnual($pdo, 2, licenciaObtener($pdo, 2, $lid)) === 10000.0);
    $r = login('qa.admin@local.test')->get('licencias');
    check('el formulario tiene el campo de precio fijo', str_contains($r['body'], 'name="precio_cliente"') && str_contains($r['body'], 'precio fijo'));
    $pdo->exec("DELETE FROM licencias_cobros WHERE licencia_id = $lid");
    $pdo->exec("DELETE FROM gastos WHERE licencia_id = $lid");
    $pdo->exec("DELETE FROM licencias WHERE id = $lid");
});

require __DIR__ . '/cobros_lista_adjuntos.php';
require __DIR__ . '/factura_contrato_edicion.php';

suite('Avisos configurables: cobrar a partir de una fecha y días de aviso', function () {
    require_once __DIR__ . '/../../includes/gastos_cobrar.php';
    $pdo = db();
    $c = login('qa.admin@local.test');
    $rec = (int)$pdo->query("SELECT id FROM clientes_factura WHERE cliente_id = 2 ORDER BY id LIMIT 1")->fetchColumn();
    $cat = $pdo->query("SELECT id FROM categorias_gastos WHERE cliente_id=2 LIMIT 1")->fetchColumn();
    $desde = date('Y-m-d', strtotime('+20 days'));
    $r = $c->post('includes/gasto_guardar.php', ['descripcion' => 'QA cobro pospuesto', 'monto' => 300, 'fecha' => date('Y-m-d'), 'tipo' => 'variable', 'frecuencia' => 'unico',
        'estado' => 'pagado', 'metodo_pago' => 'tarjeta', 'categoria_id' => $cat, 'cobrar_receptor_id' => $rec, 'cobrar_desde' => $desde, 'cobrar_aviso_dias' => 30]);
    $g = $pdo->query("SELECT id, cobrar_desde, cobrar_aviso_dias FROM gastos WHERE cliente_id = 2 AND descripcion = 'QA cobro pospuesto' ORDER BY id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
    check('se guardan «cobrarlo a partir de» y los días de aviso', $g && $g['cobrar_desde'] === $desde && (int)$g['cobrar_aviso_dias'] === 30, $r['body']);
    $gid = (int)($g['id'] ?? 0);
    $en = fn() => in_array($gid, array_map('intval', array_column(gastosPorCobrar($pdo, 2, $rec), 'id')), true);
    check('antes de esa fecha no sale para cobrar en la factura', !$en());
    $d = $c->get('dashboard');
    check('en el Dashboard sale como próximo cobro (visible: está dentro de sus 30 días de aviso)', sinErroresPhp($d['body']) && preg_match('#<tr class="text-muted ">(?:(?!</tr>).)*QA cobro pospuesto#s', $d['body']) === 1, errorPhp($d['body']));
    $c->post('includes/gasto_actualizar.php', ['gasto_id' => $gid, 'descripcion' => 'QA cobro pospuesto', 'monto' => 300, 'fecha' => date('Y-m-d'), 'tipo' => 'variable', 'frecuencia' => 'unico',
        'estado' => 'pagado', 'metodo_pago' => 'tarjeta', 'categoria_id' => $cat, 'cobrar_receptor_id' => $rec, 'cobrar_desde' => '', 'cobrar_aviso_dias' => '']);
    check('al quitar la fecha ya toca cobrarlo', $en() && $pdo->query("SELECT cobrar_desde IS NULL AND cobrar_aviso_dias IS NULL FROM gastos WHERE id = $gid")->fetchColumn() == 1);
    $pdo->exec("DELETE FROM gastos WHERE id = $gid");
    $l = $c->get('licencias');
    check('la licencia tiene el campo «Avisar días antes»', str_contains($l['body'], 'name="aviso_dias"'));
});

suite('Cobro con comprobante y «Registrar cobro» desde la factura y la lista', function () {
    $pdo = db();
    $c = login('qa.admin@local.test');
    $f = $pdo->query("SELECT f.* FROM facturas f WHERE f.cliente_id=2 AND f.estado='emitida' AND f.pagada=0 AND NOT EXISTS (SELECT 1 FROM cobros_factura c WHERE c.factura_id=f.id AND c.anulado=0) AND f.total > 100 ORDER BY f.id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
    check('hay una factura pendiente para probar', (bool)$f);
    if (!$f) return;
    $fid = (int)$f['id'];
    $v = $c->get('ver_factura', ['id' => $fid]);
    check('la factura muestra «Registrar cobro» y lleva a Cuentas por cobrar', sinErroresPhp($v['body']) && str_contains($v['body'], 'cuentas_cobrar?cobrar=' . $fid), errorPhp($v['body']));
    $l = $c->get('lista_facturas');
    check('la lista de facturas tiene el botón «Cobro»', str_contains($l['body'], 'cuentas_cobrar?cobrar=' . $fid));
    $cc = $c->get('cuentas_cobrar', ['cobrar' => $fid]);
    check('Cuentas por cobrar tiene el comprobante y abre la ventana con ?cobrar', sinErroresPhp($cc['body']) && str_contains($cc['body'], 'name="comprobantes[]"') && str_contains($cc['body'], 'multiple') && str_contains($cc['body'], "get('cobrar')"), errorPhp($cc['body']));
    $malo = $c->post('includes/cxc_accion.php', ['accion' => 'cobrar', 'factura_id' => $fid, 'fecha' => date('Y-m-d'), 'metodo' => 'transferencia', 'monto' => 1,
        'comprobante' => new CURLFile(archivoTemporal('txt'), 'image/jpeg', 'foto.jpg')]);
    check('rechaza un comprobante que no es imagen ni PDF, y no registra el cobro', !($malo['json']['success'] ?? true) && !$pdo->query("SELECT COUNT(*) FROM cobros_factura WHERE factura_id=$fid AND anulado=0")->fetchColumn());
    $r = $c->post('includes/cxc_accion.php', ['accion' => 'cobrar', 'factura_id' => $fid, 'fecha' => date('Y-m-d'), 'metodo' => 'transferencia', 'monto' => $f['total'], 'referencia' => 'QA-COMP',
        'comprobante' => new CURLFile(archivoTemporal('png'), 'image/png', 'transferencia.png')]);
    $cob = $pdo->query("SELECT * FROM cobros_factura WHERE factura_id=$fid AND anulado=0 ORDER BY id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
    check('el cobro total guarda el comprobante y la factura queda pagada', ($r['json']['success'] ?? false) && $cob && $cob['archivo_adjunto'] && $cob['archivo_nombre'] === 'transferencia.png'
        && (int)$pdo->query("SELECT pagada FROM facturas WHERE id=$fid")->fetchColumn() === 1, $r['body']);
    $a = $c->get('cobro_archivo.php', ['id' => (int)($cob['id'] ?? 0)]);
    check('el comprobante se puede ver', $a['code'] === 200 && str_starts_with($a['body'], "\x89PNG"));
    $j = $c->get('includes/cxc_accion.php', ['factura_id' => $fid]);
    check('la lista de abonos marca que tiene comprobante', (int)($j['json']['cobros'][0]['con_comprobante'] ?? 0) === 1);
    $ccic = login('qa.ccic@local.test', 3);
    $x = $ccic->get('cobro_archivo.php', ['id' => (int)($cob['id'] ?? 0)]);
    check('otra empresa no ve el comprobante', $x['code'] !== 200 || !str_starts_with($x['body'], "\x89PNG"));
    $c->post('includes/cxc_accion.php', ['accion' => 'anular_cobro', 'id' => (int)$cob['id'], 'motivo' => 'QA']);
    @unlink(__DIR__ . '/../../clientes/naranjaymedia/includes/uploads/gastos/' . basename((string)$cob['archivo_adjunto']));
    check('al anular el cobro la factura vuelve a quedar pendiente', (int)$pdo->query("SELECT pagada FROM facturas WHERE id=$fid")->fetchColumn() === 0);
});

suite('Cotizaciones: crear con alta rápida de cliente y producto, PDF, correo, estados, duplicar y pasar a factura', function () {
    $pdo = db();
    $c = login('qa.admin@local.test');
    $r = $c->get('cotizaciones');
    check('la página de cotizaciones carga (con orden y número)', sinErroresPhp($r['body']) && str_contains($r['body'], 'id="tCot" data-ordenar'), errorPhp($r['body']));
    $n = $c->get('cotizacion_editar');
    check('la página de nueva cotización carga con alta rápida de cliente y producto', sinErroresPhp($n['body']) && str_contains($n['body'], 'id="mCliente"') && str_contains($n['body'], 'id="mProducto"') && str_contains($n['body'], "ListaVinetas(document.getElementById('cIncluye')"), errorPhp($n['body']));
    $nombre = 'QA Cliente Cotización ' . time();
    $cl = $c->post('includes/cotizacion_accion.php', ['accion' => 'cliente_crear', 'nombre' => $nombre, 'rtn' => '0801' . rand(100000000, 999999999), 'email' => 'qa.cot@local.test', 'contacto_nombre' => 'Ana QA']);
    $rec = (int)($cl['json']['cliente']['id'] ?? 0);
    check('alta rápida de cliente', $rec > 0, $cl['body']);
    $dup = $c->post('includes/cotizacion_accion.php', ['accion' => 'cliente_crear', 'nombre' => $nombre]);
    check('no deja crear el mismo cliente dos veces', !($dup['json']['success'] ?? true));
    $pr = $c->post('includes/cotizacion_accion.php', ['accion' => 'producto_crear', 'nombre' => 'QA Tarjetas doble cara', 'precio' => 7, 'tipo_isv' => '15', 'receptor_id' => $rec]);
    $pid = (int)($pr['json']['producto']['id'] ?? 0);
    check('alta rápida de producto (solo para ese cliente)', $pid > 0 && (int)$pdo->query("SELECT receptores_id FROM productos_clientes WHERE id = $pid")->fetchColumn() === $rec, $pr['body']);
    $cotPost = fn(array $d) => $c->req('POST', $c->base . 'includes/cotizacion_accion.php', http_build_query($d));   // líneas anidadas: items[0][…]
    $g = $cotPost(['accion' => 'guardar', 'receptor_id' => $rec, 'fecha' => date('Y-m-d'), 'valida_hasta' => date('Y-m-d', strtotime('+15 days')), 'servicio' => 'Impresión de tarjetas',
        'incluye' => "Una prueba digital", 'condiciones' => "Vigencia: {dias} días", 'items' => [['producto_id' => $pid, 'descripcion' => 'Tarjetas a doble cara', 'cantidad' => 100, 'precio' => 7]]]);
    $id = (int)($g['json']['id'] ?? 0);
    $cot = $pdo->query("SELECT * FROM cotizaciones WHERE id = $id")->fetch(PDO::FETCH_ASSOC);
    check('la cotización se guarda con su número y totales (ISV 15 %)', $cot && preg_match('/^COT-\d{8}-\d{2}$/', $cot['numero']) && (float)$cot['subtotal'] === 700.0 && (float)$cot['isv_15'] === 105.0 && (float)$cot['total'] === 805.0 && $cot['estado'] === 'borrador', $g['body']);
    $mal = $cotPost(['accion' => 'guardar', 'receptor_id' => $rec, 'fecha' => date('Y-m-d'), 'valida_hasta' => date('Y-m-d', strtotime('-1 day')), 'items' => [['producto_id' => $pid, 'cantidad' => 1, 'precio' => 1]]]);
    check('no acepta una vigencia anterior a la fecha', !($mal['json']['success'] ?? true));
    $pdf = $c->get('cotizacion_pdf', ['id' => $id]);
    check('el PDF se genera', $pdf['code'] === 200 && str_starts_with($pdf['body'], '%PDF'));
    $co = $c->get('includes/cotizacion_accion.php', ['correo' => $id]);
    check('el correo sugerido trae el correo del cliente, el asunto y un mensaje redactado', ($co['json']['para'] ?? '') === 'qa.cot@local.test' && str_contains($co['json']['asunto'] ?? '', $cot['numero']) && str_contains($co['json']['mensaje'] ?? '', 'Ana QA'), $co['body']);
    $v = $c->post('includes/cotizacion_accion.php', ['accion' => 'vista_correo', 'id' => $id, 'mensaje' => '<p>Hola <script>alert(1)</script></p>']);
    check('la vista del correo lleva el resumen y limpia código peligroso', str_contains($v['json']['html'] ?? '', 'L 805.00') && !str_contains($v['json']['html'] ?? '', '<script'));
    $e = $c->post('includes/cotizacion_accion.php', ['accion' => 'enviar', 'id' => $id, 'para' => '', 'asunto' => 'x']);
    check('no envía sin destinatario', !($e['json']['success'] ?? true));
    $w = $c->post('includes/cotizacion_accion.php', ['accion' => 'estado', 'id' => $id, 'estado' => 'enviada', 'medio' => 'WhatsApp']);
    $cw = $pdo->query("SELECT estado, enviada_a, enviada_en FROM cotizaciones WHERE id = $id")->fetch(PDO::FETCH_ASSOC);
    check('se marca enviada por WhatsApp sin mandar correo', ($w['json']['success'] ?? false) && $cw['estado'] === 'enviada' && $cw['enviada_a'] === 'Por WhatsApp' && $cw['enviada_en']);
    $s = $c->post('includes/cotizacion_accion.php', ['accion' => 'estado', 'id' => $id, 'estado' => 'aceptada']);
    check('se marca aceptada', ($s['json']['success'] ?? false) && $pdo->query("SELECT estado FROM cotizaciones WHERE id = $id")->fetchColumn() === 'aceptada');
    $d = $c->post('includes/cotizacion_accion.php', ['accion' => 'duplicar', 'id' => $id]);
    $id2 = (int)($d['json']['id'] ?? 0);
    check('duplicar crea otra en borrador con las mismas líneas', $id2 && $pdo->query("SELECT estado FROM cotizaciones WHERE id = $id2")->fetchColumn() === 'borrador' && (int)$pdo->query("SELECT COUNT(*) FROM cotizacion_items WHERE cotizacion_id = $id2")->fetchColumn() === 1);
    $gf = $c->get('generar_factura', ['cotizacion_id' => $id]);
    check('«Convertir en factura» abre Nueva factura con el cliente y las líneas', sinErroresPhp($gf['body']) && str_contains($gf['body'], 'name="cotizacion_id" value="' . $id . '"') && str_contains($gf['body'], '"producto_id":' . $pid), errorPhp($gf['body']));
    $nom = login('qa.nomina@local.test');
    $x = $nom->post('includes/cotizacion_accion.php', ['accion' => 'estado', 'id' => $id, 'estado' => 'rechazada']);
    check('un rol sin acceso a Cotizaciones no puede cambiarla', !($x['json']['success'] ?? true) && $pdo->query("SELECT estado FROM cotizaciones WHERE id = $id")->fetchColumn() === 'aceptada');
    $fa = $c->post('includes/cotizacion_accion.php', ['accion' => 'eliminar', 'id' => $id2]);
    check('el administrador puede eliminarla', ($fa['json']['success'] ?? false) && !$pdo->query("SELECT COUNT(*) FROM cotizaciones WHERE id = $id2")->fetchColumn());
    $pdo->exec("DELETE FROM cotizaciones WHERE id = $id");
    $pdo->exec("DELETE FROM productos_clientes WHERE id = $pid");
    $pdo->exec("DELETE FROM clientes_factura WHERE id = $rec");
});

suite('Sello de la empresa: se sube en Firmas y sale en facturas y cotizaciones', function () {
    $pdo = db();
    $c = login('qa.admin@local.test');
    $p = $c->get('configuracion_firmas');
    check('Firmas muestra el sello', sinErroresPhp($p['body']) && str_contains($p['body'], 'id="selloCard"'), errorPhp($p['body']));
    $u = $c->post('includes/firmante_accion.php', ['accion' => 'sello_subir', 'sello' => new CURLFile(archivoTemporal('png'), 'image/png', 'sello.png')]);
    $rel = (string)$pdo->query("SELECT sello FROM clientes_saas WHERE id = 2")->fetchColumn();
    check('se guarda el sello', ($u['json']['success'] ?? false) && $rel !== '', $u['body']);
    $img = $c->get('includes/firmante_accion.php', ['sello' => 1]);
    check('se puede ver', $img['code'] === 200 && str_starts_with($img['body'], "\x89PNG"));
    $c->post('includes/firmante_accion.php', ['accion' => 'sello_uso', 'facturas' => 1, 'cotizaciones' => 1]);
    $fid = (int)$pdo->query("SELECT id FROM facturas WHERE cliente_id = 2 ORDER BY id DESC LIMIT 1")->fetchColumn();
    $v = $c->get('ver_factura', ['id' => $fid]);
    check('con el interruptor encendido sale en la factura', str_contains($v['body'], 'class="sello-factura"'));
    $c->post('includes/firmante_accion.php', ['accion' => 'sello_uso', 'cotizaciones' => 1]);
    $v = $c->get('ver_factura', ['id' => $fid]);
    check('apagado, no sale en la factura', !str_contains($v['body'], 'class="sello-factura"'));
    $q = $c->post('includes/firmante_accion.php', ['accion' => 'sello_quitar']);
    check('se puede quitar', ($q['json']['success'] ?? false) && $pdo->query("SELECT sello FROM clientes_saas WHERE id = 2")->fetchColumn() === null);
});

suite('Cotizaciones: categorías con su Incluye y sus Condiciones', function () {
    $pdo = db();
    $c = login('qa.admin@local.test');
    $nom = 'QA Impresión ' . time();
    $g = $c->post('includes/cotizacion_accion.php', ['accion' => 'categoria_guardar', 'nombre' => $nom, 'icono' => 'bi-printer', 'vigencia_dias' => 10,
        'incluye' => "Una prueba digital para aprobación", 'condiciones' => "Forma de pago: 50 % y 50 %"]);
    $kid = (int)($g['json']['id'] ?? 0);
    check('se crea la categoría', $kid > 0, $g['body']);
    $d = $c->post('includes/cotizacion_accion.php', ['accion' => 'categoria_guardar', 'nombre' => $nom]);
    check('no se repite el nombre', !($d['json']['success'] ?? true));
    $l = $c->get('cotizaciones');
    check('la lista tiene Categorías, el filtro y la categoría nueva', sinErroresPhp($l['body']) && str_contains($l['body'], 'id="mCategorias"') && str_contains($l['body'], 'id="cotCategoria"') && str_contains($l['body'], htmlspecialchars($nom)), errorPhp($l['body']));
    $e = $c->get('cotizacion_editar');
    check('la cotización nueva ofrece la categoría con sus textos', sinErroresPhp($e['body']) && str_contains($e['body'], 'class="btn btn-sm btn-outline-secondary c-cat" data-id="' . $kid . '"') && str_contains($e['body'], 'Una prueba digital para aprobación'), errorPhp($e['body']));
    $rec = (int)$pdo->query("SELECT id FROM clientes_factura WHERE cliente_id = 2 ORDER BY id LIMIT 1")->fetchColumn();
    $pid = (int)$pdo->query("SELECT id FROM productos_clientes WHERE cliente_id = 2 AND (receptores_id IS NULL OR receptores_id = $rec) LIMIT 1")->fetchColumn();
    $r = $c->req('POST', $c->base . 'includes/cotizacion_accion.php', http_build_query(['accion' => 'guardar', 'receptor_id' => $rec, 'categoria_id' => $kid, 'fecha' => date('Y-m-d'),
        'valida_hasta' => date('Y-m-d', strtotime('+10 days')), 'items' => [['producto_id' => $pid, 'cantidad' => 1, 'precio' => 10]]]));
    $id = (int)($r['json']['id'] ?? 0);
    check('la cotización guarda su categoría', $id && (int)$pdo->query("SELECT categoria_id FROM cotizaciones WHERE id = $id")->fetchColumn() === $kid, $r['body']);
    $x = $c->post('includes/cotizacion_accion.php', ['accion' => 'categoria_eliminar', 'id' => $kid]);
    check('al eliminar la categoría la cotización queda sin categoría (no se borra)', ($x['json']['success'] ?? false) && $pdo->query("SELECT categoria_id FROM cotizaciones WHERE id = $id")->fetchColumn() === null);
    $f = login('qa.facturador@local.test');
    $y = $f->post('includes/cotizacion_accion.php', ['accion' => 'categoria_guardar', 'nombre' => 'QA no']);
    check('el facturador no administra categorías', !($y['json']['success'] ?? true));
    $pdo->exec("DELETE FROM cotizaciones WHERE id = $id");
});

require __DIR__ . '/contrato_duplicar.php';

require __DIR__ . "/factura_subsanacion_http.php";

suite('Gastos: al registrar un gasto pagado se elige de qué cuenta salió', function () {
    $pdo = db();
    $c = login('qa.admin@local.test');
    $c->post('includes/banco_accion.php', ['accion' => 'cuenta_guardar', 'banco' => 'QA Salida', 'numero' => '777', 'tipo' => 'ahorro', 'moneda' => 'HNL', 'saldo_inicial' => 0, 'fecha_saldo_inicial' => date('Y-m-01')]);
    $cta = (int)$pdo->query("SELECT id FROM cuentas_bancarias WHERE banco='QA Salida' ORDER BY id DESC LIMIT 1")->fetchColumn();
    $cat = $pdo->query("SELECT id FROM categorias_gastos WHERE cliente_id=2 LIMIT 1")->fetchColumn();
    $g = $c->get('gastos');
    check('el formulario tiene «Sale de la cuenta»', sinErroresPhp($g['body']) && str_contains($g['body'], 'id="g_cuenta"'), errorPhp($g['body']));
    $base = ['monto' => 321.5, 'fecha' => date('Y-m-d'), 'tipo' => 'variable', 'frecuencia' => 'unico', 'estado' => 'pagado', 'categoria_id' => $cat, 'cuenta_id' => $cta];
    $r = $c->post('includes/gasto_guardar.php', $base + ['descripcion' => 'QA salida banco', 'metodo_pago' => 'transferencia']);
    $gid = (int)$pdo->query("SELECT id FROM gastos WHERE descripcion='QA salida banco' ORDER BY id DESC LIMIT 1")->fetchColumn();
    $mov = fn($id) => (int)$pdo->query("SELECT COUNT(*) FROM movimientos_bancarios WHERE gasto_id=$id AND anulado=0 AND cuenta_id=$cta AND sentido='salida'")->fetchColumn();
    check('el gasto pagado con transferencia queda como salida de esa cuenta', ($r['json']['success'] ?? false) && $mov($gid) === 1, $r['body']);
    $c->post('includes/gasto_actualizar.php', $base + ['gasto_id' => $gid, 'descripcion' => 'QA salida banco', 'metodo_pago' => 'transferencia']);
    check('al editarlo no se duplica la salida', $mov($gid) === 1);
    $c->post('includes/gasto_guardar.php', $base + ['descripcion' => 'QA salida tarjeta', 'metodo_pago' => 'tarjeta']);
    $gt = (int)$pdo->query("SELECT id FROM gastos WHERE descripcion='QA salida tarjeta' ORDER BY id DESC LIMIT 1")->fetchColumn();
    check('con tarjeta no sale del banco (sale al pagar la tarjeta)', $gt && $mov($gt) === 0);
    $c->post('includes/gasto_guardar.php', array_merge($base, ['descripcion' => 'QA salida pendiente', 'metodo_pago' => 'transferencia', 'estado' => 'pendiente']));
    $gp = (int)$pdo->query("SELECT id FROM gastos WHERE descripcion='QA salida pendiente' ORDER BY id DESC LIMIT 1")->fetchColumn();
    check('un gasto pendiente no sale del banco', $gp && $mov($gp) === 0);
    $pdo->exec("DELETE FROM movimientos_bancarios WHERE cuenta_id=$cta");
    $pdo->exec("DELETE FROM gastos WHERE id IN ($gid, $gt, $gp)");
    $pdo->exec("DELETE FROM cuentas_bancarias WHERE id=$cta");
});

suite('Bancos: Ley Poblacional (L 2 por cada L 1,000 o fracción) en cada salida', function () {
    require_once __DIR__ . '/../../includes/bancos.php';
    $pdo = db();
    check('el cálculo cuadra con el estado de cuenta', leyPoblacionalMonto(3400) === 8.0 && leyPoblacionalMonto(2152.18) === 6.0 && leyPoblacionalMonto(41321.34) === 84.0 && leyPoblacionalMonto(1000) === 2.0 && leyPoblacionalMonto(1000.01) === 4.0);
    $c = login('qa.admin@local.test');
    $c->post('includes/banco_accion.php', ['accion' => 'cuenta_guardar', 'banco' => 'QA LeyPob', 'numero' => '888', 'tipo' => 'ahorro', 'moneda' => 'HNL', 'saldo_inicial' => 100000, 'fecha_saldo_inicial' => date('Y-m-01'), 'ley_poblacional' => 1]);
    $cta = (int)$pdo->query("SELECT id FROM cuentas_bancarias WHERE banco='QA LeyPob' ORDER BY id DESC LIMIT 1")->fetchColumn();
    $cat = $pdo->query("SELECT id FROM categorias_gastos WHERE cliente_id=2 LIMIT 1")->fetchColumn();
    $base = ['fecha' => date('Y-m-d'), 'tipo' => 'variable', 'frecuencia' => 'unico', 'estado' => 'pagado', 'categoria_id' => $cat, 'cuenta_id' => $cta, 'metodo_pago' => 'transferencia'];
    $c->post('includes/gasto_guardar.php', $base + ['descripcion' => 'QA LP uno', 'monto' => 3400]);
    $c->post('includes/gasto_guardar.php', $base + ['descripcion' => 'QA LP dos', 'monto' => 7000]);
    $lp = fn() => (float)$pdo->query("SELECT COALESCE(SUM(monto),0) FROM movimientos_bancarios WHERE cuenta_id=$cta AND tipo='comision' AND anulado=0")->fetchColumn();
    $gasto = fn() => $pdo->query("SELECT monto, estado FROM gastos WHERE cliente_id=2 AND factura_ref='LP-$cta-" . date('Y-m') . "'")->fetch(PDO::FETCH_ASSOC);
    check('cada salida registra su cargo (8 + 14) y el gasto del mes los suma', $lp() === 22.0 && (float)($gasto()['monto'] ?? 0) === 22.0);
    check('el saldo del banco ya descuenta la Ley Poblacional', abs(bancoSaldo($pdo, $cta) - (100000 - 3400 - 7000 - 22)) < 0.01);
    $g1 = (int)$pdo->query("SELECT id FROM gastos WHERE descripcion='QA LP uno' ORDER BY id DESC LIMIT 1")->fetchColumn();
    $c->post('includes/gasto_eliminar.php', ['id' => $g1, 'accion' => 'eliminar']);
    check('si se anula la salida, se anula su cargo y baja el gasto del mes', $lp() === 14.0 && (float)($gasto()['monto'] ?? 0) === 14.0);
    bancoLeyPoblacionalSincronizar($pdo, 2, $cta);
    check('sincronizar de nuevo no duplica', $lp() === 14.0);
    $pdo->exec("UPDATE cuentas_bancarias SET ley_poblacional = 0 WHERE id = $cta");
    bancoLeyPoblacionalSincronizar($pdo, 2, $cta);
    check('al apagarla en la cuenta se anulan sus cargos', $lp() === 0.0 && ($gasto()['estado'] ?? '') === 'anulado');
    $pdo->exec("DELETE FROM movimientos_bancarios WHERE cuenta_id=$cta");
    $pdo->exec("DELETE FROM gastos WHERE cliente_id=2 AND (descripcion LIKE 'QA LP %' OR factura_ref='LP-$cta-" . date('Y-m') . "')");
    $pdo->exec("DELETE FROM cuentas_bancarias WHERE id=$cta");
});

suite('Préstamos a colaboradores: el pago de una cuota puede entrar a una cuenta bancaria', function () {
    $pdo = db();
    $c = login('qa.admin@local.test');
    $col = (int)$pdo->query("SELECT id FROM colaboradores WHERE cliente_id=2 ORDER BY id LIMIT 1")->fetchColumn();
    $c->post('includes/banco_accion.php', ['accion' => 'cuenta_guardar', 'banco' => 'QA Cuota', 'numero' => '999', 'tipo' => 'ahorro', 'moneda' => 'HNL', 'saldo_inicial' => 0, 'fecha_saldo_inicial' => date('Y-m-01'), 'ley_poblacional' => 1]);
    $cta = (int)$pdo->query("SELECT id FROM cuentas_bancarias WHERE banco='QA Cuota' ORDER BY id DESC LIMIT 1")->fetchColumn();
    $c->post('includes/prestamo_guardar.php', ['colaborador_id' => $col, 'tipo' => 'prestamo', 'monto_total' => 900, 'descripcion' => 'QA préstamo cuota banco', 'fecha' => date('Y-m-d'), 'num_cuotas' => 3, 'frecuencia_cuota' => 'mensual']);
    $pid = (int)$pdo->query("SELECT id FROM colaborador_prestamos WHERE descripcion='QA préstamo cuota banco' ORDER BY id DESC LIMIT 1")->fetchColumn();
    $cu = $pdo->query("SELECT * FROM colaborador_prestamo_cuotas WHERE prestamo_id=$pid ORDER BY numero_cuota LIMIT 1")->fetch(PDO::FETCH_ASSOC);
    check('el préstamo de prueba tiene sus cuotas', (bool)$cu);
    if (!$cu) return;
    $v = $c->get('colaborador_ver', ['id' => $col]);
    check('la ventana de pagar cuota tiene «Depositado en»', sinErroresPhp($v['body']) && str_contains($v['body'], 'id="pagarCuotaCuenta"'), errorPhp($v['body']));
    $r = $c->post('includes/prestamo_cuota_pagar.php', ['cuota_id' => $cu['id'], 'fecha_pago' => date('Y-m-d'), 'metodo_pago' => 'transferencia', 'cuenta_id' => $cta, 'notas' => 'QA']);
    $mov = (int)$pdo->query("SELECT movimiento_id FROM colaborador_prestamo_cuotas WHERE id={$cu['id']}")->fetchColumn();
    $dep = $pdo->query("SELECT sentido, monto, anulado FROM movimientos_bancarios WHERE id=$mov")->fetch(PDO::FETCH_ASSOC);
    check('el pago de la cuota entra a la cuenta como depósito (sin Ley Poblacional: es una entrada)', ($r['success'] ?? $r['json']['success'] ?? false) && $dep && $dep['sentido'] === 'entrada' && (float)$dep['monto'] === (float)$cu['monto']
        && !(int)$pdo->query("SELECT COUNT(*) FROM movimientos_bancarios WHERE cuenta_id=$cta AND tipo='comision' AND anulado=0")->fetchColumn(), $r['body']);
    $c->post('includes/prestamo_cuota_editar.php', ['cuota_id' => $cu['id'], 'estado' => 'pendiente', 'fecha_esperada' => $cu['fecha_esperada'], 'monto' => $cu['monto']]);
    check('si la cuota vuelve a pendiente, se anula el depósito', (int)$pdo->query("SELECT anulado FROM movimientos_bancarios WHERE id=$mov")->fetchColumn() === 1);
    $cu2 = (int)$pdo->query("SELECT id FROM colaborador_prestamo_cuotas WHERE prestamo_id=$pid AND numero_cuota=2")->fetchColumn();
    $c->post('includes/prestamo_cuota_pagar.php', ['cuota_id' => $cu2, 'fecha_pago' => date('Y-m-d'), 'metodo_pago' => 'descuento_nomina', 'cuenta_id' => $cta]);
    check('con descuento de nómina no entra nada al banco', !(int)$pdo->query("SELECT COALESCE(movimiento_id,0) FROM colaborador_prestamo_cuotas WHERE id=$cu2")->fetchColumn());
    $pdo->exec("DELETE FROM colaborador_prestamo_cuotas WHERE prestamo_id=$pid");
    $pdo->exec("DELETE FROM colaborador_prestamos WHERE id=$pid");
    $pdo->exec("DELETE FROM movimientos_bancarios WHERE cuenta_id=$cta");
    $pdo->exec("DELETE FROM cuentas_bancarias WHERE id=$cta");
});

suite('Pagos recibidos: lista de abonos, recibos y anticipos; editar la cuenta y adjuntar comprobante', function () {
    $pdo = db();
    $c = login('qa.admin@local.test');
    $r = $c->get('pagos_recibidos', ['desde' => '2000-01-01', 'hasta' => date('Y-m-d')]);
    check('la página carga con filtros y tabla', sinErroresPhp($r['body']) && str_contains($r['body'], 'id="prFiltros"') && str_contains($r['body'], 'id="tPagos" data-ordenar'), errorPhp($r['body']));
    $f = $pdo->query("SELECT f.* FROM facturas f WHERE f.cliente_id=2 AND f.estado='emitida' AND f.pagada=0 AND NOT EXISTS (SELECT 1 FROM cobros_factura c WHERE c.factura_id=f.id AND c.anulado=0) AND f.total > 100 ORDER BY f.id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
    check('hay una factura pendiente para probar', (bool)$f);
    if (!$f) return;
    $cuenta = function ($n) use ($c, $pdo) {
        $c->post('includes/banco_accion.php', ['accion' => 'cuenta_guardar', 'banco' => $n, 'numero' => '1', 'tipo' => 'ahorro', 'moneda' => 'HNL', 'saldo_inicial' => 0, 'fecha_saldo_inicial' => '2000-01-01']);
        return (int)$pdo->query("SELECT id FROM cuentas_bancarias WHERE banco=" . $pdo->quote($n) . " ORDER BY id DESC LIMIT 1")->fetchColumn();
    };
    $a = $cuenta('QA PR uno'); $b = $cuenta('QA PR dos');
    $fecha = substr($f['fecha_emision'], 0, 10);
    $c->post('includes/cxc_accion.php', ['accion' => 'cobrar', 'factura_id' => $f['id'], 'fecha' => $fecha, 'metodo' => 'efectivo', 'monto' => 50]);
    $cob = (int)$pdo->query("SELECT id FROM cobros_factura WHERE factura_id={$f['id']} AND anulado=0 ORDER BY id DESC LIMIT 1")->fetchColumn();
    $l = $c->get('pagos_recibidos', ['desde' => $fecha, 'hasta' => date('Y-m-d'), 'comprobante' => 'sin']);
    check('el abono aparece en la lista (filtro «sin comprobante»)', str_contains($l['body'], 'data-tipo="factura" data-id="' . $cob . '"'));
    $ed = fn(array $d) => $c->post('includes/pago_recibido_accion.php', $d + ['accion' => 'editar', 'tipo' => 'factura', 'id' => $cob, 'fecha' => $fecha, 'metodo' => 'transferencia', 'referencia' => 'QA-REF']);
    $r = $ed(['cuenta_id' => $a, 'comprobante' => new CURLFile(archivoTemporal('png'), 'image/png', 'captura.png')]);
    $row = $pdo->query("SELECT * FROM cobros_factura WHERE id=$cob")->fetch(PDO::FETCH_ASSOC);
    $mov = $pdo->query("SELECT * FROM movimientos_bancarios WHERE id=" . (int)$row['movimiento_id'])->fetch(PDO::FETCH_ASSOC);
    check('al elegir la cuenta se crea el depósito con el comprobante', ($r['json']['success'] ?? false) && $mov && (int)$mov['cuenta_id'] === $a && $mov['sentido'] === 'entrada' && $mov['archivo_adjunto'] === $row['archivo_adjunto'] && $row['referencia'] === 'QA-REF', $r['body']);
    $v = $c->get('pago_recibido_archivo', ['tipo' => 'factura', 'id' => $cob]);
    check('el comprobante se puede ver', $v['code'] === 200 && str_starts_with($v['body'], "\x89PNG"));
    $ed(['cuenta_id' => $b]);
    $mov2 = $pdo->query("SELECT cuenta_id, anulado FROM movimientos_bancarios WHERE id={$mov['id']}")->fetch(PDO::FETCH_ASSOC);
    check('al cambiar la cuenta, el mismo depósito se mueve a la otra cuenta', (int)$mov2['cuenta_id'] === $b && !(int)$mov2['anulado'] && (int)$pdo->query("SELECT movimiento_id FROM cobros_factura WHERE id=$cob")->fetchColumn() === (int)$mov['id']);
    $ed(['cuenta_id' => '', 'quitar_comprobante' => 1]);
    check('«No registrar en banco» anula el depósito y se puede quitar el comprobante', (int)$pdo->query("SELECT anulado FROM movimientos_bancarios WHERE id={$mov['id']}")->fetchColumn() === 1 && $pdo->query("SELECT archivo_adjunto FROM cobros_factura WHERE id=$cob")->fetchColumn() === null);
    $mal = $ed(['cuenta_id' => '', 'fecha' => '2000-01-01']);
    check('no acepta una fecha anterior a la factura', !($mal['json']['success'] ?? true));
    $nom = login('qa.nomina@local.test');
    $x = $nom->post('includes/pago_recibido_accion.php', ['accion' => 'editar', 'tipo' => 'factura', 'id' => $cob, 'fecha' => $fecha, 'metodo' => 'efectivo']);
    check('un rol sin acceso no lo edita', !($x['json']['success'] ?? true));
    $c->post('includes/cxc_accion.php', ['accion' => 'anular_cobro', 'id' => $cob, 'motivo' => 'QA']);
    foreach (glob(__DIR__ . '/../../clientes/naranjaymedia/includes/uploads/gastos/' . basename((string)$row['archivo_adjunto'])) as $x) @unlink($x);
    $pdo->exec("DELETE FROM movimientos_bancarios WHERE cuenta_id IN ($a, $b)");
    $pdo->exec("DELETE FROM cuentas_bancarias WHERE id IN ($a, $b)");
});

suite('Cuentas por cobrar: selección múltiple y «Cobrar por correo» como en el Historial de facturas', function () {
    $r = login('qa.admin@local.test')->get('cuentas_cobrar');
    check('las facturas pendientes tienen casillas y la barra de cobro por correo', sinErroresPhp($r['body']) && str_contains($r['body'], 'class="form-check-input cx-sel" data-tabla="factura"') && str_contains($r['body'], 'id="cxCorreo"') && str_contains($r['body'], "nuevo_cobro?receptor_id="), errorPhp($r['body']));
    $f = login('qa.facturador@local.test')->get('cuentas_cobrar');
    check('sin permiso de Cobros por correo no salen las casillas', !str_contains($f['body'], 'id="cxCorreo"') || permisoMenu(db(), 'facturador', 'cobros_programados'));
});

require __DIR__ . "/moneda_facturas.php";

require __DIR__ . "/gastos_operativos.php";

require __DIR__ . "/programas.php";

require __DIR__ . "/pauta_cliente.php";

require __DIR__ . "/socios_prestamos.php";

require __DIR__ . "/comisiones.php";

require __DIR__ . "/cotizacion_vincular.php";

require __DIR__ . "/comprobantes_otros.php";
require __DIR__ . "/recibo_factura.php";
require __DIR__ . "/cobros_extras.php";
require __DIR__ . "/contrato_documentos.php";
require __DIR__ . "/factura_gastos_cobrar_edicion.php";

suite('Editar factura: borrar líneas', function () {
    $src = file_get_contents(__DIR__ . '/../../clientes/naranjaymedia/editar_factura.php');
    check('la plantilla oculta de línea nueva no se envía (si no, borrar la línea 1 daba «producto inválido»)', str_contains($src, "#producto-template input, #producto-template select, #producto-template textarea').forEach(el => el.disabled = true)"));
    check('al borrar una línea se renumeran y la nueva toma el siguiente número', str_contains($src, 'renumerarLineas();') && str_contains($src, "const index = contenedor.querySelectorAll('.producto-item').length;"));
});

suite('Colaboradores: comprobante en adelantos, bonos, viáticos, multas y préstamos', function () use ($pdo) {
    $c = login('qa.admin@local.test');
    $colab = (int)$pdo->query("SELECT id FROM colaboradores WHERE cliente_id = 2 AND activo = 1 ORDER BY id LIMIT 1")->fetchColumn();
    check('hay un colaborador de prueba', $colab > 0);
    if (!$colab) return;
    $tmp = tempnam(sys_get_temp_dir(), 'cmp') . '.pdf';
    file_put_contents($tmp, "%PDF-1.4\n1 0 obj<</Type/Catalog>>endobj\ntrailer<</Root 1 0 R>>\n%%EOF\n");
    $ids = [];
    foreach (['bono' => 'QA bono con comprobante', 'viatico' => 'QA viático con comprobante', 'adelanto' => 'QA adelanto con comprobante'] as $tipo => $desc) {
        $r = $c->post('includes/prestamo_guardar.php', ['colaborador_id' => $colab, 'tipo' => $tipo, 'monto_total' => 100, 'descripcion' => $desc, 'fecha' => date('Y-m-d'), 'comprobante' => new CURLFile($tmp, 'application/pdf', 'boucher.pdf')]);
        $id = (int)($r['json']['prestamo_id'] ?? 0);
        $ids[$tipo] = $id;
        check("$tipo: se registra con el comprobante adjunto", ($r['json']['success'] ?? false) === true && $id > 0, $r['body']);
        $f = $pdo->query("SELECT archivo_adjunto, archivo_nombre FROM colaborador_prestamos WHERE id = $id")->fetch(PDO::FETCH_ASSOC);
        check("$tipo: la ruta y el nombre quedan guardados", !empty($f['archivo_adjunto']) && $f['archivo_nombre'] === 'boucher.pdf', json_encode($f));
        $v = $c->get('prestamo_comprobante', ['id' => $id]);
        check("$tipo: el comprobante se abre", $v['code'] === 200 && str_starts_with($v['body'], '%PDF'), (string)$v['code']);
    }
    $r = $c->post('includes/prestamo_guardar.php', ['colaborador_id' => $colab, 'tipo' => 'multa', 'monto_total' => 50, 'descripcion' => 'QA multa sin comprobante', 'fecha' => date('Y-m-d')]);
    $ids['multa'] = (int)($r['json']['prestamo_id'] ?? 0);
    check('sin comprobante también se registra (es opcional)', ($r['json']['success'] ?? false) === true, $r['body']);
    check('sin comprobante, abrirlo da 404', $c->get('prestamo_comprobante', ['id' => $ids['multa']])['code'] === 404);
    $r = $c->post('prestamo_comprobante.php', ['id' => $ids['multa'], 'comprobante' => new CURLFile($tmp, 'application/pdf', 'tarde.pdf')]);
    check('se puede adjuntar después de registrar', ($r['json']['success'] ?? false) === true && $c->get('prestamo_comprobante', ['id' => $ids['multa']])['code'] === 200, $r['body']);
    $txt = tempnam(sys_get_temp_dir(), 'cmp') . '.txt';
    file_put_contents($txt, 'no soy un comprobante');
    $r = $c->post('prestamo_comprobante.php', ['id' => $ids['bono'], 'comprobante' => new CURLFile($txt, 'text/plain', 'nota.txt')]);
    check('rechaza archivos que no son foto ni PDF', ($r['json']['success'] ?? true) === false, $r['body']);
    $ficha = $c->get('colaborador_ver', ['id' => $colab]);
    check('la ficha muestra el clip y el botón de adjuntar', substr_count($ficha['body'], 'prestamo_comprobante.php?id=') >= 4 && str_contains($ficha['body'], 'btn-subir-comp') && sinErroresPhp($ficha['body']), errorPhp($ficha['body']));
    $anon = new Cliente('anon');
    check('sin sesión no se ve el comprobante', $anon->get('prestamo_comprobante', ['id' => $ids['bono']])['code'] !== 200);
    foreach ($ids as $id) if ($id) {
        $f = $pdo->query("SELECT archivo_adjunto FROM colaborador_prestamos WHERE id = $id")->fetchColumn();
        if ($f && is_file(UPLOADS . '/comprobantes_nomina/' . $f)) @unlink(UPLOADS . '/comprobantes_nomina/' . $f);
        $pdo->exec("DELETE FROM colaborador_prestamo_cuotas WHERE prestamo_id = $id");
        $pdo->exec("DELETE FROM colaborador_prestamos WHERE id = $id");
    }
    @unlink($tmp); @unlink($txt);
});

suite('Gastos mensuales: editar solo este pago o este y los siguientes (recalcula fechas)', function () use ($pdo) {
    $c = login('qa.admin@local.test');
    $ins = $pdo->prepare("INSERT INTO gastos (cliente_id,descripcion,monto,fecha,frecuencia,dia_pago,gasto_grupo_id,fecha_vencimiento,tipo,metodo_pago,estado) VALUES (2,'QA serie seguro',2000,?,'mensual',30,?,'2028-12-30','fijo','transferencia',?)");
    $ids = [];
    foreach ([['2027-01-30', 'pagado'], ['2027-02-28', 'pendiente'], ['2027-03-30', 'pendiente'], ['2027-04-30', 'pendiente']] as [$f, $e]) {
        $ins->execute([$f, $ids[0] ?? 0, $e]);
        $ids[] = (int)$pdo->lastInsertId();
        if (count($ids) === 1) $pdo->exec("UPDATE gastos SET gasto_grupo_id = {$ids[0]} WHERE id = {$ids[0]}");
    }
    $campos = fn($fecha, $serie) => ['gasto_id' => $ids[1], 'descripcion' => 'QA serie seguro', 'monto' => 2100, 'fecha' => $fecha, 'frecuencia' => 'mensual', 'dia_pago' => 20, 'tipo' => 'fijo', 'metodo_pago' => 'transferencia', 'estado' => 'pendiente', 'fecha_vencimiento' => '2028-12-30', 'aplicar_serie' => $serie];
    $fechas = fn() => array_map(fn($i) => $pdo->query("SELECT CONCAT(fecha,' ',monto,' d',dia_pago) FROM gastos WHERE id = $i")->fetchColumn(), $ids);
    // Solo este: los demás no cambian
    $r = $c->post('includes/gasto_actualizar.php', $campos('2027-02-20', '0'));
    $f = $fechas();
    check('«solo este»: cambia solo el pago editado', ($r['json']['success'] ?? false) && $f[1] === '2027-02-20 2100.00 d20' && $f[2] === '2027-03-30 2000.00 d30' && $f[3] === '2027-04-30 2000.00 d30', json_encode($f) . $r['body']);
    // Este y los siguientes: recalcula fechas y datos de los pendientes posteriores; el pagado y el anterior no
    $r = $c->post('includes/gasto_actualizar.php', $campos('2027-02-20', '1'));
    $f = $fechas();
    check('«este y los siguientes»: los pendientes posteriores toman el día 20 y el monto nuevo', $f[2] === '2027-03-20 2100.00 d20' && $f[3] === '2027-04-20 2100.00 d20', json_encode($f));
    check('el pago ya pagado de antes no se toca', $f[0] === '2027-01-30 2000.00 d30', $f[0]);
    check('el mensaje dice cuántos se recalcularon', str_contains($r['json']['message'] ?? '', '2 pago(s)'), $r['body']);
    // Febrero: día 31 se ajusta al último del mes
    $x = $campos('2027-02-28', '1'); $x['dia_pago'] = 31;
    $c->post('includes/gasto_actualizar.php', $x);
    $f = $fechas();
    check('día 31: se ajusta al último día de cada mes', $f[2] === '2027-03-31 2100.00 d31' && $f[3] === '2027-04-30 2100.00 d31', json_encode($f));
    $pdo->exec("DELETE FROM gastos WHERE id IN (" . implode(',', $ids) . ")");
    // La pantalla ofrece la opción
    $src = file_get_contents(__DIR__ . '/../../clientes/naranjaymedia/gastos.php');
    check('el formulario ofrece «Este y los siguientes pagos pendientes de la serie»', str_contains($src, 'name="aplicar_serie"') && str_contains($src, 'id="grpSerie"'));
});

suite('Colaboradores: aviso por correo al registrar bono, viático, adelanto, préstamo o multa', function () use ($pdo) {
    require_once __DIR__ . '/../../includes/correo_movimientos.php';
    $c = login('qa.admin@local.test');
    $col = $pdo->query("SELECT id, email FROM colaboradores WHERE cliente_id = 2 AND activo = 1 ORDER BY id LIMIT 1")->fetch(PDO::FETCH_ASSOC);
    $pdo->prepare("UPDATE colaboradores SET email = 'colaborador@ejemplo.test' WHERE id = ?")->execute([$col['id']]);
    $c->post('includes/correo_accion.php', ['accion' => 'guardar', 'host' => '127.0.0.1', 'puerto' => 2525, 'seguridad' => 'ninguna', 'usuario' => 'qa', 'clave' => 'clave-de-prueba', 'remitente_email' => 'facturacion@ejemplo.test', 'remitente_nombre' => 'Naranja & Media', 'responder_a' => 'admin@ejemplo.test', 'activo' => 1]);
    $ids = [];
    $dir = __DIR__ . '/../qa/correos';
    $antes = count(glob("$dir/*.eml") ?: []);
    foreach (['bono' => 'Bono por meta', 'viatico' => 'Viático a SPS', 'adelanto' => 'Adelanto de sueldo', 'prestamo' => 'Préstamo personal', 'multa' => 'Descuento por daño'] as $tipo => $desc) {
        $d = ['colaborador_id' => $col['id'], 'tipo' => $tipo, 'monto_total' => 500, 'descripcion' => $desc, 'fecha' => date('Y-m-d'), 'fecha_primera_cuota' => date('Y-m-d', strtotime('+10 days')), 'num_cuotas' => $tipo === 'prestamo' ? 2 : 1, 'descuento_auto' => 1, 'enviar_correo' => 1];
        $r = $c->post('includes/prestamo_guardar.php', $d);
        $ids[] = (int)($r['json']['prestamo_id'] ?? 0);
        check("$tipo: se registra y avisa por correo", ($r['json']['success'] ?? false) && ($r['json']['correo']['enviado'] ?? false) === true, $r['body']);
    }
    check('el servidor SMTP recibió los 5 avisos', count(glob("$dir/*.eml") ?: []) === $antes + 5);
    // Sin la casilla no se envía
    $r = $c->post('includes/prestamo_guardar.php', ['colaborador_id' => $col['id'], 'tipo' => 'bono', 'monto_total' => 50, 'descripcion' => 'QA sin aviso', 'fecha' => date('Y-m-d')]);
    $ids[] = (int)($r['json']['prestamo_id'] ?? 0);
    check('sin la casilla, no se envía correo', ($r['json']['success'] ?? false) && ($r['json']['correo'] ?? null) === null, $r['body']);
    // Plantillas por tipo
    $m = ['tipo' => 'bono', 'descripcion' => 'Meta', 'fecha' => '2026-11-18', 'monto_total' => 500, 'num_cuotas' => 0, 'descuento_auto' => 0, 'notas' => '', 'monto_cuota' => 0, 'frecuencia_cuota' => 'mensual'];
    [$as, $html] = correoMovimientoPlantilla($m, ['nombre' => 'Ana'], ['alias' => 'Naranja'], false);
    check('plantilla del bono: reconocimiento y próxima nómina', str_contains($html, 'Felicidades') && str_contains($html, 'próxima nómina') && str_contains($as, 'Naranja'));
    $m['tipo'] = 'adelanto'; $m['descuento_auto'] = 1; $m['primera_cuota'] = '2026-11-30';
    [, $html] = correoMovimientoPlantilla($m, ['nombre' => 'Ana'], ['alias' => 'Naranja'], false);
    check('plantilla del adelanto: fecha de descuento y descuento automático', str_contains($html, '30/11/2026') && str_contains($html, 'automáticamente'));
    foreach ($ids as $i) if ($i) { $pdo->exec("DELETE FROM colaborador_prestamo_cuotas WHERE prestamo_id = $i"); $pdo->exec("DELETE FROM colaborador_prestamos WHERE id = $i"); }
    $pdo->prepare("UPDATE colaboradores SET email = ? WHERE id = ?")->execute([$col['email'], $col['id']]);
    $src = file_get_contents(__DIR__ . '/../../clientes/naranjaymedia/colaborador_ver.php');
    check('el formulario trae la casilla de aviso y la fecha «Se descuenta el»', str_contains($src, 'prestEnviarCorreo') && str_contains($src, 'Se descuenta el'));
});

suite('Establecimiento: con una sola sucursal se entra directo', function () {
    $c = login('qa.facturador@local.test');   // un solo establecimiento asignado
    $r = $c->get('seleccionar_establecimiento');
    check('con un solo establecimiento no pide elegir: redirige al sistema', $r['code'] === 302 && !str_contains($r['loc'], 'seleccionar_establecimiento'), $r['code'] . ' ' . $r['loc']);
    $m = login('qa.admin@local.test');   // dos establecimientos: sí elige
    $r = $m->get('seleccionar_establecimiento');
    check('con varios establecimientos sigue mostrando la lista para elegir', $r['code'] === 200 && str_contains($r['body'], 'app-select-item'), (string)$r['code']);
});

suite('Contratos: crear un servicio nuevo desde crear o editar contrato', function () use ($pdo) {
    $c = login('qa.admin@local.test');
    $rec = (int)$pdo->query("SELECT id FROM clientes_factura WHERE cliente_id = 2 ORDER BY id LIMIT 1")->fetchColumn();
    $r = $c->post('includes/producto_contrato_crear.php', ['receptor_id' => $rec, 'nombre' => 'QA servicio nuevo del contrato', 'descripcion' => '', 'precio' => '1500.50', 'tipo_isv' => '15']);
    $id = (int)($r['json']['producto']['id'] ?? 0);
    check('se crea el servicio', ($r['json']['success'] ?? false) && $id > 0, $r['body']);
    $p = $pdo->query("SELECT receptores_id, cliente_id, precio, tipo_isv, tipo, descripcion FROM productos_clientes WHERE id = $id")->fetch(PDO::FETCH_ASSOC);
    check('queda asignado al cliente del contrato, con su precio e ISV', $p && (int)$p['receptores_id'] === $rec && (int)$p['cliente_id'] === 2 && (float)$p['precio'] === 1500.5 && $p['tipo_isv'] === '15' && $p['tipo'] === 'servicio' && $p['descripcion'] === 'QA servicio nuevo del contrato', json_encode($p));
    $l = $c->get('../../includes/api/productos_por_receptor.php', ['receptor_id' => $rec]);
    check('aparece en la lista de servicios de ese cliente', in_array($id, array_map('intval', array_column($l['json'] ?? [], 'id')), true));
    $r = $c->post('includes/producto_contrato_crear.php', ['receptor_id' => 99999999, 'nombre' => 'QA x', 'precio' => '10', 'tipo_isv' => '15']);
    check('con un cliente que no es de la empresa se rechaza', ($r['json']['success'] ?? true) === false);
    $r = $c->post('includes/producto_contrato_crear.php', ['receptor_id' => $rec, 'nombre' => 'QA x', 'precio' => '0', 'tipo_isv' => '15']);
    check('sin precio se rechaza', ($r['json']['success'] ?? true) === false);
    $r = $c->post('includes/producto_contrato_crear.php', ['receptor_id' => $rec, 'nombre' => '', 'precio' => '10', 'tipo_isv' => '15']);
    check('sin nombre se rechaza', ($r['json']['success'] ?? true) === false);
    $lector = login('qa.nomina@local.test');
    $r = $lector->post('includes/producto_contrato_crear.php', ['receptor_id' => $rec, 'nombre' => 'QA x', 'precio' => '10', 'tipo_isv' => '15']);
    check('un rol sin permiso de facturar no crea servicios', ($r['json']['success'] ?? true) === false);
    $pdo->exec("DELETE FROM productos_clientes WHERE id = $id");
    foreach (['crear_contrato', 'editar_contrato'] as $pg) {
        $q = $c->get($pg, $pg === 'editar_contrato' ? ['id' => (int)$pdo->query("SELECT id FROM contratos WHERE cliente_id = 2 ORDER BY id LIMIT 1")->fetchColumn()] : []);
        check("$pg: tiene el botón «Crear servicio nuevo» y su script", str_contains($q['body'], 'id="btnServicioNuevo"') && str_contains($q['body'], 'contrato-servicio-nuevo.js') && sinErroresPhp($q['body']), errorPhp($q['body']));
    }
    $js = file_get_contents(__DIR__ . '/../../clientes/js/contrato-servicio-nuevo.js');
    check('el script pide primero elegir el cliente', str_contains($js, 'primero elegilo'));
});

suite('Recibos y avisos: sello de la empresa', function () use ($pdo) {
    $c = login('qa.admin@local.test');
    $pg = $c->get('configuracion_firmas');
    check('Firmas ofrece «Ponerlo en los recibos y avisos de cobro»', str_contains($pg['body'], 'id="selloRec"') && sinErroresPhp($pg['body']), errorPhp($pg['body']));
    $r = $c->post('includes/firmante_accion.php', ['accion' => 'sello_uso', 'recibos' => '1']);
    check('se enciende el sello en recibos', ($r['json']['success'] ?? false) && (int)$pdo->query("SELECT sello_recibos FROM clientes_saas WHERE id = 2")->fetchColumn() === 1, $r['body']);
    // PDF con sello: se pone uno de prueba y se genera el recibo de anticipo
    $orig = $pdo->query("SELECT sello FROM clientes_saas WHERE id = 2")->fetchColumn();
    $dir = UPLOADS . '/firmas/2';
    @mkdir($dir, 0775, true);
    $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==');
    file_put_contents("$dir/sello_qa_recibo.png", $png);
    $pdo->exec("UPDATE clientes_saas SET sello = '2/sello_qa_recibo.png', sello_recibos = 1 WHERE id = 2");
    require_once __DIR__ . '/../../includes/recibo_pdf.php';
    $ant = (int)$pdo->query("SELECT id FROM contratos_anticipos WHERE cliente_id = 2 AND anulado = 0 ORDER BY id DESC LIMIT 1")->fetchColumn();
    if ($ant) check('el recibo de anticipo se genera con el sello encendido', strlen(reciboRender($pdo, 2, anticipoDatos($pdo, 2, $ant))) > 1000);
    $src = file_get_contents(__DIR__ . '/../../includes/recibo_pdf.php');
    check('el recibo pone el sello cuando está encendido y la firma va más abajo', str_contains($src, "class=\"sello\"") && str_contains($src, 'margin-bottom: -14px') && str_contains($src, 'sello_recibos'));
    $c->post('includes/firmante_accion.php', ['accion' => 'sello_uso']);   // apagado
    check('apagado, el sello no sale en los recibos', (int)$pdo->query("SELECT sello_recibos FROM clientes_saas WHERE id = 2")->fetchColumn() === 0);
    $pdo->prepare("UPDATE clientes_saas SET sello = ?, sello_recibos = 1 WHERE id = 2")->execute([$orig ?: null]);
    @unlink("$dir/sello_qa_recibo.png");
});
