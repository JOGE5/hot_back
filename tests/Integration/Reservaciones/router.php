<?php

require __DIR__.'/bootstrap.php';
use App\Filament\Resources\Reservacions\Pages\CreateReservacion;
use App\Filament\Resources\Reservacions\Pages\EditReservacion;
use App\Models\Pago;
use App\Models\Reservacion;
use App\Models\ReservacionAcompanante;
use App\Models\User;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

$body = json_decode(file_get_contents('php://input'), true) ?? [];
$meta = ['pid' => getmypid(), 'connection' => DB::selectOne('select connection_id() id')->id, 'start' => microtime(true)];
header('Content-Type: application/json');
DB::listen(function ($q) use (&$meta) {
    if (str_contains($q->sql, 'DATE_ADD') || str_contains(strtolower($q->sql), 'for update') || str_contains($q->sql, 'insert ignore into `reservacion_solicitudes`')) {
        $meta['sql'][] = ['query' => $q->sql, 'ms' => $q->time];
        if(str_contains($q->sql,'from `habitaciones`') && str_contains(strtolower($q->sql),'for update')) $meta['room_ids'][] = $q->bindings[0];
    }
});
function barrier(string $name): void
{
    $name = preg_replace('/[^a-zA-Z0-9_-]/', '', $name);
    $dir = RESERVATION_TEST_RUNTIME_DIR.'/barrier-'.$name;
    if (! is_dir($dir)) {
        @mkdir($dir);
    }
    file_put_contents($dir.'/'.getmypid(), 'ready');
    $until = microtime(true) + 12;
    while (count(glob($dir.'/*')) < 2) {
        if (microtime(true) > $until) {
            throw new RuntimeException('Barrier timeout');
        } usleep(1000);
    }
}
$coordinated = false;
$held = false;
// Synchronize before acquiring the room, never after it: the loser must wait.
DB::connection()->beforeExecuting(function ($sql) use (&$coordinated, &$meta, $body) {
    if (isset($body['_barrier']) && ($body['_gate'] ?? 'room') === 'room' && ! $coordinated && str_contains($sql, 'from `habitaciones`') && str_contains(strtolower($sql), 'for update')) {
        $coordinated = true;
        $meta['lock_attempt'] = microtime(true);
        barrier($body['_barrier']);
    }
});
DB::listen(function ($q) use (&$held, &$meta, $body) {
    if (! $held && str_contains($q->sql, 'from `habitaciones`') && str_contains(strtolower($q->sql), 'for update')) {
        $held = true;
        $meta['lock_acquired'] = microtime(true);
        if (! empty($body['_hold_ms'])) {
            usleep((int) $body['_hold_ms'] * 1000);
        }
    }
});
if (isset($body['_barrier']) && ($body['_gate'] ?? '') === 'request') {
    barrier($body['_barrier']);
}
try {
    $mode = $body['_mode'] ?? 'api';
    if ($mode === 'reset') {
        DB::statement('SET FOREIGN_KEY_CHECKS=0');
        foreach (['reservacion_solicitudes', 'reservacion_acompanantes', 'pagos', 'reservaciones'] as $table) {
            DB::table($table)->truncate();
        } DB::statement('SET FOREIGN_KEY_CHECKS=1');
        $result = ['reset' => true];
    } elseif ($mode === 'inspect') {
        $result = ['rows' => Reservacion::orderBy('id')->get(['id', 'huesped_id', 'habitacion_id', 'fecha_entrada', 'fecha_salida', 'estado_reservacion', 'estado_pago']), 'blocking' => Reservacion::bloqueantesDisponibilidad()->count(), 'payments' => Pago::count(), 'companions' => ReservacionAcompanante::count(), 'requests' => DB::table('reservacion_solicitudes')->count()];
    } elseif ($mode === 'probe') {
        barrier($body['_barrier']);
        usleep(300000);
        $result = ['parallel' => true];
    } elseif ($mode === 'payment') {
        $p = Pago::create(['reservacion_id' => $body['id'], 'monto' => 100, 'metodo_pago' => 'Efectivo', 'estado_pago' => 'Confirmado']);
        $result = ['payment_id' => $p->id];
    } elseif ($mode === 'retry-exhaustion') {
        $meta['attempts'] = 0;
        app(\App\Services\ReservacionService::class)->atomica(function() use (&$meta) {
            $meta['attempts']++;
            throw new \Illuminate\Database\DeadlockException('Deadlock found when trying to get lock (DIAGNOSTIC injected)', 0);
        });
    } elseif ($mode === 'service-update') {
        $referencia = Reservacion::findOrFail($body['id']);
        if (!empty($body['_stale_status'])) DB::table('reservaciones')->where('id',$referencia->id)->update(['estado_reservacion'=>$body['_stale_status']]);
        $r = app(\App\Services\ReservacionService::class)->actualizar($referencia,$body['changes']);
        $result = ['id'=>$r->id];
    } elseif ($mode === 'panel') {
        Filament\Facades\Filament::setCurrentPanel(Filament\Facades\Filament::getPanel('admin'));
        Auth::login(User::where('email', 'admin@example.invalid')->firstOrFail());
        $test = isset($body['_id']) ? Livewire\Livewire::test(EditReservacion::class, ['record' => $body['_id']]) : Livewire\Livewire::test(CreateReservacion::class);
        $data = $body;
        foreach (array_keys($data) as $k) {
            if (str_starts_with($k, '_')) {
                unset($data[$k]);
            }
        }
        $data += ['metodo_pago' => 'Efectivo', 'origen_reservacion' => 'Recepción presencial', 'total' => 1000, 'acompanantes' => []];
        $room = $data['habitacion_id'];
        unset($data['habitacion_id']);
        $data['habitacion_id'] = $room;
        $test->fillForm($data);
        if (isset($body['_operation'])) {
            $test->set('claveSolicitud', $body['_operation']);
        }
        if (! empty($body['_fail_pago'])) {
            Pago::creating(function () {
                throw new RuntimeException('DIAGNOSTIC injected payment storage failure');
            });
        }
        if(!empty($body['_fail_companion'])) ReservacionAcompanante::creating(function(){throw new RuntimeException('DIAGNOSTIC injected companion storage failure');});
        $test->call(isset($body['_id']) ? 'save' : 'create');
        $errors = $test->errors();
        $r = $test->instance()->getRecord();
        http_response_code($r && ! $errors->count() ? 201 : 422);
        $result = ['id' => $r?->id, 'errors' => $errors->toArray(), 'transport' => 'Livewire::test full component create'];
    } else {
        $user = $body['_user'] ?? 0;
        $tokens = json_decode(file_get_contents(RESERVATION_TEST_RUNTIME_DIR.'/tokens.json'), true);
        $path = $body['_path'] ?? '/api/huesped/reservaciones';
        $verb = $body['_verb'] ?? 'POST';
        $bodyKey = $body['_operation'] ?? (string) Str::uuid();
        $sinClave = ! empty($body['_without_key']);
        foreach (array_keys($body) as $k) {
            if (str_starts_with($k, '_')) {
                unset($body[$k]);
            }
        }
        $req = Request::create($path, $verb, [], [], [], ['HTTP_ACCEPT' => 'application/json', 'CONTENT_TYPE' => 'application/json', 'HTTP_AUTHORIZATION' => 'Bearer '.$tokens[$user], 'HTTP_IDEMPOTENCY_KEY' => $bodyKey], json_encode($body));
        if($sinClave) $req->headers->remove('Idempotency-Key');
        $kernel = $app->make(Kernel::class);
        $resp = $kernel->handle($req);
        http_response_code($resp->getStatusCode());
        $raw = json_decode($resp->getContent(), true);
        $result = ['message' => $raw['message'] ?? null, 'id' => $raw['reservacion']['id'] ?? null, 'errors' => $raw['errors'] ?? null];
        $kernel->terminate($req, $resp);
    }
} catch (ValidationException $e) {
    http_response_code(422);
    $result = ['errors' => $e->errors()];
} catch (Throwable $e) {
    http_response_code(500);
    $result = ['exception' => get_class($e), 'message' => $e->getMessage()];
}
$meta['end'] = microtime(true);
echo json_encode(['meta' => $meta, 'result' => $result]);
