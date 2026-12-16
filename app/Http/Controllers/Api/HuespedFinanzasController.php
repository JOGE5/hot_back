<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Consumo;
use App\Models\Pago;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class HuespedFinanzasController extends Controller
{
    private function huespedId(Request $request): int
    {
        $user = $request->user()->loadMissing(['role', 'huesped']);
        abort_unless($user->estado && $user->role?->nombre === 'HUESPED', 403);
        abort_unless($user->huesped && $user->huesped->estado, 403);

        return (int) $user->huesped->id;
    }

    public function pagos(Request $request): JsonResponse
    {
        $id = $this->huespedId($request);
        $pagos = Pago::query()
            ->whereHas('reservacion', fn ($q) => $q->where('huesped_id', $id))
            ->select(['id', 'reservacion_id', 'monto', 'metodo_pago', 'estado_pago', 'fecha_pago'])
            ->orderByDesc('fecha_pago')->orderByDesc('id')->get();

        return response()->json(['pagos' => $pagos]);
    }

    public function consumos(Request $request): JsonResponse
    {
        $id = $this->huespedId($request);
        $consumos = Consumo::query()
            ->where('huesped_id', $id)
            ->where(function ($q) use ($id) {
                $q->whereNull('reservacion_id')
                    ->orWhereHas('reservacion', fn ($r) => $r->where('huesped_id', $id));
            })
            ->select(['id', 'reservacion_id', 'plato_id', 'cantidad', 'precio_unitario', 'total', 'fecha_consumo', 'estado'])
            ->with(['plato' => fn ($q) => $q->withTrashed()->select(['id', 'nombre'])])
            ->orderByDesc('fecha_consumo')->orderByDesc('id')->get();

        return response()->json(['consumos' => $consumos]);
    }
}
