<?php

// Los endpoints de la agenda y del cambio de estado de los turnos (contrato en docs/api/contrato-mascotas-turnos.md).
// Los métodos son static para conectarlos al router así: [TurnoControlador::class, 'listar'].
class TurnoControlador
{
    private const TURNO_NO_ENCONTRADO = 'Turno no encontrado';
    // Los que piden, ven y cancelan los turnos de sus animales desde la página: el cliente y la rescatista
    // (los animales que tiene a cargo), con las mismas reglas (devolución del 29/11; DECISIONES.md, sección 1).
    private const DUENIOS = ['CLIENTE', 'RESCATISTA'];
    private const DIAS_HACIA_ATRAS_CLIENTE = 30;

    // GET /api/pacientes/horario — público (sin sesión). El horario de atención que configuró la
    // veterinaria: {"apertura": "09:00", "cierre": "19:00", "franjas": [{"apertura": "09:00",
    // "cierre": "13:00"}, {"apertura": "16:00", "cierre": "19:00"}]} (una franja si es de corrido). Lo usan los formularios de turnos y lo
    // muestran la portada del sitio y "Contactanos" de los paneles. No es un dato privado.
    public static function horario(): void
    {
        Response::json(HorarioAtencion::actual());
    }

    // GET /api/pacientes/turnos
    // Veterinario: la agenda de un día (?fecha=, por defecto hoy). Cliente o rescatista: los turnos de sus
    // mascotas (las que tiene a cargo).
    public static function listar(): void
    {
        // Se exige sesión, pero no CSRF porque es GET.
        $sesion = Auth::requerirRol(['VETERINARIO', ...self::DUENIOS]);
        $repositorio = self::repositorio();

        if (in_array($sesion['rol'], self::DUENIOS, true)) {
            $desde = date('Y-m-d', strtotime('-' . self::DIAS_HACIA_ATRAS_CLIENTE . ' days'));
            Response::json(['turnos' => $repositorio->delCliente((int) $sesion['id'], $desde)]);
            return;
        }

        $fecha = Request::query()['fecha'] ?? date('Y-m-d');
        $errores = ValidadorFiltros::validarFecha($fecha);

        if ($errores !== []) {
            Response::error(implode(' ', $errores), 400);
            return;
        }

        Response::json(['fecha' => $fecha, 'turnos' => $repositorio->agenda($fecha)]);
    }

    // GET /api/pacientes/turnos/disponibles?desde=AAAA-MM-DD&dias=7&motivos=VACUNACION,CONTROL
    // Cliente o veterinaria: los horarios libres para un turno de esos motivos (DECISIONES.md, sección 1),
    // día por día, solo los días con algún horario. Dura la suma de los motivos (una vacuna por cada
    // VACUNACION). El cliente, desde 1 hora después de ahora y hasta 60 días adelante; la veterinaria, desde
    // ahora y hasta un año. Un horario está libre si alguna veterinaria lo tiene libre. Para seguir, pedir
    // desde=siguiente (null cuando ya no hay más días).
    public static function disponibles(): void
    {
        $sesion = Auth::requerirRol([...self::DUENIOS, 'VETERINARIO']);
        $consulta = Request::query();
        $hoy = date('Y-m-d');
        $esCliente = in_array($sesion['rol'], self::DUENIOS, true);   // con las reglas del cliente
        $ultimo = (new DateTimeImmutable($hoy))->modify($esCliente ? '+' . ValidadorTurno::DIAS_ADELANTE_CLIENTE . ' days' : '+1 year')->format('Y-m-d');

        $errores = [];
        $desde = $consulta['desde'] ?? $hoy;
        if (ValidadorFiltros::validarFecha($desde) !== []) {
            $errores['desde'] = 'La fecha no es válida';
        } elseif ($desde < $hoy || $desde > $ultimo) {
            $errores['desde'] = 'La fecha tiene que ser de hoy al ' . date('d/m/Y', strtotime($ultimo));
        }
        $dias = filter_var($consulta['dias'] ?? '7', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 31]]);
        if ($dias === false) {
            $errores['dias'] = 'Los días tienen que ser un número de 1 a 31';
        }
        $motivos = array_values(array_filter(explode(',', (string) ($consulta['motivos'] ?? ''))));
        if ($motivos === [] || count($motivos) > ValidadorTurno::MAXIMO_MOTIVOS
            || array_diff($motivos, ValidadorTurno::MOTIVOS) !== []) {
            $errores['motivos'] = 'Elegí los motivos del turno';
        }
        if ($errores !== []) {
            Response::error('Revisá los datos', 400, $errores);
            return;
        }

        $hasta = min($ultimo, (new DateTimeImmutable($desde))->modify('+' . ($dias - 1) . ' days')->format('Y-m-d'));
        $minutos = DuracionTurno::minutos($motivos);
        $franjas = self::franjas();
        $diasDeAtencion = HorarioAtencion::actual()['dias'];
        $repositorio = self::repositorio();
        $ocupados = $repositorio->ocupados($desde, $hasta);
        $veterinarias = $repositorio->veterinarias();
        // Hoy: desde ahora (la veterinaria) o desde 1 hora después (el cliente), redondeado al minuto.
        $primeraHoy = date('H:i', time() + ($esCliente ? ValidadorTurno::MINUTOS_ANTICIPACION_CLIENTE * 60 : 0));
        if ($primeraHoy < date('H:i')) {
            $primeraHoy = '24:00';   // pasada la medianoche: hoy ya no queda nada
        }

        $resultado = [];
        $precios = [];
        for ($fecha = $desde; $fecha <= $hasta; $fecha = (new DateTimeImmutable($fecha))->modify('+1 day')->format('Y-m-d')) {
            // Un día que no se atiende no aparece (Configuración → Días que se atiende).
            if (!in_array((int) (new DateTimeImmutable($fecha))->format('N'), $diasDeAtencion, true)) {
                continue;
            }
            $libres = [];
            foreach ($veterinarias as $vet) {
                foreach (DuracionTurno::horariosLibres($franjas, $ocupados[$vet][$fecha] ?? [], $minutos, $fecha === $hoy ? $primeraHoy : null) as $hora) {
                    $libres[$hora] = true;
                }
            }
            if ($libres === []) {
                continue;
            }
            $horas = array_keys($libres);
            sort($horas);
            $resultado[] = ['fecha' => $fecha, 'horarios' => array_map(function (string $hora) use ($fecha, &$precios): array {
                // El precio, con la promoción de su franja (una consulta por franja y día, no por horario).
                $franja = PrecioTurno::franjaDe($fecha, $hora);
                $clave = $fecha . $franja['franja'];
                $precios[$clave] ??= self::precioPara($fecha, $hora);
                $p = $precios[$clave];

                return ['hora' => $hora, 'precio' => [
                    'base' => (float) $p['precio_consulta'],
                    'descuento' => $p['descuento'] === null ? null : (int) $p['descuento'],
                    'final' => PrecioTurno::conDescuento((float) $p['precio_consulta'], $p['descuento'] === null ? null : (int) $p['descuento']),
                ]];
            }, $horas)];
        }

        $siguiente = (new DateTimeImmutable($hasta))->modify('+1 day')->format('Y-m-d');
        Response::json([
            'duracion' => $minutos,
            'desde' => $desde,
            'hasta' => $hasta,
            'siguiente' => $siguiente <= $ultimo ? $siguiente : null,
            'dias' => $resultado,
        ]);
    }

    // POST /api/pacientes/turnos/{id}/cancelar
    // La veterinaria cancela cualquier turno programado. El cliente, desde «Mis turnos», los de sus mascotas
    // hasta las horas antes que diga Configuración (horas_cancelar_turno, 3 por defecto) y nunca el chequeo
    // de adopción (DECISIONES.md, sección 1). El turno de otro cliente le da 404.
    public static function cancelar(array $parametros): void
    {
        $sesion = Auth::requerirRol(['VETERINARIO', ...self::DUENIOS]);
        if ($sesion['rol'] === 'VETERINARIO') {
            self::cambiarEstado($parametros, 'CANCELADO', null);
            return;
        }

        Auth::verificarCsrf($sesion);
        $repositorio = self::repositorio();
        $id = ParametroRuta::entero($parametros, 'id');
        $turno = $id === null ? null : $repositorio->detalle($id);
        if ($turno === null || $turno['duenio']['id'] !== (int) $sesion['id']) {
            Response::error(self::TURNO_NO_ENCONTRADO, 404);
            return;
        }

        $error = ValidadorTurno::cancelacionDelCliente($turno, date('Y-m-d H:i'), self::horasParaCancelar());
        if ($error !== null) {
            Response::error($error, 409);
            return;
        }

        if ($repositorio->cambiarEstado($id, 'CANCELADO', null) !== 'ok') {
            Response::error('El turno no está programado', 409);
            return;
        }

        // Al cliente no se le avisa que canceló (lo hizo él); a la veterinaria, por la campana.
        $turno = $repositorio->detalle($id);
        AvisosTurno::enviar(AvisosTurno::canceladoPorCliente($turno));
        Response::json(['turno' => $turno]);
    }

    // Hasta cuántas horas antes cancela el cliente (Configuración → Turnos; catálogo en Backend).
    public static function horasParaCancelar(): int
    {
        return class_exists('Configuracion') ? Configuracion::entero('horas_cancelar_turno', ValidadorTurno::HORAS_CANCELAR_CLIENTE, 0, 72) : ValidadorTurno::HORAS_CANCELAR_CLIENTE;
    }

    // POST /api/pacientes/turnos/{id}/ausente
    // Solo un turno de hoy o de un día anterior: no se puede faltar a un turno que todavía no llegó.
    public static function marcarAusente(array $parametros): void
    {
        self::cambiarEstado($parametros, 'AUSENTE', date('Y-m-d'));
    }

    // POST /api/pacientes/turnos — la veterinaria carga un turno desde la agenda, o el cliente pide el suyo
    // desde «Pedir turno» (devolución del 29/11). El veterinario nunca viene en el cuerpo: es el de la sesión
    // o, para el cliente, la primera veterinaria con ese horario libre.
    public static function crear(): void
    {
        // La veterinaria (desde la agenda) o el cliente o la rescatista (desde «Pedir turno», devolución del 29/11).
        $sesion = Auth::requerirRol(['VETERINARIO', ...self::DUENIOS]);
        Auth::verificarCsrf($sesion);
        $esCliente = in_array($sesion['rol'], self::DUENIOS, true);   // con las reglas del cliente

        [$datos, $errores] = ValidadorTurno::validarAlta(Request::json(), date('Y-m-d'), HorarioAtencion::actual(), date('H:i'));
        if ($errores === [] && $esCliente) {
            $errores = ValidadorTurno::reglasDelCliente($datos, date('Y-m-d'), date('H:i'));
        }

        if ($errores !== []) {
            Response::error('Revisá los datos del turno', 400, $errores);
            return;
        }

        $repositorio = self::repositorio();
        // El cliente, solo para sus mascotas: la de otro da 404, igual que si no existiera.
        if ($esCliente && $repositorio->duenioDeMascota($datos['mascota_id']) !== (int) $sesion['id']) {
            Response::error('Mascota no encontrada', 404);
            return;
        }

        // Cada vacunación o desparasitación (migraciones 025 y 026): tiene que estar en el calendario de la
        // mascota sin dar, sin una dosis anterior pendiente y sin otro turno para lo mismo.
        $calendario = new CalendarioSanitario(Database::conectar());
        foreach ($datos['motivos'] as $i => $motivo) {
            if (!isset($motivo['plan_sanitario_id'])) {
                continue;
            }

            // Con la fecha del turno: tiene que respetar los días mínimos desde la dosis anterior (26/11).
            $evento = $calendario->eventoParaTurno($datos['mascota_id'], $motivo['plan_sanitario_id'], $motivo['motivo'], $datos['fecha']);

            if ($evento['estado'] === 'mascota_inexistente') {
                Response::error('Mascota no encontrada', 404);
                return;
            }

            if ($evento['estado'] !== 'ok') {
                $codigo = $evento['estado'] === 'plan_invalido' ? 400 : 409;
                Response::error($evento['mensaje'], $codigo, ['plan_sanitario_id' => $evento['mensaje']]);
                return;
            }

            $datos['motivos'][$i]['evento_sanitario_id'] = $evento['evento_id'];
        }

        // La veterinaria carga sus turnos; el del cliente va a la primera veterinaria con ese horario libre
        // (en producción hay una sola).
        $precio = self::precioPara($datos['fecha'], $datos['hora']);
        foreach ($esCliente ? $repositorio->veterinarias() : [(int) $sesion['id']] as $veterinaria) {
            $resultado = $repositorio->crear($datos, $veterinaria, $precio, self::franjas());
            if (!in_array($resultado, ['ocupado', 'superpuesto'], true)) {
                break;
            }
        }
        $resultado ??= 'ocupado';

        // Al cliente no se le cuenta el turno de otro: el horario no está libre, y que elija otro.
        if ($esCliente && in_array($resultado, ['ocupado', 'superpuesto'], true)) {
            $mensaje = 'Ese horario ya no está libre: elegí otro';
            Response::error($mensaje, 409, ['hora' => $mensaje]);
            return;
        }

        if ($resultado === 'mascota_inexistente') {
            Response::error('Mascota no encontrada', 404);
            return;
        }

        if ($resultado === 'ocupado') {
            Response::error('Ya hay un turno a esa hora', 409, ['hora' => 'Ya tenés un turno a esa hora']);
            return;
        }

        if (self::sinLugar($resultado, $repositorio)) {
            return;
        }

        $turno = $repositorio->detalle($resultado);
        // Aviso al dueño por la campana y por WhatsApp (25/11). El del chequeo de adopción no: lo
        // manda Adopciones al adoptante y a la rescatista cuando se asigna (27/11).
        if (!AvisosTurno::esChequeo($turno)) {
            // Si lo pidió el cliente, además a la veterinaria por la campana (devolución del 29/11).
            AvisosTurno::enviar([...AvisosTurno::asignado($turno), ...($esCliente ? AvisosTurno::pedidoPorCliente($turno) : [])]);
        }

        Response::json(['turno' => $turno], 201);
    }

    // POST /api/pacientes/turnos/{id}/reprogramar — el veterinario cambia la fecha y la hora de un turno
    // programado (el cliente lo pidió por WhatsApp). La mascota y el motivo no cambian.
    public static function reprogramar(array $parametros): void
    {
        $sesion = Auth::requerirRol(['VETERINARIO']);
        Auth::verificarCsrf($sesion);

        $id = ParametroRuta::entero($parametros, 'id');
        if ($id === null) {
            Response::error(self::TURNO_NO_ENCONTRADO, 404);
            return;
        }

        [$datos, $errores] = ValidadorTurno::validarReprogramacion(Request::json(), date('Y-m-d'), HorarioAtencion::actual(), date('H:i'));

        if ($errores !== []) {
            Response::error('Revisá la fecha y la hora', 400, $errores);
            return;
        }

        // Una vacunación o desparasitación pasada a otra fecha tiene que seguir respetando los días mínimos
        // desde la dosis anterior (26/11).
        $intervalo = (new CalendarioSanitario(Database::conectar()))->intervaloParaTurno($id, $datos['fecha']);
        if ($intervalo !== null) {
            Response::error($intervalo, 409, ['fecha' => $intervalo]);
            return;
        }

        $repositorio = self::repositorio();

        $resultado = $repositorio->reprogramar($id, $datos['fecha'], $datos['hora'], self::precioPara($datos['fecha'], $datos['hora']), self::franjas());
        if (self::sinLugar($resultado, $repositorio)) {
            return;
        }

        switch ($resultado) {
            case 'ok':
                $turno = $repositorio->detalle($id);
                // El chequeo de una adopción: al adoptante y a la rescatista (27/11).
                $adopcion = AvisosTurno::esChequeo($turno) ? $repositorio->adopcionDelChequeo($id) : null;
                AvisosTurno::enviar($adopcion !== null
                    ? AvisosTurno::chequeoReprogramado($turno, $adopcion, date('YmdHis'))
                    : AvisosTurno::reprogramado($turno, date('YmdHis')));
                Response::json(['turno' => $turno]);
                return;
            case 'inexistente':
                Response::error(self::TURNO_NO_ENCONTRADO, 404);
                return;
            case 'ocupado':
                Response::error('Ya hay un turno a esa hora', 409, ['hora' => 'Ya tenés un turno a esa hora']);
                return;
            default:
                Response::error('Solo se puede reprogramar un turno programado', 409);
        }
    }

    // ---------- Ayudas ----------

    // Las franjas del horario de atención ([['apertura' => '09:00', 'cierre' => '13:00'], ...]).
    private static function franjas(): array
    {
        $horario = HorarioAtencion::actual();

        return $horario['franjas'] ?? [['apertura' => $horario['apertura'], 'cierre' => $horario['cierre']]];
    }

    // El turno no entra por su duración (DECISIONES.md, sección 1): pisa otro (409) o termina después del
    // cierre (400). El texto va en el campo hora. Devuelve true si respondió.
    private static function sinLugar(int|string $resultado, TurnoRepositorio $repositorio): bool
    {
        if ($resultado === 'superpuesto') {
            Response::error($repositorio->conflicto, 409, ['hora' => $repositorio->conflicto]);
            return true;
        }
        if ($resultado === 'cierre') {
            Response::error($repositorio->conflicto, 400, ['hora' => $repositorio->conflicto]);
            return true;
        }

        return false;
    }

    // El precio que guarda un turno de esa fecha y hora: el precio base de hoy y, si su franja tiene una
    // promoción vigente que llega hasta ese día, su descuento.
    private static function precioPara(string $fecha, string $hora): array
    {
        $franja = PrecioTurno::franjaDe($fecha, $hora);
        $promocion = $franja['dia_semana'] > 6 ? null
            : (new PromocionFranjaRepositorio(Database::conectar()))->paraTurno($franja['dia_semana'], $franja['franja'], $fecha, date('Y-m-d'));

        return PrecioTurno::paraTurno(PrecioTurno::precioBase(), $promocion);
    }

    private static function cambiarEstado(array $parametros, string $estado, ?string $hastaFecha): void
    {
        // Se exige sesión de veterinario y token CSRF.
        $sesion = Auth::requerirRol(['VETERINARIO']);
        Auth::verificarCsrf($sesion);

        $repositorio = self::repositorio();
        $id = ParametroRuta::entero($parametros, 'id');
        $resultado = $id === null ? 'inexistente' : $repositorio->cambiarEstado($id, $estado, $hastaFecha);

        switch ($resultado) {
            case 'ok':
                $turno = $repositorio->detalle($id);
                // Al cancelarlo, se le avisa al dueño (25/11). Marcarlo ausente no avisa.
                // El chequeo de una adopción: al adoptante y a la rescatista (27/11).
                if ($estado === 'CANCELADO') {
                    $adopcion = AvisosTurno::esChequeo($turno) ? $repositorio->adopcionDelChequeo($id) : null;
                    AvisosTurno::enviar($adopcion !== null
                        ? AvisosTurno::chequeoCancelado($turno, $adopcion)
                        : AvisosTurno::cancelado($turno));
                }
                Response::json(['turno' => $turno]);
                return;
            case 'inexistente':
                Response::error(self::TURNO_NO_ENCONTRADO, 404);
                return;
            case 'futuro':
                Response::error('No se puede marcar ausente un turno de un día que todavía no llegó', 409);
                return;
            default:
                Response::error('El turno no está programado', 409);
        }
    }

    private static function repositorio(): TurnoRepositorio
    {
        return new TurnoRepositorio(Database::conectar());
    }
}
