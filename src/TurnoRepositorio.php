<?php

// Acceso a la base de los turnos: la agenda del veterinario, los turnos del cliente y el cambio de estado.
// Todas las consultas SQL usan parámetros.
class TurnoRepositorio
{
    // Cada turno con su mascota, el dueño, el veterinario y la consulta (si ya se inició la atención).
    private const SELECT_TURNO =
        "SELECT t.id, t.fecha, TIME_FORMAT(t.hora, '%H:%i') AS hora, t.motivo, t.estado,
                t.precio_consulta, t.descuento,
                m.id AS mascota_id, m.nombre AS mascota_nombre, m.especie,
                d.id AS duenio_id, d.nombre AS duenio_nombre, d.telefono AS duenio_telefono,
                v.id AS veterinario_id, v.nombre AS veterinario_nombre,
                c.id AS consulta_id
         FROM turno t
         JOIN mascota m ON m.id = t.mascota_id
         JOIN usuario d ON d.id = m.duenio_id
         JOIN usuario v ON v.id = t.veterinario_id
         LEFT JOIN consulta c ON c.turno_id = t.id";

    public function __construct(private PDO $db)
    {
    }

    // Todos los turnos de un día, en cualquier estado, ordenados por hora.
    public function agenda(string $fecha): array
    {
        return $this->turnos(self::SELECT_TURNO . ' WHERE t.fecha = ? ORDER BY t.hora, t.id', [$fecha]);
    }

    // Los turnos de las mascotas de un cliente desde una fecha en adelante (hasta 100).
    public function delCliente(int $clienteId, string $desde): array
    {
        return $this->turnos(
            self::SELECT_TURNO . ' WHERE m.duenio_id = ? AND t.fecha >= ? ORDER BY t.fecha, t.hora, t.id LIMIT 100',
            [$clienteId, $desde]
        );
    }

    // Un turno, o null si no existe.
    public function detalle(int $id): ?array
    {
        return $this->turnos(self::SELECT_TURNO . ' WHERE t.id = ?', [$id])[0] ?? null;
    }

    // La adopción que tiene este turno como chequeo (27/11): {adoptante_id, adoptante}, o null si el
    // turno no está asignado a ninguna adopción en curso. Lee la tabla adopcion (SELECT, permisos de
    // la migración 007). Si no se puede leer, null: el aviso sale como el de cualquier turno.
    public function adopcionDelChequeo(int $turnoId): ?array
    {
        try {
            $consulta = $this->db->prepare(
                "SELECT a.adoptante_id, u.nombre AS adoptante
                 FROM adopcion a JOIN usuario u ON u.id = a.adoptante_id
                 WHERE a.turno_chequeo_id = ? AND a.estado = 'CHEQUEO_PENDIENTE'"
            );
            $consulta->execute([$turnoId]);
            $fila = $consulta->fetch();
        } catch (PDOException $error) {
            Logger::error('Pacientes: no se pudo leer la adopción del chequeo ' . $turnoId . ': ' . $error->getMessage());
            return null;
        }

        return $fila === false ? null : ['adoptante_id' => (int) $fila['adoptante_id'], 'adoptante' => $fila['adoptante']];
    }

    // Por qué no se pudo cargar o reprogramar el último turno ('superpuesto' o 'cierre'): el texto para
    // la veterinaria o el cliente.
    public ?string $conflicto = null;

    // Carga un turno PROGRAMADO. $datos viene de ValidadorTurno; $precio, de PrecioTurno::paraTurno
    // (el precio base y el descuento de su franja, que el turno guarda: migración 020); $franjas, del
    // horario de atención (HorarioAtencion::actual()).
    // Devuelve el id nuevo, 'mascota_inexistente' (no existe o está dada de baja), 'ocupado' (el
    // veterinario ya tiene un turno a esa misma hora), 'superpuesto' (pisa otro turno por su duración) o
    // 'cierre' (termina después del cierre de su franja). Los cancelados no cuentan (DECISIONES.md, 1).
    public function crear(array $datos, int $veterinarioId, array $precio, array $franjas = []): int|string
    {
        $activa = $this->db->prepare('SELECT 1 FROM mascota WHERE id = ? AND activo = 1');
        $activa->execute([$datos['mascota_id']]);

        if ($activa->fetchColumn() === false) {
            return 'mascota_inexistente';
        }

        $motivos = array_column($datos['motivos'] ?? [['motivo' => $datos['motivo']]], 'motivo');

        // Revisar el lugar y guardar van juntos bajo el bloqueo de la veterinaria: dos pedidos al mismo
        // tiempo no cargan dos turnos que se pisan.
        return $this->conBloqueo($veterinarioId, function () use ($datos, $veterinarioId, $precio, $franjas, $motivos): int|string {
            $lugar = $this->revisarLugar($veterinarioId, $datos['fecha'], $datos['hora'], DuracionTurno::minutos($motivos), $franjas, null);
            if ($lugar !== null) {
                return $lugar;
            }

            return $this->insertar($datos, $veterinarioId, $precio);
        });
    }

    // El INSERT del turno y sus motivos (migración 026) en una transacción: o se guardan todos, o ninguno.
    private function insertar(array $datos, int $veterinarioId, array $precio): int|string
    {
        $this->db->beginTransaction();
        try {
            $this->db->prepare(
                'INSERT INTO turno (mascota_id, veterinario_id, fecha, hora, motivo, precio_consulta, descuento, promocion_franja_id)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
            )->execute([
                $datos['mascota_id'], $veterinarioId, $datos['fecha'], $datos['hora'], $datos['motivo'],
                $precio['precio_consulta'], $precio['descuento'], $precio['promocion_franja_id'],
            ]);
            $id = (int) $this->db->lastInsertId();

            $motivo = $this->db->prepare('INSERT INTO turno_motivo (turno_id, motivo, evento_sanitario_id) VALUES (?, ?, ?)');
            foreach ($datos['motivos'] ?? [['motivo' => $datos['motivo']]] as $m) {
                $motivo->execute([$id, $m['motivo'], $m['evento_sanitario_id'] ?? null]);
            }
            $this->db->commit();
        } catch (Throwable $error) {
            $this->db->rollBack();
            // 1062: choca con uq_turno_veterinario_horario (migración 004).
            if ($error instanceof PDOException && ($error->errorInfo[1] ?? null) === 1062) {
                return 'ocupado';
            }
            throw $error;
        }

        return $id;
    }

    // Cambia la fecha y la hora de un turno PROGRAMADO, con el precio de la franja nueva (reprogramar es
    // como sacarlo de nuevo: PrecioTurno::paraTurno). Devuelve 'ok', 'inexistente', 'no_programado'
    // u 'ocupado' (el veterinario ya tiene otro turno a esa hora; los cancelados no cuentan).
    // Igual que cambiarEstado, el UPDATE comprueba el estado en la misma sentencia.
    // También 'superpuesto' o 'cierre', como crear(): el turno conserva sus motivos y su duración.
    public function reprogramar(int $id, string $fecha, string $hora, array $precio, array $franjas = []): string
    {
        $turno = $this->filaTurno($id);
        if ($turno === null) {
            return 'inexistente';
        }
        if ($turno['estado'] !== 'PROGRAMADO') {
            return 'no_programado';
        }

        return $this->conBloqueo((int) $turno['veterinario_id'], function () use ($id, $fecha, $hora, $precio, $franjas, $turno): string {
            $motivos = array_column(MotivosTurno::deTurnos($this->db, [$id => $turno['motivo']])[$id], 'motivo');
            $lugar = $this->revisarLugar((int) $turno['veterinario_id'], $fecha, $hora, DuracionTurno::minutos($motivos), $franjas, $id);

            return $lugar ?? $this->actualizarFechaYHora($id, $fecha, $hora, $precio);
        });
    }

    private function actualizarFechaYHora(int $id, string $fecha, string $hora, array $precio): string
    {
        try {
            $sentencia = $this->db->prepare(
                "UPDATE turno SET fecha = ?, hora = ?, precio_consulta = ?, descuento = ?, promocion_franja_id = ?
                 WHERE id = ? AND estado = 'PROGRAMADO'"
            );
            $sentencia->execute([$fecha, $hora, $precio['precio_consulta'], $precio['descuento'], $precio['promocion_franja_id'], $id]);
        } catch (PDOException $error) {
            // 1062: choca con uq_turno_veterinario_horario (migración 004).
            if (($error->errorInfo[1] ?? null) === 1062) {
                return 'ocupado';
            }
            throw $error;
        }

        if ($sentencia->rowCount() === 1) {
            return 'ok';
        }

        // No cambió ninguna fila: no existe, no está programado, o ya tenía esa fecha y hora.
        $sentencia = $this->db->prepare('SELECT estado FROM turno WHERE id = ?');
        $sentencia->execute([$id]);
        $actual = $sentencia->fetchColumn();

        if ($actual === false) {
            return 'inexistente';
        }

        return $actual === 'PROGRAMADO' ? 'ok' : 'no_programado';
    }

    // Pasa un turno PROGRAMADO a $estado (CANCELADO o AUSENTE). Con $hastaFecha, solo si el turno es de
    // ese día o anterior. Devuelve 'ok', 'inexistente', 'no_programado' o 'futuro'.
    // El UPDATE comprueba el estado en la misma sentencia: si dos pedidos llegan juntos, cambia uno solo.
    public function cambiarEstado(int $id, string $estado, ?string $hastaFecha = null): string
    {
        $sql = "UPDATE turno SET estado = ? WHERE id = ? AND estado = 'PROGRAMADO'";
        $parametros = [$estado, $id];

        if ($hastaFecha !== null) {
            $sql .= ' AND fecha <= ?';
            $parametros[] = $hastaFecha;
        }

        $sentencia = $this->db->prepare($sql);
        $sentencia->execute($parametros);

        if ($sentencia->rowCount() === 1) {
            return 'ok';
        }

        // No cambió: se averigua por qué, para responder el error que corresponde.
        $sentencia = $this->db->prepare('SELECT estado FROM turno WHERE id = ?');
        $sentencia->execute([$id]);
        $actual = $sentencia->fetchColumn();

        if ($actual === false) {
            return 'inexistente';
        }

        return $actual === 'PROGRAMADO' ? 'futuro' : 'no_programado';
    }

    // ---------- Duración y superposición (DECISIONES.md, sección 1) ----------

    // El id del dueño de una mascota activa, o null si no existe o está dada de baja.
    public function duenioDeMascota(int $mascotaId): ?int
    {
        $sentencia = $this->db->prepare('SELECT duenio_id FROM mascota WHERE id = ? AND activo = 1');
        $sentencia->execute([$mascotaId]);
        $duenio = $sentencia->fetchColumn();

        return $duenio === false ? null : (int) $duenio;
    }

    // ¿Es un cliente (el dueño de una mascota nueva en una urgencia)?
    public function esCliente(int $usuarioId): bool
    {
        $sentencia = $this->db->prepare("SELECT 1 FROM usuario WHERE id = ? AND rol = 'CLIENTE'");
        $sentencia->execute([$usuarioId]);

        return $sentencia->fetchColumn() !== false;
    }

    // El turno de una urgencia (DECISIONES.md, sección 2): sin mirar el horario ni la superposición. Si la
    // veterinaria ya tiene un turno que empieza en ese mismo minuto (la base no deja dos), se corre al
    // minuto siguiente. Devuelve el id; la consulta la abre ConsultaRepositorio::iniciarAtencion.
    public function crearUrgencia(int $mascotaId, int $veterinarioId, string $fecha, string $hora, array $precio): int
    {
        for ($intento = 0; ; $intento++) {
            $resultado = $this->insertar(
                ['mascota_id' => $mascotaId, 'fecha' => $fecha, 'hora' => $hora, 'motivo' => 'URGENCIA', 'motivos' => [['motivo' => 'URGENCIA']]],
                $veterinarioId,
                $precio
            );
            if (is_int($resultado) || $intento >= 30) {
                return is_int($resultado) ? $resultado : throw new RuntimeException('No se pudo cargar la urgencia');
            }
            $hora = DuracionTurno::fin($hora, 1);
        }
    }

    // Los ids de las veterinarias (las que atienden turnos).
    public function veterinarias(): array
    {
        return array_map('intval', $this->db->query("SELECT id FROM usuario WHERE rol = 'VETERINARIO' ORDER BY id")->fetchAll(PDO::FETCH_COLUMN));
    }

    // Lo que ocupa cada turno (no cancelado) entre dos fechas, por veterinaria y por día:
    // [veterinarioId][fecha] => [['hora' => '13:00', 'minutos' => 20], ...]. Para los horarios libres.
    public function ocupados(string $desde, string $hasta): array
    {
        $sentencia = $this->db->prepare(
            "SELECT id, veterinario_id, fecha, TIME_FORMAT(hora, '%H:%i') AS hora, motivo FROM turno
             WHERE fecha BETWEEN ? AND ? AND estado <> 'CANCELADO'"
        );
        $sentencia->execute([$desde, $hasta]);
        $filas = $sentencia->fetchAll();
        $motivos = MotivosTurno::deTurnos($this->db, array_column($filas, 'motivo', 'id'));
        $duraciones = DuracionTurno::porMotivo();

        $ocupados = [];
        foreach ($filas as $f) {
            $ocupados[(int) $f['veterinario_id']][$f['fecha']][] = [
                'hora' => $f['hora'],
                'minutos' => DuracionTurno::minutos(array_column($motivos[(int) $f['id']], 'motivo'), $duraciones),
            ];
        }

        return $ocupados;
    }

    // null si el turno entra, o el código del problema con su texto en $this->conflicto.
    private function revisarLugar(int $veterinarioId, string $fecha, string $hora, int $minutos, array $franjas, ?int $excepto): ?string
    {
        $this->conflicto = DuracionTurno::errorDeCierre($hora, $minutos, $franjas);
        if ($this->conflicto !== null) {
            return 'cierre';
        }

        $sentencia = $this->db->prepare(
            "SELECT id, TIME_FORMAT(hora, '%H:%i') AS hora, motivo FROM turno
             WHERE veterinario_id = ? AND fecha = ? AND estado <> 'CANCELADO' AND id <> ?
             ORDER BY hora"
        );
        $sentencia->execute([$veterinarioId, $fecha, $excepto ?? 0]);
        $otros = $sentencia->fetchAll();
        $motivos = MotivosTurno::deTurnos($this->db, array_column($otros, 'motivo', 'id'));
        $duraciones = DuracionTurno::porMotivo();

        foreach ($otros as $otro) {
            $suyos = DuracionTurno::minutos(array_column($motivos[(int) $otro['id']], 'motivo'), $duraciones);
            if (!DuracionTurno::seSuperponen($hora, $minutos, $otro['hora'], $suyos)) {
                continue;
            }
            if ($otro['hora'] === $hora) {
                $this->conflicto = null;
                return 'ocupado';
            }
            $this->conflicto = "Se superpone con otro turno, de {$otro['hora']} a " . DuracionTurno::fin($otro['hora'], $suyos)
                . " (este dura $minutos minutos)";
            return 'superpuesto';
        }

        return null;
    }

    // Corre $accion con el bloqueo de los turnos de esa veterinaria (GET_LOCK de MySQL, por conexión: se
    // suelta siempre al terminar). Si no se consigue en 10 segundos, la excepción llega como error 500.
    private function conBloqueo(int $veterinarioId, callable $accion): mixed
    {
        $nombre = 'huellavet-turnos-' . $veterinarioId;
        $bloqueo = $this->db->prepare('SELECT GET_LOCK(?, 10)');
        $bloqueo->execute([$nombre]);
        if ((int) $bloqueo->fetchColumn() !== 1) {
            throw new RuntimeException("No se pudo bloquear la agenda de la veterinaria $veterinarioId");
        }

        try {
            return $accion();
        } finally {
            $this->db->prepare('SELECT RELEASE_LOCK(?)')->execute([$nombre]);
        }
    }

    private function filaTurno(int $id): ?array
    {
        $sentencia = $this->db->prepare('SELECT veterinario_id, motivo, estado FROM turno WHERE id = ?');
        $sentencia->execute([$id]);
        $fila = $sentencia->fetch();

        return $fila === false ? null : $fila;
    }

    // ---------- Ayudas ----------

    // Ejecuta la consulta y arma cada turno con la forma del contrato.
    private function turnos(string $sql, array $parametros): array
    {
        $sentencia = $this->db->prepare($sql);
        $sentencia->execute($parametros);
        $filas = $sentencia->fetchAll();
        // Todos los motivos de cada turno (migración 026), con una sola consulta más.
        $motivos = MotivosTurno::deTurnos($this->db, array_column($filas, 'motivo', 'id'));

        return array_map(fn (array $fila): array => [
            'id' => (int) $fila['id'],
            'fecha' => $fila['fecha'],
            'hora' => $fila['hora'],
            // El motivo principal (MotivosTurno::principal); todos los motivos van en 'motivos', al final.
            'motivo' => $fila['motivo'],
            'estado' => $fila['estado'],
            'mascota' => [
                'id' => (int) $fila['mascota_id'],
                'nombre' => $fila['mascota_nombre'],
                'especie' => $fila['especie']
            ],
            'duenio' => [
                'id' => (int) $fila['duenio_id'],
                'nombre' => $fila['duenio_nombre'],
                'telefono' => $fila['duenio_telefono']
            ],
            'veterinario' => [
                'id' => (int) $fila['veterinario_id'],
                'nombre' => $fila['veterinario_nombre']
            ],
            'consulta_id' => $fila['consulta_id'] === null ? null : (int) $fila['consulta_id'],
            // El precio que guardó el turno al sacarse (null en los turnos de antes de la migración 020).
            'precio' => $fila['precio_consulta'] === null ? null : [
                'base' => (float) $fila['precio_consulta'],
                'descuento' => $fila['descuento'] === null ? null : (int) $fila['descuento'],
                'final' => PrecioTurno::conDescuento((float) $fila['precio_consulta'], $fila['descuento'] === null ? null : (int) $fila['descuento']),
            ],
            // Todos los motivos (migración 026), cada uno con el evento del calendario que se da
            // (vacunación o desparasitación) o null.
            'motivos' => $motivos[(int) $fila['id']],
        ], $filas);
    }
}
