<?php

require_once __DIR__ . '/consultas.php';

const ASIS_INTENTS = [
    'top_productos' => [
        'descripcion' => 'Productos mas vendidos o menos vendidos en un periodo, opcionalmente por dia de la semana o por categoria. La metrica decide el orden: "unidades" es por piezas movidas, "importe" es por dinero facturado. Responde a: que se vende mas, cual es mi producto estrella, top de ventas, best seller, que producto me deja mas dinero, que se vende menos, cual no sale, producto mas popular, que compran mas mis clientes.',
        'fn'     => 'asis_q_top_productos',
        'params' => [
            'orden'      => ['tipo' => 'enum', 'valores' => ['mas', 'menos'], 'default' => 'mas'],
            'periodo'    => ['tipo' => 'enum', 'valores' => ASIS_PERIODOS, 'default' => 'mes_actual'],
            'rango'      => ['tipo' => 'rango', 'default' => null],
            'dia_semana' => ['tipo' => 'dia', 'default' => null],
            'limite'     => ['tipo' => 'int', 'min' => 1, 'max' => 50, 'default' => 10],
            'categoria'  => ['tipo' => 'texto', 'max' => 60, 'default' => null],
            'metrica'    => ['tipo' => 'enum', 'valores' => ['unidades', 'importe'], 'default' => 'unidades'],
        ],
    ],
    'ventas_periodo' => [
        'descripcion' => 'Cuanto dinero se vendio en un periodo: importe total, numero de tickets y ticket promedio; puede comparar contra el periodo anterior. Responde a: cuanto vendi, cuanto facture, como voy este mes, como me fue, cuanto entro, cuantas ventas hice, ticket promedio, voy mejor que el mes pasado.',
        'fn'     => 'asis_q_ventas_periodo',
        'params' => [
            'periodo'           => ['tipo' => 'enum', 'valores' => ASIS_PERIODOS, 'default' => 'mes_actual'],
            'rango'             => ['tipo' => 'rango', 'default' => null],
            'comparar_anterior' => ['tipo' => 'bool', 'default' => false],
        ],
    ],
    'stock_bajo' => [
        'descripcion' => 'Productos con existencia baja: su stock esta en cero o por debajo del minimo configurado. Responde a: que esta agotado, que se acabo, que productos no tengo, sin existencia, sin inventario, que esta por acabarse, poco stock, stock bajo, que me falta, cuales estan en rojo. Si la pregunta pide ademas a quien comprarle o cuanto pedir, esa es resurtido_sugerido. Si pide los negativos (existencia menor a cero), esa es inventario_negativo.',
        'fn'     => 'asis_q_stock_bajo',
        'params' => ['limite' => ['tipo' => 'int', 'min' => 1, 'max' => 50, 'default' => 20]],
    ],
    'inventario_negativo' => [
        'descripcion' => 'Lista COMPLETA de productos con existencia NEGATIVA (stock menor a cero). Responde a: hazme una lista de los negativos, que productos estan en negativo, inventario negativo, existencias negativas, que se vendio sin tener, que tengo en menos, cuantos negativos tengo. No pongas limite salvo que la pregunta diga un numero (por ejemplo "los 10 mas negativos").',
        'fn'     => 'asis_q_inventario_negativo',
        'params' => ['limite' => ['tipo' => 'int', 'min' => 1, 'max' => ASIS_EXPORT_LISTA_MAX, 'default' => ASIS_EXPORT_LISTA_MAX]],
        // Al worker solo va esto: el costo unitario no sale de la maquina (§8).
        'narrar' => ['producto', 'categoria', 'stock'],
    ],
    'sin_movimiento' => [
        'descripcion' => 'Productos que NO tuvieron ninguna venta en el periodo, aunque tengan existencia. Responde a: que no se vende, que esta parado, mercancia muerta, producto estancado, que lleva sin venderse, que no ha salido, inventario que no rota.',
        'fn'     => 'asis_q_sin_movimiento',
        'params' => [
            'periodo' => ['tipo' => 'enum', 'valores' => ASIS_PERIODOS, 'default' => 'ultimos_30_dias'],
            'rango'   => ['tipo' => 'rango', 'default' => null],
            'limite'  => ['tipo' => 'int', 'min' => 1, 'max' => 50, 'default' => 20],
        ],
    ],
    'valor_inventario' => [
        'descripcion' => 'Cuanto vale todo el inventario que tengo ahora, valuado a costo y a precio de venta. Responde a: cuanto vale mi inventario, cuanto tengo invertido en mercancia, valor del almacen, cuanto dinero tengo en producto.',
        'fn'     => 'asis_q_valor_inventario',
        'params' => [],
    ],
    'mejores_clientes' => [
        'descripcion' => 'Clientes que mas compraron en el periodo, ordenados por importe. Responde a: quienes son mis mejores clientes, quien compra mas, mis clientes top, quien me deja mas dinero, clientes principales.',
        'fn'     => 'asis_q_mejores_clientes',
        'params' => [
            'periodo' => ['tipo' => 'enum', 'valores' => ASIS_PERIODOS, 'default' => 'mes_actual'],
            'rango'   => ['tipo' => 'rango', 'default' => null],
            'limite'  => ['tipo' => 'int', 'min' => 1, 'max' => 50, 'default' => 10],
        ],
    ],
    'quien_debe' => [
        'descripcion' => 'Clientes que tienen saldo pendiente de credito y cuanto deben cada uno. Responde a: quien me debe, cuanto me deben, cartera vencida, cuentas por cobrar, deudores, a quien le tengo que cobrar, quien no me ha pagado.',
        'fn'     => 'asis_q_quien_debe',
        'params' => ['limite' => ['tipo' => 'int', 'min' => 1, 'max' => 50, 'default' => 20]],
    ],
    'clientes_inactivos' => [
        'descripcion' => 'Clientes registrados que NO compraron nada en el periodo. Responde a: quien no ha vuelto, clientes perdidos, clientes inactivos, quien dejo de comprarme, a quien no he visto.',
        'fn'     => 'asis_q_clientes_inactivos',
        'params' => [
            'periodo' => ['tipo' => 'enum', 'valores' => ASIS_PERIODOS, 'default' => 'ultimos_30_dias'],
            'rango'   => ['tipo' => 'rango', 'default' => null],
            'limite'  => ['tipo' => 'int', 'min' => 1, 'max' => 50, 'default' => 20],
        ],
    ],
    'utilidad_periodo' => [
        'descripcion' => 'Cuanto se gano de verdad en un periodo: ingreso, costo de lo vendido, utilidad bruta y margen porcentual. Puede comparar contra el periodo anterior. Responde a: cuanto gane, cuanta utilidad tuve, cual es mi ganancia, cuanto me queda limpio, que margen manejo, estoy ganando o perdiendo.',
        'fn'     => 'asis_q_utilidad_periodo',
        'params' => [
            'periodo'           => ['tipo' => 'enum', 'valores' => ASIS_PERIODOS, 'default' => 'mes_actual'],
            'rango'             => ['tipo' => 'rango', 'default' => null],
            'comparar_anterior' => ['tipo' => 'bool', 'default' => false],
        ],
    ],
    'margen_por_producto' => [
        'descripcion' => 'Que productos dejan mas utilidad en el periodo, ordenados por ganancia y no por piezas. Responde a: que producto me deja mas ganancia, cual es mas rentable, donde gano mas, que me conviene vender, cual deja mejor margen.',
        'fn'     => 'asis_q_margen_por_producto',
        'params' => [
            'periodo'   => ['tipo' => 'enum', 'valores' => ASIS_PERIODOS, 'default' => 'mes_actual'],
            'rango'     => ['tipo' => 'rango', 'default' => null],
            'limite'    => ['tipo' => 'int', 'min' => 1, 'max' => 50, 'default' => 10],
            'categoria' => ['tipo' => 'texto', 'max' => 60, 'default' => null],
        ],
    ],
    'gastos_periodo' => [
        'descripcion' => 'Cuanto se gasto en un periodo. Cuenta el gasto del negocio: no incluye pagos de compras a proveedor ni reembolsos de devoluciones, que se miden aparte. Con agrupar=concepto (el default) desglosa por el concepto tal como el comerciante lo escribio al registrar el gasto, que es su propia forma de nombrarlo; con agrupar=categoria lo agrupa en cajones genericos (gasolina, renta, luz, comida, nomina, limpieza, otros); con agrupar=total da una sola cifra. Responde a: cuanto gaste, en que se me fue el dinero, cuales son mis gastos, cuanto sali, gastos del mes, en que gasto mas.',
        'fn'     => 'asis_q_gastos_periodo',
        'params' => [
            'periodo' => ['tipo' => 'enum', 'valores' => ASIS_PERIODOS, 'default' => 'mes_actual'],
            'rango'   => ['tipo' => 'rango', 'default' => null],
            'agrupar' => ['tipo' => 'enum', 'valores' => ['concepto', 'categoria', 'total'], 'default' => 'concepto'],
        ],
    ],
    'compras_de_producto' => [
        'descripcion' => 'En que compras entro un producto: numero o folio de la compra, fecha, proveedor, cantidad y costo al que se compro. Se busca por nombre o por codigo, completo o en parte. Responde a: en que compra esta tal producto, dame el numero de compra donde viene, donde esta la compra de este producto, cuando compre esto, a quien se lo compre, de que proveedor vino, en que factura entro, historial de compras de un producto, cuanto me costo la ultima vez que lo compre. Es la unica consulta que busca UN producto concreto en vez de resumir un periodo.',
        'modulo' => 'compras',
        'fn'     => 'asis_q_compras_de_producto',
        'params' => [
            'producto' => ['tipo' => 'texto', 'max' => 60, 'default' => null],
            'limite'   => ['tipo' => 'int', 'min' => 1, 'max' => 50, 'default' => 20],
        ],
    ],
    'deuda_proveedores' => [
        'descripcion' => 'Cuanto se le debe a cada proveedor por compras a credito y si ya vencio. Responde a: cuanto debo, a quien le debo, cuentas por pagar, deuda con proveedores, que facturas tengo pendientes, que se me vencio.',
        'fn'     => 'asis_q_deuda_proveedores',
        'modulo' => 'compras',
        'params' => ['limite' => ['tipo' => 'int', 'min' => 1, 'max' => 50, 'default' => 20]],
    ],
    'dinero_en_caja' => [
        'descripcion' => 'Cuanto efectivo deberia haber en la caja ahora mismo: fondo inicial, cobros en efectivo aun no rendidos, abonos y salidas. Es dinero contante, no ventas a credito ni apartados sin cobrar. Responde a: cuanto hay en caja, cuanto efectivo tengo, cuanto deberia tener, cuanto llevo hoy en caja, como va la caja.',
        'fn'     => 'asis_q_dinero_en_caja',
        'params' => [],
    ],
    'ventas_por_forma_pago' => [
        'descripcion' => 'Desglose del dinero por forma de pago en un periodo: efectivo, tarjeta, transferencia, credito. Con base=caja dice cuanto ENTRO de verdad (cobros de mostrador mas abonos de credito y de apartado, cada uno con el metodo con que se cobro); usala para: cuanto cobre, cuanto entro en efectivo, cuanto me pagaron con tarjeta, cuanto dinero recibi. Con base=devengado dice como se pactaron las ventas del periodo, incluye el bucket credito y suma igual que el total vendido; usala para: como me pagan mis clientes, cuanto vendi a credito, que tanto es tarjeta, reparto de formas de pago.',
        'fn'     => 'asis_q_ventas_por_forma_pago',
        'params' => [
            'periodo' => ['tipo' => 'enum', 'valores' => ASIS_PERIODOS, 'default' => 'mes_actual'],
            'rango'   => ['tipo' => 'rango', 'default' => null],
            'base'    => ['tipo' => 'enum', 'valores' => ['caja', 'devengado'], 'default' => 'caja'],
        ],
    ],
    'ventas_por_dia' => [
        'descripcion' => 'Como se reparten las ventas por dia. Con agrupar=dia_semana compara lunes contra martes contra sabado y dice que dia de la semana vende mas y cual menos; con agrupar=fecha da los dias concretos de mayor venta. Responde a: que dia vendo mas, cual es mi mejor dia, que dia es mas alto en ventas, que dia se vende menos, mi peor dia, que dia conviene abrir mas temprano, como se reparte la semana, cual fue el dia mas alto, mis mejores dias del mes, en que dias hay mas movimiento.',
        'fn'     => 'asis_q_ventas_por_dia',
        'params' => [
            'periodo' => ['tipo' => 'enum', 'valores' => ASIS_PERIODOS, 'default' => 'ultimos_30_dias'],
            'rango'   => ['tipo' => 'rango', 'default' => null],
            'agrupar' => ['tipo' => 'enum', 'valores' => ['dia_semana', 'fecha'], 'default' => 'dia_semana'],
            'limite'  => ['tipo' => 'int', 'min' => 1, 'max' => 50, 'default' => 10],
        ],
    ],
    'ventas_por_vendedor' => [
        'descripcion' => 'Cuanto vendio cada empleado en un periodo, con su numero de tickets y su ticket promedio. Responde a: quien vendio mas, cual empleado vende mejor, ventas por vendedor, quien atendio mas, como va mi equipo.',
        'fn'     => 'asis_q_ventas_por_vendedor',
        'params' => [
            'periodo' => ['tipo' => 'enum', 'valores' => ASIS_PERIODOS, 'default' => 'mes_actual'],
            'rango'   => ['tipo' => 'rango', 'default' => null],
            'limite'  => ['tipo' => 'int', 'min' => 1, 'max' => 50, 'default' => 10],
        ],
    ],
    'apartados_pendientes' => [
        'descripcion' => 'Apartados que todavia tienen saldo por cobrar, con su fecha de vencimiento. Responde a: que apartados me deben, cuanto me falta cobrar de apartados, quien tiene apartado pendiente, apartados por vencer, quien no ha liquidado.',
        'fn'     => 'asis_q_apartados_pendientes',
        'params' => ['limite' => ['tipo' => 'int', 'min' => 1, 'max' => 50, 'default' => 20]],
    ],
    'productos_por_caducar' => [
        'descripcion' => 'Productos y lotes cuya fecha de caducidad esta proxima o ya paso, y cuanta existencia queda. Responde a: que se me va a caducar, que esta por vencer, caducidades proximas, que producto se echa a perder, que tengo que sacar primero.',
        'fn'     => 'asis_q_productos_por_caducar',
        'modulo' => 'inventario',
        'params' => [
            'dias'   => ['tipo' => 'int', 'min' => 1, 'max' => 365, 'default' => 30],
            'limite' => ['tipo' => 'int', 'min' => 1, 'max' => 50, 'default' => 20],
        ],
    ],
    'resurtido_sugerido' => [
        'descripcion' => 'Lista de que hay que resurtir: productos agotados o bajo su minimo que SI se venden, agrupados por el proveedor que los surte, con cuanto pedir de cada uno. Responde a: que tengo que pedir, que le compro a cada proveedor, lista de resurtido, que me falta y quien me lo vende, arma mi pedido, que reordeno, productos agotados que mas se venden.',
        'fn'     => 'asis_q_resurtido_sugerido',
        'params' => [
            'periodo'       => ['tipo' => 'enum', 'valores' => ASIS_PERIODOS, 'default' => 'ultimos_30_dias'],
            'rango'         => ['tipo' => 'rango', 'default' => null],
            'limite'        => ['tipo' => 'int', 'min' => 1, 'max' => 50, 'default' => 30],
            'solo_agotados' => ['tipo' => 'bool', 'default' => false],
        ],
    ],
];

function asis_error(string $msg): array
{
    return ['ok' => false, 'params' => [], 'error' => $msg];
}

function asis_validar(mixed $intent, array $params): array
{
    if (!is_string($intent) || !isset(ASIS_INTENTS[$intent])) {
        return asis_error('No reconozco esa consulta.');
    }
    $spec = ASIS_INTENTS[$intent]['params'];

    foreach (array_keys($params) as $k) {
        if (!isset($spec[$k])) {
            return asis_error("El parametro '{$k}' no aplica a esta consulta.");
        }
    }

    $out = [];
    foreach ($spec as $nombre => $regla) {
        if (!array_key_exists($nombre, $params) || $params[$nombre] === null || $params[$nombre] === '') {
            $out[$nombre] = $regla['default'];
            continue;
        }
        $v = $params[$nombre];

        switch ($regla['tipo']) {
            case 'enum':
                if (!is_string($v) || !in_array($v, $regla['valores'], true)) {
                    return asis_error("Valor no permitido para '{$nombre}'.");
                }
                $out[$nombre] = $v;
                break;

            case 'dia':
                if (!is_string($v) || asis_dia_indice($v) === null) {
                    return asis_error("No reconozco el dia '{$nombre}'.");
                }
                $out[$nombre] = $v;
                break;

            case 'int':
                if (!is_int($v) && !(is_string($v) && preg_match('/^\d+$/', $v))) {
                    return asis_error("'{$nombre}' debe ser un numero entero.");
                }
                $n = (int) $v;
                if ($n < $regla['min'] || $n > $regla['max']) {
                    return asis_error("'{$nombre}' debe estar entre {$regla['min']} y {$regla['max']}.");
                }
                $out[$nombre] = $n;
                break;

            case 'bool':
                if (!is_bool($v)) {
                    return asis_error("'{$nombre}' debe ser verdadero o falso.");
                }
                $out[$nombre] = $v;
                break;

            case 'rango':
                if (!is_array($v)) {
                    return asis_error("'{$nombre}' debe traer desde y hasta.");
                }
                $partes = asis_rango_partes($v);
                if ($partes === null) {
                    return asis_error('No pude usar esas fechas. Reviso hasta un año a la vez, en formato dia/mes/año.');
                }
                $now = $GLOBALS['__asis_now'] ?? null;
                $hoy = asis_hoy('', $now);
                if (strcmp($partes['hasta'], $hoy) > 0) {
                    return asis_error('Todavia no tengo datos de fechas que no han llegado.');
                }
                $out[$nombre] = ['desde' => $partes['desde'], 'hasta' => $partes['hasta']];
                break;

            default:
                if (!is_string($v) || mb_strlen($v) > $regla['max']) {
                    return asis_error("'{$nombre}' no es un texto valido.");
                }
                $out[$nombre] = $v;
                break;
        }
    }
    return ['ok' => true, 'params' => $out, 'error' => null];
}

function asis_intents_disponibles(PDO $conn): array
{
    $out = [];
    foreach (ASIS_INTENTS as $key => $spec) {
        $mod = $spec['modulo'] ?? null;
        if ($mod !== null && function_exists('modulo_habilitado') && !modulo_habilitado($conn, $mod)) {
            continue;
        }
        $out[$key] = $spec;
    }
    return $out;
}

function asis_ejecutar(PDO $conn, string $intent, array $params): array
{
    $disp = asis_intents_disponibles($conn);
    if (!isset($disp[$intent])) {
        throw new InvalidArgumentException('intent fuera del catalogo');
    }
    $fn = $disp[$intent]['fn'];
    return $fn($conn, $params);
}

function asis_catalogo_para_llm(PDO $conn): array
{
    $out = [];
    foreach (asis_intents_disponibles($conn) as $key => $spec) {
        $params = [];
        foreach ($spec['params'] as $nombre => $regla) {
            $params[$nombre] = match ($regla['tipo']) {
                'enum'  => ['valores' => $regla['valores']],
                'dia'   => ['valores' => array_keys(ASIS_DIAS_SEMANA)],
                'int'   => ['rango' => [$regla['min'], $regla['max']]],
                'bool'  => ['valores' => [true, false]],
                'rango' => ['formato' => 'YYYY-MM-DD', 'campos' => ['desde', 'hasta']],
                default => ['texto_libre' => true],
            };
        }
        $out[] = ['key' => $key, 'descripcion' => $spec['descripcion'], 'params' => (object) $params];
    }
    return $out;
}
