-- Préstamos e inversiones otorgados por la empresa (dinero que sale del banco y se devuelve con interés), p. ej. la inversión en una financiera.
-- El interés es simple, sobre el capital pendiente, con una tasa mensual que se puede editar (se recalcula todo).
ALTER TABLE movimientos_bancarios MODIFY tipo ENUM('deposito','retiro','transferencia','cheque','pago_gasto','cobro_factura','comision','interes','ajuste','prestamo_colaborador','prestamo_recibido','prestamo_socio','prestamo_otorgado') NOT NULL;

CREATE TABLE IF NOT EXISTS prestamos_otorgados (
    id INT AUTO_INCREMENT PRIMARY KEY,
    cliente_id INT NOT NULL,
    deudor VARCHAR(150) NOT NULL,
    descripcion VARCHAR(255) NULL,
    monto DECIMAL(14,2) NOT NULL,
    fecha DATE NOT NULL,
    tasa_mensual DECIMAL(7,4) NOT NULL DEFAULT 0,
    fecha_vence DATE NULL,
    cuenta_id INT NULL,
    movimiento_id INT NULL,
    referencia VARCHAR(100) NULL,
    notas TEXT NULL,
    archivo_adjunto VARCHAR(255) NULL,
    archivo_nombre VARCHAR(255) NULL,
    estado ENUM('activo','cobrado','anulado') NOT NULL DEFAULT 'activo',
    usuario_id INT NULL,
    creado_en TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_cliente (cliente_id, estado)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS prestamos_otorgados_cobros (
    id INT AUTO_INCREMENT PRIMARY KEY,
    cliente_id INT NOT NULL,
    prestamo_id INT NOT NULL,
    fecha DATE NOT NULL,
    tipo ENUM('interes','capital') NOT NULL,
    monto DECIMAL(14,2) NOT NULL,
    cuenta_id INT NULL,
    movimiento_id INT NULL,
    referencia VARCHAR(100) NULL,
    notas VARCHAR(255) NULL,
    archivo_adjunto VARCHAR(255) NULL,
    archivo_nombre VARCHAR(255) NULL,
    anulado TINYINT(1) NOT NULL DEFAULT 0,
    usuario_id INT NULL,
    creado_en TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_prestamo (prestamo_id, anulado)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
