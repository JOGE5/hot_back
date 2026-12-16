<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\Auth;

class Consumo extends Model
{
    use SoftDeletes;

    protected $table = 'consumos';

    protected $fillable = [
        'reservacion_id',
        'huesped_id',
        'habitacion_id',
        'plato_id',
        'cantidad',
        'precio_unitario',
        'total',
        'fecha_consumo',
        'estado',
        'observacion',
        'registrado_por',
    ];

    protected $casts = [
        'cantidad' => 'integer',
        'precio_unitario' => 'decimal:2',
        'total' => 'decimal:2',
        'fecha_consumo' => 'datetime',
        'stock_movimientos' => 'array',
    ];

    public function save(array $options = [])
    {
        return \Illuminate\Support\Facades\DB::transaction(function () use ($options) {
            $anterior = $this->exists ? self::query()->whereKey($this->getKey())->lockForUpdate()->firstOrFail() : null;
            $error = static function (string $mensaje): never {
                throw \Illuminate\Validation\ValidationException::withMessages(['cantidad' => $mensaje]);
            };
            $this->cantidad ??= 1;
            $this->estado ??= 'Confirmado';
            if (filter_var($this->getAttributes()['cantidad'] ?? null, FILTER_VALIDATE_INT) === false || $this->cantidad < 1
                || ! in_array($this->estado, ['Pendiente', 'Confirmado', 'Anulado'], true)) {
                $error('Cantidad o estado de consumo inválido.');
            }
            if ($anterior && ($anterior->getRawOriginal('stock_movimientos') !== $this->getRawOriginal('stock_movimientos')
                || $anterior->estado !== $this->getRawOriginal('estado')
                || (int) $anterior->cantidad !== (int) $this->getRawOriginal('cantidad')
                || (int) $anterior->plato_id !== (int) $this->getRawOriginal('plato_id'))) {
                $error('El consumo cambió. Actualice la página e intente nuevamente.');
            }
            if ($this->reservacion_id) {
                $reserva = Reservacion::find($this->reservacion_id);
                if (! $reserva || ($this->huesped_id && (int) $this->huesped_id !== (int) $reserva->huesped_id)
                    || ($this->habitacion_id && (int) $this->habitacion_id !== (int) $reserva->habitacion_id)) {
                    $error('El huésped y la habitación deben corresponder a la reservación.');
                }
                $this->huesped_id = $reserva->huesped_id;
                $this->habitacion_id = $reserva->habitacion_id;
            }
            $cambio = ! $anterior || $this->isDirty(['estado', 'plato_id', 'cantidad']);
            if (! $cambio) {
                $this->stock_movimientos = $anterior->stock_movimientos;
                return parent::save($options);
            }
            if ($anterior && $anterior->estado === 'Confirmado' && $anterior->stock_movimientos === null) {
                $error('Consumo histórico sin movimiento verificable. No se puede ajustar el stock automáticamente.');
            }
            $previo = $anterior?->stock_movimientos ?? [];
            $nuevo = [];
            if ($this->estado === 'Confirmado') {
                $plato = Plato::query()->whereKey($this->plato_id)->first();
                if (! $plato || $plato->estado !== 'Disponible') {
                    $error('El plato no está disponible.');
                }
                // Conserva la receta original cuando cambia solamente la cantidad.
                if ($anterior && $anterior->estado === 'Confirmado' && (int) $anterior->plato_id === (int) $this->plato_id && $previo) {
                    foreach ($previo as $id => $cantidad) {
                        $nuevo[$id] = (int) round($cantidad / $anterior->cantidad * $this->cantidad);
                    }
                } else {
                    $receta = \Illuminate\Support\Facades\DB::table('ingrediente_plato')->where('plato_id', $this->plato_id)->get();
                    foreach ($receta as $fila) {
                        $unidades = (int) round((float) $fila->cantidad_requerida * 100);
                        if ($unidades <= 0) {
                            $error('La receta contiene cantidades inválidas.');
                        }
                        $nuevo[$fila->ingrediente_id] = ($nuevo[$fila->ingrediente_id] ?? 0) + $unidades * $this->cantidad;
                    }
                }
                if (! $nuevo) {
                    $error('El plato no tiene una receta registrada.');
                }
            }
            $ids = array_unique(array_merge(array_keys($previo), array_keys($nuevo)));
            sort($ids, SORT_NUMERIC);
            foreach ($ids as $id) {
                $delta = ($nuevo[$id] ?? 0) - ($previo[$id] ?? 0);
                if (! $delta) {
                    continue;
                }
                $ingrediente = Ingrediente::withTrashed()->whereKey($id)->lockForUpdate()->first();
                if (! $ingrediente || ($delta > 0 && ($ingrediente->trashed() || $ingrediente->estado_visual === 'Vencido'))) {
                    $error('Existe un ingrediente vencido, eliminado o no disponible.');
                }
                $saldo = (int) round((float) $ingrediente->stock_actual * 100) - $delta;
                if ($saldo < 0) {
                    $error('Stock insuficiente de ' . $ingrediente->nombre . '.');
                }
                $ingrediente->stock_actual = $saldo / 100;
                if (! $ingrediente->save()) {
                    $error('No se pudo actualizar el inventario.');
                }
            }
            $this->stock_movimientos = $nuevo;
            $guardado = parent::save($options);
            if (! $guardado) {
                $error('No se pudo guardar el consumo.');
            }
            return $guardado;
        });
    }

    protected static function booted(): void
    {
        static::deleting(function (Consumo $consumo): void {
            if ($consumo->estado === 'Confirmado') {
                throw \Illuminate\Validation\ValidationException::withMessages(['estado' => 'Anule el consumo antes de eliminarlo.']);
            }
        });

        static::creating(function (Consumo $consumo): void {
            if ($consumo->cantidad === null) {
                $consumo->cantidad = 1;
            }

            if (empty($consumo->estado)) {
                $consumo->estado = 'Confirmado';
            }

            if (empty($consumo->registrado_por) && Auth::check()) {
                $consumo->registrado_por = Auth::id();
            }

            $consumo->total = $consumo->calcularTotal();
        });

        static::saving(function (Consumo $consumo): void {
            if ($consumo->cantidad === null) {
                $consumo->cantidad = 1;
            }

            if (filter_var($consumo->getAttributes()['cantidad'] ?? null, FILTER_VALIDATE_INT) === false || $consumo->cantidad < 1) {
                throw \Illuminate\Validation\ValidationException::withMessages(['cantidad' => 'La cantidad debe ser un entero positivo.']);
            }
            if (! is_numeric($consumo->getAttributes()['precio_unitario'] ?? null) || (float) $consumo->precio_unitario <= 0) {
                throw \Illuminate\Validation\ValidationException::withMessages(['precio_unitario' => 'El precio debe ser positivo.']);
            }
            $consumo->total = $consumo->calcularTotal();

            if (empty($consumo->registrado_por) && Auth::check()) {
                $consumo->registrado_por = Auth::id();
            }
        });
    }

    public function reservacion(): BelongsTo
    {
        return $this->belongsTo(Reservacion::class, 'reservacion_id');
    }

    public function huesped(): BelongsTo
    {
        return $this->belongsTo(Huesped::class, 'huesped_id');
    }

    public function habitacion(): BelongsTo
    {
        return $this->belongsTo(Habitacion::class, 'habitacion_id');
    }

    public function plato(): BelongsTo
    {
        return $this->belongsTo(Plato::class, 'plato_id');
    }

    public function registradoPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'registrado_por');
    }

    public function calcularTotal(): float
    {
        $cantidad = $this->cantidad ?? 1;
        $precio = $this->precio_unitario ?? 0;

        return (float) $cantidad * (float) $precio;
    }
}
