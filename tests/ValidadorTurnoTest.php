<?php

use PHPUnit\Framework\TestCase;

class ValidadorTurnoTest extends TestCase
{
    private const HOY = '2026-11-06';

    // 27/11 (devolución del profesor): hoy, una hora que ya pasó no vale; la de ahora sí, y otro día, cualquiera.
    public function testHoyNoSePuedeDarUnTurnoEnUnaHoraQueYaPaso(): void
    {
        $base = ['mascota_id' => 101, 'motivo' => 'CONSULTA'];

        [, $errores] = ValidadorTurno::validarAlta($base + ['fecha' => self::HOY, 'hora' => '10:00'], self::HOY, null, '15:20');
        $this->assertSame('Esa hora ya pasó: hoy el turno tiene que ser a las 15:20 o después', $errores['hora']);

        [, $errores] = ValidadorTurno::validarAlta($base + ['fecha' => self::HOY, 'hora' => '15:20'], self::HOY, null, '15:20');
        $this->assertSame([], $errores);

        [, $errores] = ValidadorTurno::validarAlta($base + ['fecha' => '2026-11-07', 'hora' => '08:00'], self::HOY, null, '15:20');
        $this->assertSame([], $errores);

        [, $errores] = ValidadorTurno::validarReprogramacion(['fecha' => self::HOY, 'hora' => '09:30'], self::HOY, null, '15:20');
        $this->assertArrayHasKey('hora', $errores);
    }

    public function testAceptaUnTurnoValido(): void
    {
        $datos = ['mascota_id' => 101, 'fecha' => self::HOY, 'hora' => '17:30', 'motivo' => 'VACUNACION', 'plan_sanitario_id' => 5];
        [$limpios, $errores] = ValidadorTurno::validarAlta($datos, self::HOY);

        $this->assertSame([], $errores);
        // Un motivo suelto (como antes de la migración 026) queda como una lista de uno.
        $this->assertSame([
            'mascota_id' => 101, 'fecha' => self::HOY, 'hora' => '17:30',
            'motivos' => [['motivo' => 'VACUNACION', 'plan_sanitario_id' => 5]], 'motivo' => 'VACUNACION',
        ], $limpios);
    }

    // Migración 025: vacunación y desparasitación dicen cuál (un ítem del plan sanitario).
    public function testVacunacionYDesparasitacionPidenCual(): void
    {
        $base = ['mascota_id' => 101, 'fecha' => self::HOY, 'hora' => '17:30'];

        [, $errores] = ValidadorTurno::validarAlta($base + ['motivo' => 'VACUNACION'], self::HOY);
        $this->assertSame(['plan_sanitario_id' => 'Elegí la vacuna'], $errores);

        [, $errores] = ValidadorTurno::validarAlta($base + ['motivo' => 'DESPARASITACION', 'plan_sanitario_id' => '1'], self::HOY);
        $this->assertSame(['plan_sanitario_id' => 'Elegí la desparasitación'], $errores);
    }

    public function testLosMotivosNuevosNoPidenNadaDelCalendario(): void
    {
        foreach (['CASTRACION', 'CIRUGIA', 'CONTROL', 'CONSULTA'] as $motivo) {
            $datos = ['mascota_id' => 101, 'fecha' => self::HOY, 'hora' => '17:30', 'motivo' => $motivo, 'plan_sanitario_id' => 5];
            [$limpios, $errores] = ValidadorTurno::validarAlta($datos, self::HOY);

            $this->assertSame([], $errores, $motivo);
            // Si llega, no se usa: el turno no queda atado al calendario.
            $this->assertSame([['motivo' => $motivo]], $limpios['motivos'], $motivo);
        }
    }

    // Migración 026: un turno con varios motivos.
    public function testVariosMotivos(): void
    {
        $base = ['mascota_id' => 101, 'fecha' => self::HOY, 'hora' => '17:30'];
        $motivos = [
            ['motivo' => 'VACUNACION', 'plan_sanitario_id' => 5],
            ['motivo' => 'VACUNACION', 'plan_sanitario_id' => 2],
            ['motivo' => 'CONTROL'],
        ];
        [$limpios, $errores] = ValidadorTurno::validarAlta($base + ['motivos' => $motivos], self::HOY);
        $this->assertSame([], $errores);
        $this->assertSame($motivos, $limpios['motivos']);
        $this->assertSame('VACUNACION', $limpios['motivo']);   // el principal: el primero

        // El chequeo de adopción es el principal aunque no venga primero (Adopciones lo busca en turno.motivo).
        [$limpios] = ValidadorTurno::validarAlta($base + ['motivos' => [['motivo' => 'CONSULTA'], ['motivo' => 'CHEQUEO_ADOPCION']]], self::HOY);
        $this->assertSame('CHEQUEO_ADOPCION', $limpios['motivo']);

        [, $errores] = ValidadorTurno::validarAlta($base + ['motivos' => [['motivo' => 'CONTROL'], ['motivo' => 'CONTROL']]], self::HOY);
        $this->assertSame(['motivos' => 'Hay un motivo repetido'], $errores);

        [, $errores] = ValidadorTurno::validarAlta($base + ['motivos' => [['motivo' => 'VACUNACION', 'plan_sanitario_id' => 5], ['motivo' => 'VACUNACION', 'plan_sanitario_id' => 5]]], self::HOY);
        $this->assertSame(['motivos' => 'Hay un motivo repetido'], $errores);

        [, $errores] = ValidadorTurno::validarAlta($base + ['motivos' => []], self::HOY);
        $this->assertSame(['motivos' => 'Elegí al menos un motivo'], $errores);

        [, $errores] = ValidadorTurno::validarAlta($base + ['motivos' => [['motivo' => 'VACUNACION']]], self::HOY);
        $this->assertSame(['plan_sanitario_id' => 'Elegí la vacuna'], $errores);
    }

    public function testMarcaCadaCampoInvalido(): void
    {
        [, $errores] = ValidadorTurno::validarAlta(
            ['mascota_id' => '101', 'fecha' => '06/11/2026', 'hora' => '25:00', 'motivo' => 'PELUQUERIA'],
            self::HOY
        );

        $this->assertSame(['mascota_id', 'fecha', 'hora', 'motivos'], array_keys($errores));
    }

    public function testNoAceptaUnaFechaPasada(): void
    {
        [, $errores] = ValidadorTurno::validarAlta(
            ['mascota_id' => 101, 'fecha' => '2026-11-05', 'hora' => '10:00', 'motivo' => 'CONSULTA'],
            self::HOY
        );

        $this->assertSame(['fecha'], array_keys($errores));
    }

    public function testLaHoraTieneQueSerHHMM(): void
    {
        foreach (['9:00', '09:60', '0900', '09:00:00'] as $hora) {
            [, $errores] = ValidadorTurno::validarAlta(
                ['mascota_id' => 1, 'fecha' => self::HOY, 'hora' => $hora, 'motivo' => 'CONSULTA'],
                self::HOY
            );
            $this->assertArrayHasKey('hora', $errores, $hora);
        }
    }

    public function testLaFechaNoPuedeSerDeMasDeUnAnioAdelante(): void
    {
        $turno = ['mascota_id' => 101, 'hora' => '10:00', 'motivo' => 'CONSULTA'];

        [, $alLimite] = ValidadorTurno::validarAlta($turno + ['fecha' => '2027-11-06'], self::HOY);
        [, $pasado] = ValidadorTurno::validarAlta($turno + ['fecha' => '2027-11-07'], self::HOY);
        [, $lejano] = ValidadorTurno::validarAlta($turno + ['fecha' => '2999-01-01'], self::HOY);

        $this->assertSame([], $alLimite);
        $this->assertSame(['fecha'], array_keys($pasado));
        $this->assertSame(['fecha'], array_keys($lejano));
    }

    public function testLaHoraTieneQueEstarDentroDelHorarioDeAtencion(): void
    {
        foreach (['08:00' => [], '19:59' => [], '07:59' => ['hora'], '20:00' => ['hora'], '03:00' => ['hora']] as $hora => $esperado) {
            [, $errores] = ValidadorTurno::validarAlta(
                ['mascota_id' => 1, 'fecha' => self::HOY, 'hora' => $hora, 'motivo' => 'CONSULTA'],
                self::HOY
            );
            $this->assertSame($esperado, array_keys($errores), $hora);
        }
    }

    public function testUsaElHorarioQueLePasan(): void
    {
        // La veterinaria configuró de 09:00 a 13:00.
        $horario = ['apertura' => '09:00', 'cierre' => '13:00'];
        foreach (['09:00' => [], '12:59' => [], '08:30' => ['hora'], '13:00' => ['hora']] as $hora => $esperado) {
            [, $errores] = ValidadorTurno::validarAlta(
                ['mascota_id' => 1, 'fecha' => self::HOY, 'hora' => $hora, 'motivo' => 'CONSULTA'],
                self::HOY,
                $horario
            );
            $this->assertSame($esperado, array_keys($errores), $hora);
        }

        [, $errores] = ValidadorTurno::validarReprogramacion(['fecha' => self::HOY, 'hora' => '08:30'], self::HOY, $horario);
        $this->assertSame('El horario de atención es de 09:00 a 13:00', $errores['hora']);
    }

    public function testElHorarioSaleDeLaConfiguracion(): void
    {
        $lunesASabado = ['dias' => [1, 2, 3, 4, 5, 6]];
        Configuracion::reiniciar(['hora_apertura' => '09:30', 'hora_cierre' => '18:00']);
        $franja = ['apertura' => '09:30', 'cierre' => '18:00'];
        $this->assertSame($lunesASabado + [...$franja, 'franjas' => [$franja]], HorarioAtencion::actual());

        // Sin nada guardado, el de siempre (de lunes a sábado).
        Configuracion::reiniciar([]);
        $this->assertSame($lunesASabado + ValidadorTurno::horarioPorDefecto(), HorarioAtencion::actual());
        $this->assertSame(['apertura' => '08:00', 'cierre' => '20:00'], HorarioAtencion::actual()['franjas'][0]);

        // Un valor que no es una hora, o un cierre antes de la apertura: el de siempre.
        Configuracion::reiniciar(['hora_apertura' => 'temprano']);
        $this->assertSame('08:00', HorarioAtencion::actual()['apertura']);
        Configuracion::reiniciar(['hora_apertura' => '21:00']);
        $this->assertSame($lunesASabado + ValidadorTurno::horarioPorDefecto(), HorarioAtencion::actual());

        // Los días que se atiende (devolución del 29/11); algo que no son días: de lunes a sábado.
        Configuracion::reiniciar(['dias_atencion' => '1,3,5']);
        $this->assertSame([1, 3, 5], HorarioAtencion::actual()['dias']);
        Configuracion::reiniciar(['dias_atencion' => 'lunes']);
        $this->assertSame([1, 2, 3, 4, 5, 6], HorarioAtencion::actual()['dias']);

        Configuracion::reiniciar();
    }

    public function testFaltaTodo(): void
    {
        [, $errores] = ValidadorTurno::validarAlta([], self::HOY);

        $this->assertCount(4, $errores);
    }

    public function testReprogramarSoloPideFechaYHora(): void
    {
        [$limpios, $errores] = ValidadorTurno::validarReprogramacion(['fecha' => self::HOY, 'hora' => '19:30'], self::HOY);

        $this->assertSame([], $errores);
        $this->assertSame(['fecha' => self::HOY, 'hora' => '19:30'], $limpios);
    }

    public function testReprogramarUsaLasMismasReglasQueElAlta(): void
    {
        [, $errores] = ValidadorTurno::validarReprogramacion(['fecha' => '2026-11-05', 'hora' => '20:00'], self::HOY);

        $this->assertSame(['fecha', 'hora'], array_keys($errores));
    }

    public function testHorarioCortadoEnDosFranjas(): void
    {
        Configuracion::reiniciar(['hora_apertura' => '09:00', 'hora_cierre' => '13:00', 'hora_apertura_2' => '16:00', 'hora_cierre_2' => '19:00']);
        $horario = HorarioAtencion::actual();
        $this->assertSame('09:00', $horario['apertura']);
        $this->assertSame('19:00', $horario['cierre']);
        $this->assertCount(2, $horario['franjas']);

        [$limpios, $errores] = ValidadorTurno::validarAlta(['mascota_id' => 1, 'fecha' => self::HOY, 'hora' => '16:30', 'motivo' => 'CONSULTA'], self::HOY, $horario);
        $this->assertSame([], $errores);
        $this->assertSame('16:30', $limpios['hora']);

        // En el corte (de 13 a 16) no se dan turnos.
        [, $errores] = ValidadorTurno::validarReprogramacion(['fecha' => self::HOY, 'hora' => '14:00'], self::HOY, $horario);
        $this->assertSame('El horario de atención es de 09:00 a 13:00 y de 16:00 a 19:00', $errores['hora']);

        // Una segunda franja incompleta o que pisa la primera se ignora: de corrido.
        Configuracion::reiniciar(['hora_apertura' => '09:00', 'hora_cierre' => '13:00', 'hora_apertura_2' => '12:00', 'hora_cierre_2' => '19:00']);
        $this->assertCount(1, HorarioAtencion::actual()['franjas']);
        Configuracion::reiniciar(['hora_apertura_2' => '21:00']);
        $this->assertCount(1, HorarioAtencion::actual()['franjas']);

        Configuracion::reiniciar();
    }

    public function testSeAtiendeLas24Horas(): void
    {
        Configuracion::reiniciar(['hora_apertura' => '00:00', 'hora_cierre' => '23:59']);
        [, $errores] = ValidadorTurno::validarReprogramacion(['fecha' => self::HOY, 'hora' => '03:15'], self::HOY, HorarioAtencion::actual());
        $this->assertArrayNotHasKey('hora', $errores);
        Configuracion::reiniciar();
    }

    // Configuración → Días que se atiende (devolución del 29/11): los otros días no se dan turnos.
    public function testUnDiaQueNoSeAtiendeNoSeDaTurno(): void
    {
        $horario = ValidadorTurno::horarioPorDefecto() + ['dias' => [1, 2, 3, 4, 5, 6]];
        // 2026-12-06 es domingo; 2026-12-07, lunes.
        [, $errores] = ValidadorTurno::validarAlta(['mascota_id' => 101, 'fecha' => '2026-12-06', 'hora' => '10:00', 'motivo' => 'CONSULTA'], '2026-12-01', $horario);
        $this->assertSame(['fecha' => 'Ese día no se atiende: los turnos son de lunes a sábado'], $errores);

        [, $errores] = ValidadorTurno::validarAlta(['mascota_id' => 101, 'fecha' => '2026-12-07', 'hora' => '10:00', 'motivo' => 'CONSULTA'], '2026-12-01', $horario);
        $this->assertSame([], $errores);

        [, $errores] = ValidadorTurno::validarReprogramacion(['fecha' => '2026-12-06', 'hora' => '10:00'], '2026-12-01', $horario);
        $this->assertSame(['fecha'], array_keys($errores));
    }

    public function testElTextoDeLosDias(): void
    {
        $this->assertSame('de lunes a sábado', ValidadorTurno::textoDias([1, 2, 3, 4, 5, 6]));
        $this->assertSame('de lunes a viernes', ValidadorTurno::textoDias([5, 4, 3, 2, 1]));
        $this->assertSame('los lunes, miércoles y viernes', ValidadorTurno::textoDias([1, 3, 5]));
        $this->assertSame('los sábados y domingos', ValidadorTurno::textoDias([6, 7]));
        $this->assertSame('los martes', ValidadorTurno::textoDias([2]));
        $this->assertSame('todos los días', ValidadorTurno::textoDias([1, 2, 3, 4, 5, 6, 7]));
    }

    // Lo que se le pide además al cliente que saca su turno (DECISIONES.md, sección 1).
    public function testLasReglasDelCliente(): void
    {
        $turno = fn (string $fecha, string $hora, array $motivos = [['motivo' => 'CONSULTA']]) => ['fecha' => $fecha, 'hora' => $hora, 'motivos' => $motivos];

        $this->assertSame([], ValidadorTurno::reglasDelCliente($turno('2026-12-02', '09:00'), '2026-11-30', '15:00'));
        // Hoy, con 1 hora de anticipación como mínimo.
        $this->assertSame([], ValidadorTurno::reglasDelCliente($turno('2026-11-30', '16:00'), '2026-11-30', '15:00'));
        $this->assertSame(
            ['hora' => 'Pedí el turno con al menos 1 hora de anticipación: hoy, desde las 16:00'],
            ValidadorTurno::reglasDelCliente($turno('2026-11-30', '15:45'), '2026-11-30', '15:00')
        );
        $this->assertSame(
            ['hora' => 'Hoy ya no se pueden pedir turnos: elegí otro día'],
            ValidadorTurno::reglasDelCliente($turno('2026-11-30', '23:30'), '2026-11-30', '23:10')
        );
        // Hasta 60 días adelante.
        $this->assertSame([], ValidadorTurno::reglasDelCliente($turno('2027-01-29', '10:00'), '2026-11-30', '15:00'));
        $this->assertSame(
            ['fecha' => 'Podés pedir turno hasta 60 días adelante (hasta el 29/01/2027)'],
            ValidadorTurno::reglasDelCliente($turno('2027-01-30', '10:00'), '2026-11-30', '15:00')
        );
        // Una urgencia no se pide como turno.
        $this->assertSame(
            ['motivos' => 'Para una urgencia no se pide turno: llamá o escribí por WhatsApp a la veterinaria'],
            ValidadorTurno::reglasDelCliente($turno('2026-12-02', '09:00', [['motivo' => 'URGENCIA']]), '2026-11-30', '15:00')
        );
        // El chequeo de adopción lo carga la veterinaria.
        $this->assertSame(
            ['motivos' => 'El chequeo de adopción lo carga la veterinaria'],
            ValidadorTurno::reglasDelCliente($turno('2026-12-02', '09:00', [['motivo' => 'CONSULTA'], ['motivo' => 'CHEQUEO_ADOPCION']]), '2026-11-30', '15:00')
        );
    }

    // El cliente cancela su turno hasta las horas antes de Configuración, y nunca el chequeo de adopción.
    public function testCuandoPuedeCancelarElCliente(): void
    {
        $turno = ['estado' => 'PROGRAMADO', 'motivo' => 'CONSULTA', 'fecha' => '2026-12-02', 'hora' => '10:00'];

        $this->assertNull(ValidadorTurno::cancelacionDelCliente($turno, '2026-12-02 07:00', 3));
        $this->assertSame(
            'Falta menos de 3 horas para el turno: para cancelarlo, avisale a la veterinaria por WhatsApp',
            ValidadorTurno::cancelacionDelCliente($turno, '2026-12-02 07:01', 3)
        );
        $this->assertSame(
            'Falta menos de 1 hora para el turno: para cancelarlo, avisale a la veterinaria por WhatsApp',
            ValidadorTurno::cancelacionDelCliente($turno, '2026-12-02 09:30', 1)
        );
        // Con 0 horas, hasta la hora del turno.
        $this->assertNull(ValidadorTurno::cancelacionDelCliente($turno, '2026-12-02 10:00', 0));
        $this->assertSame('El turno ya empezó: avisale a la veterinaria por WhatsApp', ValidadorTurno::cancelacionDelCliente($turno, '2026-12-02 10:01', 0));

        $this->assertSame('El turno no está programado', ValidadorTurno::cancelacionDelCliente(['estado' => 'CANCELADO'] + $turno, '2026-11-30 10:00', 3));
        $this->assertSame(
            'El chequeo de adopción lo cancela la veterinaria: escribile por WhatsApp',
            ValidadorTurno::cancelacionDelCliente(['motivo' => 'CHEQUEO_ADOPCION'] + $turno, '2026-11-30 10:00', 3)
        );
    }

    // Una urgencia no se carga como turno (DECISIONES.md, sección 2): se atiende desde «Urgencia».
    public function testUnaUrgenciaNoSeCargaComoTurno(): void
    {
        [, $errores] = ValidadorTurno::validarAlta(['mascota_id' => 101, 'fecha' => self::HOY, 'hora' => '17:30', 'motivo' => 'URGENCIA'], self::HOY);
        $this->assertSame(['motivos' => 'Una urgencia no se carga como turno: usá el botón «Urgencia» de la agenda'], $errores);
    }

    // La fecha y la hora de una urgencia: opcionales (ahora), nunca en el futuro; antes, sí.
    public function testLaFechaYLaHoraDeUnaUrgencia(): void
    {
        $this->assertSame([['fecha' => '2026-11-30', 'hora' => '15:10'], []], ValidadorTurno::fechaYHoraDeUrgencia([], '2026-11-30', '15:10'));
        $this->assertSame([['fecha' => '2026-11-28', 'hora' => '23:30'], []], ValidadorTurno::fechaYHoraDeUrgencia(['fecha' => '2026-11-28', 'hora' => '23:30'], '2026-11-30', '15:10'));
        // Un domingo a la madrugada también: no mira el horario de atención.
        $this->assertSame([], ValidadorTurno::fechaYHoraDeUrgencia(['fecha' => '2026-11-29', 'hora' => '03:00'], '2026-11-30', '15:10')[1]);
        $this->assertSame(['fecha' => 'La fecha no puede ser futura'], ValidadorTurno::fechaYHoraDeUrgencia(['fecha' => '2026-12-01'], '2026-11-30', '15:10')[1]);
        $this->assertSame(['hora' => 'La hora no puede ser posterior a ahora (15:10)'], ValidadorTurno::fechaYHoraDeUrgencia(['hora' => '15:11'], '2026-11-30', '15:10')[1]);
        $this->assertSame(['hora' => 'La hora debe tener el formato HH:MM'], ValidadorTurno::fechaYHoraDeUrgencia(['hora' => '3pm'], '2026-11-30', '15:10')[1]);
    }
}
