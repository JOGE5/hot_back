# Pruebas de integración de reservaciones

Arnés extraído de las pruebas del diagnóstico. Ejecuta el kernel HTTP/rutas/Sanctum de la API y los componentes completos de creación/edición de Filament mediante `Livewire::test`. No depende de un frontend separado.

## Preparación

Requiere PHP y las dependencias de Composer del proyecto, Python 3 y una instancia **nueva y vacía** de MariaDB 10.4.32/InnoDB exclusiva de pruebas:

- Host: `127.0.0.1`.
- Puerto: `33317`.
- Base: `hot_diagnostic_fix`.
- Usuario con permisos de migración y escritura únicamente sobre ese entorno aislado.

El bootstrap fuerza ese destino y lo comprueba antes de escribir. Si hay configuración cacheada que apunta a otra base, la guarda impide continuar. Las suites restablecen sus tablas entre intentos; **no deben ejecutarse sobre datos que deban conservarse**. `setup.php` crea migraciones y fixtures; no es idempotente y necesita una base nueva para que los identificadores sean reproducibles.

Configure las siguientes variables en cada proceso del arnés desde su entorno privado, sin guardar sus valores en Git:

```text
HOT_RESERVATION_TEST_DB_USERNAME
HOT_RESERVATION_TEST_DB_PASSWORD
HOT_RESERVATION_TEST_RUNTIME_DIR
```

El directorio runtime debe existir fuera del repositorio, con permisos 0700. Puede prepararse con `mktemp -d` y compartirse entre las terminales. Contiene tokens generados para usuarios ficticios y archivos de barrera; los tokens se escriben con permisos 0600. Las contraseñas de fixtures se generan aleatoriamente y no se imprimen. Las credenciales de la instancia de pruebas no tienen valores predeterminados en el código.

Desde la raíz del proyecto, con ese entorno preparado:

```bash
php tests/Integration/Reservaciones/setup.php
```

En dos terminales independientes, con las mismas variables:

```bash
php -S 127.0.0.1:38136 tests/Integration/Reservaciones/router.php
```

```bash
php -S 127.0.0.1:38137 tests/Integration/Reservaciones/router.php
```

En otra terminal, ejecute las suites sucesivamente:

```bash
python3 tests/Integration/Reservaciones/run.py
python3 tests/Integration/Reservaciones/run_extra.py
python3 tests/Integration/Reservaciones/verify.py
```

Los resultados JSON y logs generados están excluidos de Git. No agregue tokens, credenciales ni volcados de bases al repositorio. Al terminar, detenga solo estos servidores de pruebas y gestione el runtime privado y la instancia de pruebas según su entorno.

## Qué se comprueba

- API/API, panel/panel y API/panel con dos procesos HTTP, conexiones independientes y una habitación sin reservas.
- Posposiciones y ediciones simultáneas; conservación del periodo de la solicitud rechazada.
- Cambios de habitación en orden de bloqueo ascendente.
- Doble envío con clave, replay secuencial, payload distinto y compatibilidad API sin clave.
- Reversión completa ante fallos de pago y acompañantes; ausencia de pagos inventados para pendientes.
- Solapamientos, ambos lados del margen de dos días, estados bloqueantes y habitaciones diferentes.
- Revalidación de estado obsoleto y agotamiento de una excepción de interbloqueo simulada.

La barrera actúa antes de adquirir la habitación; el ganador retiene el bloqueo 250 ms y el verificador exige contención real. Para la misma operación, se coordina el inicio porque el perdedor ya espera en la fila de idempotencia. Se registran PID, conexión, tiempos, respuestas y filas finales; contar dos reservas en periodos válidos no se confunde con un cruce.

Las respuestas 201/422 del adaptador para el panel resumen éxito/validación del componente: no describen el protocolo HTTP nativo de Livewire. No se prueban login facial, CSRF ni navegación de un cliente separado mediante este arnés. El recorrido manual previo en navegador se documenta en [la documentación de la corrección](../../../docs/reservaciones-concurrencia.md).

`router.php` es exclusivamente una herramienta de pruebas local, con restablecimiento de fixtures e inyección de fallos. No es una ruta de Laravel ni debe publicarse. Los modos de preparación directa del servicio están identificados como fixtures; no se presentan como pasos de navegador.

Las fechas sintéticas de la suite están fijadas en 2027. Si se repite después de esas fechas, deben trasladarse coherentemente todas las fechas de los runners y sus verificaciones antes de ejecutar; no se debe relajar la regla de fechas de la aplicación.
