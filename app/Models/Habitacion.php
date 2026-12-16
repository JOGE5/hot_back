<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Habitacion extends Model
{
    use SoftDeletes;

    protected $table = 'habitaciones';

    public const CAPACIDADES_POR_TIPO = [
        'Simple' => 2,
        'Doble' => 5,
        'Matrimonial' => 5,
        'Familiar' => 7,
        'Suite' => 6,
    ];

    protected $fillable = [
        'numero',
        'tipo',
        'capacidad',
        'precio_noche',
        'estado',
        'descripcion',
        'activo',
    ];

    protected $casts = [
        'capacidad' => 'integer',
        'precio_noche' => 'decimal:2',
        'activo' => 'boolean',
    ];

    public function reservaciones(): HasMany
    {
        return $this->hasMany(Reservacion::class, 'habitacion_id');
    }

    public static function capacidadMaximaPorTipo(?string $tipo): int
    {
        return self::CAPACIDADES_POR_TIPO[$tipo] ?? 0;
    }

    public function capacidadMaximaReservable(): int
    {
        $registrada = max(0, (int) $this->capacidad);
        $limite = self::capacidadMaximaPorTipo($this->tipo);
        return $limite > 0 ? min($registrada, $limite) : $registrada;
    }

    public function codigoPublico(): string
    {
        return (string) ($this->getAttribute('codigo_publico') ?: $this->numero);
    }

    public function getEstadoVisualAttribute(): string
    {
        if ($this->estado === 'Mantenimiento') {
            return 'Mantenimiento';
        }

        if (! $this->activo || $this->estado === 'Inactiva') {
            return 'Inactiva';
        }

        if ($this->estado === 'Ocupada' || $this->reservaciones()->where('estado_reservacion', 'En estadía')->exists()) {
            return 'Ocupada';
        }

        $tieneReservaActiva = $this->reservaciones()
            ->whereIn('estado_reservacion', ['Pendiente de pago', 'Confirmada', 'En estadía'])
            ->exists();

        return $tieneReservaActiva ? 'Reservada' : 'Disponible';
    }
}
