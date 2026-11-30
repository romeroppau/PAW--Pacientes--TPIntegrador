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
}
