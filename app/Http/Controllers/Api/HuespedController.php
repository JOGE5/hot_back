<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Habitacion;
use App\Models\Menu;
use App\Models\Paquete;
use App\Models\Reservacion;
use Carbon\Carbon;
use Illuminate\Http\Request;
use App\Services\ReservacionService;
use Illuminate\Validation\ValidationException;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;

class HuespedController extends Controller
{
    private const ESTADOS_RESERVACION_MODIFICABLES_POR_HUESPED = [
        'Pendiente de pago',
        'Confirmada',
    ];

    public function cambiarPassword(Request $request)
    {
        $data = $request->validate([
            'password_actual' => ['required', 'string'],
            'password_nuevo' => ['required', 'string', 'min:8', 'confirmed'],
            'password_nuevo_confirmation' => ['required', 'string'],
        ]);

        $user = $request->user()->loadMissing('role');

        if (! $user->role || $user->role->nombre !== 'HUESPED') {
            return response()->json([
                'message' => 'No tienes permisos para realizar esta acción.',
            ], 403);
        }

        if (! Hash::check($data['password_actual'], $user->password)) {
            return response()->json([
                'message' => 'La contraseña actual no es correcta.',
            ], 422);
        }

        $user->password = Hash::make($data['password_nuevo']);
        $user->save();

        return response()->json([
            'message' => 'Contraseña actualizada correctamente.',
        ]);
    }

    public function dashboard(Request $request)
    {
        $user = $request->user()->load('huesped');

        if (! $user->huesped) {
            return response()->json([
                'message' => 'Perfil de huésped no encontrado.',
            ], 404);
        }

        $huesped = $user->huesped;

        $reservaciones = Reservacion::with('habitacion')
            ->where('huesped_id', $huesped->id)
            ->latest()
            ->limit(5)
            ->get();

        return response()->json([
            'huesped' => [
                'id' => $huesped->id,
                'nombre_completo' => trim($huesped->nombres . ' ' . $huesped->apellido_paterno . ' ' . ($huesped->apellido_materno ?? '')),
                'documento' => $huesped->numero_documento,
                'correo' => $huesped->correo_electronico,
            ],
            'resumen' => [
                'total_reservaciones' => Reservacion::where('huesped_id', $huesped->id)->count(),
                'reservaciones_activas' => Reservacion::where('huesped_id', $huesped->id)
                    ->whereIn('estado_reservacion', ['Pendiente de pago', 'Confirmada', 'En estadía'])
                    ->count(),
            ],
            'ultimas_reservaciones' => $reservaciones,
        ]);
    }

    public function habitacionesDisponibles(Request $request)
    {
        $data = $request->validate([
            'fecha_entrada' => ['nullable', 'date', 'required_with:fecha_salida'],
            'fecha_salida' => ['nullable', 'date', 'required_with:fecha_entrada', 'after:fecha_entrada'],
        ]);

        $habitaciones = Habitacion::query()
            ->select([
                'id',
                'numero',
                'tipo',
                'capacidad',
                'precio_noche',
                'estado',
                'descripcion',
            ])
            ->where('estado', 'Disponible')
            ->when(
                ! empty($data['fecha_entrada']) && ! empty($data['fecha_salida']),
                function ($query) use ($data) {
                    $query->whereDoesntHave('reservaciones', function ($reservacionQuery) use ($data) {
                        $reservacionQuery->conConflictoDisponibilidad(
                            $data['fecha_entrada'],
                            $data['fecha_salida'],
                        );
                    });
                }
            )
            ->orderBy('numero')
            ->get();

        return response()->json([
            'habitaciones' => $habitaciones,
        ]);
    }

    public function misReservaciones(Request $request)
    {
        $user = $request->user()->load('huesped');

        if (! $user->huesped) {
            return response()->json([
                'message' => 'Perfil de huesped no encontrado.',
            ], 404);
        }

        $reservaciones = Reservacion::query()
            ->select([
                'id',
                'huesped_id',
                'habitacion_id',
                'origen_reservacion',
                'fecha_entrada',
                'fecha_salida',
                'cantidad_personas',
                'total',
                'estado_reservacion',
                'metodo_pago',
                'estado_pago',
            ])
            ->with([
                'habitacion:id,numero,tipo,capacidad,precio_noche,estado,descripcion',
                'pagos:id,reservacion_id,monto,metodo_pago,estado_pago,fecha_pago',
            ])
            ->where('huesped_id', $user->huesped->id)
            ->latest('fecha_entrada')
            ->get();

        return response()->json([
            'reservaciones' => $reservaciones,
        ]);
    }

    public function crearReservacion(Request $request)
    {
        $data = $request->validate([
            'habitacion_id' => ['required', 'exists:habitaciones,id'],
            'fecha_entrada' => ['required', 'date', 'after_or_equal:today'],
            'fecha_salida' => ['required', 'date', 'after:fecha_entrada'],
            'cantidad_personas' => ['required', 'integer', 'min:1'],
        ]);

        $user = $request->user()->load('huesped');

        if (! $user->huesped) {
            return response()->json([
                'message' => 'Perfil de huésped no encontrado.',
            ], 404);
        }

        $fechaEntrada = Carbon::parse($data['fecha_entrada'])->startOfDay();
        $fechaSalida = Carbon::parse($data['fecha_salida'])->startOfDay();
        $noches = $fechaEntrada->diffInDays($fechaSalida);

        if ($noches < 1) {
            return response()->json([
                'message' => 'La reservación debe tener al menos una noche.',
            ], 422);
        }

        $servicio = app(ReservacionService::class);
        $clave = $request->header('Idempotency-Key', $request->input('idempotency_key'));
        $datosSolicitud = [
            'habitacion_id' => (int) $data['habitacion_id'],
            'fecha_entrada' => $fechaEntrada->toDateString(),
            'fecha_salida' => $fechaSalida->toDateString(),
            'cantidad_personas' => (int) $data['cantidad_personas'],
        ];
        // Older clients without a key deduplicate an identical active booking. Explicit
        // keys identify an operation permanently, even after cancellation or checkout.
        $implicita = $clave === null;
        $clave ??= hash('sha256', json_encode($datosSolicitud));
        try {
            validator(['idempotency_key' => $clave], ['idempotency_key' => ['required', 'string', 'max:128', 'regex:/^[A-Za-z0-9_-]{8,128}$/']])->validate();
            $reservacion = $servicio->solicitud('api:'.$user->id, $clave, $datosSolicitud, function () use ($servicio, $datosSolicitud, $user): Reservacion {
                return $servicio->crear([
                    ...$datosSolicitud,
                    'huesped_id' => $user->huesped->id,
                    'origen_reservacion' => 'Web huésped',
                    'estado_reservacion' => 'Pendiente de pago',
                    'estado_pago' => 'Pendiente',
                    'metodo_pago' => null,
                    'codigo_checkin' => null,
                    'observacion' => 'Reservación creada desde panel huésped',
                ], function (Habitacion $habitacion) use ($datosSolicitud): void {
                    if ($habitacion->estado !== 'Disponible') {
                        throw ValidationException::withMessages(['habitacion_id' => 'La habitación no está disponible.']);
                    }
                    if ($datosSolicitud['cantidad_personas'] > $habitacion->capacidad) {
                        throw ValidationException::withMessages(['cantidad_personas' => 'La cantidad de personas supera la capacidad de la habitación.']);
                    }
                });
            }, $implicita)->load('habitacion');
        } catch (ValidationException $e) {
            return response()->json(['message' => collect($e->errors())->flatten()->first(), 'errors' => $e->errors()], 422);
        }

        return response()->json([
            'message' => 'Reservación creada correctamente.',
            'reservacion' => $reservacion,
        ], 201);
    }

    public function cancelarReservacion(Request $request, Reservacion $reservacion)
    {
        $data = $request->validate([
            'motivo' => ['nullable', 'string', 'max:1000'],
        ]);

        $huesped = $this->huespedAutenticado($request);

        if ($huesped instanceof \Illuminate\Http\JsonResponse) {
            return $huesped;
        }

        if (! $this->reservacionPerteneceAlHuesped($reservacion, $huesped->id)) {
            return response()->json([
                'message' => 'No tienes permisos para modificar esta reservaciÃ³n.',
            ], 403);
        }

        if (! $this->reservacionPuedeSerModificadaPorHuesped($reservacion)) {
            return response()->json([
                'message' => 'Esta reservaciÃ³n no puede ser cancelada en su estado actual.',
            ], 422);
        }

        try {
            app(ReservacionService::class)->actualizar($reservacion, function (Reservacion $actual) use ($data, $huesped): array {
                $this->validarCambioHuesped($actual, $huesped->id);

                return [
                    'estado_reservacion' => 'Cancelada',
                    'observacion' => ! empty($data['motivo']) ? $data['motivo'] : $actual->observacion,
                ];
            });
        } catch (ValidationException $e) {
            return response()->json(['message' => collect($e->errors())->flatten()->first(), 'errors' => $e->errors()], 422);
        }

        return response()->json([
            'message' => 'ReservaciÃ³n cancelada correctamente.',
        ]);
    }

    public function posponerReservacion(Request $request, Reservacion $reservacion)
    {
        $data = $request->validate([
            'fecha_entrada' => ['required', 'date', 'after_or_equal:today'],
            'fecha_salida' => ['required', 'date', 'after:fecha_entrada'],
        ]);

        $huesped = $this->huespedAutenticado($request);

        if ($huesped instanceof \Illuminate\Http\JsonResponse) {
            return $huesped;
        }

        if (! $this->reservacionPerteneceAlHuesped($reservacion, $huesped->id)) {
            return response()->json([
                'message' => 'No tienes permisos para modificar esta reservaciÃ³n.',
            ], 403);
        }

        if (! $this->reservacionPuedeSerModificadaPorHuesped($reservacion)) {
            return response()->json([
                'message' => 'Esta reservaciÃ³n no puede ser pospuesta en su estado actual.',
            ], 422);
        }

        $fechaEntrada = Carbon::parse($data['fecha_entrada'])->startOfDay();
        $fechaSalida = Carbon::parse($data['fecha_salida'])->startOfDay();

        try {
            app(ReservacionService::class)->actualizar($reservacion, [
                'fecha_entrada' => $fechaEntrada->toDateString(),
                'fecha_salida' => $fechaSalida->toDateString(),
            ], fn (Reservacion $actual) => $this->validarCambioHuesped($actual, $huesped->id));
        } catch (ValidationException $e) {
            return response()->json(['message' => collect($e->errors())->flatten()->first(), 'errors' => $e->errors()], 422);
        }

        return response()->json([
            'message' => 'Reservación pospuesta correctamente.',
        ]);
    }

    private function validarCambioHuesped(Reservacion $actual, int $huespedId): void
    {
        if (! $this->reservacionPerteneceAlHuesped($actual, $huespedId) || ! $this->reservacionPuedeSerModificadaPorHuesped($actual)) {
            throw ValidationException::withMessages(['estado_reservacion' => 'Esta reservación ya no puede ser modificada por el huésped en su estado actual.']);
        }
    }

    private function huespedAutenticado(Request $request)
    {
        $user = $request->user()->load('huesped');

        if (! $user->huesped) {
            return response()->json([
                'message' => 'Perfil de huÃ©sped no encontrado.',
            ], 404);
        }

        return $user->huesped;
    }

    private function reservacionPerteneceAlHuesped(Reservacion $reservacion, int $huespedId): bool
    {
        return (int) $reservacion->huesped_id === $huespedId;
    }

    private function reservacionPuedeSerModificadaPorHuesped(Reservacion $reservacion): bool
    {
        return in_array($reservacion->estado_reservacion, self::ESTADOS_RESERVACION_MODIFICABLES_POR_HUESPED, true);
    }

    public function menuDelDia()
    {
        $fechaMenu = today();

        $menus = Menu::query()
            ->select([
                'id',
                'fecha_menu',
                'tipo_menu',
                'estado',
            ])
            ->with([
                'platos' => function ($query) {
                    $query
                        ->select([
                            'platos.id',
                            'nombre',
                            'descripcion',
                            'categoria',
                            'precio',
                            'imagen',
                            'estado',
                            'tiempo_preparacion',
                        ])
                        ->where('platos.estado', 'Disponible')
                        ->orderBy('menu_plato.orden');
                },
            ])
            ->whereDate('fecha_menu', $fechaMenu)
            ->where('estado', 'Publicado')
            ->orderBy('tipo_menu')
            ->get();

        Log::debug('API huesped menu del dia consultado.', [
            'fecha_today' => $fechaMenu->toDateString(),
            'menus_encontrados' => $menus->count(),
            'platos_asociados' => $menus->sum(fn (Menu $menu) => $menu->platos->count()),
        ]);

        $data = $menus->map(function (Menu $menu) {
            return [
                'id' => $menu->id,
                'fecha_menu' => $menu->fecha_menu?->toDateString(),
                'tipo_menu' => $menu->tipo_menu,
                'estado' => $menu->estado,
                'platos' => $menu->platos->map(function ($plato) {
                    return [
                        'id' => $plato->id,
                        'nombre' => $plato->nombre,
                        'descripcion' => $plato->descripcion,
                        'categoria' => $plato->categoria,
                        'precio' => $plato->precio,
                        'imagen' => $plato->imagen,
                        'estado' => $plato->estado,
                        'tiempo_preparacion' => $plato->tiempo_preparacion,
                        'orden' => $plato->pivot?->orden,
                    ];
                })->values(),
            ];
        })->values();

        return response()->json([
            'success' => true,
            'data' => $data,
            'message' => $data->isEmpty()
                ? 'No hay menu publicado para hoy.'
                : 'Menu del dia obtenido correctamente.',
        ]);
    }

    public function paquetes()
    {
        $paquetes = Paquete::query()
            ->select([
                'id',
                'nombre',
                'descripcion',
                'imagen',
                'tipo_habitacion',
                'tour_incluido',
                'incluye_desayuno',
                'incluye_almuerzo',
                'incluye_cena',
                'duracion_dias',
                'precio_total',
                'estado',
                'created_at',
            ])
            ->where('estado', 'Publicado')
            ->latest()
            ->get();

        return response()->json([
            'paquetes' => $paquetes,
        ]);
    }
}
