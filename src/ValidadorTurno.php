<?php

// Validación del alta y de la reprogramación de un turno. No usa la base de datos.
// Devuelve [$limpios, $errores], con un error por campo (igual que ValidadorMascota).
// El horario de atención lo pasa quien llama (HorarioAtencion::actual(), que la veterinaria cambia
// desde su panel); si no lo pasa, es el de siempre: de HORA_APERTURA a HORA_CIERRE.
class ValidadorTurno
{
    // Migración 025: más motivos. CHEQUEO_ADOPCION lo usan los chequeos de adopción.
    public const MOTIVOS = ['CONSULTA', 'VACUNACION', 'DESPARASITACION', 'CASTRACION', 'CIRUGIA', 'CONTROL', 'URGENCIA', 'CHEQUEO_ADOPCION'];
    // Los motivos que dan algo del calendario sanitario: el turno dice cuál (plan_sanitario_id).
    public const MOTIVOS_DEL_CALENDARIO = ['VACUNACION', 'DESPARASITACION'];
    // El cliente pide su turno con 1 hora de anticipación como mínimo y hasta 60 días adelante
    // (DECISIONES.md, sección 1).
    public const MINUTOS_ANTICIPACION_CLIENTE = 60;
    public const DIAS_ADELANTE_CLIENTE = 60;
    // Hasta cuántas horas antes el cliente cancela su turno, si la veterinaria no lo cambió en Configuración.
    public const HORAS_CANCELAR_CLIENTE = 3;
    // Un turno puede tener varios motivos (migración 026), hasta este tope.
    public const MAXIMO_MOTIVOS = 8;
    // Horario por defecto (el mismo que figura en el catálogo de configuración de Backend).
    public const HORA_APERTURA = '08:00';
    public const HORA_CIERRE = '20:00';
    private const ANIOS_HACIA_ADELANTE = 1;

    // $ahora: la hora actual (HH:MM, Argentina). Un turno de hoy no puede ser en una hora que ya pasó
    // (27/11, devolución del profesor). Sin $ahora (las pruebas de antes), no se controla.
    public static function validarAlta(array $datos, string $hoy, ?array $horario = null, ?string $ahora = null): array
    {
        $limpios = [];
        $errores = [];

        $mascota = $datos['mascota_id'] ?? null;
        if (!is_int($mascota) || $mascota <= 0) {
            $errores['mascota_id'] = 'Elegí la mascota';
        } else {
            $limpios['mascota_id'] = $mascota;
        }

        self::validarFechaYHora($datos, $hoy, $horario ?? self::horarioPorDefecto(), $limpios, $errores, $ahora);

        self::validarMotivos($datos, $limpios, $errores);

        return [$limpios, $errores];
    }

    // Los motivos del turno (migración 026): {"motivos": [{"motivo": "VACUNACION", "plan_sanitario_id": 5},
    // {"motivo": "CONSULTA"}]}. Por compatibilidad también se acepta uno suelto: {"motivo": "CONSULTA"}
    // (con su "plan_sanitario_id" si es del calendario). Deja en $limpios 'motivos' (cada uno con su
    // plan_sanitario_id si es del calendario) y 'motivo' (el principal, MotivosTurno::principal).
    private static function validarMotivos(array $datos, array &$limpios, array &$errores): void
    {
        $lista = $datos['motivos'] ?? null;
        if ($lista === null && array_key_exists('motivo', $datos)) {
            $lista = [['motivo' => $datos['motivo'], 'plan_sanitario_id' => $datos['plan_sanitario_id'] ?? null]];
        }

        if (!is_array($lista) || !array_is_list($lista) || $lista === []) {
            $errores['motivos'] = 'Elegí al menos un motivo';
            return;
        }

        if (count($lista) > self::MAXIMO_MOTIVOS) {
            $errores['motivos'] = 'Un turno puede tener hasta ' . self::MAXIMO_MOTIVOS . ' motivos';
            return;
        }

        $motivos = [];
        $vistos = [];
        foreach ($lista as $item) {
            $motivo = is_array($item) ? ($item['motivo'] ?? null) : null;
            if (!is_string($motivo) || !in_array($motivo, self::MOTIVOS, true)) {
                $errores['motivos'] = 'Elegí el motivo de la lista';
                return;
            }

            $limpio = ['motivo' => $motivo];
            $clave = $motivo;
            if (in_array($motivo, self::MOTIVOS_DEL_CALENDARIO, true)) {
                $plan = $item['plan_sanitario_id'] ?? null;
                if (!is_int($plan) || $plan <= 0) {
                    $errores['plan_sanitario_id'] = $motivo === 'VACUNACION' ? 'Elegí la vacuna' : 'Elegí la desparasitación';
                    return;
                }
                $limpio['plan_sanitario_id'] = $plan;
                $clave .= '-' . $plan;
            }

            if (isset($vistos[$clave])) {
                $errores['motivos'] = 'Hay un motivo repetido';
                return;
            }
            $vistos[$clave] = true;
            $motivos[] = $limpio;
        }

        // Una urgencia no se carga como turno: se atiende con POST /api/pacientes/urgencias (DECISIONES.md, 2).
        if (in_array('URGENCIA', array_column($motivos, 'motivo'), true)) {
            $errores['motivos'] = 'Una urgencia no se carga como turno: usá el botón «Urgencia» de la agenda';
            return;
        }

        $limpios['motivos'] = $motivos;
        $limpios['motivo'] = MotivosTurno::principal($motivos);
    }

    // Lo que se le pide además al cliente que saca su turno (DECISIONES.md, sección 1), sobre los datos ya
    // validados por validarAlta: no elige el chequeo de adopción ni una urgencia, y lo pide con 1 hora de anticipación como
    // mínimo y hasta 60 días adelante. $ahora: "HH:MM" de hoy. Devuelve los errores por campo.
    public static function reglasDelCliente(array $datos, string $hoy, string $ahora): array
    {
        $errores = [];
        $motivos = array_column($datos['motivos'], 'motivo');
        if (in_array('CHEQUEO_ADOPCION', $motivos, true)) {
            $errores['motivos'] = 'El chequeo de adopción lo carga la veterinaria';
        } elseif (in_array('URGENCIA', $motivos, true)) {
            // Las urgencias se atienden sin turno: las carga la veterinaria con el botón «Urgencia» de la agenda.
            $errores['motivos'] = 'Para una urgencia no se pide turno: llamá o escribí por WhatsApp a la veterinaria';
        }

        $ultimo = (new DateTimeImmutable($hoy))->modify('+' . self::DIAS_ADELANTE_CLIENTE . ' days');
        if ($datos['fecha'] > $ultimo->format('Y-m-d')) {
            $errores['fecha'] = 'Podés pedir turno hasta ' . self::DIAS_ADELANTE_CLIENTE . ' días adelante (hasta el ' . $ultimo->format('d/m/Y') . ')';
        } elseif ($datos['fecha'] === $hoy) {
            $minutos = (int) substr($ahora, 0, 2) * 60 + (int) substr($ahora, 3, 2) + self::MINUTOS_ANTICIPACION_CLIENTE;
            $desde = sprintf('%02d:%02d', intdiv($minutos, 60), $minutos % 60);
            if ($minutos >= 24 * 60) {
                $errores['hora'] = 'Hoy ya no se pueden pedir turnos: elegí otro día';
            } elseif ($datos['hora'] < $desde) {
                $errores['hora'] = "Pedí el turno con al menos 1 hora de anticipación: hoy, desde las $desde";
            }
        }

        return $errores;
    }

    // La fecha y la hora de una urgencia (DECISIONES.md, sección 2): opcionales (sin ellas, $hoy y $ahora) y
    // nunca en el futuro; sí antes, para cargar una urgencia que se atendió y no se cargó. No mira el horario
    // de atención ni los días que se atiende. Devuelve [['fecha', 'hora'], errores].
    public static function fechaYHoraDeUrgencia(array $datos, string $hoy, string $ahora): array
    {
        $errores = [];
        $fecha = $datos['fecha'] ?? '';
        $hora = $datos['hora'] ?? '';
        $fecha = $fecha === '' || $fecha === null ? $hoy : $fecha;
        $hora = $hora === '' || $hora === null ? $ahora : $hora;

        if (ValidadorFiltros::validarFecha($fecha) !== []) {
            $errores['fecha'] = 'La fecha no es válida';
        } elseif ($fecha > $hoy) {
            $errores['fecha'] = 'La fecha no puede ser futura';
        }
        if (!is_string($hora) || !preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $hora)) {
            $errores['hora'] = 'La hora debe tener el formato HH:MM';
        } elseif ($fecha === $hoy && $hora > $ahora) {
            $errores['hora'] = "La hora no puede ser posterior a ahora ($ahora)";
        }

        return [['fecha' => $fecha, 'hora' => $hora], $errores];
    }

    // Por qué el cliente no puede cancelar este turno desde la página, o null si puede. $turno: el detalle
    // (TurnoRepositorio::detalle); $ahora: "AAAA-MM-DD HH:MM"; $horas: las de Configuración.
    public static function cancelacionDelCliente(array $turno, string $ahora, int $horas): ?string
    {
        if ($turno['estado'] !== 'PROGRAMADO') {
            return 'El turno no está programado';
        }
        if ($turno['motivo'] === 'CHEQUEO_ADOPCION') {
            return 'El chequeo de adopción lo cancela la veterinaria: escribile por WhatsApp';
        }

        $limite = (new DateTimeImmutable($turno['fecha'] . ' ' . substr($turno['hora'], 0, 5)))->modify("-$horas hours");
        if (new DateTimeImmutable($ahora) > $limite) {
            return $horas === 0
                ? 'El turno ya empezó: avisale a la veterinaria por WhatsApp'
                : "Falta menos de $horas " . ($horas === 1 ? 'hora' : 'horas') . ' para el turno: para cancelarlo, avisale a la veterinaria por WhatsApp';
        }

        return null;
    }

    // Reprogramar: solo cambian la fecha y la hora, con las mismas reglas del alta.
    public static function validarReprogramacion(array $datos, string $hoy, ?array $horario = null, ?string $ahora = null): array
    {
        $limpios = [];
        $errores = [];
        self::validarFechaYHora($datos, $hoy, $horario ?? self::horarioPorDefecto(), $limpios, $errores, $ahora);

        return [$limpios, $errores];
    }

    // El mismo formato que HorarioAtencion::actual(), con una sola franja.
    public static function horarioPorDefecto(): array
    {
        $franja = ['apertura' => self::HORA_APERTURA, 'cierre' => self::HORA_CIERRE];

        return [...$franja, 'franjas' => [$franja]];
    }

    // [1, 2, 3, 4, 5] → "de lunes a viernes"; [1, 3, 5] → "los lunes, miércoles y viernes".
    public static function textoDias(array $dias): string
    {
        $nombres = [1 => 'lunes', 2 => 'martes', 3 => 'miércoles', 4 => 'jueves', 5 => 'viernes', 6 => 'sábados', 7 => 'domingos'];
        sort($dias);
        if (count($dias) === 7) {
            return 'todos los días';
        }
        if (count($dias) > 2 && end($dias) - $dias[0] === count($dias) - 1) {
            $hasta = [6 => 'sábado', 7 => 'domingo'][end($dias)] ?? $nombres[end($dias)];
            return "de {$nombres[$dias[0]]} a $hasta";
        }
        $lista = array_map(fn (int $d): string => $nombres[$d], $dias);
        $ultimo = array_pop($lista);

        return 'los ' . ($lista === [] ? $ultimo : implode(', ', $lista) . ' y ' . $ultimo);
    }

    // "de 09:00 a 13:00 y de 16:00 a 19:00"
    public static function textoHorario(array $franjas): string
    {
        return implode(' y ', array_map(fn ($f) => 'de ' . $f['apertura'] . ' a ' . $f['cierre'], $franjas));
    }

    private static function validarFechaYHora(array $datos, string $hoy, array $horario, array &$limpios, array &$errores, ?string $ahora = null): void
    {
        // Fecha: de hoy hasta un año adelante.
        $fecha = $datos['fecha'] ?? null;
        if (ValidadorFiltros::validarFecha($fecha) !== []) {
            $errores['fecha'] = 'La fecha no es válida';
        } elseif ($fecha < $hoy) {
            $errores['fecha'] = 'La fecha no puede ser anterior a hoy';
        } elseif ($fecha > (new DateTimeImmutable($hoy))->modify('+' . self::ANIOS_HACIA_ADELANTE . ' year')->format('Y-m-d')) {
            $errores['fecha'] = 'La fecha no puede ser de más de un año adelante';
        } elseif (isset($horario['dias']) && !in_array((int) (new DateTimeImmutable($fecha))->format('N'), $horario['dias'], true)) {
            // Un día que no se atiende (Configuración → Días que se atiende).
            $errores['fecha'] = 'Ese día no se atiende: los turnos son ' . self::textoDias($horario['dias']);
        } else {
            $limpios['fecha'] = $fecha;
        }

        // Hora: HH:MM de 24 horas, dentro de alguna franja del horario de atención (el último turno de
        // cada una empieza antes de su cierre). Sin 'franjas', una sola: de apertura a cierre.
        $franjas = $horario['franjas'] ?? [['apertura' => $horario['apertura'], 'cierre' => $horario['cierre']]];
        $dentro = static fn (string $hora): bool => array_filter(
            $franjas,
            fn ($f) => $hora >= $f['apertura'] && $hora < $f['cierre']
        ) !== [];
        $hora = $datos['hora'] ?? null;
        if (!is_string($hora) || !preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $hora)) {
            $errores['hora'] = 'La hora debe tener el formato HH:MM';
        } elseif (!$dentro($hora)) {
            $errores['hora'] = 'El horario de atención es ' . self::textoHorario($franjas);
        } elseif ($ahora !== null && ($limpios['fecha'] ?? null) === $hoy && $hora < $ahora) {
            // Hoy, una hora que ya pasó (la misma hora y minuto todavía vale: el paciente está llegando).
            $errores['hora'] = "Esa hora ya pasó: hoy el turno tiene que ser a las $ahora o después";
        } else {
            $limpios['hora'] = $hora;
        }
    }
}
