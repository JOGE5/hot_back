<?php

require __DIR__.'/bootstrap.php';
use App\Models\Habitacion;
use App\Models\Huesped;
use App\Models\Role;
use App\Models\User;
use Illuminate\Support\Facades\Artisan;

Artisan::call('migrate', ['--force' => true]);
echo Artisan::output();
for ($i = 1; $i <= 2; $i++) {
    $u = User::create(['name' => 'Diagnostic '.$i, 'email' => "diagnostic$i@example.invalid", 'password' => bin2hex(random_bytes(32)), 'estado' => true]);
    Huesped::create(['user_id' => $u->id, 'nombres' => 'Diagnostic', 'apellido_paterno' => (string) $i, 'tipo_documento' => 'CI', 'numero_documento' => 'DIAG'.$i, 'fecha_nacimiento' => '1990-01-01']);
    $tokens[] = $u->createToken('diagnostic')->plainTextToken;
    Habitacion::create(['numero' => 'DIAG'.$i, 'tipo' => 'Simple', 'capacidad' => 2, 'precio_noche' => 100, 'estado' => 'Disponible', 'activo' => true]);
}
file_put_contents(RESERVATION_TEST_RUNTIME_DIR.'/tokens.json', json_encode($tokens));
chmod(RESERVATION_TEST_RUNTIME_DIR.'/tokens.json', 0600);
$role = Role::create(['nombre' => 'ADMIN', 'estado' => true]);
User::create(['email' => 'admin@example.invalid', 'name' => 'Diagnostic Admin', 'password' => bin2hex(random_bytes(32)), 'estado' => true, 'role_id' => $role->id]);
echo json_encode($d->select('SELECT VERSION() version, @@tx_isolation isolation_level, DATABASE() db'))."\n";
