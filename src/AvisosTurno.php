<?php

// Avisos al dueño cuando la veterinaria le da, le reprograma o le cancela un turno (25/11), por la
// campana del sitio y por WhatsApp. Se los pasa a Backend por POST /internal/notificaciones (tipo TURNO,
// migración 024), cada uno con un id_operacion fijo para que un reintento no lo repita. Backend manda el
// WhatsApp en el momento. Si Backend no responde, el turno queda igual: el aviso no es parte de la acción.
// Contrato: docs/api/contrato-mascotas-turnos.md ("Avisos de turnos").
class AvisosTurno
{
    private const CANALES = ['WEB' => 'web', 'WHATSAPP' => 'whatsapp'];

    private const MOTIVOS = [
        'CONSULTA' => 'consulta',
        'VACUNACION' => 'vacunación',
        'DESPARASITACION' => 'desparasitación',
        'CASTRACION' => 'castración',
        'CIRUGIA' => 'cirugía',
        'CONTROL' => 'control',
        'URGENCIA' => 'urgencia',
        'CHEQUEO_ADOPCION' => 'chequeo de adopción',
    ];

    // $turno: el detalle del turno (TurnoRepositorio::detalle).
    public static function asignado(array $turno): array
    {
        $mascota = $turno['mascota']['nombre'];
        $mensaje = "Tenés turno de " . self::motivo($turno) . " para $mascota el " . self::cuando($turno['fecha'], $turno['hora'])
            . ' en HuellaVet.' . self::precio($turno) . ' Si no podés ir, avisanos por WhatsApp.';

        return self::avisos($turno, $mensaje, "turno-{$turno['id']}-asignado");
    }

    // $momento (AAAAMMDDHHMMSS): un turno se puede reprogramar más de una vez.
    public static function reprogramado(array $turno, string $momento): array
    {
        $mascota = $turno['mascota']['nombre'];
        $mensaje = "Cambiamos el turno de $mascota: ahora es el " . self::cuando($turno['fecha'], $turno['hora'])
            . ' en HuellaVet.' . self::precio($turno) . ' Si no podés ir, avisanos por WhatsApp.';

        return self::avisos($turno, $mensaje, "turno-{$turno['id']}-reprogramado-$momento");
    }

    public static function cancelado(array $turno): array
    {
        $mascota = $turno['mascota']['nombre'];
        $mensaje = "Cancelamos el turno de " . self::motivo($turno) . " de $mascota del " . self::cuando($turno['fecha'], $turno['hora'])
            . '. Si querés otro, escribinos por WhatsApp.';

        return self::avisos($turno, $mensaje, "turno-{$turno['id']}-cancelado");
    }

    // ---------- Turno del chequeo de adopción (27/11) ----------
    // Al cargarlo no se avisa: Adopciones avisa al adoptante y a la rescatista cuando la veterinaria lo
    // asigna a la adopción (si no, la rescatista, que todavía es la dueña, recibía dos avisos distintos).
    // Si después se reprograma o se cancela en la agenda, el aviso va al adoptante y a la rescatista
    // (antes solo a la dueña, la rescatista: el adoptante no se enteraba).

    // ¿Es el turno del chequeo de una adopción? (por su motivo principal o por uno de sus motivos)
    // A la veterinaria del turno, solo por la campana, cuando el cliente lo pide desde «Pedir turno»
    // (devolución del 29/11; DECISIONES.md, sección 1).
    public static function pedidoPorCliente(array $turno): array
    {
        $mensaje = "{$turno['duenio']['nombre']} pidió turno para {$turno['mascota']['nombre']} el "
            . self::cuando($turno['fecha'], $turno['hora']) . ': ' . self::motivo($turno) . '.';

        return [self::aLaVeterinaria($turno, $mensaje, "turno-{$turno['id']}-pedido-por-cliente")];
    }

    // A la veterinaria, por la campana, cuando el cliente cancela su turno desde «Mis turnos».
    public static function canceladoPorCliente(array $turno): array
    {
        $mensaje = "{$turno['duenio']['nombre']} canceló el turno de {$turno['mascota']['nombre']} del "
            . self::cuando($turno['fecha'], $turno['hora']) . ': ' . self::motivo($turno) . '. El horario quedó libre.';

        return [self::aLaVeterinaria($turno, $mensaje, "turno-{$turno['id']}-cancelado-por-cliente")];
    }

    private static function aLaVeterinaria(array $turno, string $mensaje, string $operacion): array
    {
        return [
            'usuario_id' => (int) $turno['veterinario']['id'],
            'tipo' => 'TURNO',
            'canal' => 'WEB',
            'mensaje' => mb_substr($mensaje, 0, 500),
            'fecha_programada' => date('Y-m-d H:i:s'),
            'id_operacion' => "$operacion-web",
        ];
    }

    public static function esChequeo(array $turno): bool
    {
        if (($turno['motivo'] ?? null) === 'CHEQUEO_ADOPCION') {
            return true;
        }

        return in_array('CHEQUEO_ADOPCION', array_column($turno['motivos'] ?? [], 'motivo'), true);
    }

    // $adopcion: {adoptante_id, adoptante} (TurnoRepositorio::adopcionDelChequeo). $momento: AAAAMMDDHHMMSS.
    public static function chequeoReprogramado(array $turno, array $adopcion, string $momento): array
    {
        $mascota = $turno['mascota']['nombre'];
        $cuando = self::cuando($turno['fecha'], $turno['hora']);

        return self::avisosDelChequeo(
            $turno,
            $adopcion,
            "Cambiamos el turno del chequeo de adopción de $mascota: ahora es el $cuando en HuellaVet (Av. San Martín 1450, Luján). Si no podés ir, avisanos por WhatsApp.",
            "Cambiamos el turno del chequeo de adopción de $mascota con {$adopcion['adoptante']}: ahora es el $cuando en HuellaVet.",
            "turno-{$turno['id']}-reprogramado-$momento"
        );
    }

    public static function chequeoCancelado(array $turno, array $adopcion): array
    {
        $mascota = $turno['mascota']['nombre'];
        $cuando = self::cuando($turno['fecha'], $turno['hora']);

        return self::avisosDelChequeo(
            $turno,
            $adopcion,
            "Cancelamos el turno del chequeo de adopción de $mascota del $cuando. Te vamos a escribir por WhatsApp para coordinar uno nuevo.",
            "Cancelamos el turno del chequeo de adopción de $mascota con {$adopcion['adoptante']} del $cuando. La veterinaria va a coordinar uno nuevo.",
            "turno-{$turno['id']}-cancelado"
        );
    }

    // Al adoptante y a la rescatista (la dueña de la mascota hasta que se completa la adopción), por
    // la campana y por WhatsApp.
    private static function avisosDelChequeo(array $turno, array $adopcion, string $alAdoptante, string $aLaRescatista, string $operacion): array
    {
        $avisos = [];
        foreach ([
            'adoptante' => [(int) $adopcion['adoptante_id'], $alAdoptante],
            'rescatista' => [(int) $turno['duenio']['id'], $aLaRescatista],
        ] as $quien => [$usuarioId, $mensaje]) {
            foreach (self::CANALES as $canal => $sufijo) {
                $avisos[] = [
                    'usuario_id' => $usuarioId,
                    'tipo' => 'TURNO',
                    'canal' => $canal,
                    'mensaje' => mb_substr($mensaje, 0, 500),
                    'fecha_programada' => date('Y-m-d H:i:s'),
                    'id_operacion' => "$operacion-$quien-$sufijo",
                ];
            }
        }

        return $avisos;
    }

    // Deja los avisos en Backend. Devuelve cuántos quedaron (el resto va al log).
    public static function enviar(array $avisos): int
    {
        $dejados = 0;
        foreach ($avisos as $aviso) {
            $codigo = self::notificar($aviso);
            if ($codigo === 200) {
                $dejados++;
            } else {
                Logger::error("Pacientes: no se pudo dejar el aviso {$aviso['id_operacion']} (Backend respondió $codigo)");
            }
        }

        return $dejados;
    }

    // "2026-11-26" y "10:00:00" → "jueves 26/11 a las 10:00".
    public static function cuando(string $fecha, string $hora): string
    {
        $dias = ['domingo', 'lunes', 'martes', 'miércoles', 'jueves', 'viernes', 'sábado'];
        $momento = strtotime($fecha . ' 12:00:00');

        return $dias[(int) date('w', $momento)] . ' ' . date('d/m', $momento) . ' a las ' . substr($hora, 0, 5);
    }

    // Todos los motivos del turno (migración 026): "vacunación (Antirrábica), vacunación (Séxtuple, 2.ª dosis)
    // y control". El paréntesis del nombre de la dosis pasa a ir después de una coma.
    private static function motivo(array $turno): string
    {
        $textos = array_map(function (array $m): string {
            $texto = self::MOTIVOS[$m['motivo']] ?? 'consulta';
            $evento = $m['evento_sanitario'] ?? null;

            return $evento === null ? $texto : "$texto (" . preg_replace('/\s*\((.+)\)$/u', ', $1', $evento['nombre']) . ')';
        }, $turno['motivos'] ?? [['motivo' => $turno['motivo']]]);

        $ultimo = array_pop($textos);

        return $textos === [] ? $ultimo : implode(', ', $textos) . ' y ' . $ultimo;
    }

    // " La consulta: $ 12.750 (15 % de descuento)." si el turno guardó su precio (migración 020).
    private static function precio(array $turno): string
    {
        $precio = $turno['precio'] ?? null;
        if ($precio === null || $turno['motivo'] === 'CHEQUEO_ADOPCION') {
            return '';
        }

        $texto = ' La consulta: $ ' . number_format((float) $precio['final'], 0, ',', '.');
        if ($precio['descuento'] !== null) {
            $texto .= " ({$precio['descuento']} % de descuento)";
        }

        return $texto . '.';
    }

    // Uno por canal (campana y WhatsApp), al dueño de la mascota.
    private static function avisos(array $turno, string $mensaje, string $operacion): array
    {
        $avisos = [];
        foreach (self::CANALES as $canal => $sufijo) {
            $avisos[] = [
                'usuario_id' => (int) $turno['duenio']['id'],
                'tipo' => 'TURNO',
                'canal' => $canal,
                'mensaje' => mb_substr($mensaje, 0, 500),
                'fecha_programada' => date('Y-m-d H:i:s'),
                'id_operacion' => "$operacion-$sufijo",
            ];
        }

        return $avisos;
    }

    // Llamada interna a Backend (de proceso a proceso, sin pasar por Nginx), como ClienteInventario.
    // Devuelve el código HTTP, o 0 si no se pudo comunicar.
    private static function notificar(array $aviso): int
    {
        $token = Config::get('INTERNAL_TOKEN');
        if (!is_string($token) || $token === '') {
            Logger::error('Pacientes: falta INTERNAL_TOKEN para llamar a Backend');
            return 0;
        }

        $base = Config::get('BACKEND_URL') ?: 'http://127.0.0.1:9001';
        $contexto = stream_context_create(['http' => [
            'method' => 'POST',
            'header' => "Content-Type: application/json\r\nX-Servicio-Token: $token\r\n",
            'content' => json_encode($aviso, JSON_UNESCAPED_UNICODE),
            'timeout' => 4, // un aviso no puede demorar la acción de la veterinaria (incluye el WhatsApp inmediato)
            'ignore_errors' => true,
        ]]);

        $cuerpo = @file_get_contents($base . '/internal/notificaciones', false, $contexto);
        if ($cuerpo === false) {
            return 0;
        }

        $cabeceras = function_exists('http_get_last_response_headers')
            ? (http_get_last_response_headers() ?? [])
            : ($http_response_header ?? []);

        return preg_match('#^HTTP/\S+\s+(\d{3})#', $cabeceras[0] ?? '', $c) ? (int) $c[1] : 0;
    }
}
