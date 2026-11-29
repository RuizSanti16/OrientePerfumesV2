<?php
/* TEMPORAL. Anade genero y momento de uso a tbl_productos y se borra
   despues de comprobar que entraron.

   Mira antes si ya estaban, asi que ejecutarlo dos veces no rompe
   nada. Solo anade columnas: no borra ni modifica datos.
*/

header('Content-Type: application/json');

if (($_GET['clave'] ?? '') !== 'genero-momento-op') {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/../configuracion/Conexion.php';

function existeColumna(PDO $pdo, $tabla, $columna) {
    $s = $pdo->prepare("
        SELECT 1 FROM information_schema.COLUMNS
         WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :t AND COLUMN_NAME = :c
    ");
    $s->execute([':t' => $tabla, ':c' => $columna]);
    return (bool) $s->fetch();
}

$pasos = [];

foreach (['genero', 'momento_uso'] as $columna) {
    if (existeColumna($pdo, 'tbl_productos', $columna)) {
        $pasos[] = "tbl_productos.$columna: ya estaba";
        continue;
    }
    try {
        $pdo->exec("ALTER TABLE tbl_productos ADD COLUMN $columna VARCHAR(20) NULL DEFAULT NULL");
        $pasos[] = "tbl_productos.$columna: anadida";
    } catch (PDOException $e) {
        $pasos[] = "tbl_productos.$columna: FALLO -> " . $e->getMessage();
    }
}

$resultado = [
    'pasos' => $pasos,
    'estado_final' => [
        'genero'      => existeColumna($pdo, 'tbl_productos', 'genero'),
        'momento_uso' => existeColumna($pdo, 'tbl_productos', 'momento_uso'),
    ],
];

/* La consulta que hace la ficha del producto */
try {
    $pdo->query("SELECT id_producto, nombre, genero, momento_uso FROM tbl_productos LIMIT 1")->fetch();
    $resultado['lectura'] = 'funciona';
    $resultado['productos'] = (int) $pdo->query("SELECT COUNT(*) FROM tbl_productos")->fetchColumn();
    $resultado['con_genero'] = (int) $pdo->query("SELECT COUNT(*) FROM tbl_productos WHERE genero IS NOT NULL")->fetchColumn();
} catch (PDOException $e) {
    $resultado['lectura'] = $e->getMessage();
}

echo json_encode($resultado, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
