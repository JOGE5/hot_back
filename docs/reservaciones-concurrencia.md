# Exclusividad e idempotencia de reservaciones

La creación administrativa, la edición y la posposición podían consultar disponibilidad y guardar sin coordinarse sobre la misma habitación. Dos operaciones aceptadas podían terminar en reservas superpuestas. Además, un fallo del pago automático podía dejar una reserva confirmada sin pago.

## Comportamiento implementado

`ReservacionService` centraliza creación, actualización, disponibilidad e idempotencia. Dentro de una transacción adquiere las habitaciones por ID ascendente y después relee/bloquea la reserva. Revalida el estado actual, excluye la propia reserva y consulta conflictos con una lectura actual `FOR UPDATE`, evitando depender de una instantánea anterior de REPEATABLE-READ. La habitación existe y puede bloquearse aunque todavía no haya reservas. Los bloqueos se conservan hasta terminar la transacción exterior.

Se mantienen el margen de **dos días** y los estados que bloquean: **Pendiente de pago, Confirmada y En estadía**. Cancelada y Finalizada quedan fuera del filtro existente. Las escrituras futuras deben respetar el mismo servicio/protocolo; las actualizaciones SQL masivas no aplican automáticamente esta protección.

Las páginas de creación y edición de Filament incluyen relaciones y eventos locales en la transacción. El pago y su actualización de reserva también son atómicos. Un error obligatorio revierte la operación completa; una reserva legítimamente pendiente no genera un pago ficticio. Los flujos administrativos de check-in/check-out usan el servicio y se conserva la adaptación de API para que las vías de escritura sean coherentes.

El conflicto devuelve 422 con `message` en API; el panel muestra validación y notificación equivalentes. El selector de habitación tiene un mensaje explícito para el caso en que una selección quedó obsoleta. Los interbloqueos reconocidos tienen hasta tres intentos y un rechazo controlado al agotarse; los fallos ajenos a contención no se ocultan.

## Idempotencia y migración

La migración `2026_11_10_000000_create_reservacion_solicitudes_table` añade `reservacion_solicitudes`, con clave primaria derivada del actor/operación, huella del payload y FK a la reserva con eliminación restringida. La asociación y la reserva se confirman o revierten juntas. No se modifican migraciones anteriores ni se usa una unicidad de habitación/fechas exactas para resolver solapamientos.

En el panel, cada formulario genera `claveSolicitud`; el reenvío conserva esa clave y recupera la reserva original sin repetir pagos, acompañantes o hooks. Crear otra reserva genera una clave nueva. Reutilizar una clave con otros datos se rechaza en el servidor.

La API admite `Idempotency-Key` o `idempotency_key` en el JSON. La misma operación válida devuelve el mismo ID con el contrato de creación 201. La clave explícita conserva su asociación incluso tras cancelar; una operación nueva necesita otra clave. Para clientes antiguos sin clave se deduplica una reserva activa idéntica por usuario/habitación/fechas/personas. Tras liberar el periodo, esa compatibilidad permite otra reserva; no identifica permanentemente un reintento antiguo.

La migración se aplica con el proceso de despliegue habitual antes de servir el código actualizado. En la puesta en funcionamiento local previa se aplicó solo esta migración, después de un respaldo restaurado y verificado; sus archivos privados y datos no forman parte del commit.

## Evidencia anterior y cobertura

El diagnóstico y la corrección se verificaron sobre MariaDB **10.4.32/InnoDB**, aislamiento REPEATABLE-READ. La batería corregida registró **107 escenarios y 381 comprobaciones**. Los artefactos originales permanecen como evidencia local y no se versionan por contener información del entorno, capturas o datos auxiliares.

| Escenario | Antes | Después observado |
|---|---|---|
| Creación API/API | Una aceptación y un rechazo | Se conserva, 10/10 parejas |
| Panel/panel | Dos reservas superpuestas | Una aceptación, un rechazo y una reserva, 10/10 |
| API/panel | Dos reservas superpuestas | Una aceptación, un rechazo y una reserva, 10/10 |
| Dos posposiciones al mismo periodo | Ambas aceptadas | Solo una se traslada; la otra conserva sus fechas, 10/10 |
| Dos ediciones del panel al mismo periodo | Riesgo por consulta/escritura separadas | Solo una ocupa el destino, 5/5 |
| Cambios permitidos de habitación en sentidos opuestos | Sin protocolo común | Ambos válidos; orden de bloqueos ascendente, 5/5 |
| Reenvío con la misma clave | El panel duplicaba | Mismo ID, una reserva y ningún pago duplicado |
| Fallo inyectado del pago automático | Reserva confirmada sin pago | Reversión de reserva, pago y asociación |
| Fallo de acompañante después del pago | Sin cobertura atómica común | Reversión de todas las filas relacionadas |
| Cruces y margen de dos días | Rechazados secuencialmente | Se mantiene la regla; dos días exactos se permiten |

Se comprobaron procesos y conexiones diferentes, solapamiento temporal y espera efectiva por el bloqueo. Los 500 de las pruebas de integridad corresponden a errores deliberadamente inyectados; no se aceptan como respuesta normal de indisponibilidad. El agotamiento de interbloqueos se verificó mediante una excepción simulada; no se afirma haber forzado todos los interbloqueos naturales posibles.

Posteriormente se comprobó el panel real en navegador integrado: creación, selección obsoleta sobre periodo ocupado, guardado de nuevas fechas y doble clic con una única fila persistida. El doble clic no instrumentó la red para garantizar dos envíos efectivos; el replay del servidor se comprobó por separado con dos POST HTTP reales y el mismo ID. También se comprobaron las respuestas 422/200 de posposición mediante la API. Los registros anteriores se conservaron mediante comparación de huellas. El recorrido del cliente Vue no forma parte de esta corrección administrativa.

## Reproducción

El [arnés de integración](../tests/Integration/Reservaciones/README.md) permite regenerar y verificar la evidencia con una instancia aislada y credenciales suministradas por entorno. Los runners mantienen las mismas comprobaciones del diagnóstico; no se incluyen credenciales, tokens, resultados generados, capturas, logs ni respaldos.

En la preparación del commit se contrastaron los hashes funcionales con el manifiesto de la puesta en marcha, se revisó la evidencia anterior y se comprobó sintaxis. La adaptación de las pruebas para Git afecta a sus rutas y a la configuración privada de credenciales; no modifica las reglas funcionales. Una batería finita no prueba ausencia universal de carreras: las nuevas vías de escritura deben mantener la misma disciplina de transacciones y bloqueos.
