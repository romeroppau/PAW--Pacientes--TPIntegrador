<?php

use PHPUnit\Framework\TestCase;

// Cuánto dura un turno y si choca con otro (src/DuracionTurno.php; DECISIONES.md, sección 1).
class DuracionTurnoTest extends TestCase
{
    public function testCadaMotivoTieneSuDuracionPorDefecto(): void
    {
        $this->assertSame(20, DuracionTurno::minutos(['CONSULTA'], DuracionTurno::POR_DEFECTO));
        $this->assertSame(20, DuracionTurno::minutos(['CHEQUEO_ADOPCION'], DuracionTurno::POR_DEFECTO));
        $this->assertSame(15, DuracionTurno::minutos(['VACUNACION'], DuracionTurno::POR_DEFECTO));
        $this->assertSame(60, DuracionTurno::minutos(['CASTRACION'], DuracionTurno::POR_DEFECTO));
        $this->assertSame(90, DuracionTurno::minutos(['CIRUGIA'], DuracionTurno::POR_DEFECTO));
        $this->assertSame(30, DuracionTurno::minutos(['URGENCIA'], DuracionTurno::POR_DEFECTO));
    }

    public function testVariosMotivosDuranLaSuma(): void
    {
        $this->assertSame(35, DuracionTurno::minutos(['VACUNACION', 'CONTROL'], DuracionTurno::POR_DEFECTO));
        // Dos vacunas son dos motivos de vacunación: cuentan dos veces.
        $this->assertSame(50, DuracionTurno::minutos(['VACUNACION', 'VACUNACION', 'CONSULTA'], DuracionTurno::POR_DEFECTO));
        // Con lo que cambió la veterinaria en Configuración.
        $this->assertSame(55, DuracionTurno::minutos(['CASTRACION'], ['CASTRACION' => 55] + DuracionTurno::POR_DEFECTO));
    }

    public function testLaHoraDeFin(): void
    {
        $this->assertSame('11:05', DuracionTurno::fin('10:30', 35));
        $this->assertSame('13:00', DuracionTurno::fin('12:00', 60));
        $this->assertSame('24:10', DuracionTurno::fin('23:40', 30));
    }

    public function testDosTurnosSeSuperponenSiUnoEmpiezaAntesDeQueTermineElOtro(): void
    {
        // Castración de 10:00 a 11:00 y una vacuna a las 10:30: se pisan.
        $this->assertTrue(DuracionTurno::seSuperponen('10:30', 15, '10:00', 60));
        $this->assertTrue(DuracionTurno::seSuperponen('09:50', 15, '10:00', 60));
        // A la misma hora, también.
        $this->assertTrue(DuracionTurno::seSuperponen('10:00', 15, '10:00', 15));
        // Uno que empieza justo cuando termina el otro, no.
        $this->assertFalse(DuracionTurno::seSuperponen('11:00', 15, '10:00', 60));
        $this->assertFalse(DuracionTurno::seSuperponen('09:45', 15, '10:00', 60));
    }

    public function testElTurnoTerminaAntesDelCierreDeSuFranja(): void
    {
        $franjas = [['apertura' => '09:00', 'cierre' => '13:00'], ['apertura' => '16:00', 'cierre' => '19:00']];

        $this->assertNull(DuracionTurno::errorDeCierre('12:40', 20, $franjas));
        $this->assertNull(DuracionTurno::errorDeCierre('18:00', 60, $franjas));
        $this->assertSame(
            'El turno dura 60 minutos y terminaría a las 13:30, después del cierre (13:00)',
            DuracionTurno::errorDeCierre('12:30', 60, $franjas)
        );
        // Fuera de toda franja: eso lo responde ValidadorTurno.
        $this->assertNull(DuracionTurno::errorDeCierre('14:00', 20, $franjas));
    }

    // Horarios libres (1.3): cada 15 minutos y cuando termina cada turno, si el turno entero entra.
    public function testUnHuecoDeUnTurnoCanceladoSeOfreceAunqueNoCaigaEnLos15Minutos(): void
    {
        $franjas = [['apertura' => '13:00', 'cierre' => '14:00']];
        // Consultas a las 13:00 y a las 13:40; la de las 13:20 se canceló: libre de 13:20 a 13:40.
        $ocupados = [['hora' => '13:00', 'minutos' => 20], ['hora' => '13:40', 'minutos' => 20]];

        $this->assertSame(['13:20'], DuracionTurno::horariosLibres($franjas, $ocupados, 20));
        // Una vacuna (15 minutos) también entra a las 13:20; a las 13:15 o 13:30 no.
        $this->assertSame(['13:20'], DuracionTurno::horariosLibres($franjas, $ocupados, 15));
        // Una castración (60 minutos) no entra en ese hueco.
        $this->assertSame([], DuracionTurno::horariosLibres($franjas, $ocupados, 60));
    }

    public function testSinTurnosSeOfreceCada15MinutosHastaQueYaNoEntra(): void
    {
        $franjas = [['apertura' => '09:00', 'cierre' => '10:00'], ['apertura' => '16:00', 'cierre' => '16:30']];

        $this->assertSame(['09:00', '09:15', '09:30', '09:45', '16:00', '16:15'], DuracionTurno::horariosLibres($franjas, [], 15));
        $this->assertSame(['09:00', '09:15', '09:30', '16:00'], DuracionTurno::horariosLibres($franjas, [], 30));
        $this->assertSame(['09:00'], DuracionTurno::horariosLibres($franjas, [], 60));
    }

    public function testHoySoloDesdeLaPrimeraHoraPosible(): void
    {
        $franjas = [['apertura' => '09:00', 'cierre' => '11:00']];

        $this->assertSame(['10:15', '10:30', '10:45'], DuracionTurno::horariosLibres($franjas, [], 15, '10:05'));
        $this->assertSame([], DuracionTurno::horariosLibres($franjas, [], 15, '24:00'));
    }
}
