<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Auth;
use App\Services\ReservacionService;

class Pago extends Model
{
    protected $table = 'pagos';

    protected $fillable = [
        'reservacion_id',
        'monto',
        'metodo_pago',
        'estado_pago',
        'fecha_pago',
        'comprobante',
        'observacion',
        'registrado_por',
    ];

    protected $casts = [
        'monto' => 'decimal:2',
        'fecha_pago' => 'datetime',
    ];

    public function reservacion(): BelongsTo
    {
        return $this->belongsTo(Reservacion::class, 'reservacion_id');
    }

    public function registradoPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'registrado_por');
    }

    public function save(array $options = [])
    {
        $referencia = Reservacion::findOrFail($this->reservacion_id);

        // Acquire the same room -> reservation locks before writing a payment.
        // A failing saved event rolls back both the payment and its reservation update.
        return app(ReservacionService::class)->conReservaBloqueada($referencia, null, function (Reservacion $actual) use ($options) {
            if (! is_numeric($this->getAttributes()['monto'] ?? null) || (float) $this->monto <= 0 || (float) $this->monto > (float) $actual->total) {
                throw \Illuminate\Validation\ValidationException::withMessages(['monto' => 'El importe debe ser positivo y no superar el total.']);
            }
            if ($this->estado_pago === 'Confirmado' && (! $this->exists || $this->isDirty(['estado_pago', 'monto']))) {
                if (in_array($actual->estado_reservacion, ['Cancelada', 'Finalizada', 'En estadía'], true)
                    || round((float) $this->monto, 2) !== round((float) $actual->total, 2)
                    || self::where('reservacion_id', $actual->id)->where('estado_pago', 'Confirmado')
                        ->when($this->exists, fn ($q) => $q->whereKeyNot($this->id))->exists()) {
                    throw \Illuminate\Validation\ValidationException::withMessages(['estado_pago' => 'No se puede confirmar este pago: revise el estado, importe y pagos anteriores.']);
                }
            }
            if ($this->exists && $this->getRawOriginal('estado_pago') === 'Confirmado' && $this->isDirty(['estado_pago', 'monto', 'reservacion_id'])) {
                throw \Illuminate\Validation\ValidationException::withMessages(['estado_pago' => 'No se puede alterar un pago confirmado desde esta operación.']);
            }
            $this->setRelation('reservacion', $actual);

            return parent::save($options);
        });
    }

    protected static function booted()
    {
        static::creating(function ($pago) {
            if (!$pago->registrado_por) {
                $pago->registrado_por = Auth::id();
            }
        });

        static::saved(function ($pago) {
            $reservacion = $pago->reservacion;
            
            if (!$reservacion) return;
            if (in_array($reservacion->estado_reservacion, ['Cancelada', 'En estadía', 'Finalizada'], true) && $pago->estado_pago !== 'Confirmado') return;

            if ($pago->estado_pago === 'Confirmado') {
                if (empty($pago->fecha_pago)) {
                    $pago->fecha_pago = now();
                    $pago->saveQuietly();
                }

                $reservacion->estado_pago = 'Confirmado';
                $reservacion->metodo_pago = $pago->metodo_pago;
                
                if (empty($reservacion->codigo_checkin)) {
                    $reservacion->codigo_checkin = 'CHK-' . strtoupper(substr(uniqid(), -6));
                }
                
                // Solo si no está en estadía o finalizada, la marcamos Confirmada
                if (in_array($reservacion->estado_reservacion, ['Pendiente de pago'])) {
                    $reservacion->estado_reservacion = 'Confirmada';
                }
                
                app(ReservacionService::class)->actualizar($reservacion, $reservacion->getDirty(), permitirCerrada: true);
            } elseif ($pago->estado_pago === 'Pendiente') {
                $reservacion->estado_pago = 'Pendiente';
                if ($reservacion->estado_reservacion === 'Confirmada') {
                    $reservacion->estado_reservacion = 'Pendiente de pago';
                }
                app(ReservacionService::class)->actualizar($reservacion, $reservacion->getDirty(), permitirCerrada: true);
            } elseif ($pago->estado_pago === 'Rechazado') {
                $reservacion->estado_pago = 'Pendiente'; // O rechazado en la reserva, pero Pendiente permite reintentar
                if (in_array($reservacion->estado_reservacion, ['Pendiente de pago', 'Confirmada'], true)) {
                    $reservacion->estado_reservacion = 'Pendiente de pago';
                }
                app(ReservacionService::class)->actualizar($reservacion, $reservacion->getDirty(), permitirCerrada: true);
            }
        });
    }
}