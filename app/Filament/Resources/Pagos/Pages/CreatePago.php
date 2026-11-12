<?php

namespace App\Filament\Resources\Pagos\Pages;

use App\Filament\Resources\Pagos\PagoResource;
use App\Support\LogSistema;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;

class CreatePago extends CreateRecord
{
    protected static string $resource = PagoResource::class;

    protected function handleRecordCreation(array $data): Model
    {
        try {
            return parent::handleRecordCreation($data);
        } catch (ValidationException $e) {
            $mensaje = collect($e->errors())->flatten()->first();
            Notification::make()->title('No se pudo guardar el pago')->body($mensaje)->danger()->send();
            throw ValidationException::withMessages(['data.estado_pago' => $mensaje]);
        }
    }

    protected function afterCreate(): void
    {
        if ($this->record->estado_pago !== 'Confirmado') {
            return;
        }

        LogSistema::registrar(
            'CONFIRMAR_PAGO',
            'Pagos',
            'Pago confirmado #' . $this->record->id . ' para reservación #' . $this->record->reservacion_id . ' por Bs. ' . $this->record->monto . '.'
        );
    }
}
