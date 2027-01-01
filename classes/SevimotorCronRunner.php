<?php
/**
 * Motor de ejecución del cron maestro, compartido por los dos lanzadores:
 *  - controllers/front/cron.php  (llamada por URL)
 *  - cron_cli.php                (script PHP por línea de comandos)
 * Ambos ejecutan exactamente este mismo código; solo cambia cómo se muestra
 * el resultado.
 */
if (!defined('_PS_VERSION_')) {
    exit;
}

require_once dirname(__FILE__) . '/SevimotorCronScheduler.php';

class SevimotorCronRunner
{
    /** Tamaño máximo del log antes del recorte de seguridad. */
    const LOG_MAX_BYTES = 2097152;
    /** Líneas que se conservan cuando salta el recorte de seguridad. */
    const LOG_KEEP_LINES = 8000;
    /** La purga por antigüedad se hace como mucho una vez por hora. */
    const PURGE_EVERY_SECONDS = 3600;

    protected $source;
    protected $logs_dir;
    protected $log_file;
    protected $lock_file;

    public function __construct($source = 'web')
    {
        $this->source = ($source === 'cli') ? 'cli' : 'web';
        $this->logs_dir = self::prepareLogsDir();
        $this->log_file = self::getLogFile();
        $this->lock_file = $this->logs_dir . '/cron.lock';
    }

    /* ------------------------------------------------------------------ */
    /*  Carpeta y fichero de log                                          */
    /* ------------------------------------------------------------------ */

    public static function getLogsDir()
    {
        return _PS_MODULE_DIR_ . 'sevimotorcrons/logs';
    }

    /**
     * El log contiene las URLs de los crons con sus claves. El .htaccess no
     * sirve en servidores solo con nginx, así que el nombre no es adivinable.
     */
    public static function getLogFile()
    {
        return self::getLogsDir() . '/cron-' . Tools::substr(md5(_COOKIE_KEY_ . 'sevimotorcrons-log'), 0, 20) . '.log';
    }

    /**
     * Crea y protege la carpeta del log y conserva el log de versiones anteriores.
     */
    public static function prepareLogsDir()
    {
        $dir = self::getLogsDir();
        if (!is_dir($dir)) {
            @mkdir($dir, 0755, true);
        }
        if (!is_dir($dir)) {
            return $dir;
        }

        $rules = "<IfModule mod_authz_core.c>\n    Require all denied\n</IfModule>\n"
            . "<IfModule !mod_authz_core.c>\n    Order deny,allow\n    Deny from all\n</IfModule>\n";
        if (!is_file($dir . '/.htaccess') || @file_get_contents($dir . '/.htaccess') !== $rules) {
            @file_put_contents($dir . '/.htaccess', $rules);
        }
        if (!is_file($dir . '/index.php')) {
            @file_put_contents($dir . '/index.php', "<?php\nheader('Location: ../');\nexit;\n");
        }
        if (is_file($dir . '/cron.log') && !is_file(self::getLogFile())) {
            @rename($dir . '/cron.log', self::getLogFile());
        }

        return $dir;
    }

    /* ------------------------------------------------------------------ */
    /*  Lectura de configuración (también la usa el panel de admin)       */
    /* ------------------------------------------------------------------ */

    /**
     * Todos los ajustes son comunes a la instalación. Con multitienda, si cada
     * lado leyera "su" tienda, el cron y el panel verían valores distintos.
     */
    public static function conf($key)
    {
        return Configuration::getGlobalValue($key);
    }

    public static function getConfigKeys()
    {
        return array(
            'SEVIMOTOR_CRON_TOKEN', 'SEVIMOTOR_CRON_URLS', 'SEVIMOTOR_CRON_STATUS', 'SEVIMOTOR_CRON_EMAIL',
            'SEVIMOTOR_CRON_RETRIES', 'SEVIMOTOR_CRON_RETRY_WAIT', 'SEVIMOTOR_LOG_RETENTION_DAYS',
            'SEVIMOTOR_TICK_MINUTES', 'SEVIMOTOR_NOTIFY_MISSED', 'SEVIMOTOR_LAST_TICK',
            'SEVIMOTOR_LAST_TICK_SOURCE', 'SEVIMOTOR_LAST_PURGE',
        );
    }

    /**
     * Multitienda: las versiones anteriores a la 7.1.0 podían guardar los ajustes
     * por tienda. Los reúne en los comunes sin perder ninguna URL y borra los sueltos.
     */
    public static function unifyShops()
    {
        if (!Shop::isFeatureActive()) {
            return;
        }

        $where = '`name` IN (\'' . implode('\', \'', self::getConfigKeys()) . '\') AND (`id_shop` > 0 OR `id_shop_group` > 0)';
        $rows = Db::getInstance()->executeS(
            'SELECT `name`, `value`, `id_shop` FROM `' . _DB_PREFIX_ . 'configuration` WHERE ' . $where . ' ORDER BY `id_shop`',
            true,
            false
        );
        if (!is_array($rows) || empty($rows)) {
            return;
        }

        $default_shop = (int) Configuration::get('PS_SHOP_DEFAULT');
        $lists = array();
        $statuses = array(self::getStatusMap());
        $values = array();
        foreach ($rows as $row) {
            $id_shop = (int) $row['id_shop'];
            if ($row['name'] === 'SEVIMOTOR_CRON_URLS') {
                $lists[$id_shop] = self::decodeUrls($row['value']);
            } elseif ($row['name'] === 'SEVIMOTOR_CRON_STATUS') {
                $map = json_decode((string) $row['value'], true);
                $statuses[] = is_array($map) ? $map : array();
            } elseif (!isset($values[$row['name']]) || $id_shop === $default_shop) {
                // Manda la tienda por defecto: es la que usa el cron por línea de comandos
                $values[$row['name']] = $row['value'];
            }
        }

        if (!empty($lists)) {
            if (!isset($lists[$default_shop])) {
                array_unshift($lists, self::getUrlsList());
            }
            $merged = array();
            foreach ($lists as $list) {
                foreach ($list as $row) {
                    $merged[md5(json_encode($row))] = $row;
                }
            }
            Configuration::updateGlobalValue('SEVIMOTOR_CRON_URLS', self::encode(array_values($merged)));
        }

        $status_map = array();
        foreach ($statuses as $map) {
            foreach ($map as $key => $info) {
                $ts = isset($info['last_run_ts']) ? (int) $info['last_run_ts'] : 0;
                if (!isset($status_map[$key]) || $ts > (int) $status_map[$key]['last_run_ts']) {
                    $info['last_run_ts'] = $ts;
                    $status_map[$key] = $info;
                }
            }
        }
        Configuration::updateGlobalValue('SEVIMOTOR_CRON_STATUS', self::encode($status_map));

        foreach ($values as $name => $value) {
            Configuration::updateGlobalValue($name, $value);
        }

        Db::getInstance()->delete('configuration', $where);
    }

    /**
     * JSON apto para Configuration, que quita las etiquetas HTML al guardar: un
     * "<" dentro de un mensaje de error dejaba el JSON cortado.
     */
    public static function encode($data)
    {
        return json_encode($data, JSON_HEX_TAG | JSON_PARTIAL_OUTPUT_ON_ERROR);
    }

    /**
     * Clave de cada fila en el mapa de estados: la URL. Si la misma URL está
     * varias veces con horarios distintos, las repetidas llevan además su número.
     *
     * @return array las mismas filas, cada una con su 'key'
     */
    public static function withKeys(array $rows)
    {
        $seen = array();
        foreach ($rows as $i => $row) {
            $n = isset($seen[$row['url']]) ? $seen[$row['url']] + 1 : 1;
            $seen[$row['url']] = $n;
            $rows[$i]['key'] = $row['url'] . ($n > 1 ? ' #' . $n : '');
        }

        return $rows;
    }

    public static function getUrlsList()
    {
        return self::decodeUrls(self::conf('SEVIMOTOR_CRON_URLS'));
    }

    protected static function decodeUrls($raw)
    {
        $decoded = json_decode((string) $raw, true);

        if (!is_array($decoded)) {
            $lines = array_filter(array_map('trim', explode("\n", (string) $raw)));
            $decoded = array();
            foreach ($lines as $line) {
                $decoded[] = array('url' => $line, 'enabled' => true);
            }
        }

        $out = array();
        foreach ($decoded as $row) {
            $out[] = SevimotorCronScheduler::normalize($row);
        }

        return $out;
    }

    public static function getStatusMap()
    {
        $decoded = json_decode((string) self::conf('SEVIMOTOR_CRON_STATUS'), true);
        return is_array($decoded) ? $decoded : array();
    }

    /**
     * Guarda el resultado de UNA fila sobre lo que haya en ese momento en la base
     * de datos: un latido puede durar minutos y entretanto se puede haber guardado
     * la configuración, que no hay que machacar con el mapa leído al empezar.
     */
    protected function saveStatus($key, array $info)
    {
        $map = $this->readStatusNow();
        // Si al guardar se ha fijado una marca posterior (cambio de horario), manda esa
        if (isset($map[$key]['last_run_ts'])) {
            $info['last_run_ts'] = max($info['last_run_ts'], (int) $map[$key]['last_run_ts']);
        }
        $map[$key] = $info;
        Configuration::updateGlobalValue('SEVIMOTOR_CRON_STATUS', self::encode($map));
    }

    /** Mapa de estados leído de la base de datos, sin la caché de Configuration */
    protected function readStatusNow()
    {
        $raw = Db::getInstance()->getValue(
            'SELECT `value` FROM `' . _DB_PREFIX_ . 'configuration`'
            . ' WHERE `name` = \'SEVIMOTOR_CRON_STATUS\' AND (`id_shop` IS NULL OR `id_shop` = 0) AND (`id_shop_group` IS NULL OR `id_shop_group` = 0)',
            false
        );
        $map = json_decode((string) $raw, true);

        return is_array($map) ? $map : array();
    }

    /**
     * Apunta que el fallo de estas filas ya se ha avisado. Solo se llama si el
     * correo ha salido: si no, se vuelve a intentar en el siguiente fallo.
     */
    protected function markAlerted(array $keys)
    {
        $map = $this->readStatusNow();
        foreach ($keys as $key) {
            if (isset($map[$key])) {
                $map[$key]['alerted'] = 1;
            }
        }
        Configuration::updateGlobalValue('SEVIMOTOR_CRON_STATUS', self::encode($map));
    }

    /**
     * Estado que se guarda de una fila tras ejecutarla. Mientras siga fallando
     * conserva desde cuándo falla y si ya se avisó.
     */
    protected function buildInfo($is_ok, $http_code, $message, $mark, array $before)
    {
        $info = array(
            'status' => $is_ok ? 'ok' : 'error',
            'http_code' => $http_code,
            'message' => $message,
            'last_run' => date('d/m/Y H:i:s'),
            'last_run_ts' => $mark,
        );
        if (!$is_ok) {
            $info['fail_since'] = !empty($before['fail_since']) ? $before['fail_since'] : $info['last_run'];
            $info['alerted'] = empty($before['alerted']) ? 0 : 1;
        }

        return $info;
    }

    public static function getAllowedTicks()
    {
        return array(1, 2, 5, 10, 15);
    }

    public static function getTickMinutes()
    {
        $v = (int) self::conf('SEVIMOTOR_TICK_MINUTES');
        return in_array($v, self::getAllowedTicks(), true) ? $v : 5;
    }

    public static function isMissedNotifyEnabled()
    {
        $v = self::conf('SEVIMOTOR_NOTIFY_MISSED');
        // Si la clave no existe (módulo actualizado sin pasar por instalación),
        // el aviso queda activado por defecto.
        return $v === false ? true : (bool) (int) $v;
    }

    public static function sourceLabel($source)
    {
        return $source === 'cli' ? 'script PHP' : 'URL';
    }

    /* ------------------------------------------------------------------ */
    /*  Ejecución                                                          */
    /* ------------------------------------------------------------------ */

    /**
     * Ejecuta un latido. Devuelve:
     *  state   => done | idle | locked | error
     *  results => lista de array(url, status: ok|error|pending|skipped, detail)
     *  lines   => líneas escritas en el log durante este latido
     *  failed  => URLs que fallaron tras agotar los reintentos
     */
    public function run()
    {
        @set_time_limit(0);
        @ignore_user_abort(true);

        self::unifyShops();

        $now_ts = time();
        $stamp = date('d/m/Y H:i:s', $now_ts);
        $src = self::sourceLabel($this->source);
        $tick = self::getTickMinutes();

        $result = array('state' => 'done', 'results' => array(), 'lines' => array(), 'failed' => 0);

        // El latido se registra ANTES del bloqueo: si la ejecución anterior sigue
        // en marcha, el cron está vivo igualmente y no debe contar como perdido.
        $missed = $this->registerHeartbeat($now_ts, $tick);

        $lock = @fopen($this->lock_file, 'c');
        if ($lock === false) {
            $this->logLine($result, "=== Ejecución iniciada: $stamp === ($src) [ERROR] No se pudo abrir el fichero de bloqueo; no se ejecuta nada.");
            $result['state'] = 'error';
            return $result;
        }

        if (!flock($lock, LOCK_EX | LOCK_NB)) {
            fclose($lock);
            $this->logLine($result, "=== Ejecución iniciada: $stamp === ($src) Latido omitido: la ejecución anterior sigue en curso.");
            if ($missed !== null) {
                $this->logLine($result, '[AVISO] ' . $missed);
                if (self::isMissedNotifyEnabled()) {
                    $this->sendAlertEmail(array($missed));
                }
            }
            $result['state'] = 'locked';
            return $result;
        }

        try {
            $this->maybePurge($now_ts);
            $this->execute($result, $now_ts, $stamp, $src, $tick, $missed);
        } catch (Exception $e) {
            $this->logLine($result, '[ERROR] Excepción no controlada: ' . $e->getMessage());
            $result['state'] = 'error';
        } catch (Throwable $e) {
            // PHP 7+: los errores fatales (Error) no heredan de Exception.
            // En PHP 5.6 esta rama simplemente nunca se usa.
            $this->logLine($result, '[ERROR] Error no controlado: ' . $e->getMessage());
            $result['state'] = 'error';
        }

        flock($lock, LOCK_UN);
        fclose($lock);

        return $result;
    }

    protected function execute(array &$result, $now_ts, $stamp, $src, $tick, $missed)
    {
        $rows = self::withKeys(self::getUrlsList());
        $status_map = self::getStatusMap();

        // 1) Decidir (instantáneo) qué toca, qué no y qué está desactivado.
        $due = array();
        $pending = array();
        $disabled = array();

        foreach ($rows as $row) {
            if ($row['url'] === '') {
                continue;
            }
            if (empty($row['enabled'])) {
                $disabled[] = $row;
                continue;
            }
            $last = isset($status_map[$row['key']]['last_run_ts']) ? (int) $status_map[$row['key']]['last_run_ts'] : 0;
            if (SevimotorCronScheduler::isDue($row, $last, $now_ts)) {
                $due[] = $row;
            } else {
                $pending[] = array('row' => $row, 'next' => SevimotorCronScheduler::nextRun($row, $last, $now_ts));
            }
        }

        foreach ($disabled as $row) {
            $result['results'][] = array('url' => SevimotorCronScheduler::label($row), 'status' => 'skipped', 'detail' => '');
        }

        foreach ($pending as $p) {
            $result['results'][] = array(
                'url' => SevimotorCronScheduler::label($p['row']),
                'status' => 'pending',
                'detail' => $p['next'] !== null ? 'próxima: ' . $this->fmtNext($p['next'], $tick) : '',
            );
        }

        $alerts = array();
        $recovered = array();
        $to_mark = array();
        if ($missed !== null && self::isMissedNotifyEnabled()) {
            $alerts[] = $missed;
        }

        // 2) Latido sin nada que hacer: UNA sola línea en el log, no un bloque.
        //    Con latidos cada 5 minutos, escribir cuatro líneas "NO TOCA" en cada
        //    uno llenaba el log de ruido y el recorte por tamaño se comía los días.
        if (empty($due)) {
            $next_min = null;
            foreach ($pending as $p) {
                if ($p['next'] !== null && ($next_min === null || $p['next'] < $next_min)) {
                    $next_min = $p['next'];
                }
            }
            $line = "=== Ejecución iniciada: $stamp === ($src) Nada que ejecutar";
            if ($next_min !== null) {
                $line .= ' · próxima: ' . $this->fmtNext($next_min, $tick);
            }
            $this->logLine($result, $line);
            if ($missed !== null) {
                $this->logLine($result, '[AVISO] ' . $missed);
            }
            if (!empty($alerts)) {
                $this->sendAlertEmail($alerts);
            }
            $result['state'] = 'idle';
            return;
        }

        // 3) Hay trabajo: bloque completo, escrito línea a línea según ocurre.
        //    Si el proceso muere a mitad, el log conserva hasta dónde llegó.
        $this->logLine($result, "=== Ejecución iniciada: $stamp === ($src)");
        if ($missed !== null) {
            $this->logLine($result, '[AVISO] ' . $missed);
        }
        foreach ($disabled as $row) {
            $this->logLine($result, '[OMITIDA] ' . SevimotorCronScheduler::label($row) . ' (desactivada)');
        }
        foreach ($pending as $p) {
            $next_txt = $p['next'] !== null ? $this->fmtNext($p['next'], $tick) : '-';
            $this->logLine($result, '[NO TOCA] ' . SevimotorCronScheduler::label($p['row']) . ' (próxima: ' . $next_txt . ')');
        }

        $max_retries = max(0, (int) self::conf('SEVIMOTOR_CRON_RETRIES'));
        $retry_wait = max(0, (int) self::conf('SEVIMOTOR_CRON_RETRY_WAIT'));

        foreach ($due as $row) {
            $label = SevimotorCronScheduler::label($row);
            $last = isset($status_map[$row['key']]['last_run_ts']) ? (int) $status_map[$row['key']]['last_run_ts'] : 0;

            $attempt = 0;
            $http_code = 0;
            $curl_error = '';

            do {
                $attempt++;
                list($http_code, $curl_error, $may_be_running) = $this->fetchUrl($row['url'], $row['timeout']);
                $is_ok = $http_code >= 200 && $http_code < 300;

                // Si puede seguir en marcha al otro lado, reintentar la lanzaría por duplicado
                if ($is_ok || $may_be_running) {
                    break;
                }

                if ($attempt <= $max_retries) {
                    $this->logLine($result, sprintf(
                        '[REINTENTO %d/%d] HTTP %s -> %s | %s',
                        $attempt,
                        $max_retries,
                        $http_code ? $http_code : 'sin respuesta',
                        $label,
                        $curl_error
                    ));
                    if ($retry_wait > 0) {
                        sleep($retry_wait);
                    }
                }
            } while ($attempt <= $max_retries);

            $mark = SevimotorCronScheduler::runMark($row, $last, $now_ts);
            $before = isset($status_map[$row['key']]) ? $status_map[$row['key']] : array();

            if ($is_ok) {
                $this->logLine($result, sprintf('[OK] HTTP %d -> %s (intento %d)', $http_code, $label, $attempt));
                $info = $this->buildInfo(true, $http_code, $attempt > 1 ? sprintf('tras %d intentos', $attempt) : '', $mark, $before);
                if (!empty($before['alerted'])) {
                    $recovered[] = 'Vuelve a funcionar: ' . $label . (!empty($before['fail_since']) ? ' (fallaba desde el ' . $before['fail_since'] . ')' : '');
                }
                $result['results'][] = array(
                    'url' => $label,
                    'status' => 'ok',
                    'detail' => $attempt > 1 ? sprintf('tras %d intentos', $attempt) : '',
                );
            } else {
                $message = sprintf(
                    'HTTP %s -> %s | Detalle: %s | Intentos: %d',
                    $http_code ? $http_code : 'sin respuesta',
                    $label,
                    $curl_error,
                    $attempt
                );
                $this->logLine($result, '[ERROR] ' . $message);
// Se avisa al empezar a fallar, no en cada ejecución
                if (empty($before['alerted'])) {
                    $alerts[] = ($may_be_running ? 'No ha terminado a tiempo (no se reintenta para no lanzarla dos veces): ' : 'Fallo tras agotar los reintentos: ') . $message;
                    $to_mark[] = $row['key'];
                }
                $result['failed']++;
                $info = $this->buildInfo(false, $http_code, $curl_error !== '' ? $curl_error : ('HTTP ' . $http_code), $mark, $before);
                $result['results'][] = array(
                    'url' => $label,
                    'status' => 'error',
                    'detail' => 'HTTP ' . ($http_code ? $http_code : '—') . ($curl_error !== '' ? ' — ' . $curl_error : ''),
                );
            }

            // Se guarda tras CADA URL: si el proceso muere a mitad, las que ya
            // se ejecutaron no se repiten en el siguiente latido.
            $this->saveStatus($row['key'], $info);
        }

        $this->logLine($result, '=== Fin de ejecución: ' . date('d/m/Y H:i:s') . ' ===');
        $this->writeLog("\n");

        if ((!empty($alerts) || !empty($recovered)) && $this->sendAlertEmail($alerts, $recovered) && !empty($to_mark)) {
            $this->markAlerted($to_mark);
        }

        $result['state'] = 'done';
    }

    /**
     * Lanza una sola URL a mano, desde la configuración, sin cambiar su
     * programación y sin reintentos ni correos: el resultado se ve en pantalla.
     *
     * @return array(ok, texto)
     */
    public function runOne($key)
    {
        @set_time_limit(0);
        @ignore_user_abort(true);

        $row = null;
        foreach (self::withKeys(self::getUrlsList()) as $candidate) {
            if ($candidate['key'] === $key) {
                $row = $candidate;
                break;
            }
        }
        if ($row === null) {
            return array(false, 'Esta URL no está guardada. Guarda la configuración y vuelve a probar.');
        }

        // El mismo bloqueo que el latido: así no se lanza dos veces a la vez
        $lock = @fopen($this->lock_file, 'c');
        if ($lock === false) {
            return array(false, 'No se pudo abrir el fichero de bloqueo: revisa los permisos de ' . $this->logs_dir . '.');
        }
        if (!flock($lock, LOCK_EX | LOCK_NB)) {
            fclose($lock);

            return array(false, 'El cron está trabajando en este momento. Espera a que termine y vuelve a probar.');
        }

        $start = time();
        $log = array('lines' => array());
        $this->logLine($log, '=== Ejecución iniciada: ' . date('d/m/Y H:i:s') . ' === (a mano)');
        list($http_code, $error) = $this->fetchUrl($row['url'], $row['timeout']);
        $is_ok = $http_code >= 200 && $http_code < 300;
        $text = 'HTTP ' . ($http_code ? $http_code : 'sin respuesta') . ($error !== '' ? ' — ' . $error : '');

        $map = $this->readStatusNow();
        $before = isset($map[$key]) ? $map[$key] : array();
        $mark = isset($before['last_run_ts']) ? (int) $before['last_run_ts'] : 0;
        $this->saveStatus($key, $this->buildInfo($is_ok, $http_code, $is_ok ? 'a mano' : $text, $mark, $before));
        $this->logLine($log, ($is_ok ? '[OK] ' : '[ERROR] ') . $text . ' -> ' . SevimotorCronScheduler::label($row));
        $this->writeLog("\n");

        flock($lock, LOCK_UN);
        fclose($lock);

        return array($is_ok, sprintf('%s (%d s)', $text, time() - $start));
    }

    /* ------------------------------------------------------------------ */
    /*  Latidos perdidos                                                   */
    /* ------------------------------------------------------------------ */

    /**
     * Guarda la hora de este latido y, si desde el anterior ha pasado bastante
     * más de lo previsto, devuelve el mensaje de aviso. Así el módulo detecta
     * por sí mismo los latidos que el servidor no llegó a lanzar (los 503/500
     * de Plesk), aunque en ese momento no pudiera ejecutarse.
     */
    protected function registerHeartbeat($now_ts, $tick)
    {
        $prev = (int) self::conf('SEVIMOTOR_LAST_TICK');
        Configuration::updateGlobalValue('SEVIMOTOR_LAST_TICK', (int) $now_ts);
        Configuration::updateGlobalValue('SEVIMOTOR_LAST_TICK_SOURCE', $this->source);

        if ($prev <= 0 || $now_ts <= $prev) {
            return null;
        }

        $expected = $tick * 60;
        $gap = $now_ts - $prev;
        if ($gap <= $expected * 1.5) {
            return null;
        }

        $lost = max(1, (int) round($gap / $expected) - 1);

        return sprintf(
            'El cron maestro no se ejecutó entre las %s y las %s: %d %s (debería latir cada %d min). Revisa la tarea programada del servidor.',
            date('d/m/Y H:i', $prev),
            date('d/m/Y H:i', $now_ts),
            $lost,
            $lost === 1 ? 'latido perdido' : 'latidos perdidos',
            $tick
        );
    }

    /* ------------------------------------------------------------------ */
    /*  Utilidades                                                         */
    /* ------------------------------------------------------------------ */

    protected function fmtNext($ts, $tick)
    {
        return date('d/m/Y H:i', SevimotorCronScheduler::alignToTick($ts, $tick));
    }

    /**
     * Petición a una URL hija. Devuelve array(http_code, error, puede_seguir_en_marcha).
     */
    protected function fetchUrl($url, $timeout)
    {
        $ch = curl_init();
        curl_setopt($ch, CURLOPT_URL, $url);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_TIMEOUT, $timeout);
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 15);
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);
        curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 2);
        curl_setopt($ch, CURLOPT_FOLLOWLOCATION, true);
        curl_setopt($ch, CURLOPT_PROTOCOLS, CURLPROTO_HTTP | CURLPROTO_HTTPS);
        curl_setopt($ch, CURLOPT_REDIR_PROTOCOLS, CURLPROTO_HTTP | CURLPROTO_HTTPS);
        curl_setopt($ch, CURLOPT_USERAGENT, 'SevimotorCrons/7.0 (+PrestaShop cron dispatcher)');
        curl_exec($ch);
        $this->wakeDb();
        $http_code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curl_error = curl_error($ch);
        // Agotado el tiempo con la petición ya enviada (no al conectar)
        $sent = (float) curl_getinfo($ch, CURLINFO_PRETRANSFER_TIME) > 0;
        $may_be_running = curl_errno($ch) === 28 && $sent;
        if (PHP_VERSION_ID < 80000) {
            curl_close($ch);
        }

        if ($may_be_running) {
            $curl_error = sprintf('no ha respondido en %d segundos; puede seguir en marcha', $timeout);
        } elseif ($http_code === 504 || $http_code === 524) {
            // El proxy (nginx, Cloudflare) se cansó de esperar, pero el script sigue
            $may_be_running = true;
            $curl_error = 'el servidor cortó la espera; puede seguir en marcha';
        }

        return array($http_code, $curl_error, $may_be_running);
    }

    /**
     * MySQL puede cerrar la conexión mientras se espera a una URL lenta, y con
     * PHP 8 PrestaShop ya no reconecta solo: se perdería el resultado y la URL
     * se volvería a lanzar en cada latido.
     */
    protected function wakeDb()
    {
        try {
            if (@Db::getInstance()->getValue('SELECT 1', false)) {
                return;
            }
        } catch (Exception $e) {
        }
        Db::getInstance()->connect();
    }

    protected function logLine(array &$result, $line)
    {
        $result['lines'][] = $line;
        $this->writeLog($line . "\n");
    }

    protected function writeLog($text)
    {
        @file_put_contents($this->log_file, $text, FILE_APPEND | LOCK_EX);

        clearstatcache(true, $this->log_file);
        if (file_exists($this->log_file) && filesize($this->log_file) > self::LOG_MAX_BYTES) {
            $lines = @file($this->log_file, FILE_IGNORE_NEW_LINES);
            if ($lines !== false) {
                $trimmed = array_slice($lines, -self::LOG_KEEP_LINES);
                @file_put_contents(
                    $this->log_file,
                    '=== Log recortado automáticamente el ' . date('d/m/Y H:i:s') . " por tamaño ===\n" . implode("\n", $trimmed) . "\n",
                    LOCK_EX
                );
            }
        }
    }

    protected function maybePurge($now_ts)
    {
        $last_purge = (int) self::conf('SEVIMOTOR_LAST_PURGE');
        if ($now_ts - $last_purge < self::PURGE_EVERY_SECONDS) {
            return;
        }
        Configuration::updateGlobalValue('SEVIMOTOR_LAST_PURGE', (int) $now_ts);
        $this->purgeOldLogEntries((int) self::conf('SEVIMOTOR_LOG_RETENTION_DAYS'));
    }

    /**
     * Elimina los bloques de ejecución más antiguos que $retention_days.
     * 0 = no borrar por antigüedad (queda solo el recorte por tamaño).
     */
    protected function purgeOldLogEntries($retention_days)
    {
        if ($retention_days <= 0 || !file_exists($this->log_file)) {
            return;
        }

        $content = @file_get_contents($this->log_file);
        if ($content === false || trim($content) === '') {
            return;
        }

        $cutoff = time() - ($retention_days * 86400);
        $blocks = preg_split('/(?=^=== Ejecución iniciada: )/mu', $content);
        if (!is_array($blocks)) {
            return;
        }

        $kept = array();
        foreach ($blocks as $block) {
            if (trim($block) === '') {
                continue;
            }
            if (preg_match('/=== Ejecución iniciada: (\d{2})\/(\d{2})\/(\d{4}) (\d{2}):(\d{2}):(\d{2}) ===/', $block, $m)) {
                $block_ts = mktime((int) $m[4], (int) $m[5], (int) $m[6], (int) $m[2], (int) $m[1], (int) $m[3]);
                if ($block_ts < $cutoff) {
                    continue;
                }
            }
            $kept[] = $block;
        }

        $new_content = implode('', $kept);
        if ($new_content !== $content) {
            @file_put_contents($this->log_file, $new_content, LOCK_EX);
        }
    }

    /**
     * Un único correo por latido con todas las incidencias juntas.
     */
    protected function sendAlertEmail(array $alerts, array $recovered = array())
    {
        $to = trim((string) self::conf('SEVIMOTOR_CRON_EMAIL'));
        if ($to === '' || !Validate::isEmail($to)) {
            return false;
        }

        // En línea de comandos no existe HTTP_HOST: se usa el dominio de la tienda.
        $domain = (string) Configuration::get('PS_SHOP_DOMAIN');
        if ($domain === '') {
            $domain = isset($_SERVER['HTTP_HOST']) ? $_SERVER['HTTP_HOST'] : 'localhost';
        }

        // Solo recuperaciones: el asunto no debe sonar a problema
        $only_good = empty($alerts);
        $subject = sprintf('[Sevimotor Crons] %s en %s - %s', $only_good ? 'Recuperado' : 'Incidencias', $domain, date('d/m/Y H:i'));
        $intro = $only_good ? 'Vuelven a funcionar crons que fallaban en' : 'Se han detectado incidencias en los crons de';
        $alerts = array_merge($alerts, $recovered);
        $source = self::sourceLabel($this->source);
        $error = '';

        // Con el correo de la tienda (SMTP incluido), que es el que llega
        try {
            $items = '';
            foreach ($alerts as $alert) {
                $items .= '<li style="margin-bottom:8px;">' . htmlspecialchars($alert, ENT_QUOTES, 'UTF-8') . '</li>';
            }
            $context = Context::getContext();
            if (!is_object($context->link)) {
                $context->link = new Link();
            }
            $sent = Mail::Send(
                (int) Configuration::get('PS_LANG_DEFAULT'),
                'sevimotorcrons_aviso',
                $subject,
                array(
                    '{intro}' => $intro,
                    '{dominio}' => htmlspecialchars($domain, ENT_QUOTES, 'UTF-8'),
                    '{fecha}' => date('d/m/Y H:i:s'),
                    '{incidencias_html}' => '<ul>' . $items . '</ul>',
                    '{incidencias_txt}' => '- ' . implode("\n- ", $alerts),
                    '{origen}' => $source,
                ),
                $to,
                null,
                null,
                null,
                null,
                null,
                _PS_MODULE_DIR_ . 'sevimotorcrons/mails/',
                false
            );
            if ($sent) {
                return true;
            }
            $error = 'PrestaShop no pudo enviarlo (revisa Parámetros avanzados > Correo electrónico)';
        } catch (Exception $e) {
            $error = $e->getMessage();
        } catch (Throwable $e) {
            $error = $e->getMessage();
        }

        // Último recurso: el correo del servidor
        $body = $intro . ' ' . $domain . ' el ' . date('d/m/Y H:i:s') . ":\n\n";
        $body .= '- ' . implode("\n- ", $alerts) . "\n\n";
        $body .= 'Lanzado por: ' . $source . "\n";
        $headers = 'From: no-reply@' . preg_replace('/^www\./i', '', $domain) . "\r\n";
        $headers .= "Content-Type: text/plain; charset=UTF-8\r\n";
        $headers .= "Content-Transfer-Encoding: 8bit\r\n";

        $sent = function_exists('mail') && @mail($to, '=?UTF-8?B?' . base64_encode($subject) . '?=', $body, $headers);
        $this->writeLog('[AVISO] Correo a ' . $to . ': ' . $error . '. ' . ($sent ? 'Enviado con el correo del servidor.' : 'Tampoco salió con el correo del servidor.') . "\n");

        return $sent;
    }
}
