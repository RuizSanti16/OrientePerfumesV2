<?php
/* =============================================================
   api/producto_detalle.php
   GET  ?id=X  → info completa del producto
   POST → guardar detalle completo (admin)
============================================================= */
header('Content-Type: application/json');
require_once __DIR__ . '/../configuracion/cors.php';
require_once '../configuracion/Conexion.php';

/* Tienda cerrada al publico: responde 503 a quien no traiga sesion
   de administrador. La comprobacion va aqui, en el servidor, porque
   un aviso puesto solo en React no impediria pedir los datos
   directamente a este endpoint. */
require_once __DIR__ . "/../configuracion/mantenimiento.php";
bloquearSiMantenimiento($pdo);

require_once '../configuracion/auth.php';
$method = $_SERVER['REQUEST_METHOD'];

if ($method !== 'GET' && $method !== 'OPTIONS') {
    verificarTokenAdmin($pdo);
}

/* Auto-migración: añadir id_referencia si no existe */
try {
    $pdo->query("SELECT id_referencia FROM tbl_producto_dupes LIMIT 1");
} catch (PDOException $e) {
    $pdo->exec("ALTER TABLE tbl_producto_dupes ADD COLUMN id_referencia INT NULL DEFAULT NULL");
}

try {
    switch ($method) {

        case 'GET':
            $id = intval($_GET['id'] ?? 0);
            if (!$id) { echo json_encode(['ok'=>false,'mensaje'=>'ID requerido']); break; }

            /* Producto base */
            $s = $pdo->prepare("
                SELECT p.*, c.nombre AS nombre_categoria
                FROM tbl_productos p
                LEFT JOIN tbl_categorias c ON p.id_categoria = c.id_categoria
                WHERE p.id_producto = :id
            ");
            $s->execute([':id' => $id]);
            $producto = $s->fetch();
            if (!$producto) { echo json_encode(['ok'=>false,'mensaje'=>'Producto no encontrado']); break; }

            /* Presentaciones */
            $producto['presentaciones'] = $producto['presentaciones']
                ? json_decode($producto['presentaciones'], true) ?: []
                : [];

            /* Imágenes adicionales */
            $s = $pdo->prepare("SELECT * FROM tbl_producto_imagenes WHERE id_producto=:id ORDER BY orden ASC");
            $s->execute([':id' => $id]);
            $producto['imagenes'] = $s->fetchAll();

            /* Notas */
            $s = $pdo->prepare("SELECT * FROM tbl_producto_notas WHERE id_producto=:id ORDER BY tipo, id ASC");
            $s->execute([':id' => $id]);
            $notas = $s->fetchAll();
            $producto['notas'] = [
                'salida'   => array_values(array_filter($notas, fn($n) => $n['tipo']==='salida')),
                'corazon'  => array_values(array_filter($notas, fn($n) => $n['tipo']==='corazon')),
                'fondo'    => array_values(array_filter($notas, fn($n) => $n['tipo']==='fondo')),
            ];

            /* Dupes — incluye ref_id: id_referencia explícita o búsqueda automática por nombre */
            $s = $pdo->prepare("
                SELECT d.*,
                       COALESCE(
                           d.id_referencia,
                           (SELECT p2.id_producto FROM tbl_productos p2
                            WHERE LOWER(TRIM(p2.nombre)) = LOWER(TRIM(d.nombre))
                            LIMIT 1)
                       ) AS ref_id
                FROM tbl_producto_dupes d
                WHERE d.id_producto = :id
                ORDER BY d.id ASC
            ");
            $s->execute([':id' => $id]);
            $producto['dupes'] = $s->fetchAll();

            /* Ratings */
            $s = $pdo->prepare("SELECT * FROM tbl_producto_ratings WHERE id_producto=:id ORDER BY fecha DESC");
            $s->execute([':id' => $id]);
            $ratings = $s->fetchAll();
            $producto['ratings'] = $ratings;
            $producto['rating_promedio'] = count($ratings)
                ? round(array_sum(array_column($ratings,'estrellas')) / count($ratings), 1)
                : 0;

            /* Stock actual (público: solo el número, sin info sensible)

               La columna de tbl_inventario se llama `stock`; no existe
               ninguna `stock_actual`. La consulta fallaba siempre y el
               catch devolvía null, así que la ficha de producto nunca
               mostraba existencias. Se conserva el catch porque este
               endpoint es público y un fallo aquí no debe tumbar la
               página, pero ahora deja rastro en el log. */
            try {
                $s = $pdo->prepare("
                    SELECT stock FROM tbl_inventario
                    WHERE id_producto = :id
                    LIMIT 1
                ");
                $s->execute([':id' => $id]);
                $inv = $s->fetch();
                $producto['stock_actual'] = $inv ? (int)$inv['stock'] : null;
            } catch (PDOException $e) {
                error_log('[OrientPerfumes] Stock en producto_detalle: ' . $e->getMessage());
                $producto['stock_actual'] = null;
            }

            echo json_encode(['ok'=>true,'data'=>$producto]);
            break;

        case 'POST':
            $b = json_decode(file_get_contents('php://input'), true);
            $id = intval($b['id_producto'] ?? 0);
            if (!$id) { echo json_encode(['ok'=>false,'mensaje'=>'ID requerido']); break; }

            $pdo->beginTransaction();

            /* Actualizar descripción del producto base */
            /* Genero y momento de uso.

               Se comprueban contra una lista cerrada: son etiquetas
               que la ficha pinta con su icono y su color, y aceptar
               texto libre acabaria con "Unisex", "unisex" y "UNISEX"
               conviviendo, que es justo lo que impide agruparlos o
               filtrar por ellos mas adelante. Vacio significa sin
               especificar y no se muestra nada. */
            $generosOk  = ['hombre', 'mujer', 'unisex'];
            $momentosOk = ['dia', 'noche', 'ambos'];

            if (array_key_exists('genero', $b)) {
                $v = strtolower(trim((string) $b['genero']));
                $pdo->prepare("UPDATE tbl_productos SET genero=:g WHERE id_producto=:id")
                    ->execute([':g' => in_array($v, $generosOk, true) ? $v : null, ':id' => $id]);
            }
            if (array_key_exists('momento_uso', $b)) {
                $v = strtolower(trim((string) $b['momento_uso']));
                $pdo->prepare("UPDATE tbl_productos SET momento_uso=:m WHERE id_producto=:id")
                    ->execute([':m' => in_array($v, $momentosOk, true) ? $v : null, ':id' => $id]);
            }

            if (isset($b['descripcion'])) {
                $pdo->prepare("UPDATE tbl_productos SET descripcion=:d WHERE id_producto=:id")
                    ->execute([':d'=>$b['descripcion'],':id'=>$id]);
            }

            /* Imágenes adicionales */
            if (isset($b['imagenes'])) {
                $pdo->prepare("DELETE FROM tbl_producto_imagenes WHERE id_producto=:id")->execute([':id'=>$id]);
                $si = $pdo->prepare("INSERT INTO tbl_producto_imagenes (id_producto,imagen,orden) VALUES (:id,:img,:orden)");
                foreach ($b['imagenes'] as $orden => $img) {
                    if ($img) $si->execute([':id'=>$id,':img'=>$img,':orden'=>$orden]);
                }
            }

            /* Notas */
            if (isset($b['notas'])) {
                $pdo->prepare("DELETE FROM tbl_producto_notas WHERE id_producto=:id")->execute([':id'=>$id]);
                $sn = $pdo->prepare("INSERT INTO tbl_producto_notas (id_producto,tipo,nota) VALUES (:id,:tipo,:nota)");
                foreach (['salida','corazon','fondo'] as $tipo) {
                    foreach (($b['notas'][$tipo] ?? []) as $nota) {
                        if (trim($nota)) $sn->execute([':id'=>$id,':tipo'=>$tipo,':nota'=>trim($nota)]);
                    }
                }
            }

            /* Dupes */
            if (isset($b['dupes'])) {
                $pdo->prepare("DELETE FROM tbl_producto_dupes WHERE id_producto=:id")->execute([':id'=>$id]);
                $sd = $pdo->prepare("INSERT INTO tbl_producto_dupes (id_producto,nombre,marca,imagen,id_referencia) VALUES (:id,:n,:m,:img,:ref)");
                /* Para rellenar los datos de un dupe vinculado al catalogo
                   sin que haya que escribirlos a mano. */
                $buscar = $pdo->prepare("SELECT nombre, marca, imagen FROM tbl_productos WHERE id_producto = :id LIMIT 1");

                foreach ($b['dupes'] as $dupe) {
                    $ref    = !empty($dupe['id_referencia']) ? intval($dupe['id_referencia']) : null;
                    $nombre = trim((string) ($dupe['nombre'] ?? ''));
                    $marca  = trim((string) ($dupe['marca']  ?? ''));
                    $imagen = trim((string) ($dupe['imagen'] ?? ''));

                    /* Si esta vinculado, lo que falte se toma del producto
                       del catalogo.

                       Antes se exigia un nombre escrito a mano y, si no
                       lo habia, la linea se descartaba en silencio: el
                       administrador elegia el perfume del desplegable,
                       guardaba, el servidor contestaba "guardado
                       correctamente" y el dupe no aparecia por ninguna
                       parte. */
                    if ($ref !== null && ($nombre === '' || $marca === '' || $imagen === '')) {
                        $buscar->execute([':id' => $ref]);
                        if ($ref_prod = $buscar->fetch()) {
                            if ($nombre === '') $nombre = (string) $ref_prod['nombre'];
                            if ($marca  === '') $marca  = (string) $ref_prod['marca'];
                            if ($imagen === '') $imagen = (string) $ref_prod['imagen'];
                        }
                    }

                    /* Sin nombre y sin vinculo no hay nada que guardar */
                    if ($nombre === '') continue;

                    $sd->execute([':id'=>$id,':n'=>$nombre,':m'=>$marca,':img'=>$imagen,':ref'=>$ref]);
                }
            }

            $pdo->commit();
            echo json_encode(['ok'=>true,'mensaje'=>'Detalle guardado correctamente']);
            break;

        case 'DELETE':
            /* Eliminar rating */
            $id = intval($_GET['rating_id'] ?? 0);
            if (!$id) { echo json_encode(['ok'=>false,'mensaje'=>'ID requerido']); break; }
            $pdo->prepare("DELETE FROM tbl_producto_ratings WHERE id=:id")->execute([':id'=>$id]);
            echo json_encode(['ok'=>true,'mensaje'=>'Calificación eliminada']);
            break;

        default:
            http_response_code(405);
            echo json_encode(['ok'=>false,'mensaje'=>'Método no permitido']);
    }
} catch (PDOException $e) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    http_response_code(500);
    responderErrorServidor($e, basename(__FILE__));
}
require_once '../configuracion/CerrarConexion.php';
?>