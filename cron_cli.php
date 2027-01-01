<?php
/**
 * Sevimotor Gestor Avanzado de Crons — lanzador por línea de comandos.
 *
 * Es el método recomendado: PHP se ejecuta directamente, sin pasar por el
 * servidor web, así que el latido no ocupa ningún proceso de la web mientras
 * dura y no compite con las visitas ni con los crons de otros dominios.
 *
 *   Plesk:  Tareas programadas -> "Ejecutar un script PHP" -> este fichero
 *   cPanel: Trabajos de cron   -> php /ruta/a/modules/sevimotorcrons/cron_cli.php
 *
 * Las instrucciones exactas para cada panel, con las rutas de esta
 * instalación ya rellenas, están en la configuración del módulo.
 */

// Nunca desde el navegador: por web ya existe la URL con token.
if (PHP_SAPI !== 'cli') {
    if (!headers_sent()) {
        header('HTTP/1.1 403 Forbidden');
    }
    exit('Este script solo se puede ejecutar desde la línea de comandos.');
}

$ps_root = realpath(dirname(__FILE__) . '/../..');
if ($ps_root === false || !is_file($ps_root . '/config/config.inc.php')) {
    fwrite(STDERR, '[sevimotorcrons] No se encuentra config/config.inc.php de PrestaShop (buscado en ' . dirname(__FILE__) . "/../..).\n");
    exit(2);
}

// PrestaShop detecta la línea de comandos por sí mismo y rellena HTTP_HOST,
// SERVER_NAME y REMOTE_ADDR con los datos de la tienda por defecto
// (Shop::initialize). No hay que inventarse esas variables aquí: si se definiera
// REMOTE_ADDR a mano, podría dejar de reconocer que está en línea de comandos.
if (!isset($_SERVER['REQUEST_METHOD'])) {
    $_SERVER['REQUEST_METHOD'] = 'GET';
}

chdir($ps_root);
require_once $ps_root . '/config/config.inc.php';

if (!Module::isInstalled('sevimotorcrons') || !Module::isEnabled('sevimotorcrons')) {
    fwrite(STDERR, "[sevimotorcrons] El módulo no está instalado o está desactivado.\n");
    exit(3);
}

require_once _PS_MODULE_DIR_ . 'sevimotorcrons/classes/SevimotorCronRunner.php';

$runner = new SevimotorCronRunner('cli');
$result = $runner->run();

// Resumen por la salida estándar: es lo que muestra Plesk al pulsar
// "Ejecutar ahora". En la tarea programada normal se descarta.
echo implode(PHP_EOL, $result['lines']) . PHP_EOL;

// Código de salida:
//  0 -> el latido se ha ejecutado (aunque alguna URL hija haya fallado: de eso
//       ya avisa el módulo por email, no hace falta un segundo correo del panel)
//  1 -> el propio latido no ha podido ejecutarse: esto sí debe avisar el panel
if ($result['state'] === 'error') {
    fwrite(STDERR, "[sevimotorcrons] El latido no pudo completarse. Revisa el log del módulo.\n");
    exit(1);
}

exit(0);
