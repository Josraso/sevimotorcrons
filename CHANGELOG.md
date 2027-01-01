# Cambios

## 7.4.0 — 2027-01-01

- Pantalla nueva con tres pestañas: Crons, Log y Configuración. El estado del cron maestro está siempre a la vista.
- Cada cron ocupa una línea con su nombre, cuándo se ejecuta, el último resultado y la próxima vez. Sus campos se abren al pulsar el lápiz.
- Los crons que fallan salen arriba, en rojo y con el motivo, y hay un contador de errores.
- Buscador y filtro de crons con error o desactivados.
- Botón para duplicar un cron.
- Activar, desactivar o quitar un cron se guarda al momento.
- El log empieza por lo más reciente.
- Las instrucciones del servidor están plegadas cuando el cron ya funciona.
- Aviso si el servidor recorta el formulario por tener muchos crons, en vez de perder los últimos.

## 7.3.0 — 2027-01-01

- Cada URL puede llevar un nombre. Se escribe encima de la dirección y sale también en el registro, en los correos y en los resultados.

## 7.2.0 — 2027-01-01

- Los avisos llegan cuando una URL empieza a fallar y cuando se recupera, no en cada ejecución fallida. Si el correo no sale, se vuelve a intentar en el siguiente fallo.
- Cada URL tiene su tiempo máximo de espera, de 90 segundos a 30 minutos.
- Botón para ejecutar al momento una URL desde la lista, con el resultado en pantalla y sin cambiar su programación.

## 7.1.0 — 2027-01-01

**Arreglos**

- Una URL diaria, semanal o mensual recién añadida (o a la que se le cambia la hora) ya no se lanza en el siguiente latido: espera a su hora.
- Si una URL tarda demasiado en responder, ya no se reintenta: seguía en marcha y se lanzaba por duplicado. Se avisa de que no terminó a tiempo.
- Guardar la configuración mientras el cron está trabajando ya no se pierde ni se mezcla con los resultados de ese latido.
- Si al guardar hay un dato mal, el formulario conserva todo lo que habías escrito.
- El formulario guarda bien en PrestaShop 8 y 9.
- Se puede poner la misma URL varias veces con horarios distintos.
- Se admiten direcciones con corchetes o exclamaciones, y se rechazan las que no empiezan por http:// o https://.
- Con la tienda en mantenimiento, el cron lanzado por URL sigue funcionando.
- La «Próxima» ejecución que se muestra es la real cuando una URL va con retraso, y las semanales no se saltan un día en el cambio de hora.
- Una URL desactivada conserva el resultado de su última ejecución.
- En multitienda, el panel y el cron usan los mismos ajustes.

**Mejoras**

- Los avisos salen con el correo configurado en la tienda (SMTP incluido). Si falla, se usa el del servidor y se anota en el registro.
- El registro, que contiene las claves de los crons, ya no está en una dirección adivinable.
- Aviso en la configuración si la carpeta del registro no tiene permisos de escritura.
- Cualquier respuesta 2xx cuenta como correcta, no solo la 200.
- Actualizaciones desde la propia tienda.

## 7.0.0

- Una sola tarea en el servidor, por script PHP o por URL, con frecuencia propia para cada URL.
- Reintentos, registro, detección de latidos perdidos y aviso por correo.
