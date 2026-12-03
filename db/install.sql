SET NAMES utf8mb4;
SET FOREIGN_KEY_CHECKS = 0;
SET SQL_MODE = 'NO_AUTO_VALUE_ON_ZERO';
SET time_zone = '+00:00';

DROP TABLE IF EXISTS `usuarios`;
CREATE TABLE `usuarios` (
  `id`                    INT          NOT NULL AUTO_INCREMENT,
  `nombre`                VARCHAR(100) NOT NULL,
  `usuario`               VARCHAR(50)  NOT NULL,
  `password`              VARCHAR(255) NOT NULL,
  `rol`                   VARCHAR(20)  DEFAULT 'admin',
  `must_change_password`  TINYINT(1)   NOT NULL DEFAULT 1,
  `permisos`              TEXT         DEFAULT NULL,
  `created_at`            TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `modo_aprendizaje`      TINYINT(1)   NOT NULL DEFAULT 1,
  PRIMARY KEY (`id`),
  UNIQUE KEY `usuario` (`usuario`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `proveedores`;
CREATE TABLE `proveedores` (
  `id`              INT          NOT NULL AUTO_INCREMENT,
  `empresa`         VARCHAR(100) NOT NULL,
  `contacto_nombre` VARCHAR(100) DEFAULT NULL,
  `telefono`        VARCHAR(20)  DEFAULT NULL,
  `email`           VARCHAR(100) DEFAULT NULL,
  `direccion`       TEXT         DEFAULT NULL,
  `rfc`             VARCHAR(13)  DEFAULT NULL,
  `created_at`      DATETIME     DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `categorias`;
CREATE TABLE `categorias` (
  `id`          INT         NOT NULL AUTO_INCREMENT,
  `nombre`      VARCHAR(50) NOT NULL,
  `descripcion` TEXT        DEFAULT NULL,
  `created_at`  TIMESTAMP   NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `nombre` (`nombre`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `clientes`;
CREATE TABLE `clientes` (
  `id`                  INT          NOT NULL AUTO_INCREMENT,
  `nombre`              VARCHAR(100) NOT NULL,
  `telefono`            VARCHAR(20)  DEFAULT NULL,
  `direccion`           TEXT         DEFAULT NULL,
  `email`               VARCHAR(100) DEFAULT NULL,
  `limite_credito`      DECIMAL(10,2) DEFAULT 0.00,
  `plazo_credito_dias`  INT          DEFAULT 0,
  `plazo_credito_meses` INT          DEFAULT 0,
  `saldo_actual`        DECIMAL(10,2) DEFAULT 0.00,
  `puntos`              DECIMAL(10,2) DEFAULT 0.00,
  `tipo_precio`         VARCHAR(10) NOT NULL DEFAULT 'p1' CHECK (`tipo_precio` IN ('p1','p2','p3')),
  `codigo_tarjeta`      VARCHAR(50)  DEFAULT NULL,
  `created_at`          DATETIME     DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `configuracion`;
CREATE TABLE `configuracion` (
  `id`                        INT          NOT NULL DEFAULT 1,
  `empresa_nombre`            VARCHAR(100) DEFAULT 'Mi Tienda',
  `empresa_direccion`         TEXT         DEFAULT NULL,
  `empresa_telefono`          VARCHAR(50)  DEFAULT NULL,
  `empresa_rfc`               VARCHAR(20)  DEFAULT NULL,
  `mensaje_ticket`            TEXT         DEFAULT NULL,
  `logo_url`                  VARCHAR(255) DEFAULT NULL,
  `printer_name`              VARCHAR(100) DEFAULT NULL,
  `updated_at`                TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  `tema_color`                VARCHAR(50)  DEFAULT 'default',
  `ticket_mostrar_logo`       TINYINT(1)   DEFAULT 1,
  `ticket_mostrar_direccion`  TINYINT(1)   DEFAULT 1,
  `ticket_mostrar_telefono`   TINYINT(1)   DEFAULT 1,
  `ticket_mostrar_precio_unit`TINYINT(1)   DEFAULT 1,
  `ticket_mostrar_leyenda`    TINYINT(1)   DEFAULT 1,
  `ticket_css_personalizado`  TEXT         DEFAULT NULL,
  `print_auto_abono`          TINYINT(1)   DEFAULT 1,
  `bascula_activa`            TINYINT(1)   DEFAULT 0,
  `bascula_puerto`            VARCHAR(50)  DEFAULT 'COM1',
  `bascula_baud_rate`         INT          DEFAULT 9600,
  `bascula_bits_datos`        VARCHAR(50)  DEFAULT '',
  `bascula_paridad`           VARCHAR(50)  DEFAULT '',
  `bascula_bits_stop`         VARCHAR(50)  DEFAULT '',
  `bascula_flujo`             VARCHAR(50)  DEFAULT '',
  `bascula_comando`           VARCHAR(8)   DEFAULT 'P',
  `bascula_vendor_id`         INT          DEFAULT NULL,
  `bascula_product_id`        INT          DEFAULT NULL,
  `ventas_touch`              TINYINT(1)   DEFAULT 0,
  `mobile_public_url`         VARCHAR(255) DEFAULT NULL,
  `vertical`                  VARCHAR(32)  DEFAULT NULL,
  `metodo_valuacion`          VARCHAR(16)  DEFAULT 'promedio',
  `modulos_activos`           TEXT         DEFAULT NULL,
  `favicon_url`               VARCHAR(255) DEFAULT NULL,
  `marca_pie`                 VARCHAR(120) DEFAULT NULL,
  `mostrar_marca_pie`         TINYINT(1)   DEFAULT 1,
  `nota_mostrar_logo`         TINYINT(1)   DEFAULT 1,
  `nota_mostrar_direccion`    TINYINT(1)   DEFAULT 1,
  `nota_mostrar_telefono`     TINYINT(1)   DEFAULT 1,
  `nota_mostrar_rfc`          TINYINT(1)   DEFAULT 0,
  `nota_mostrar_atendio`      TINYINT(1)   DEFAULT 1,
  `nota_mostrar_metodo_pago`  TINYINT(1)   DEFAULT 1,
  `nota_mostrar_precio_unit`  TINYINT(1)   DEFAULT 1,
  `nota_mostrar_saldos`       TINYINT(1)   DEFAULT 1,
  `nota_mostrar_totales_creditos` TINYINT(1) DEFAULT 1,
  `nota_mostrar_pagare`       TINYINT(1)   DEFAULT 1,
  `nota_pagare_beneficiario`  VARCHAR(150) DEFAULT NULL,
  `nota_pagare_texto`         TEXT         DEFAULT NULL,
  `nota_pagare_interes_default` DECIMAL(5,2) DEFAULT NULL,
  `nota_slogan`               VARCHAR(255) DEFAULT NULL,
  `nota_mostrar_slogan`       TINYINT(1)   DEFAULT 0,
  `nota_watermark_texto`      VARCHAR(100) DEFAULT NULL,
  `nota_mostrar_watermark`    TINYINT(1)   DEFAULT 0,
  `mensaje_nota`              TEXT         DEFAULT NULL,
  `nota_css_personalizado`    TEXT         DEFAULT NULL,
  `nota_labels`               TEXT         DEFAULT NULL,
  `tema_custom_json`          TEXT         DEFAULT NULL,
  `auto_backup_enabled`       TINYINT(1)   DEFAULT 1,
  `last_auto_backup_at`       DATETIME     DEFAULT NULL,
  `tz_local_desde`            DATETIME     DEFAULT NULL,
  `inventario_permitir_negativos` TINYINT(1)   DEFAULT 0,
  `vale_descuento_default`        DECIMAL(5,2) NOT NULL DEFAULT 0,
  `vale_vigencia_dias`            INT          NOT NULL DEFAULT 30,
  `caja_sesiones_activa`          TINYINT(1)   DEFAULT 0,
  `caja_sesion_compartida`        TINYINT(1)   DEFAULT 0,
  `caja_tolerancia`               DECIMAL(10,2) DEFAULT 20.00,
  `caja_monto_inicio`             DECIMAL(10,2) DEFAULT NULL,
  `caja_monto_cierre`             DECIMAL(10,2) DEFAULT NULL,
  `reimpresion_max_copias`        INT           NOT NULL DEFAULT 0,
  `comision_tarjeta_tipo`         VARCHAR(12)   NOT NULL DEFAULT 'ninguna',
  `comision_tarjeta_valor`        DECIMAL(10,4) NOT NULL DEFAULT 0,
  `comision_tarjeta_paga`         VARCHAR(10)   NOT NULL DEFAULT 'negocio',
  `traspaso_tienda_nombre`        VARCHAR(60)   DEFAULT NULL,
  `codigo_auto_activo`            TINYINT(1)    NOT NULL DEFAULT 0,
  `codigo_auto_modo`              VARCHAR(12)   NOT NULL DEFAULT 'progresivo',
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `config_temas`;
CREATE TABLE `config_temas` (
  `modulo`        VARCHAR(50) NOT NULL,
  `primary_color` VARCHAR(20) DEFAULT NULL,
  `primary_dark`  VARCHAR(20) DEFAULT NULL,
  `primary_light` VARCHAR(20) DEFAULT NULL,
  `bg_color`      VARCHAR(20) DEFAULT NULL,
  `card_bg`       VARCHAR(20) DEFAULT NULL,
  `text_dark`     VARCHAR(20) DEFAULT NULL,
  `text_muted`    VARCHAR(20) DEFAULT NULL,
  `text_light`    VARCHAR(20) DEFAULT NULL,
  `success_color` VARCHAR(20) DEFAULT NULL,
  `info_color`    VARCHAR(20) DEFAULT NULL,
  `warning_color` VARCHAR(20) DEFAULT NULL,
  `danger_color`  VARCHAR(20) DEFAULT NULL,
  PRIMARY KEY (`modulo`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `productos`;
CREATE TABLE `productos` (
  `id`           INT           NOT NULL AUTO_INCREMENT,
  `codigo`       VARCHAR(50)   DEFAULT NULL,
  `nombre`       VARCHAR(100)  NOT NULL,
  `talla`        VARCHAR(10)   DEFAULT NULL,
  `color`        VARCHAR(30)   DEFAULT NULL,
  `grupo_id`     INT           DEFAULT NULL,
  `precio`       DECIMAL(10,2) NOT NULL,
  `precio2`      DECIMAL(10,2) DEFAULT NULL,
  `precio3`      DECIMAL(10,2) DEFAULT NULL,
  `costo`        DECIMAL(10,2) DEFAULT 0.00,
  `stock`        DECIMAL(10,3) DEFAULT 0.000,
  `stock_minimo` DECIMAL(10,3) DEFAULT 5.000,
  `apartado`     DECIMAL(10,3) DEFAULT 0.000,
  `es_granel`    TINYINT(1)    DEFAULT 0,
  `categoria`    VARCHAR(50)   DEFAULT NULL,
  `proveedor_id` INT           DEFAULT NULL,
  `caducidad`    DATE          DEFAULT NULL,
  `created_at`   TIMESTAMP     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `imagen_url`   VARCHAR(255)  DEFAULT NULL,
  `tipo`         VARCHAR(16)   NOT NULL DEFAULT 'simple',
  `maneja_lotes` TINYINT(1)    NOT NULL DEFAULT 0,
  `costo_confirmado_en` DATETIME DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_productos_codigo` (`codigo`),
  KEY `idx_productos_grupo_id` (`grupo_id`),
  KEY `idx_productos_proveedor_id` (`proveedor_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `producto_grupos`;
CREATE TABLE `producto_grupos` (
  `id`              INT           NOT NULL AUTO_INCREMENT,
  `nombre`          VARCHAR(100)  NOT NULL,
  `categoria`       VARCHAR(50)   DEFAULT NULL,
  `precio_base`     DECIMAL(10,2) DEFAULT NULL,
  `costo_base`      DECIMAL(10,2) DEFAULT NULL,
  `imagen_url`      VARCHAR(255)  DEFAULT NULL,
  `clave_sat`       VARCHAR(10)   DEFAULT NULL,
  `unidad_sat`      VARCHAR(5)    DEFAULT NULL,
  `tasa_iva`        DECIMAL(5,4)  DEFAULT 0.1600,
  `iva_exento`      TINYINT(1)    DEFAULT 0,
  `objeto_impuesto` VARCHAR(2)    DEFAULT '02',
  `tiene_talla`     TINYINT(1)    NOT NULL DEFAULT 1,
  `tiene_color`     TINYINT(1)    NOT NULL DEFAULT 0,
  `created_at`      TIMESTAMP     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `ventas`;
CREATE TABLE `ventas` (
  `id`              INT           NOT NULL AUTO_INCREMENT,
  `usuario_id`      INT           DEFAULT NULL,
  `cliente_id`      INT           DEFAULT NULL,
  `total`           DECIMAL(10,2) NOT NULL,
  `pago_con`        DECIMAL(10,2) DEFAULT 0.00,
  `cambio`          DECIMAL(10,2) DEFAULT 0.00,
  `fecha`           DATETIME      DEFAULT CURRENT_TIMESTAMP,
  `metodo_pago`     VARCHAR(50)   DEFAULT 'efectivo',
  `estado`          VARCHAR(20) DEFAULT 'completada' CHECK (`estado` IN ('completada','cancelada','abierta','pendiente')),
  `corte_id`        INT           DEFAULT NULL,
  `sesion_id`       INT           DEFAULT NULL,
  `detalles_pago`   TEXT          DEFAULT NULL,
  `estado_entrega`  VARCHAR(20) DEFAULT 'entregado' CHECK (`estado_entrega` IN ('entregado','pendiente','parcial')),
  `puntos_ganados`  DECIMAL(10,2) DEFAULT 0.00,
  `puntos_usados`   DECIMAL(10,2) DEFAULT 0.00,
  `idempotency_key` VARCHAR(64)   DEFAULT NULL,
  `uid`             VARCHAR(48)   DEFAULT NULL,
  `caja_id`         VARCHAR(8)    DEFAULT NULL,
  `comision_tarjeta`      DECIMAL(12,2) NOT NULL DEFAULT 0,
  `comision_tarjeta_paga` VARCHAR(10)   DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `idx_ventas_idempotency` (`idempotency_key`),
  KEY `idx_ventas_fecha` (`fecha`),
  KEY `idx_ventas_cliente_id` (`cliente_id`),
  KEY `idx_ventas_estado_fecha` (`estado`, `fecha`),
  KEY `idx_ventas_corte_id` (`corte_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `compras`;
CREATE TABLE `compras` (
  `id`             INT           NOT NULL AUTO_INCREMENT,
  `proveedor_id`   INT           NOT NULL,
  `usuario_id`     INT           NOT NULL,
  `folio`          VARCHAR(20)   DEFAULT NULL,
  `fecha`          DATETIME      DEFAULT CURRENT_TIMESTAMP,
  `total`          DECIMAL(10,2) NOT NULL DEFAULT 0.00,
  `observaciones`  TEXT          DEFAULT NULL,
  `forma_pago`     VARCHAR(30)   DEFAULT NULL,
  `estado`             VARCHAR(20) DEFAULT 'completada' CHECK (`estado` IN ('completada','cancelada','pendiente')),
  `fecha_vencimiento`  DATE          DEFAULT NULL,
  `monto_pagado`       DECIMAL(10,2) DEFAULT 0.00,
  `estado_pago`        VARCHAR(20)   DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `proveedor_id` (`proveedor_id`),
  KEY `usuario_id`   (`usuario_id`),
  CONSTRAINT `compras_ibfk_1` FOREIGN KEY (`proveedor_id`) REFERENCES `proveedores` (`id`),
  CONSTRAINT `compras_ibfk_2` FOREIGN KEY (`usuario_id`)   REFERENCES `usuarios`    (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `cortes_caja`;
CREATE TABLE `cortes_caja` (
  `id`                  INT           NOT NULL AUTO_INCREMENT,
  `usuario_id`          INT           NOT NULL,
  `sesion_id`           INT           DEFAULT NULL,
  `estado`              VARCHAR(20)   DEFAULT 'cerrado',
  `fecha_apertura`      TIMESTAMP     NULL DEFAULT NULL,
  `fecha_corte`         TIMESTAMP     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `monto_ventas`        DECIMAL(10,2) DEFAULT 0.00,
  `monto_inicial`       DECIMAL(10,2) DEFAULT 0.00,
  `monto_final_esperado`DECIMAL(10,2) DEFAULT 0.00,
  `monto_final_real`    DECIMAL(10,2) DEFAULT 0.00,
  `diferencia`          DECIMAL(10,2) DEFAULT 0.00,
  `observaciones`       TEXT          DEFAULT NULL,
  `total_cancelaciones` INT           DEFAULT 0,
  `monto_cancelado`     DECIMAL(10,2) DEFAULT 0.00,
  `monto_efectivo`      DECIMAL(10,2) DEFAULT 0.00,
  `monto_tarjeta`       DECIMAL(10,2) DEFAULT 0.00,
  `monto_transferencia` DECIMAL(10,2) DEFAULT 0.00,
  `monto_credito`       DECIMAL(10,2) DEFAULT 0.00,
  `monto_puntos`        DECIMAL(10,2) DEFAULT 0.00,
  `monto_egresos`       DECIMAL(10,2) DEFAULT 0.00,
  `monto_vale`          DECIMAL(10,2) DEFAULT 0.00,
  `monto_dejado`        DECIMAL(10,2) DEFAULT NULL,
  `monto_deposito`      DECIMAL(10,2) DEFAULT NULL,
  `caja_id`             VARCHAR(8)    DEFAULT NULL,
  `uid`                 VARCHAR(48)   DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `usuario_id` (`usuario_id`),
  CONSTRAINT `cortes_caja_ibfk_1` FOREIGN KEY (`usuario_id`) REFERENCES `usuarios` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `caja_sesiones`;
CREATE TABLE `caja_sesiones` (
  `id`                 INT           NOT NULL AUTO_INCREMENT,
  `usuario_id`         INT           NOT NULL,
  `estado`             VARCHAR(10)   NOT NULL DEFAULT 'abierta' CHECK (`estado` IN ('abierta','cerrada')),
  `fondo_declarado`    DECIMAL(10,2) NOT NULL DEFAULT 0.00,
  `fondo_esperado`     DECIMAL(10,2) DEFAULT NULL,
  `sesion_anterior_id` INT           DEFAULT NULL,
  `apertura_fecha`     DATETIME      DEFAULT NULL,
  `cierre_fecha`       DATETIME      DEFAULT NULL,
  `conteo_final`       DECIMAL(10,2) DEFAULT NULL,
  `conteo_detalle`     TEXT          DEFAULT NULL,
  `esperado_final`     DECIMAL(10,2) DEFAULT NULL,
  `diferencia`         DECIMAL(10,2) DEFAULT NULL,
  `monto_dejado`       DECIMAL(10,2) DEFAULT NULL,
  `monto_deposito`     DECIMAL(10,2) DEFAULT NULL,
  `aprobado_por`       INT           DEFAULT NULL,
  `observaciones`      TEXT          DEFAULT NULL,
  `caja_id`            VARCHAR(8)    DEFAULT NULL,
  `compartida`         TINYINT(1)    DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_cs_usuario_estado` (`usuario_id`, `estado`),
  KEY `idx_cs_caja_estado` (`caja_id`, `estado`),
  CONSTRAINT `caja_sesiones_ibfk_1` FOREIGN KEY (`usuario_id`) REFERENCES `usuarios` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `detalle_ventas`;
CREATE TABLE `detalle_ventas` (
  `id`                 INT           NOT NULL AUTO_INCREMENT,
  `venta_id`           INT           NOT NULL,
  `producto_id`        INT           DEFAULT NULL,
  `cantidad`           DECIMAL(10,3) DEFAULT NULL,
  `precio_unitario`    DECIMAL(10,2) NOT NULL,
  `subtotal`           DECIMAL(10,2) NOT NULL,
  `promo_info`         VARCHAR(255)  DEFAULT NULL,
  `nombre_producto`    VARCHAR(255)  DEFAULT NULL,
  `cantidad_entregada` DECIMAL(10,3) DEFAULT 0.000,
  `nivel_precio`       VARCHAR(8)    DEFAULT NULL,
  `costo_unitario`     DECIMAL(12,4) DEFAULT NULL,
  `comision_tarjeta`   DECIMAL(12,2) NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`),
  KEY `venta_id`    (`venta_id`),
  KEY `producto_id` (`producto_id`),
  CONSTRAINT `detalle_ventas_ibfk_1` FOREIGN KEY (`venta_id`)    REFERENCES `ventas`   (`id`),
  CONSTRAINT `detalle_ventas_ibfk_2` FOREIGN KEY (`producto_id`) REFERENCES `productos` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `detalle_cotizaciones`;
DROP TABLE IF EXISTS `cotizaciones`;
CREATE TABLE `cotizaciones` (
  `id`             INT           NOT NULL AUTO_INCREMENT,
  `folio`          VARCHAR(20)   DEFAULT NULL,
  `cliente_id`     INT           DEFAULT NULL,
  `usuario_id`     INT           DEFAULT NULL,
  `fecha`          DATETIME      DEFAULT CURRENT_TIMESTAMP,
  `vigencia_hasta` DATE          DEFAULT NULL,
  `total`          DECIMAL(10,2) NOT NULL DEFAULT 0.00,
  `estado`         VARCHAR(20)   NOT NULL DEFAULT 'borrador' CHECK (`estado` IN ('borrador','enviada','aceptada','vencida','convertida','cancelada')),
  `venta_id`       INT           DEFAULT NULL,
  `nivel_precio`   VARCHAR(8)    DEFAULT NULL,
  `observaciones`  TEXT          DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_cotiz_estado` (`estado`),
  KEY `idx_cotiz_cliente` (`cliente_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `detalle_cotizaciones` (
  `id`              INT           NOT NULL AUTO_INCREMENT,
  `cotizacion_id`   INT           NOT NULL,
  `producto_id`     INT           DEFAULT NULL,
  `cantidad`        DECIMAL(10,3) DEFAULT NULL,
  `precio_unitario` DECIMAL(10,2) NOT NULL,
  `subtotal`        DECIMAL(10,2) NOT NULL,
  `nombre_producto` VARCHAR(255)  DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `cotizacion_id` (`cotizacion_id`),
  CONSTRAINT `detalle_cotiz_ibfk_1` FOREIGN KEY (`cotizacion_id`) REFERENCES `cotizaciones` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `detalle_compra`;
CREATE TABLE `detalle_compra` (
  `id`             INT           NOT NULL AUTO_INCREMENT,
  `compra_id`      INT           NOT NULL,
  `producto_id`    INT           NOT NULL,
  `cantidad`       DECIMAL(10,2) NOT NULL,
  `costo_unitario` DECIMAL(10,2) NOT NULL,
  `subtotal`       DECIMAL(10,2) NOT NULL,
  `costo_desconocido` TINYINT(1) NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`),
  KEY `compra_id`   (`compra_id`),
  KEY `producto_id` (`producto_id`),
  CONSTRAINT `detalle_compra_ibfk_1` FOREIGN KEY (`compra_id`)   REFERENCES `compras`   (`id`) ON DELETE CASCADE,
  CONSTRAINT `detalle_compra_ibfk_2` FOREIGN KEY (`producto_id`) REFERENCES `productos` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `pagos_compra`;
CREATE TABLE `pagos_compra` (
  `id`               INT           NOT NULL AUTO_INCREMENT,
  `compra_id`        INT           NOT NULL,
  `proveedor_id`     INT           DEFAULT NULL,
  `usuario_id`       INT           DEFAULT NULL,
  `monto`            DECIMAL(10,2) NOT NULL,
  `metodo_pago`      VARCHAR(30)   DEFAULT 'efectivo',
  `sale_de_caja`     TINYINT(1)    DEFAULT 0,
  `origen_egreso_id` INT           DEFAULT NULL,
  `referencia`       VARCHAR(100)  DEFAULT NULL,
  `fecha`            TIMESTAMP     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_pc_compra`    (`compra_id`),
  KEY `idx_pc_proveedor` (`proveedor_id`),
  CONSTRAINT `pagos_compra_ibfk_1` FOREIGN KEY (`compra_id`) REFERENCES `compras` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `movimientos_cxp` (
  `id`                INT            NOT NULL AUTO_INCREMENT,
  `uid`               VARCHAR(24)    DEFAULT NULL,
  `proveedor_id`      INT            NOT NULL,
  `monto`             DECIMAL(14,4)  NOT NULL,
  `tipo`              VARCHAR(24)    NOT NULL,
  `doc_tipo`          VARCHAR(24)    DEFAULT NULL,
  `doc_id`            INT            DEFAULT NULL,
  `fecha_vencimiento` DATE           DEFAULT NULL,
  `motivo`            TEXT           DEFAULT NULL,
  `usuario_id`        INT            DEFAULT NULL,
  `caja_id`           VARCHAR(8)     DEFAULT NULL,
  `fecha`             DATETIME       NOT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_cxpmov_prov`       (`proveedor_id`),
  KEY `idx_cxpmov_prov_fecha` (`proveedor_id`, `fecha`),
  KEY `idx_cxpmov_doc`        (`doc_tipo`, `doc_id`),
  KEY `idx_cxpmov_uid`        (`uid`),
  CONSTRAINT `movimientos_cxp_ibfk_1` FOREIGN KEY (`proveedor_id`) REFERENCES `proveedores` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `documentos_cxp` (
  `id`                INT            NOT NULL AUTO_INCREMENT,
  `proveedor_id`      INT            NOT NULL,
  `tipo`              VARCHAR(24)    NOT NULL,
  `folio`             VARCHAR(40)    DEFAULT NULL,
  `monto`             DECIMAL(10,2)  NOT NULL,
  `fecha`             DATE           NOT NULL,
  `fecha_vencimiento` DATE           DEFAULT NULL,
  `observaciones`     TEXT           DEFAULT NULL,
  `usuario_id`        INT            DEFAULT NULL,
  `estado`            VARCHAR(20)    DEFAULT 'vigente',
  `creado_en`         DATETIME       NOT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_cxpdoc_prov` (`proveedor_id`),
  KEY `idx_cxpdoc_tipo` (`tipo`),
  CONSTRAINT `documentos_cxp_ibfk_1` FOREIGN KEY (`proveedor_id`) REFERENCES `proveedores` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `pagos_cxp`;
CREATE TABLE `pagos_cxp` (
  `id`           INT            NOT NULL AUTO_INCREMENT,
  `uid`          VARCHAR(24)    DEFAULT NULL,
  `documento_id` INT            NOT NULL,
  `monto`        DECIMAL(14,4)  NOT NULL,
  `metodo_pago`  VARCHAR(24)    NOT NULL DEFAULT 'efectivo',
  `sale_de_caja` TINYINT(1)     NOT NULL DEFAULT 1,
  `sesion_id`    INT            DEFAULT NULL,
  `corte_id`     INT            DEFAULT NULL,
  `usuario_id`   INT            DEFAULT NULL,
  `fecha`        DATETIME       NOT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_pagoscxp_doc` (`documento_id`),
  KEY `idx_pagoscxp_uid` (`uid`),
  CONSTRAINT `pagos_cxp_ibfk_1` FOREIGN KEY (`documento_id`) REFERENCES `documentos_cxp` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `devolucion_compra_detalle`;
CREATE TABLE `devolucion_compra_detalle` (
  `id`                INT            NOT NULL AUTO_INCREMENT,
  `documento_id`      INT            NOT NULL,
  `producto_id`       INT            NOT NULL,
  `detalle_compra_id` INT            DEFAULT NULL,
  `cantidad`          DECIMAL(14,4)  NOT NULL,
  `costo_unitario`    DECIMAL(14,4)  NOT NULL,
  `costo_inventario`  DECIMAL(14,4)  NOT NULL,
  `motivo`            VARCHAR(20)    DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_devcompra_doc` (`documento_id`),
  KEY `idx_devcompra_prod` (`producto_id`),
  KEY `idx_devcompra_detalle` (`detalle_compra_id`),
  CONSTRAINT `devolucion_compra_detalle_ibfk_1` FOREIGN KEY (`documento_id`) REFERENCES `documentos_cxp` (`id`),
  CONSTRAINT `devolucion_compra_detalle_ibfk_2` FOREIGN KEY (`producto_id`) REFERENCES `productos` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `ajustes_inventario`;
CREATE TABLE `ajustes_inventario` (
  `id`               INT           NOT NULL AUTO_INCREMENT,
  `producto_id`      INT           NOT NULL,
  `usuario_id`       INT           NOT NULL,
  `cantidad_sistema` DECIMAL(10,2) NOT NULL,
  `cantidad_fisica`  DECIMAL(10,2) NOT NULL,
  `diferencia`       DECIMAL(10,2) NOT NULL,
  `costo_total`      DECIMAL(12,4) DEFAULT NULL,
  `inventario_id`    INT           DEFAULT NULL,
  `tipo_movimiento`  VARCHAR(40) DEFAULT 'ajuste',
  `motivo`           TEXT          DEFAULT NULL,
  `fecha`            DATETIME      DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `producto_id` (`producto_id`),
  KEY `usuario_id`  (`usuario_id`),
  KEY `idx_ajustes_inventario_inventario_id` (`inventario_id`),
  CONSTRAINT `ajustes_inventario_ibfk_1` FOREIGN KEY (`producto_id`) REFERENCES `productos` (`id`),
  CONSTRAINT `ajustes_inventario_ibfk_2` FOREIGN KEY (`usuario_id`)  REFERENCES `usuarios`  (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `inventarios_fisicos`;
CREATE TABLE `inventarios_fisicos` (
  `id`                INT           NOT NULL AUTO_INCREMENT,
  `folio`             VARCHAR(60)   NOT NULL,
  `usuario_id`        INT           NOT NULL,
  `fecha_inicio`      DATETIME      DEFAULT NULL,
  `fecha_cierre`      DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `scope_mode`        VARCHAR(16)   NOT NULL DEFAULT 'completo',
  `scope_categorias`  TEXT          DEFAULT NULL,
  `total_contados`    INT           NOT NULL DEFAULT 0,
  `total_diferencias` INT           NOT NULL DEFAULT 0,
  `total_faltantes`   INT           NOT NULL DEFAULT 0,
  `sobrante_costo`    DECIMAL(12,4) NOT NULL DEFAULT 0,
  `merma_costo`       DECIMAL(12,4) NOT NULL DEFAULT 0,
  `observaciones`     TEXT          DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_inventarios_fisicos_folio` (`folio`),
  KEY `idx_inventarios_fisicos_fecha` (`fecha_cierre`),
  KEY `idx_inventarios_fisicos_usuario` (`usuario_id`),
  CONSTRAINT `inventarios_fisicos_ibfk_1` FOREIGN KEY (`usuario_id`) REFERENCES `usuarios` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `promociones`;
CREATE TABLE `promociones` (
  `id`          INT           NOT NULL AUTO_INCREMENT,
  `nombre`      VARCHAR(100)  NOT NULL,
  `tipo`        VARCHAR(20) NOT NULL CHECK (`tipo` IN ('porcentaje','monto_fijo','2x1')),
  `valor`       DECIMAL(10,2) DEFAULT NULL,
  `alcance`     VARCHAR(20) NOT NULL CHECK (`alcance` IN ('global','categoria','producto')),
  `alcance_id`  VARCHAR(100)  DEFAULT NULL,
  `activo`      TINYINT(1)    DEFAULT 1,
  `acumulable`  TINYINT(1)    DEFAULT 0,
  `fecha_inicio`DATE          DEFAULT NULL,
  `fecha_fin`   DATE          DEFAULT NULL,
  `created_at`  TIMESTAMP     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `ticket_denominaciones`;
CREATE TABLE `ticket_denominaciones` (
  `id`           INT           NOT NULL AUTO_INCREMENT,
  `venta_id`     INT           NOT NULL,
  `denominacion` DECIMAL(10,2) NOT NULL,
  `cantidad`     INT           NOT NULL,
  `tipo`         VARCHAR(10) DEFAULT 'billete' CHECK (`tipo` IN ('billete','moneda')),
  `created_at`   TIMESTAMP     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `venta_id` (`venta_id`),
  CONSTRAINT `ticket_denominaciones_ibfk_1` FOREIGN KEY (`venta_id`) REFERENCES `ventas` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `system_versions`;
CREATE TABLE `system_versions` (
  `id`             INT          NOT NULL AUTO_INCREMENT,
  `nombre`         VARCHAR(150) NOT NULL,
  `descripcion`    VARCHAR(255) NOT NULL,
  `archivo_zip`    VARCHAR(255) NOT NULL,
  `archivo_sql`    VARCHAR(255) NOT NULL,
  `usuario_id`     INT          NOT NULL,
  `usuario_nombre` VARCHAR(150) NOT NULL,
  `created_at`     TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `version_history`;
CREATE TABLE `version_history` (
  `id`             INT          NOT NULL AUTO_INCREMENT,
  `usuario_id`     INT          NOT NULL,
  `usuario_nombre` VARCHAR(150) NOT NULL,
  `descripcion`    VARCHAR(255) NOT NULL,
  `pos_code`       LONGTEXT     NOT NULL,
  `created_at`     TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `pagos_ventas`;
CREATE TABLE `pagos_ventas` (
  `id`          INT           NOT NULL AUTO_INCREMENT,
  `venta_id`    INT           NOT NULL,
  `metodo_pago` VARCHAR(50)   NOT NULL,
  `monto`       DECIMAL(10,2) NOT NULL,
  `referencia`  VARCHAR(255)  DEFAULT NULL,
  `created_at`  TIMESTAMP     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `uid`         VARCHAR(48)   DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `venta_id` (`venta_id`),
  CONSTRAINT `pagos_ventas_ibfk_1` FOREIGN KEY (`venta_id`) REFERENCES `ventas` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `egresos_caja`;
CREATE TABLE `egresos_caja` (
  `id`          INT           NOT NULL AUTO_INCREMENT,
  `usuario_id`  INT           NOT NULL,
  `fecha`       TIMESTAMP     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `concepto`    VARCHAR(100)  NOT NULL,
  `descripcion` VARCHAR(255)  DEFAULT NULL,
  `monto`       DECIMAL(10,2) NOT NULL,
  `metodo_pago` VARCHAR(50)   NOT NULL DEFAULT 'efectivo',
  `corte_id`    INT           DEFAULT NULL,
  `sesion_id`   INT           DEFAULT NULL,
  `estado`      VARCHAR(20)   DEFAULT 'activo',
  `afecta_caja` TINYINT(1)    NOT NULL DEFAULT 1,
  `origen_devolucion_id` INT  DEFAULT NULL,
  `origen_compra_id` INT  DEFAULT NULL,
  `uid`         VARCHAR(48)   DEFAULT NULL,
  `categoria`   VARCHAR(50)   NOT NULL DEFAULT 'otros',
  PRIMARY KEY (`id`),
  KEY `idx_corte_id` (`corte_id`),
  KEY `idx_fecha`    (`fecha`),
  KEY `usuario_id`   (`usuario_id`),
  CONSTRAINT `egresos_caja_ibfk_1` FOREIGN KEY (`usuario_id`) REFERENCES `usuarios` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `creditos`;
CREATE TABLE `creditos` (
  `id`           INT           NOT NULL AUTO_INCREMENT,
  `venta_id`     INT           DEFAULT NULL,
  `cliente_id`   INT           NOT NULL,
  `usuario_id`   INT           DEFAULT NULL,
  `monto_total`  DECIMAL(10,2) NOT NULL DEFAULT 0.00,
  `monto_pagado` DECIMAL(10,2) DEFAULT 0.00,
  `estado`       VARCHAR(20)   DEFAULT 'pendiente',
  `fecha_limite` DATE          DEFAULT NULL,
  `folio`        VARCHAR(40)   DEFAULT NULL,
  `observaciones` VARCHAR(255) DEFAULT NULL,
  `created_at`   TIMESTAMP     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `revertida_fecha`         DATETIME DEFAULT NULL,
  `revertida_devolucion_id` INT      DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `cliente_id` (`cliente_id`),
  KEY `venta_id`   (`venta_id`),
  CONSTRAINT `creditos_ibfk_1` FOREIGN KEY (`cliente_id`) REFERENCES `clientes` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `abonos_credito`;
CREATE TABLE `abonos_credito` (
  `id`            INT           NOT NULL AUTO_INCREMENT,
  `credito_id`    INT           DEFAULT NULL,
  `venta_id`      INT           DEFAULT NULL,
  `cliente_id`    INT           DEFAULT NULL,
  `usuario_id`    INT           DEFAULT NULL,
  `monto`         DECIMAL(10,2) NOT NULL,
  `metodo_pago`   VARCHAR(50)   DEFAULT 'efectivo',
  `pago_grupo_id` VARCHAR(40)   DEFAULT NULL,
  `fecha`         TIMESTAMP     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `corte_id`      INT           DEFAULT NULL,
  `sesion_id`     INT           DEFAULT NULL,
  `referencia`    VARCHAR(255)  DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `credito_id`     (`credito_id`),
  KEY `cliente_id`     (`cliente_id`),
  KEY `idx_ac_pago_grupo` (`pago_grupo_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `apartados`;
CREATE TABLE `apartados` (
  `id`                INT          NOT NULL AUTO_INCREMENT,
  `venta_id`          INT          NOT NULL,
  `plazo_meses`       INT          NOT NULL DEFAULT 1,
  `fecha_vencimiento` DATE         DEFAULT NULL,
  `estado`            VARCHAR(20)  DEFAULT 'pendiente',
  `created_at`        TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `venta_id` (`venta_id`),
  KEY `idx_estado`      (`estado`),
  KEY `idx_vencimiento` (`fecha_vencimiento`),
  CONSTRAINT `apartados_ibfk_1` FOREIGN KEY (`venta_id`) REFERENCES `ventas` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `abonos_apartado`;
CREATE TABLE `abonos_apartado` (
  `id`          INT           NOT NULL AUTO_INCREMENT,
  `apartado_id` INT           NOT NULL,
  `usuario_id`  INT           NOT NULL,
  `fecha`       TIMESTAMP     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `monto`       DECIMAL(10,2) NOT NULL,
  `metodo_pago` VARCHAR(50)   NOT NULL DEFAULT 'efectivo',
  `referencia`  VARCHAR(255)  DEFAULT NULL,
  `corte_id`    INT           DEFAULT NULL,
  `sesion_id`   INT           DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_apartado_id` (`apartado_id`),
  KEY `idx_fecha`       (`fecha`),
  CONSTRAINT `abonos_apartado_ibfk_1` FOREIGN KEY (`apartado_id`) REFERENCES `apartados` (`id`) ON DELETE CASCADE,
  CONSTRAINT `abonos_apartado_ibfk_2` FOREIGN KEY (`usuario_id`)  REFERENCES `usuarios`  (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `entregas_ventas`;
CREATE TABLE `entregas_ventas` (
  `id`                 INT           NOT NULL AUTO_INCREMENT,
  `venta_id`           INT           NOT NULL,
  `detalle_venta_id`   INT           DEFAULT NULL,
  `producto_id`        INT           DEFAULT NULL,
  `cantidad`           DECIMAL(10,3) NOT NULL,
  `fecha`              TIMESTAMP     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `usuario_id`         INT           NOT NULL,
  `revertida_fecha`         DATETIME DEFAULT NULL,
  `revertida_devolucion_id` INT      DEFAULT NULL,
  `entrega_grupo_id`        VARCHAR(40)   DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `venta_id` (`venta_id`),
  CONSTRAINT `entregas_ventas_ibfk_1` FOREIGN KEY (`venta_id`) REFERENCES `ventas` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `configuracion_puntos`;
CREATE TABLE `configuracion_puntos` (
  `id`                INT           NOT NULL AUTO_INCREMENT,
  `tipo_acumulacion`  VARCHAR(20) NOT NULL DEFAULT 'monto_fijo' CHECK (`tipo_acumulacion` IN ('monto_fijo','porcentaje')),
  `monto_para_punto`  DECIMAL(10,2) DEFAULT 100.00,
  `puntos_otorgados`  DECIMAL(10,2) DEFAULT 1.00,
  `porcentaje_compra` DECIMAL(5,2)  DEFAULT 0.00,
  `valor_punto`       DECIMAL(10,2) DEFAULT 1.00,
  `habilitado`        TINYINT(1)    DEFAULT 1,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO `configuracion_puntos`
  (`id`, `tipo_acumulacion`, `monto_para_punto`, `puntos_otorgados`, `porcentaje_compra`, `valor_punto`, `habilitado`)
VALUES
  (1, 'monto_fijo', 100.00, 1.00, 0.00, 1.00, 0);

DROP TABLE IF EXISTS `producto_codigos`;
CREATE TABLE `producto_codigos` (
  `id`          INT          NOT NULL AUTO_INCREMENT,
  `producto_id` INT          NOT NULL,
  `codigo`      VARCHAR(50)  NOT NULL,
  PRIMARY KEY (`id`),
  KEY `producto_id` (`producto_id`),
  KEY `idx_codigo`  (`codigo`),
  CONSTRAINT `producto_codigos_ibfk_1` FOREIGN KEY (`producto_id`) REFERENCES `productos` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `producto_componentes`;
CREATE TABLE `producto_componentes` (
  `id`            INT           NOT NULL AUTO_INCREMENT,
  `producto_id`   INT           NOT NULL,
  `componente_id` INT           NOT NULL,
  `cantidad`      DECIMAL(10,3) NOT NULL DEFAULT 1.000,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_producto_componente` (`producto_id`, `componente_id`),
  KEY `idx_pc_componente` (`componente_id`),
  CONSTRAINT `producto_componentes_ibfk_1` FOREIGN KEY (`producto_id`)   REFERENCES `productos` (`id`) ON DELETE CASCADE,
  CONSTRAINT `producto_componentes_ibfk_2` FOREIGN KEY (`componente_id`) REFERENCES `productos` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `procesos_guardados`;
CREATE TABLE `procesos_guardados` (
  `id`         INT          NOT NULL AUTO_INCREMENT,
  `usuario_id` INT          NOT NULL,
  `modulo`     VARCHAR(30)  NOT NULL,
  `nombre`     VARCHAR(120) DEFAULT NULL,
  `payload`    LONGTEXT     NOT NULL,
  `created_at` DATETIME     DEFAULT CURRENT_TIMESTAMP,
  `updated_at` DATETIME     DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_usuario_modulo` (`usuario_id`, `modulo`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `auth_tokens`;
CREATE TABLE `auth_tokens` (
  `id`             INT          NOT NULL AUTO_INCREMENT,
  `usuario_id`     INT          NOT NULL,
  `selector`       VARCHAR(24)  NOT NULL,
  `validator_hash` CHAR(64)     NOT NULL,
  `expires`        DATETIME     NOT NULL,
  `created_at`     DATETIME     DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_auth_tokens_selector` (`selector`),
  KEY `idx_auth_tokens_usuario` (`usuario_id`),
  CONSTRAINT `auth_tokens_ibfk_1` FOREIGN KEY (`usuario_id`) REFERENCES `usuarios` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `sync_uid_map` (
  `uid`      VARCHAR(48) NOT NULL,
  `entidad`  VARCHAR(40) NOT NULL,
  `pk_local` INT         NOT NULL,
  `lclock`   BIGINT      NOT NULL DEFAULT 0,
  PRIMARY KEY (`uid`, `entidad`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `sync_meta` (
  `clave` VARCHAR(40) NOT NULL,
  `valor` BIGINT      NOT NULL DEFAULT 0,
  PRIMARY KEY (`clave`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `sync_log` (
  `id`          INT          NOT NULL AUTO_INCREMENT,
  `uid`         VARCHAR(48)  NOT NULL,
  `origen_caja` VARCHAR(8)   NOT NULL,
  `entidad`     VARCHAR(40)  NOT NULL,
  `op`          VARCHAR(10)  NOT NULL,
  `payload`     TEXT         NOT NULL,
  `lclock`      BIGINT       NOT NULL,
  `fecha_wall`  DATETIME     NOT NULL,
  `aplicado`    TINYINT(1)   NOT NULL DEFAULT 1,
  `sync_seq`    BIGINT       DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_sync_log_origen` (`origen_caja`, `id`),
  KEY `idx_sync_log_uid_ent` (`uid`, `entidad`),
  KEY `idx_sync_log_seq` (`sync_seq`),
  KEY `idx_sync_log_pendientes` (`aplicado`, `id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `sync_upstream` (
  `caja_id`         VARCHAR(8)   NOT NULL,
  `endpoint`        VARCHAR(255) NOT NULL,
  `es_coordinadora` TINYINT(1)   NOT NULL DEFAULT 0,
  `last_pulled`     BIGINT       NOT NULL DEFAULT 0,
  `last_ok`         DATETIME     DEFAULT NULL,
  PRIMARY KEY (`caja_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `sync_alertas` (
  `id`               INT           NOT NULL AUTO_INCREMENT,
  `tipo`             VARCHAR(24)   NOT NULL,
  `producto_id`      INT           DEFAULT NULL,
  `producto_uid`     VARCHAR(48)   DEFAULT NULL,
  `caja_origen`      VARCHAR(8)    DEFAULT NULL,
  `cantidad`         DECIMAL(14,4) DEFAULT NULL,
  `stock_resultante` DECIMAL(14,4) DEFAULT NULL,
  `detalle`          TEXT          DEFAULT NULL,
  `visto`            TINYINT(1)    NOT NULL DEFAULT 0,
  `fecha`            DATETIME      NOT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_sync_alertas_visto` (`visto`, `id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `cfdi_emitidos` (
  `id`              INT           NOT NULL AUTO_INCREMENT,
  `venta_id`        INT           DEFAULT NULL,
  `tipo`            VARCHAR(10)   DEFAULT 'ingreso',
  `uuid`            VARCHAR(36)   DEFAULT NULL,
  `serie`           VARCHAR(10)   DEFAULT NULL,
  `folio`           VARCHAR(20)   DEFAULT NULL,
  `pac_id`          VARCHAR(64)   DEFAULT NULL,
  `estado`          VARCHAR(12)   DEFAULT 'pendiente',
  `forma_pago`      VARCHAR(2)    DEFAULT NULL,
  `metodo_pago`     VARCHAR(3)    DEFAULT NULL,
  `uso_cfdi`        VARCHAR(4)    DEFAULT NULL,
  `rfc_receptor`    VARCHAR(13)   DEFAULT NULL,
  `subtotal`        DECIMAL(10,2) DEFAULT NULL,
  `iva_total`       DECIMAL(10,2) DEFAULT NULL,
  `total`           DECIMAL(10,2) DEFAULT NULL,
  `xml_path`        VARCHAR(255)  DEFAULT NULL,
  `pdf_path`        VARCHAR(255)  DEFAULT NULL,
  `respuesta_pac`   TEXT          DEFAULT NULL,
  `error_mensaje`   VARCHAR(500)  DEFAULT NULL,
  `idempotency_key` VARCHAR(64)   DEFAULT NULL,
  `created_at`      TIMESTAMP     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `timbrado_at`     DATETIME      DEFAULT NULL,
  `cancelado_at`    DATETIME      DEFAULT NULL,
  `reclamado_at`    DATETIME      DEFAULT NULL,
  `reclamo_ficha`   VARCHAR(64)   DEFAULT NULL,
  `pac_cuenta`      VARCHAR(64)   DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `idx_cfdi_idempotency` (`idempotency_key`),
  KEY `idx_cfdi_venta_id` (`venta_id`),
  KEY `idx_cfdi_estado` (`estado`),
  KEY `idx_cfdi_uuid` (`uuid`),
  CONSTRAINT `cfdi_emitidos_ibfk_1` FOREIGN KEY (`venta_id`) REFERENCES `ventas` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `cfdi_global_ventas` (
  `id`       INT NOT NULL AUTO_INCREMENT,
  `cfdi_id`  INT NOT NULL,
  `venta_id` INT NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `venta_id` (`venta_id`),
  CONSTRAINT `cfdi_global_ventas_ibfk_1` FOREIGN KEY (`cfdi_id`) REFERENCES `cfdi_emitidos` (`id`) ON DELETE CASCADE,
  CONSTRAINT `cfdi_global_ventas_ibfk_2` FOREIGN KEY (`venta_id`) REFERENCES `ventas` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `cfdi_rep` (
  `id`              INT           NOT NULL AUTO_INCREMENT,
  `abono_id`        INT           DEFAULT NULL,
  `pago_grupo_id`   VARCHAR(40)   DEFAULT NULL,
  `credito_id`      INT           DEFAULT NULL,
  `factura_cfdi_id` INT           DEFAULT NULL,
  `factura_uuid`    VARCHAR(36)   DEFAULT NULL,
  `rep_cfdi_id`     INT           DEFAULT NULL,
  `rep_uuid`        VARCHAR(36)   DEFAULT NULL,
  `pac_id`          VARCHAR(64)   DEFAULT NULL,
  `estado`          VARCHAR(12)   DEFAULT 'pendiente',
  `forma_pago`      VARCHAR(2)    DEFAULT NULL,
  `monto`           DECIMAL(10,2) DEFAULT NULL,
  `error_mensaje`   VARCHAR(500)  DEFAULT NULL,
  `created_at`      TIMESTAMP     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `timbrado_at`     DATETIME      DEFAULT NULL,
  `reclamado_at`    DATETIME      DEFAULT NULL,
  `reclamo_ficha`   VARCHAR(64)   DEFAULT NULL,
  `pac_cuenta`      VARCHAR(64)   DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_cfdi_rep_pago_grupo` (`pago_grupo_id`),
  KEY `idx_cfdi_rep_abono` (`abono_id`),
  KEY `idx_cfdi_rep_estado` (`estado`),
  KEY `idx_cfdi_rep_factura` (`factura_uuid`),
  CONSTRAINT `cfdi_rep_ibfk_2` FOREIGN KEY (`factura_cfdi_id`) REFERENCES `cfdi_emitidos` (`id`),
  CONSTRAINT `cfdi_rep_ibfk_3` FOREIGN KEY (`rep_cfdi_id`) REFERENCES `cfdi_emitidos` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `cfdi_rep_documentos` (
  `id`                 INT           NOT NULL AUTO_INCREMENT,
  `cfdi_rep_id`        INT           NOT NULL,
  `factura_cfdi_id`    INT           DEFAULT NULL,
  `factura_uuid`       VARCHAR(36)   DEFAULT NULL,
  `num_parcialidad`    INT           DEFAULT NULL,
  `imp_saldo_ant`      DECIMAL(10,2) DEFAULT NULL,
  `imp_pagado`         DECIMAL(10,2) DEFAULT NULL,
  `imp_saldo_insoluto` DECIMAL(10,2) DEFAULT NULL,
  `objeto_imp`         VARCHAR(2)    DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_repdoc_rep_factura` (`cfdi_rep_id`, `factura_uuid`),
  KEY `idx_repdoc_rep` (`cfdi_rep_id`),
  CONSTRAINT `cfdi_rep_documentos_ibfk_1` FOREIGN KEY (`cfdi_rep_id`) REFERENCES `cfdi_rep` (`id`) ON DELETE CASCADE,
  CONSTRAINT `cfdi_rep_documentos_ibfk_2` FOREIGN KEY (`factura_cfdi_id`) REFERENCES `cfdi_emitidos` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `kits_venta`;
CREATE TABLE `kits_venta` (
  `producto_id`     INT  NOT NULL,
  `vigencia_inicio` DATE DEFAULT NULL,
  `vigencia_fin`    DATE DEFAULT NULL,
  PRIMARY KEY (`producto_id`),
  CONSTRAINT `kits_venta_ibfk_1` FOREIGN KEY (`producto_id`) REFERENCES `productos` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `vales`;
CREATE TABLE `vales` (
  `id`                   INT           NOT NULL AUTO_INCREMENT,
  `numero`               INT           NOT NULL,
  `origen_venta_id`      INT           NOT NULL,
  `cliente_id`           INT           DEFAULT NULL,
  `monto_original`       DECIMAL(10,2) NOT NULL,
  `saldo`                DECIMAL(10,2) NOT NULL,
  `estado`               VARCHAR(16)   NOT NULL DEFAULT 'vigente',
  `usuario_id`           INT           NOT NULL,
  `fecha`                TIMESTAMP     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `codigo`               VARCHAR(24)   DEFAULT NULL,
  `fecha_expiracion`     DATETIME      DEFAULT NULL,
  `descuento_porcentaje` DECIMAL(5,2)  NOT NULL DEFAULT 0,
  `vale_padre_id`        INT           DEFAULT NULL,
  `origen_devolucion_id` INT           DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `numero` (`numero`),
  UNIQUE KEY `uq_vale_codigo` (`codigo`),
  KEY `idx_estado` (`estado`),
  KEY `idx_origen` (`origen_venta_id`),
  CONSTRAINT `vales_ibfk_1` FOREIGN KEY (`origen_venta_id`) REFERENCES `ventas` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `vale_redenciones`;
CREATE TABLE `vale_redenciones` (
  `id`       INT           NOT NULL AUTO_INCREMENT,
  `vale_id`  INT           NOT NULL,
  `venta_id` INT           NOT NULL,
  `monto`    DECIMAL(10,2) NOT NULL,
  `fecha`    TIMESTAMP     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `revertida_fecha`         DATETIME DEFAULT NULL,
  `revertida_devolucion_id` INT      DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_vale` (`vale_id`),
  CONSTRAINT `vale_redenciones_ibfk_1` FOREIGN KEY (`vale_id`)  REFERENCES `vales` (`id`),
  CONSTRAINT `vale_redenciones_ibfk_2` FOREIGN KEY (`venta_id`) REFERENCES `ventas` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `devolucion_detalle`;
DROP TABLE IF EXISTS `devoluciones`;
CREATE TABLE `devoluciones` (
  `id`                   INT           NOT NULL AUTO_INCREMENT,
  `venta_id`             INT           NOT NULL,
  `cliente_id`           INT           DEFAULT NULL,
  `usuario_id`           INT           NOT NULL,
  `tipo`                 VARCHAR(16)   NOT NULL DEFAULT 'total',
  `monto_devuelto`       DECIMAL(10,2) NOT NULL DEFAULT 0,
  `descuento_porcentaje` DECIMAL(5,2)  NOT NULL DEFAULT 0,
  `monto_vale`           DECIMAL(10,2) NOT NULL DEFAULT 0,
  `refund_method`        VARCHAR(16)   NOT NULL DEFAULT 'vale',
  `monto_efectivo`       DECIMAL(10,2) NOT NULL DEFAULT 0,
  `motivo`               TEXT          DEFAULT NULL,
  `fecha`                TIMESTAMP     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_dev_venta` (`venta_id`),
  CONSTRAINT `devoluciones_ibfk_1` FOREIGN KEY (`venta_id`) REFERENCES `ventas` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `devolucion_detalle` (
  `id`                   INT           NOT NULL AUTO_INCREMENT,
  `devolucion_id`        INT           NOT NULL,
  `detalle_venta_id`     INT           NOT NULL,
  `producto_id`          INT           DEFAULT NULL,
  `cantidad`             DECIMAL(10,3) NOT NULL DEFAULT 0,
  `importe`              DECIMAL(10,2) NOT NULL DEFAULT 0,
  `cantidad_reingresada` DECIMAL(10,3) NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`),
  KEY `idx_dd_devolucion` (`devolucion_id`),
  KEY `idx_dd_detalle` (`detalle_venta_id`),
  CONSTRAINT `devolucion_detalle_ibfk_1` FOREIGN KEY (`devolucion_id`) REFERENCES `devoluciones` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `reversas_terminal` (
  `id`              INT           NOT NULL AUTO_INCREMENT,
  `venta_id`        INT           NOT NULL,
  `devolucion_id`   INT           DEFAULT NULL,
  `metodo_pago`     VARCHAR(50)   NOT NULL,
  `monto`           DECIMAL(10,2) NOT NULL,
  `estado`          VARCHAR(20)   NOT NULL DEFAULT 'pendiente',
  `usuario_id`      INT           NOT NULL,
  `fecha`           TIMESTAMP     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `reversada_por`   INT           DEFAULT NULL,
  `reversada_fecha` DATETIME      DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_rt_estado` (`estado`),
  CONSTRAINT `reversas_terminal_ibfk_1` FOREIGN KEY (`venta_id`) REFERENCES `ventas` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `cont_lease` (
  `id`           INT          NOT NULL AUTO_INCREMENT,
  `lease_blob`   TEXT         NOT NULL,
  `ultimo_visto` VARCHAR(32)  DEFAULT NULL,
  `revocado_en`  VARCHAR(32)  DEFAULT NULL,
  `fetched_at`   DATETIME     DEFAULT NULL,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `producto_lotes` (
  `id`               INT           NOT NULL AUTO_INCREMENT,
  `producto_id`      INT           NOT NULL,
  `codigo_lote`      VARCHAR(60)   DEFAULT NULL,
  `costo_unitario`   DECIMAL(12,4) NOT NULL DEFAULT 0,
  `costo_desconocido` TINYINT(1)  NOT NULL DEFAULT 0,
  `cantidad_inicial` DECIMAL(12,3) NOT NULL DEFAULT 0,
  `cantidad_restante` DECIMAL(12,3) NOT NULL DEFAULT 0,
  `caducidad`        DATE          DEFAULT NULL,
  `origen`           VARCHAR(16)   NOT NULL DEFAULT 'manual',
  `origen_ref_id`    INT           DEFAULT NULL,
  `usuario_id`       INT           DEFAULT NULL,
  `fecha`            DATETIME      DEFAULT CURRENT_TIMESTAMP,
  `activo`           TINYINT(1)    NOT NULL DEFAULT 1,
  PRIMARY KEY (`id`),
  CONSTRAINT `producto_lotes_ibfk_1` FOREIGN KEY (`producto_id`) REFERENCES `productos` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `venta_lote_consumo` (
  `id`             INT           NOT NULL AUTO_INCREMENT,
  `venta_id`       INT           NOT NULL,
  `detalle_id`     INT           DEFAULT NULL,
  `lote_id`        INT           NOT NULL,
  `cantidad`       DECIMAL(12,3) NOT NULL,
  `costo_unitario` DECIMAL(12,4) NOT NULL,
  PRIMARY KEY (`id`),
  CONSTRAINT `vlc_ibfk_1` FOREIGN KEY (`venta_id`) REFERENCES `ventas` (`id`),
  CONSTRAINT `vlc_ibfk_2` FOREIGN KEY (`lote_id`)  REFERENCES `producto_lotes` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `inventario_movimientos` (
  `id`             INT           NOT NULL AUTO_INCREMENT,
  `uid`            VARCHAR(24)   DEFAULT NULL,
  `producto_id`    INT           NOT NULL,
  `lote_id`        INT           DEFAULT NULL,
  `cantidad`       DECIMAL(14,4) NOT NULL,
  `costo_unitario` DECIMAL(14,4) DEFAULT NULL,
  `tipo`           VARCHAR(24)   NOT NULL,
  `motivo`         TEXT          DEFAULT NULL,
  `doc_tipo`       VARCHAR(24)   DEFAULT NULL,
  `doc_id`         INT           DEFAULT NULL,
  `usuario_id`     INT           DEFAULT NULL,
  `caja_id`        VARCHAR(8)    DEFAULT NULL,
  `fecha`          DATETIME      NOT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_invmov_prod`      (`producto_id`),
  KEY `idx_invmov_prod_lote` (`producto_id`, `lote_id`),
  KEY `idx_invmov_doc`       (`doc_tipo`, `doc_id`),
  KEY `idx_invmov_uid`       (`uid`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `db_admin_audit` (
  `id`          INT          NOT NULL AUTO_INCREMENT,
  `created_at`  DATETIME     DEFAULT CURRENT_TIMESTAMP,
  `user_id`     INT,
  `user_nombre` VARCHAR(100),
  `accion`      VARCHAR(20)  NOT NULL,
  `tabla`       VARCHAR(60)  NOT NULL,
  `row_pk`      VARCHAR(100),
  `before_json` TEXT,
  `after_json`  TEXT,
  PRIMARY KEY (`id`),
  KEY `idx_db_admin_audit_tabla`   (`tabla`),
  KEY `idx_db_admin_audit_created` (`created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `pagos_terminal_tx` (
  `id`             INT           NOT NULL AUTO_INCREMENT,
  `provider`       VARCHAR(50)   NOT NULL,
  `provider_tx_id` VARCHAR(100)  NOT NULL,
  `device_id`      VARCHAR(100)  NOT NULL,
  `monto`          DECIMAL(10,2) NOT NULL,
  `status`         VARCHAR(20)   DEFAULT 'pending',
  `venta_id`       INT           DEFAULT NULL,
  `sesion_id`      INT           DEFAULT NULL,
  `usuario_id`     INT           DEFAULT NULL,
  `detalle`        TEXT          DEFAULT NULL,
  `created_at`     DATETIME      DEFAULT CURRENT_TIMESTAMP,
  `updated_at`     DATETIME      DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  CONSTRAINT `ptx_ibfk_1` FOREIGN KEY (`venta_id`) REFERENCES `ventas` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `configuracion_caja` (
  `caja_id` VARCHAR(8)  NOT NULL,
  `clave`   VARCHAR(64) NOT NULL,
  `valor`   TEXT        DEFAULT NULL,
  PRIMARY KEY (`caja_id`, `clave`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `tutor_progreso` (
  `id`         INT         NOT NULL AUTO_INCREMENT,
  `usuario_id` INT         NOT NULL,
  `clave`      VARCHAR(80) NOT NULL,
  `created_at` TIMESTAMP   NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `idx_tutor_progreso_usuario_clave` (`usuario_id`, `clave`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `tutor_practica` (
  `id`           INT          NOT NULL AUTO_INCREMENT,
  `estado`       VARCHAR(12)  NOT NULL DEFAULT 'activa',
  `archivo`      VARCHAR(255) NOT NULL,
  `marcas`       TEXT         DEFAULT NULL,
  `iniciada_por` INT          DEFAULT NULL,
  `iniciada_en`  TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `cerrada_por`  INT          DEFAULT NULL,
  `cerrada_en`   DATETIME     DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_tutor_practica_estado` (`estado`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `corte_revisiones` (
  `id`          INT          NOT NULL AUTO_INCREMENT,
  `corte_id`    INT          NOT NULL,
  `estado`      VARCHAR(12)  NOT NULL CHECK (`estado` IN ('revisado','observado')),
  `nota`        VARCHAR(255) DEFAULT NULL,
  `usuario_id`  INT          NOT NULL,
  `revisado_en` DATETIME     NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_corte_revisiones_corte` (`corte_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `solicitudes_autorizacion` (
  `id`              INT          NOT NULL AUTO_INCREMENT,
  `tipo`            VARCHAR(20)  NOT NULL CHECK (`tipo` IN ('precio_cero','precio_venta','entrega_saldo','entrega_credito','cierre_caja')),
  `estado`          VARCHAR(12)  NOT NULL CHECK (`estado` IN ('pendiente','aprobada','rechazada','cancelada','expirada','consumida')),
  `solicitante_id`  INT          NOT NULL,
  `caja_id`         VARCHAR(8)   DEFAULT NULL,
  `entidad_tipo`    VARCHAR(20)  DEFAULT NULL,
  `entidad_id`      INT          DEFAULT NULL,
  `parametros`      TEXT         NOT NULL,
  `huella`          VARCHAR(64)  NOT NULL,
  `resumen`         VARCHAR(255) NOT NULL,
  `nota`            VARCHAR(255) DEFAULT NULL,
  `creada_en`       DATETIME     NOT NULL,
  `expira_en`       DATETIME     NOT NULL,
  `resuelta_por`    INT          DEFAULT NULL,
  `resuelta_en`     DATETIME     DEFAULT NULL,
  `nota_resolucion` VARCHAR(255) DEFAULT NULL,
  `consumida_en`    DATETIME     DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_solicitudes_aut_estado` (`estado`, `creada_en`),
  KEY `idx_solicitudes_aut_solicitante` (`solicitante_id`, `estado`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `traspaso_envios` (
  `id`             INT         NOT NULL AUTO_INCREMENT,
  `folio`          VARCHAR(20) NOT NULL,
  `fecha`          DATE        NOT NULL,
  `creado`         DATETIME    NOT NULL,
  `tienda_local`   VARCHAR(60) DEFAULT NULL,
  `usuario_id`     INT         DEFAULT NULL,
  `origen`         VARCHAR(10) NOT NULL DEFAULT 'generado' CHECK (`origen` IN ('generado','importado')),
  `anulado_en`     DATETIME    DEFAULT NULL,
  `anulado_por`    INT         DEFAULT NULL,
  `anulado_motivo` TEXT        DEFAULT NULL,
  `cerrado_en`     DATETIME    DEFAULT NULL,
  `cerrado_razon`  VARCHAR(10) DEFAULT NULL CHECK (`cerrado_razon` IN ('reinicio')),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_traspaso_envios_folio` (`folio`),
  KEY `idx_traspaso_envios_creado` (`creado`),
  KEY `idx_traspaso_envios_usuario` (`usuario_id`),
  KEY `idx_traspaso_envios_anulado_por` (`anulado_por`),
  CONSTRAINT `traspaso_envios_ibfk_1` FOREIGN KEY (`usuario_id`) REFERENCES `usuarios` (`id`),
  CONSTRAINT `traspaso_envios_ibfk_2` FOREIGN KEY (`anulado_por`) REFERENCES `usuarios` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `traspaso_envio_lineas` (
  `id`             INT          NOT NULL AUTO_INCREMENT,
  `envio_id`       INT          NOT NULL,
  `renglon`        INT          NOT NULL,
  `origen_tienda`  VARCHAR(60)  NOT NULL,
  `destino_tienda` VARCHAR(60)  NOT NULL,
  `codigo_origen`  VARCHAR(255) NOT NULL DEFAULT '',
  `nombre_origen`  TEXT         NOT NULL,
  `talla_origen`   VARCHAR(255) NOT NULL DEFAULT '',
  `color_origen`   VARCHAR(255) NOT NULL DEFAULT '',
  `codigo_destino` VARCHAR(255) NOT NULL DEFAULT '',
  `nombre_destino` TEXT         NOT NULL,
  `talla_destino`  VARCHAR(255) NOT NULL DEFAULT '',
  `color_destino`  VARCHAR(255) NOT NULL DEFAULT '',
  `cantidad`       INT          NOT NULL,
  `sugerido`       INT          NOT NULL,
  `origen_tiene`   INT          NOT NULL DEFAULT 0,
  `destino_tiene`  INT          NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_traspaso_envio_lineas_renglon` (`envio_id`, `renglon`),
  CONSTRAINT `traspaso_envio_lineas_ibfk_1` FOREIGN KEY (`envio_id`) REFERENCES `traspaso_envios` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `traspaso_reportes` (
  `id`            INT         NOT NULL AUTO_INCREMENT,
  `tienda`        VARCHAR(60) NOT NULL,
  `fecha_archivo` VARCHAR(20) NOT NULL,
  `formato`       INT         NOT NULL,
  `folios`        INT         NOT NULL,
  `renglones`     INT         NOT NULL,
  `subido`        DATETIME    NOT NULL,
  `usuario_id`    INT         DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_traspaso_reportes_tienda` (`tienda`),
  KEY `idx_traspaso_reportes_usuario` (`usuario_id`),
  CONSTRAINT `traspaso_reportes_ibfk_1` FOREIGN KEY (`usuario_id`) REFERENCES `usuarios` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `traspaso_reporte_lineas` (
  `id`          INT          NOT NULL AUTO_INCREMENT,
  `reporte_id`  INT          NOT NULL,
  `folio`       VARCHAR(20)  NOT NULL,
  `sentido`     VARCHAR(5)   NOT NULL CHECK (`sentido` IN ('sale','entra')),
  `otra_tienda` VARCHAR(60)  NOT NULL,
  `renglon`     INT          DEFAULT NULL,
  `codigo`      VARCHAR(255) NOT NULL DEFAULT '',
  `nombre`      TEXT         NOT NULL,
  `talla`       VARCHAR(255) NOT NULL DEFAULT '',
  `color`       VARCHAR(255) NOT NULL DEFAULT '',
  `cantidad`    INT          NOT NULL,
  `aplicado_en` VARCHAR(20)  DEFAULT NULL,
  `resumen`     TINYINT(1)   NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`),
  KEY `idx_traspaso_reporte_lineas_folio` (`reporte_id`, `folio`),
  CONSTRAINT `traspaso_reporte_lineas_ibfk_1` FOREIGN KEY (`reporte_id`) REFERENCES `traspaso_reportes` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `traspaso_bitacora` (
  `id`          INT          NOT NULL AUTO_INCREMENT,
  `folio`       VARCHAR(20)  NOT NULL,
  `linea`       INT          DEFAULT NULL,
  `sentido`     VARCHAR(5)   NOT NULL CHECK (`sentido` IN ('sale','entra')),
  `esta_tienda` VARCHAR(60)  NOT NULL,
  `otra_tienda` VARCHAR(60)  NOT NULL,
  `renglon`     INT          DEFAULT NULL,
  `codigo`      VARCHAR(255) NOT NULL DEFAULT '',
  `nombre`      TEXT         NOT NULL,
  `talla`       VARCHAR(255) NOT NULL DEFAULT '',
  `color`       VARCHAR(255) NOT NULL DEFAULT '',
  `cantidad`    INT          NOT NULL,
  `producto_id` INT          DEFAULT NULL,
  `ajuste_id`   INT          DEFAULT NULL,
  `usuario_id`  INT          DEFAULT NULL,
  `fecha`       DATETIME     NOT NULL,
  `historico`   TINYINT(1)   NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_traspaso_bitacora_ajuste` (`ajuste_id`),
  UNIQUE KEY `uq_traspaso_bitacora_folio_linea` (`folio`, `linea`),
  KEY `idx_traspaso_bitacora_producto` (`producto_id`),
  KEY `idx_traspaso_bitacora_usuario` (`usuario_id`),
  KEY `idx_traspaso_bitacora_fecha` (`fecha`),
  CONSTRAINT `traspaso_bitacora_ibfk_1` FOREIGN KEY (`producto_id`) REFERENCES `productos` (`id`) ON DELETE SET NULL,
  CONSTRAINT `traspaso_bitacora_ibfk_2` FOREIGN KEY (`ajuste_id`) REFERENCES `ajustes_inventario` (`id`) ON DELETE SET NULL,
  CONSTRAINT `traspaso_bitacora_ibfk_3` FOREIGN KEY (`usuario_id`) REFERENCES `usuarios` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

SET FOREIGN_KEY_CHECKS = 1;
