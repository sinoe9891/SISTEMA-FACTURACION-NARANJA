-- Archivos extra (reporte en Excel/PDF/Word, imágenes…) que se adjuntan a un cobro por correo, además de sus facturas o recibos.
CREATE TABLE IF NOT EXISTS cobros_programados_extras (
    id INT AUTO_INCREMENT PRIMARY KEY,
    cobro_id INT NOT NULL,
    nombre VARCHAR(150) NOT NULL,
    archivo VARCHAR(255) NOT NULL,
    tamano INT NULL,
    KEY idx_cobro (cobro_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
