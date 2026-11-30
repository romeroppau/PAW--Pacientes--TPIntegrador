<?php

// Acceso a la base de las consultas, sus ítems y su factura. Todas las consultas SQL usan parámetros.
// Los nombres de tabla y columna salen de TIPOS, nunca del pedido.
class ConsultaRepositorio
{
    // Tope de la cantidad de un mismo insumo o producto en una consulta (sumando todas las veces que se agregó).
    public const CANTIDAD_MAXIMA = 100000;

    private const TIPOS = [
        'insumos' => [
            'item' => 'item_insumo_consulta', 'catalogo' => 'insumo',
            'columna' => 'insumo_id', 'precio' => 'costo_unitario', 'origen' => 'costo',
            // Solo en la consulta abierta (detalle): qué aplicación del calendario es el insumo
            // (migración 025) y su stock, para avisar si falta. La factura y el historial no los llevan.
            'extra' => ', c.aplicacion, c.stock'
        ],
        'productos' => [
            'item' => 'item_producto_consulta', 'catalogo' => 'producto',
            'columna' => 'producto_id', 'precio' => 'precio_unitario', 'origen' => 'precio',
            'extra' => ''
        ]
    ];

    public function __construct(private PDO $db)
    {
    }

    // Crea la consulta de un turno PROGRAMADO y lo pasa a EN_ATENCION, en una sola transacción.
    // El valor de la consulta es el que guardó el turno al sacarse (precio base con el descuento de su
    // franja, migración 020) y no se edita. Un turno de antes de la migración no lo tiene: usa
    // $precioBase (el de la configuración de hoy), sin descuento.
    // Devuelve ['estado' => 'ok', 'id' => n], 'turno_inexistente' o 'no_programado'.
    // $hoy: con la fecha de hoy, solo si el turno es de hoy (si no, 'otro_dia' con el mensaje); null para la
    // urgencia, que puede ser de un día anterior (UrgenciaControlador).
    public function iniciarAtencion(int $turnoId, float $precioBase, ?string $hoy = null): array
    {
        return $this->enTransaccion(function () use ($turnoId, $precioBase, $hoy): array {
            $turno = $this->fila('SELECT fecha, estado, precio_consulta, descuento FROM turno WHERE id = ? FOR UPDATE', [$turnoId]);

            if ($turno === null) {
                return ['estado' => 'turno_inexistente'];
            }

            if ($turno['estado'] !== 'PROGRAMADO') {
                return ['estado' => 'no_programado'];
            }

            $error = $hoy === null ? null : ValidadorConsulta::errorDeAtencion((string) $turno['fecha'], $hoy);
            if ($error !== null) {
                return ['estado' => 'otro_dia', 'mensaje' => $error];
            }

            $valor = $turno['precio_consulta'] === null
                ? PrecioTurno::conDescuento($precioBase, null)
                : PrecioTurno::conDescuento((float) $turno['precio_consulta'], $turno['descuento'] === null ? null : (int) $turno['descuento']);
            $this->ejecutar('INSERT INTO consulta (turno_id, valor_base) VALUES (?, ?)', [$turnoId, number_format($valor, 2, '.', '')]);
            $id = (int) $this->db->lastInsertId();
            $this->ejecutar("UPDATE turno SET estado = 'EN_ATENCION' WHERE id = ?", [$turnoId]);

            return ['estado' => 'ok', 'id' => $id];
        });
    }

    public function estado(int $id): ?string
    {
        return $this->valor('SELECT estado FROM consulta WHERE id = ?', [$id]);
    }

    // La consulta con sus ítems y el total calculado, o null si no existe.
    public function detalle(int $id): ?array
    {
        $consulta = $this->fila(
            'SELECT c.id, c.turno_id, c.diagnostico, c.observaciones, c.valor_base, c.estado,
                    c.finalizada_en, t.mascota_id, t.motivo, t.precio_consulta AS precio_lista, t.descuento
             FROM consulta c JOIN turno t ON t.id = c.turno_id
             WHERE c.id = ?',
            [$id]
        );

        if ($consulta === null) {
            return null;
        }

        // Si el turno tenía descuento (franja promocionada): el precio sin descuento y el porcentaje.
        $consulta['descuento'] = $consulta['descuento'] === null ? null : (int) $consulta['descuento'];
        if ($consulta['descuento'] === null) {
            $consulta['precio_lista'] = null;
        }

        $consulta['insumos'] = $this->items($id, 'insumos', true);
        $consulta['productos'] = $this->items($id, 'productos', true);

        // Todos los motivos del turno (migración 026) y lo que se da del calendario (vacunas y
        // desparasitaciones), cada uno con los insumos que sirven para darlo (con su stock), para que la
        // veterinaria cargue uno. Sin cargarlos no se finaliza.
        $consulta['motivos'] = MotivosTurno::deTurnos($this->db, [(int) $consulta['turno_id'] => $consulta['motivo']])[(int) $consulta['turno_id']];
        $consulta['eventos_sanitarios'] = array_map(fn (array $evento): array => $evento + [
            'insumos' => array_map(fn (array $i): array => ['id' => (int) $i['id'], 'nombre' => $i['nombre'], 'stock' => (int) $i['stock']], $this->filas(
                'SELECT id, nombre, stock FROM insumo WHERE aplicacion = ? AND activo = 1 ORDER BY stock DESC, nombre',
                [$evento['aplicacion']]
            )),
        ], MotivosTurno::eventos($consulta['motivos']));
        $consulta['total'] = FacturaConsulta::calcular(
            $consulta['valor_base'],
            $consulta['insumos'],
            $consulta['productos']
        )['total'];

        return $consulta;
    }

    // Ítems de la consulta. $tipo: 'insumos' o 'productos'. $conExtra: con la aplicación y el stock de
    // cada insumo (solo para la veterinaria, en la consulta).
    public function items(int $consultaId, string $tipo, bool $conExtra = false): array
    {
        $t = self::TIPOS[$tipo];
        $extra = $conExtra ? $t['extra'] : '';

        return $this->filas(
            "SELECT i.id, i.{$t['columna']}, c.nombre, i.cantidad, i.{$t['precio']}{$extra}
             FROM {$t['item']} i JOIN {$t['catalogo']} c ON c.id = i.{$t['columna']}
             WHERE i.consulta_id = ? ORDER BY i.id",
            [$consultaId]
        );
    }

    // Cambia solo los campos presentes en $cambios (diagnostico, observaciones, valor_base).
    public function actualizar(int $id, array $cambios): void
    {
        $sets = [];
        $parametros = [];

        foreach (['diagnostico', 'observaciones', 'valor_base'] as $campo) {
            if (array_key_exists($campo, $cambios)) {
                $sets[] = "$campo = ?";
                $parametros[] = $cambios[$campo];
            }
        }

        if ($sets === []) {
            return;
        }

        $parametros[] = $id;
        $this->ejecutar(
            'UPDATE consulta SET ' . implode(', ', $sets) . " WHERE id = ? AND estado = 'ABIERTA'",
            $parametros
        );
    }

    // Agrega un insumo o producto; si ya estaba, suma la cantidad. Copia el costo o precio de ese momento.
    // Devuelve 'ok', 'consulta_inexistente', 'finalizada', 'item_inexistente' o 'supera_maximo'.
    public function agregarItem(int $consultaId, string $tipo, int $itemId, int $cantidad): string
    {
        $t = self::TIPOS[$tipo];

        return $this->enTransaccion(function () use ($consultaId, $t, $itemId, $cantidad): string {
            $estado = $this->valor('SELECT estado FROM consulta WHERE id = ? FOR UPDATE', [$consultaId]);

            if ($estado === null) {
                return 'consulta_inexistente';
            }

            if ($estado !== 'ABIERTA') {
                return 'finalizada';
            }

            $precio = $this->valor(
                "SELECT {$t['origen']} FROM {$t['catalogo']} WHERE id = ? AND activo = 1",
                [$itemId]
            );

            if ($precio === null) {
                return 'item_inexistente';
            }

            // El tope cuenta lo que ya había de este ítem en la consulta: agregarlo de nuevo suma,
            // y el total tampoco puede pasar el máximo. La consulta está bloqueada (FOR UPDATE arriba),
            // así que dos pedidos al mismo tiempo no pueden pasarlo entre los dos.
            $yaHay = (int) $this->valor(
                "SELECT cantidad FROM {$t['item']} WHERE consulta_id = ? AND {$t['columna']} = ?",
                [$consultaId, $itemId]
            );

            if ($yaHay + $cantidad > self::CANTIDAD_MAXIMA) {
                return 'supera_maximo';
            }

            $this->ejecutar(
                "INSERT INTO {$t['item']} (consulta_id, {$t['columna']}, cantidad, {$t['precio']})
                 VALUES (?, ?, ?, ?)
                 ON DUPLICATE KEY UPDATE cantidad = cantidad + VALUES(cantidad)",
                [$consultaId, $itemId, $cantidad, $precio]
            );

            return 'ok';
        });
    }

    // Quita un ítem de una consulta abierta. Mismos resultados que agregarItem.
    public function quitarItem(int $consultaId, string $tipo, int $itemId): string
    {
        $t = self::TIPOS[$tipo];

        return $this->enTransaccion(function () use ($consultaId, $t, $itemId): string {
            $estado = $this->valor('SELECT estado FROM consulta WHERE id = ? FOR UPDATE', [$consultaId]);

            if ($estado === null) {
                return 'consulta_inexistente';
            }

            if ($estado !== 'ABIERTA') {
                return 'finalizada';
            }

            $borradas = $this->ejecutar(
                "DELETE FROM {$t['item']} WHERE id = ? AND consulta_id = ?",
                [$itemId, $consultaId]
            );

            return $borradas > 0 ? 'ok' : 'item_inexistente';
        });
    }

    // Cierra la consulta en una transacción: factura, consulta FINALIZADA, turno ATENDIDO y, si el turno
    // era para algo del calendario (vacuna o desparasitación), queda dado en el calendario.
    // Devuelve la factura, o null si la consulta no existe o ya estaba finalizada.
    public function finalizar(int $consultaId): ?array
    {
        return $this->enTransaccion(function () use ($consultaId): ?array {
            $consulta = $this->fila(
                'SELECT c.valor_base, c.estado, c.turno_id, t.motivo, t.mascota_id
                 FROM consulta c JOIN turno t ON t.id = c.turno_id
                 WHERE c.id = ? FOR UPDATE',
                [$consultaId]
            );

            if ($consulta === null || $consulta['estado'] !== 'ABIERTA') {
                return null;
            }

            $importes = FacturaConsulta::calcular(
                $consulta['valor_base'],
                $this->items($consultaId, 'insumos'),
                $this->items($consultaId, 'productos')
            );

            // La hora sale de PHP (hora de Argentina, ver index.php): NOW() de MySQL está en UTC.
            $ahora = date('Y-m-d H:i:s');

            // El número definitivo usa el id de la factura, que se conoce recién después del INSERT.
            $this->ejecutar(
                'INSERT INTO factura_consulta
                   (numero, consulta_id, subtotal_base, subtotal_insumos, subtotal_productos, total, fecha)
                 VALUES (?, ?, ?, ?, ?, ?, ?)',
                [
                    'C-TMP-' . $consultaId, $consultaId, $importes['subtotal_base'],
                    $importes['subtotal_insumos'], $importes['subtotal_productos'], $importes['total'], $ahora
                ]
            );
            $facturaId = (int) $this->db->lastInsertId();
            $this->ejecutar(
                'UPDATE factura_consulta SET numero = ? WHERE id = ?',
                [FacturaConsulta::numero($facturaId), $facturaId]
            );

            $this->ejecutar(
                "UPDATE consulta SET estado = 'FINALIZADA', finalizada_en = ?
                 WHERE id = ? AND estado = 'ABIERTA'",
                [$ahora, $consultaId]
            );
            $this->ejecutar("UPDATE turno SET estado = 'ATENDIDO' WHERE id = ?", [$consulta['turno_id']]);

            // Se marca en el calendario lo que se dio: los eventos de los motivos del turno (migración 026)
            // o, en un turno de vacunación de antes, la vacuna sin dar más vieja de la mascota.
            // marcarAplicado() no abre otra transacción: si algo falla, se deshace todo junto con la factura.
            $calendario = new CalendarioSanitario($this->db);
            $turnoId = (int) $consulta['turno_id'];
            $eventos = array_column(MotivosTurno::eventos(MotivosTurno::deTurnos($this->db, [$turnoId => $consulta['motivo']])[$turnoId]), 'id');
            if ($eventos === [] && $consulta['motivo'] === 'VACUNACION') {
                $eventos = array_filter([$calendario->vacunaPendiente((int) $consulta['mascota_id'])]);
            }

            foreach ($eventos as $eventoId) {
                $calendario->marcarAplicado((int) $eventoId, $consultaId);
            }

            return $this->factura($consultaId);
        });
    }

    public function factura(int $consultaId): ?array
    {
        return $this->fila(
            "SELECT numero, subtotal_base, subtotal_insumos, subtotal_productos, total, estado, fecha,
                    medio_pago, DATE_FORMAT(pagada_en, '%Y-%m-%d %H:%i:%s') AS pagada_en
             FROM factura_consulta WHERE consulta_id = ?",
            [$consultaId]
        );
    }

    // La veterinaria registra el pago de la factura (migración 030): queda PAGADA con el medio, cuándo
    // y quién. Solo si estaba pendiente: dos clics a la vez no la marcan dos veces (el UPDATE es
    // condicional). Devuelve 'pagada', 'ya_pagada' o 'no_existe'.
    public function marcarPagada(int $consultaId, string $medio, int $usuarioId, string $ahora): string
    {
        $cambiadas = $this->ejecutar(
            "UPDATE factura_consulta SET estado = 'PAGADA', medio_pago = ?, pagada_en = ?, pagada_por = ?
             WHERE consulta_id = ? AND estado = 'PENDIENTE_PAGO'",
            [$medio, $ahora, $usuarioId, $consultaId]
        );

        if ($cambiadas === 1) {
            return 'pagada';
        }

        return $this->factura($consultaId) === null ? 'no_existe' : 'ya_pagada';
    }

    // La factura con lo que hace falta para mostrarla: la consulta (fecha del turno, diagnóstico y
    // valor base), la mascota, el dueño y los ítems. null si la consulta no existe o no está finalizada.
    public function facturaConDetalle(int $consultaId): ?array
    {
        $factura = $this->factura($consultaId);
        if ($factura === null) {
            return null;
        }

        $datos = $this->fila(
            'SELECT c.id, c.turno_id, c.diagnostico, c.valor_base, t.fecha, t.hora, t.motivo, t.precio_consulta, t.descuento,
                    m.id AS mascota_id, m.nombre AS mascota, u.id AS cliente_id, u.nombre AS cliente
             FROM consulta c
             JOIN turno t ON t.id = c.turno_id
             JOIN mascota m ON m.id = t.mascota_id
             JOIN usuario u ON u.id = m.duenio_id
             WHERE c.id = ?',
            [$consultaId]
        );

        $factura['consulta'] = [
            'id' => (int) $datos['id'],
            'fecha' => $datos['fecha'],
            'hora' => substr((string) $datos['hora'], 0, 5),
            'motivo' => $datos['motivo'],
            'motivos' => MotivosTurno::deTurnos($this->db, [(int) $datos['turno_id'] => $datos['motivo']])[(int) $datos['turno_id']],
            'diagnostico' => $datos['diagnostico'],
            'valor_base' => $datos['valor_base'],
            // Si el turno tenía descuento (franja promocionada): el precio sin descuento y el porcentaje.
            'precio_lista' => $datos['descuento'] === null ? null : $datos['precio_consulta'],
            'descuento' => $datos['descuento'] === null ? null : (int) $datos['descuento'],
            'insumos' => $this->items($consultaId, 'insumos'),
            'productos' => $this->items($consultaId, 'productos'),
        ];
        $factura['mascota'] = ['id' => (int) $datos['mascota_id'], 'nombre' => $datos['mascota']];
        $factura['cliente'] = ['id' => (int) $datos['cliente_id'], 'nombre' => $datos['cliente']];

        return $factura;
    }

    // Id del dueño de la mascota, o null si la mascota no existe.
    public function duenioDeMascota(int $mascotaId): ?int
    {
        $duenio = $this->valor('SELECT duenio_id FROM mascota WHERE id = ?', [$mascotaId]);

        return $duenio === null ? null : (int) $duenio;
    }

    // Consultas finalizadas de una mascota, de la más reciente a la más antigua (hasta 50).
    public function historial(int $mascotaId): array
    {
        $consultas = $this->filas(
            // motivo (25/11): el principal del turno, y motivos (migración 026): todos, para que el dueño
            // vea, por ejemplo, que tuvo el chequeo de adopción y la antirrábica ese día.
            "SELECT c.id, c.turno_id, t.motivo, c.diagnostico, c.observaciones, c.valor_base, c.finalizada_en, t.fecha
             FROM consulta c JOIN turno t ON t.id = c.turno_id
             WHERE t.mascota_id = ? AND c.estado = 'FINALIZADA'
             ORDER BY c.finalizada_en DESC, c.id DESC LIMIT 50",
            [$mascotaId]
        );

        $motivos = MotivosTurno::deTurnos($this->db, array_column($consultas, 'motivo', 'turno_id'));
        foreach ($consultas as &$consulta) {
            $consulta['motivos'] = $motivos[(int) $consulta['turno_id']];
            unset($consulta['turno_id']);
            $consulta['insumos'] = $this->items($consulta['id'], 'insumos');
            $consulta['productos'] = $this->items($consulta['id'], 'productos');
            $consulta['factura'] = $this->factura($consulta['id']);
        }

        return $consultas;
    }

    // Pacientes atendidos (la veterinaria, "Historial clínico"): las mascotas con al menos una consulta
    // finalizada, la de la consulta más reciente primero. $buscar filtra por el nombre de la mascota o
    // del dueño. Devuelve [filas de la página, hay_mas]. Cada fila: la mascota, su dueño, cuántas
    // consultas tuvo y la fecha y el diagnóstico de la última.
    public function pacientesAtendidos(?string $buscar, int $pagina, int $porPagina): array
    {
        $where = "c.estado = 'FINALIZADA'";
        $parametros = [];
        if ($buscar !== null) {
            // % y _ son comodines de LIKE: se escapan para buscarlos como texto.
            $patron = '%' . addcslashes($buscar, '%_\\') . '%';
            $where .= ' AND (m.nombre LIKE ? OR d.nombre LIKE ?)';
            $parametros = [$patron, $patron];
        }

        // Se pide uno de más para saber si hay otra página. LIMIT y OFFSET son enteros calculados acá.
        $limite = $porPagina + 1;
        $desde = ($pagina - 1) * $porPagina;
        $filas = $this->filas(
            "SELECT m.id, m.nombre, m.especie, m.raza, m.activo, d.id AS duenio_id, d.nombre AS duenio_nombre,
                    COUNT(*) AS consultas, MAX(c.finalizada_en) AS ultima
             FROM consulta c
             JOIN turno t ON t.id = c.turno_id
             JOIN mascota m ON m.id = t.mascota_id
             JOIN usuario d ON d.id = m.duenio_id
             WHERE $where
             GROUP BY m.id, m.nombre, m.especie, m.raza, m.activo, d.id, d.nombre
             ORDER BY ultima DESC, m.id DESC
             LIMIT $limite OFFSET $desde",
            $parametros
        );
        $hayMas = count($filas) > $porPagina;
        $filas = array_slice($filas, 0, $porPagina);

        // El diagnóstico de la última consulta de cada una (una sola consulta para toda la página).
        $diagnosticos = [];
        if ($filas !== []) {
            $ids = array_map(fn (array $f): int => (int) $f['id'], $filas);
            $marcas = implode(', ', array_fill(0, count($ids), '?'));
            foreach ($this->filas(
                "SELECT t.mascota_id, c.diagnostico FROM consulta c JOIN turno t ON t.id = c.turno_id
                 WHERE c.estado = 'FINALIZADA' AND t.mascota_id IN ($marcas)
                 ORDER BY c.finalizada_en DESC, c.id DESC",
                $ids
            ) as $f) {
                $diagnosticos[(int) $f['mascota_id']] ??= $f['diagnostico'];
            }
        }

        return [array_map(fn (array $f): array => [
            'mascota' => [
                'id' => (int) $f['id'],
                'nombre' => $f['nombre'],
                'especie' => $f['especie'],
                'raza' => $f['raza'],
                'activo' => (bool) $f['activo'],
            ],
            'duenio' => ['id' => (int) $f['duenio_id'], 'nombre' => $f['duenio_nombre']],
            'consultas' => (int) $f['consultas'],
            'ultima_consulta' => [
                'fecha' => substr((string) $f['ultima'], 0, 10),
                'diagnostico' => $diagnosticos[(int) $f['id']] ?? null,
            ],
        ], $filas), $hayMas];
    }

    // ---------- Ayudas ----------

    // Ejecuta la acción dentro de una transacción: confirma si termina bien y deshace si lanza un error.
    private function enTransaccion(callable $accion): mixed
    {
        $this->db->beginTransaction();

        try {
            $resultado = $accion();
            $this->db->commit();

            return $resultado;
        } catch (Throwable $error) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }

            throw $error;
        }
    }

    // Ejecuta una sentencia y devuelve las filas afectadas.
    private function ejecutar(string $sql, array $parametros): int
    {
        $sentencia = $this->db->prepare($sql);
        $sentencia->execute($parametros);

        return $sentencia->rowCount();
    }

    private function filas(string $sql, array $parametros): array
    {
        $sentencia = $this->db->prepare($sql);
        $sentencia->execute($parametros);

        return $sentencia->fetchAll();
    }

    private function fila(string $sql, array $parametros): ?array
    {
        $filas = $this->filas($sql, $parametros);

        return $filas[0] ?? null;
    }

    // Primera columna de la primera fila, o null si no hay filas.
    private function valor(string $sql, array $parametros): mixed
    {
        $sentencia = $this->db->prepare($sql);
        $sentencia->execute($parametros);
        $valor = $sentencia->fetchColumn();

        return $valor === false ? null : $valor;
    }
}