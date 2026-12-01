<?php

// Urgencias (devolución del 29/11; DECISIONES.md, sección 2): la veterinaria atiende sin turno, desde el
// botón «Urgencia» de la agenda. Se crea un turno de motivo URGENCIA ya en atención y su consulta, y la
// pantalla abre la consulta. Es la única forma de atender sin un turno del día, y la única en que la
// veterinaria da de alta una mascota (la de un cliente que ya tiene cuenta, o la de uno sin activar que
// cargó recién con POST /api/clientes de Backend).
class UrgenciaControlador
{
    // POST /api/pacientes/urgencias
    //   { "mascota_id": 101 }                                     una mascota cargada
    //   { "duenio_id": 120, "mascota": { "nombre", "especie", … } } una mascota nueva, del dueño 120
    //   "fecha" y "hora" son opcionales: sin ellas, ahora. Nunca en el futuro (sí antes: una urgencia que se
    //   atendió y no se cargó).
    // 201 { "consulta": { "id" }, "turno": {...} }
    public static function crear(): void
    {
        $sesion = Auth::requerirRol(['VETERINARIO']);
        Auth::verificarCsrf($sesion);

        $datos = Request::json();
        $hoy = date('Y-m-d');
        [$cuando, $errores] = ValidadorTurno::fechaYHoraDeUrgencia($datos, $hoy, date('H:i'));

        $db = Database::conectar();
        $turnos = new TurnoRepositorio($db);
        $mascotaId = null;
        $nueva = null;

        if (isset($datos['mascota_id'])) {
            $mascotaId = is_int($datos['mascota_id']) && $turnos->duenioDeMascota($datos['mascota_id']) !== null ? $datos['mascota_id'] : null;
            if ($mascotaId === null) {
                $errores['mascota_id'] = 'Elegí la mascota de la lista';
            }
        } else {
            $duenio = $datos['duenio_id'] ?? null;
            if (!is_int($duenio) || !$turnos->esCliente($duenio)) {
                $errores['duenio_id'] = 'Elegí el dueño (o cargalo si no tiene cuenta)';
            }
            [$nueva, $erroresMascota] = ValidadorMascota::validar(is_array($datos['mascota'] ?? null) ? $datos['mascota'] : [], $hoy);
            foreach ($erroresMascota as $campo => $mensaje) {
                $errores['mascota_' . $campo] = $mensaje;
            }
        }

        if ($errores !== []) {
            Response::error('Revisá los datos de la urgencia', 400, $errores);
            return;
        }

        // La mascota nueva (con su transacción): si después falla la urgencia, queda cargada igual.
        if ($nueva !== null) {
            $mascotaId = (new MascotaRepositorio($db))->crear($datos['duenio_id'], $nueva, $hoy);
        }

        // Precio de la consulta, sin promoción (DECISIONES.md, sección 2).
        $precioBase = PrecioTurno::precioBase();
        $turnoId = $turnos->crearUrgencia($mascotaId, (int) $sesion['id'], $cuando['fecha'], $cuando['hora'], PrecioTurno::paraTurno($precioBase, null));
        $consulta = (new ConsultaRepositorio($db))->iniciarAtencion($turnoId, $precioBase);

        Response::json(['consulta' => ['id' => $consulta['id']], 'turno' => $turnos->detalle($turnoId)], 201);
    }
}
