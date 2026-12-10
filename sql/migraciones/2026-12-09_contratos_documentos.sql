-- Documentos de un contrato (orden de compra, propuesta firmada, anexos…). Viajan por correo junto con las facturas, recibos o avisos de ese contrato.
CREATE TABLE IF NOT EXISTS contratos_documentos (
    id INT AUTO_INCREMENT PRIMARY KEY,
    cliente_id INT NOT NULL,
    contrato_id INT NOT NULL,
    nombre VARCHAR(150) NOT NULL,
    archivo VARCHAR(120) NOT NULL,
    archivo_nombre VARCHAR(200) NULL,
    mime VARCHAR(100) NULL,
    tamano INT NULL,
    notas VARCHAR(255) NULL,
    adjuntar_por_defecto TINYINT(1) NOT NULL DEFAULT 1,
    usuario_id INT NULL,
    creado_en DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    actualizado_en DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    KEY idx_contrato (cliente_id, contrato_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
