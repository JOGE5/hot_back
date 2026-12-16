<?php

namespace App\Services;

use App\Models\Habitacion;
use App\Models\Reservacion;
use Carbon\Carbon;
use Closure;
use Illuminate\Support\Collection;
use Illuminate\Database\DeadlockException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ReservacionService
{
    /** The request row and the result are committed together, including panel relationships. */
    public function solicitud(string $ambito, string $clave, array $datos, Closure $operacion, bool $soloActivas = false): Reservacion
    {
        validator(['clave' => $clave], ['clave' => ['required', 'string', 'max:128', 'regex:/^[A-Za-z0-9_-]{8,128}$/']])->validate();
        $id = hash('sha256', $ambito.'|'.$clave);
        $huella = hash('sha256', json_encode($this->ordenar($datos), JSON_THROW_ON_ERROR));

        return $this->atomica(function () use ($id, $huella, $operacion, $soloActivas): Reservacion {
            DB::table('reservacion_solicitudes')->insertOrIgnore([
                'id' => $id, 'huella' => $huella, 'created_at' => now(), 'updated_at' => now(),
            ]);
            $solicitud = DB::table('reservacion_solicitudes')->where('id', $id)->lockForUpdate()->first();
            if (! hash_equals($solicitud->huella, $huella)) {
                throw ValidationException::withMessages(['idempotency_key' => 'La clave de la solicitud ya fue utilizada con otros datos. Utilice una nueva clave para una operación diferente.']);
            }
            if ($solicitud->reservacion_id) {
                // A locking read also sees results committed after a panel validation snapshot.
                $anterior = Reservacion::whereKey($solicitud->reservacion_id)->lockForUpdate()->firstOrFail();
                if (! $soloActivas || in_array($anterior->estado_reservacion, Reservacion::estadosBloqueantesDisponibilidad(), true)) {
                    return $anterior;
                }
            }
            $reservacion = $operacion();
            DB::table('reservacion_solicitudes')->where('id', $id)->update([
                'reservacion_id' => $reservacion->id, 'updated_at' => now(),
            ]);

            return $reservacion;
        });
    }

    public function crear(array $datos, ?Closure $validar = null): Reservacion
    {
        return $this->atomica(function () use ($datos, $validar): Reservacion {
            $habitacion = $this->bloquearHabitaciones([$datos['habitacion_id']])->first();
            $validar?->__invoke($habitacion);
            if (! $habitacion->activo || in_array($habitacion->estado, ['Ocupada', 'Mantenimiento', 'Inactiva'], true)) {
                throw ValidationException::withMessages(['habitacion_id' => 'La habitación no está disponible.']);
            }
            $datos += ['estado_reservacion' => 'Pendiente de pago', 'estado_pago' => 'Pendiente'];
            $reservacion = new Reservacion($datos);
            $this->validarPeriodo($reservacion);
            $this->validarCapacidad($reservacion, $habitacion);
            $this->validarDisponibilidad($reservacion);
            $reservacion->total = $this->total($reservacion, $habitacion);
            $reservacion->save(); // Includes the existing automatic-payment event.

            return $reservacion;
        });
    }

    /** Lock rooms in ID order, then the reservation, before inspecting its current state. */
    public function conReservaBloqueada(Reservacion $referencia, ?int $destino, Closure $operacion): mixed
    {
        return $this->atomica(function () use ($referencia, $destino, $operacion) {
            $origen = (int) $referencia->getRawOriginal('habitacion_id');
            $habitaciones = $this->bloquearHabitaciones([$origen, $destino ?? $origen]);
            $actual = Reservacion::whereKey($referencia->id)->lockForUpdate()->firstOrFail();
            if ((int) $actual->habitacion_id !== $origen) {
                throw ValidationException::withMessages(['habitacion_id' => 'La reservación cambió de habitación. Actualice la página e intente nuevamente.']);
            }

            return $operacion($actual, $habitaciones);
        });
    }

    public function actualizar(Reservacion $referencia, array|Closure $cambios, ?Closure $validar = null, bool $permitirCerrada = false): Reservacion
    {
        $destino = is_array($cambios) && isset($cambios['habitacion_id']) ? (int) $cambios['habitacion_id'] : null;

        return $this->conReservaBloqueada($referencia, $destino, function ($actual, $habitaciones) use ($referencia, $cambios, $validar, $permitirCerrada): Reservacion {
            if ($actual->estaCerradaPorCheckout() && ! $permitirCerrada) {
                throw ValidationException::withMessages(['estado_reservacion' => 'La reservación ya fue finalizada y no puede ser modificada.']);
            }
            if ($actual->estado_reservacion !== $referencia->getRawOriginal('estado_reservacion')) {
                throw ValidationException::withMessages(['estado_reservacion' => 'El estado de la reservación cambió. Actualice la página e intente nuevamente.']);
            }
            $validar?->__invoke($actual);
            $datos = $cambios instanceof Closure ? $cambios($actual) : $cambios;
            $cerrada = $actual->estaCerradaPorCheckout();
            $actual->fill($datos);
            if ($cerrada && $actual->isDirty(['habitacion_id', 'fecha_entrada', 'fecha_salida', 'estado_reservacion'])) {
                throw ValidationException::withMessages(['estado_reservacion' => 'La reservación ya fue finalizada y no puede ser modificada.']);
            }
            $habitacion = $habitaciones->get((int) $actual->habitacion_id);
            if (! $habitacion) {
                throw ValidationException::withMessages(['habitacion_id' => 'La habitación cambió durante la operación. Intente nuevamente.']);
            }
            if ($actual->isDirty(['habitacion_id', 'fecha_entrada', 'fecha_salida']) && in_array($habitacion->estado, ['Mantenimiento', 'Inactiva'], true)) {
                throw ValidationException::withMessages(['habitacion_id' => 'La habitación no está disponible.']);
            }
            $this->validarPeriodo($actual);
            if ($actual->isDirty(['habitacion_id', 'cantidad_personas'])) {
                $this->validarCapacidad($actual, $habitacion);
            }
            $this->validarDisponibilidad($actual);
            if (array_intersect(['habitacion_id', 'fecha_entrada', 'fecha_salida'], array_keys($datos))) {
                $actual->total = $this->total($actual, $habitacion);
            }
            $actual->save();

            return $actual;
        });
    }

    public function atomica(Closure $operacion): mixed
    {
        $anidada = DB::transactionLevel() > 0;
        try {
            return DB::transaction($operacion, 3);
        } catch (\PDOException $e) {
            // An outer service transaction owns retries of the whole operation.
            $contencion = $e instanceof DeadlockException
                || in_array((int) ($e->errorInfo[1] ?? 0), [1205, 1213], true)
                || (string) $e->getCode() === '40001';
            if ($anidada || ! $contencion) {
                throw $e;
            }
            throw ValidationException::withMessages([
                'fecha_salida' => 'Otra solicitud está modificando la disponibilidad. Actualice los datos e intente nuevamente.',
            ]);
        }
    }

    private function bloquearHabitaciones(array $ids): Collection
    {
        $habitaciones = collect();
        $ids = array_unique(array_map('intval', $ids));
        sort($ids, SORT_NUMERIC);
        // Separate primary-key reads make acquisition order explicit, independent of the query plan.
        foreach ($ids as $id) {
            $habitaciones->put($id, Habitacion::whereKey($id)->lockForUpdate()->firstOrFail());
        }

        return $habitaciones;
    }

    private function validarDisponibilidad(Reservacion $reservacion): void
    {
        if (! in_array($reservacion->estado_reservacion, Reservacion::estadosBloqueantesDisponibilidad(), true)) {
            return;
        }
        // first() FOR UPDATE is a current read, unlike an EXISTS subquery or an RR snapshot.
        $conflicto = Reservacion::where('habitacion_id', $reservacion->habitacion_id)
            ->conConflictoDisponibilidad($reservacion->fecha_entrada->toDateString(), $reservacion->fecha_salida->toDateString(), $reservacion->id)
            ->lockForUpdate()->first(['id']);
        if ($conflicto) {
            throw ValidationException::withMessages(['fecha_salida' => Reservacion::MENSAJE_HABITACION_NO_DISPONIBLE]);
        }
    }

    private function validarCapacidad(Reservacion $reservacion, Habitacion $habitacion): void
    {
        if ($reservacion->cantidad_personas < 1 || $reservacion->cantidad_personas > $habitacion->capacidadMaximaReservable()) {
            throw ValidationException::withMessages(['cantidad_personas' => 'La cantidad de huéspedes supera la capacidad disponible o es inválida.']);
        }
    }

    private function validarPeriodo(Reservacion $reservacion): void
    {
        if (! $reservacion->fecha_salida->greaterThan($reservacion->fecha_entrada)) {
            throw ValidationException::withMessages(['fecha_salida' => 'La fecha de salida debe ser mayor a la fecha de entrada.']);
        }
    }

    private function total(Reservacion $reservacion, Habitacion $habitacion): float
    {
        return Carbon::parse($reservacion->fecha_entrada)->diffInDays($reservacion->fecha_salida) * (float) $habitacion->precio_noche;
    }

    private function ordenar(array $datos): array
    {
        if (! array_is_list($datos)) {
            ksort($datos);
        }
        foreach ($datos as &$valor) {
            if (is_array($valor)) {
                $valor = $this->ordenar($valor);
            }
        }

        return $datos;
    }
}
