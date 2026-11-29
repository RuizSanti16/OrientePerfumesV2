-- =============================================================
-- Genero y momento de uso del perfume
--
-- Dos datos que cualquiera mira antes de comprar una fragancia y que
-- no estaban en ninguna parte: para quien es y si va mejor de dia o
-- de noche.
--
-- Van en tbl_productos y no en una tabla de detalle porque son
-- atributos del producto, como la marca o el precio: asi salen en el
-- listado sin una consulta mas y pueden usarse para filtrar.
--
-- NULL significa "sin especificar", y entonces no se muestra nada.
-- Los productos que ya existen quedan asi hasta que alguien los
-- complete.
--
-- CUIDADO AL APLICARLA
-- En local corre MariaDB y en Hostinger MySQL 8. Aqui solo se anaden
-- columnas, que ambos aceptan igual.
-- =============================================================

ALTER TABLE tbl_productos
    ADD COLUMN genero      VARCHAR(20) NULL DEFAULT NULL AFTER descripcion,
    ADD COLUMN momento_uso VARCHAR(20) NULL DEFAULT NULL AFTER genero;
