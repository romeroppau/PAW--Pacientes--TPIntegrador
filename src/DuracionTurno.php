<?php

// Cuánto dura un turno y si choca con otro (DECISIONES.md, sección 1; devolución del 29/11).
// - Cada motivo dura lo que dice Configuración (duracion_<motivo>, de 5 a 240 minutos).
// - Un turno con varios motivos dura la suma.
// - Dos turnos de la misma veterinaria no se superponen, y un turno termina antes del cierre de su franja.
// Las reglas (los métodos que no leen Configuración) no usan la base: se prueban con PHPUnit.
class DuracionTurno
{
    // Los valores por defecto: los mismos del catálogo de Configuración de Backend (CatalogoConfiguracion).
    public const POR_DEFECTO = [
        'CONSULTA' => 20,
        'CHEQUEO_ADOPCION' => 20,
        'CONTROL' => 20,
        'VACUNACION' => 15,
        'DESPARASITACION' => 15,
        'CASTRACION' => 60,
        'CIRUGIA' => 90,
        'URGENCIA' => 30,
    ];
    public const MINIMO = 5;
    // Cada cuántos minutos se ofrecen horarios (además de cuando termina cada turno).
    public const CADA = 15;
    public const MAXIMO = 240;

    // La duración de cada motivo, con lo que haya guardado la veterinaria en Configuración.
    public static function porMotivo(): array
    {
        $duraciones = self::POR_DEFECTO;
        if (class_exists('Configuracion')) {
            foreach ($duraciones as $motivo => $defecto) {
                $duraciones[$motivo] = Configuracion::entero('duracion_' . strtolower($motivo), $defecto, self::MINIMO, self::MAXIMO);
            }
        }

        return $duraciones;
    }

    // Los minutos de un turno: la suma de sus motivos (códigos: ['VACUNACION', 'CONTROL']). Dos vacunas
    // son dos motivos de vacunación: cuentan dos veces.
    public static function minutos(array $motivos, ?array $duraciones = null): int
    {
        $duraciones ??= self::porMotivo();

        return array_sum(array_map(fn (string $m): int => $duraciones[$m] ?? self::POR_DEFECTO['CONSULTA'], $motivos));
    }

    // "10:30" + 35 minutos → "11:05". Puede pasar de las 23:59 ("24:10"): solo se compara como texto con
    // otras horas del mismo día, y así un turno que se pasa de medianoche nunca entra en una franja.
    public static function fin(string $hora, int $minutos): string
    {
        $total = self::enMinutos($hora) + $minutos;

        return sprintf('%02d:%02d', intdiv($total, 60), $total % 60);
    }

    // ¿El turno [desdeA, desdeA + minutosA) pisa a [desdeB, desdeB + minutosB)? Uno que termina justo
    // cuando empieza el otro no lo pisa.
    public static function seSuperponen(string $desdeA, int $minutosA, string $desdeB, int $minutosB): bool
    {
        $a = self::enMinutos($desdeA);
        $b = self::enMinutos($desdeB);

        return $a < $b + $minutosB && $b < $a + $minutosA;
    }

    // El mensaje de error si un turno que empieza a $hora y dura $minutos no termina antes del cierre de
    // su franja (la franja donde empieza); null si entra. Si no empieza en ninguna franja, también null:
    // eso lo revisa ValidadorTurno con su propio mensaje.
    public static function errorDeCierre(string $hora, int $minutos, array $franjas): ?string
    {
        foreach ($franjas as $franja) {
            if ($hora >= $franja['apertura'] && $hora < $franja['cierre']) {
                $fin = self::fin($hora, $minutos);

                return $fin <= $franja['cierre'] ? null
                    : "El turno dura $minutos minutos y terminaría a las $fin, después del cierre ({$franja['cierre']})";
            }
        }

        return null;
    }

    // Los horarios libres de un día para un turno de $minutos (DECISIONES.md, sección 1), en orden.
    // Se ofrece cada 15 minutos desde la apertura de cada franja y, además, la hora en que termina cada
    // turno: ahí suele empezar un hueco (un turno cancelado entre dos consultas de 20 minutos deja libre de
    // 13:20 a 13:40, y ni las 13:15 ni las 13:30 entrarían). Un horario sirve si el turno entero entra antes
    // del cierre de su franja y no pisa ninguno de $ocupados ([['hora' => '13:00', 'minutos' => 20], ...]).
    // $desde: hoy, la primera hora posible ("14:35"); null para un día que todavía no llegó.
    public static function horariosLibres(array $franjas, array $ocupados, int $minutos, ?string $desde = null): array
    {
        $libres = [];
        foreach ($franjas as $franja) {
            $candidatos = [];
            for ($m = self::enMinutos($franja['apertura']); $m < self::enMinutos($franja['cierre']); $m += self::CADA) {
                $candidatos[] = sprintf('%02d:%02d', intdiv($m, 60), $m % 60);
            }
            foreach ($ocupados as $o) {
                $candidatos[] = self::fin($o['hora'], $o['minutos']);
            }

            foreach (array_unique($candidatos) as $hora) {
                if ($hora < $franja['apertura'] || $hora >= $franja['cierre'] || ($desde !== null && $hora < $desde)) {
                    continue;
                }
                if (self::fin($hora, $minutos) > $franja['cierre']) {
                    continue;
                }
                foreach ($ocupados as $o) {
                    if (self::seSuperponen($hora, $minutos, $o['hora'], $o['minutos'])) {
                        continue 2;
                    }
                }
                $libres[$hora] = true;
            }
        }

        $libres = array_keys($libres);
        sort($libres);

        return $libres;
    }

    private static function enMinutos(string $hora): int
    {
        return (int) substr($hora, 0, 2) * 60 + (int) substr($hora, 3, 2);
    }
}
