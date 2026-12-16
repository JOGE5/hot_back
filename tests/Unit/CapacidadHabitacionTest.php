<?php

namespace Tests\Unit;

use App\Models\Habitacion;
use PHPUnit\Framework\TestCase;

class CapacidadHabitacionTest extends TestCase
{
    public function test_capacidad_registrada_inferior_al_tipo(): void
    {
        $habitacion = new Habitacion(['tipo' => 'Simple', 'capacidad' => 1]);
        $this->assertSame(1, $habitacion->capacidadMaximaReservable());
    }

    public function test_capacidad_registrada_superior_al_tipo(): void
    {
        $habitacion = new Habitacion(['tipo' => 'Simple', 'capacidad' => 10]);
        $this->assertSame(2, $habitacion->capacidadMaximaReservable());
    }

    public function test_capacidad_invalida_no_permite_ocupacion(): void
    {
        $habitacion = new Habitacion(['tipo' => 'Simple', 'capacidad' => 0]);
        $this->assertSame(0, $habitacion->capacidadMaximaReservable());
    }
}
