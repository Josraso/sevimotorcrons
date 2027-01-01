<?php
/**
 * Motor de ejecución del cron maestro, compartido por los dos lanzadores:
 *  - controllers/front/cron.php  (llamada por URL)
 *  - cron_cli.php                (script PHP por línea de comandos)
 * Ambos ejecutan exactamente este mismo código; solo cambia cómo se muestra
 * el resultado.
 */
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
        $this->logs_dir = _PS_MODULE_DIR_ . 'sevimotorcrons/logs';
        if (!is_dir($this->logs_dir)) {
            @mkdir($this->logs_dir, 0755, true);
        }
        if (is_dir($this->logs_dir) && !file_exists($this->logs_dir . '/.htaccess')) {
            @file_put_contents($this->logs_dir . '/.htaccess', "Require all denied\nDeny from all\n");
            @file_put_contents($this->logs_dir . '/index.php', "<?php\nheader('Location: ../');\nexit;\n");
        }
        $this->log_file = $this->logs_dir . '/cron.log';
        $this->lock_file = $this->logs_dir . '/cron.lock';
    }

    /* ------------------------------------------------------------------ */
    /*  Lectura de configuración (también la usa el panel de admin)       */
    /* ------------------------------------------------------------------ */

    public static function getUrlsList()
    {
        $raw = Configuration::get('SEVIMOTOR_CRON_URLS');
        $decoded = json_decode($raw, true);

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
        $decoded = json_decode(Configuration::get('SEVIMOTOR_CRON_STATUS'), true);
        return is_array($decoded) ? $decoded : array();
    }

    public static function getAllowedTicks()
    {
        return array(1, 2, 5, 10, 15);
    }

    public static function getTickMinutes()
    {
        $v = (int) Configuration::get('SEVIMOTOR_TICK_MINUTES');
        return in_array($v, self::getAllowedTicks(), true) ? $v : 5;
    }

    public static function isMissedNotifyEnabled()
    {
        $v = Configuration::get('SEVIMOTOR_NOTIFY_MISSED');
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
        $rows = self::getUrlsList();
        $status_map = self::getStatusMap();
        $status_changed = false;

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
            $last = isset($status_map[$row['url']]['last_run_ts']) ? (int) $status_map[$row['url']]['last_run_ts'] : 0;
            if (SevimotorCronScheduler::isDue($row, $last, $now_ts)) {
                $due[] = $row;
            } else {
                $pending[] = array('row' => $row, 'next' => SevimotorCronScheduler::nextRun($row, $last, $now_ts));
            }
        }

        foreach ($disabled as $row) {
            $u = $row['url'];
            if (!isset($status_map[$u]['status']) || $status_map[$u]['status'] !== 'skipped') {
                $status_map[$u] = array(
                    'status' => 'skipped',
                    'http_code' => 0,
                    'message' => '',
                    'last_run' => $stamp,
                    'last_run_ts' => isset($status_map[$u]['last_run_ts']) ? (int) $status_map[$u]['last_run_ts'] : 0,
                );
                $status_changed = true;
            }
            $result['results'][] = array('url' => $u, 'status' => 'skipped', 'detail' => '');
        }

        foreach ($pending as $p) {
            $result['results'][] = array(
                'url' => $p['row']['url'],
                'status' => 'pending',
                'detail' => $p['next'] !== null ? 'próxima: ' . $this->fmtNext($p['next'], $tick) : '',
            );
        }

        $alerts = array();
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
            if ($status_changed) {
                Configuration::updateValue('SEVIMOTOR_CRON_STATUS', json_encode($status_map));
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
            $this->logLine($result, '[OMITIDA] ' . $row['url'] . ' (desactivada)');
        }
        foreach ($pending as $p) {
            $next_txt = $p['next'] !== null ? $this->fmtNext($p['next'], $tick) : '-';
            $this->logLine($result, '[NO TOCA] ' . $p['row']['url'] . ' (próxima: ' . $next_txt . ')');
        }
        if ($status_changed) {
            Configuration::updateValue('SEVIMOTOR_CRON_STATUS', json_encode($status_map));
        }

        $max_retries = max(0, (int) Configuration::get('SEVIMOTOR_CRON_RETRIES'));
        $retry_wait = max(0, (int) Configuration::get('SEVIMOTOR_CRON_RETRY_WAIT'));

        foreach ($due as $row) {
            $url = $row['url'];
            $last = isset($status_map[$url]['last_run_ts']) ? (int) $status_map[$url]['last_run_ts'] : 0;

            $attempt = 0;
            $http_code = 0;
            $curl_error = '';

            do {
                $attempt++;
                list($http_code, $curl_error) = $this->fetchUrl($url);

                if ($http_code === 200) {
                    break;
                }

                if ($attempt <= $max_retries) {
                    $this->logLine($result, sprintf(
                        '[REINTENTO %d/%d] HTTP %s -> %s | %s',
                        $attempt,
                        $max_retries,
                        $http_code ? $http_code : 'sin respuesta',
                        $url,
                        $curl_error
                    ));
                    if ($retry_wait > 0) {
                        sleep($retry_wait);
                    }
                }
            } while ($attempt <= $max_retries);

            $mark = SevimotorCronScheduler::runMark($row, $last, $now_ts);

            if ($http_code === 200) {
                $this->logLine($result, sprintf('[OK] HTTP 200 -> %s (intento %d)', $url, $attempt));
                $status_map[$url] = array(
                    'status' => 'ok',
                    'http_code' => 200,
                    'message' => $attempt > 1 ? sprintf('tras %d intentos', $attempt) : '',
                    'last_run' => date('d/m/Y H:i:s'),
                    'last_run_ts' => $mark,
                );
                $result['results'][] = array(
                    'url' => $url,
                    'status' => 'ok',
                    'detail' => $attempt > 1 ? sprintf('tras %d intentos', $attempt) : '',
                );
            } else {
                $message = sprintf(
                    'HTTP %s -> %s | Detalle: %s | Intentos: %d',
                    $http_code ? $http_code : 'sin respuesta',
                    $url,
                    $curl_error,
                    $attempt
                );
                $this->logLine($result, '[ERROR] ' . $message);
                $alerts[] = 'Fallo tras agotar los reintentos: ' . $message;
                $result['failed']++;
                $status_map[$url] = array(
                    'status' => 'error',
                    'http_code' => $http_code,
                    'message' => $curl_error !== '' ? $curl_error : ('HTTP ' . $http_code),
                    'last_run' => date('d/m/Y H:i:s'),
                    'last_run_ts' => $mark,
                );
                $result['results'][] = array(
                    'url' => $url,
                    'status' => 'error',
                    'detail' => 'HTTP ' . ($http_code ? $http_code : '—') . ($curl_error !== '' ? ' — ' . $curl_error : ''),
                );
            }

            // Se guarda tras CADA URL: si el proceso muere a mitad, las que ya
            // se ejecutaron no se repiten en el siguiente latido.
            Configuration::updateValue('SEVIMOTOR_CRON_STATUS', json_encode($status_map));
        }

        $this->logLine($result, '=== Fin de ejecución: ' . date('d/m/Y H:i:s') . ' ===');
        $this->writeLog("\n");

        if (!empty($alerts)) {
            $this->sendAlertEmail($alerts);
        }

        $result['state'] = 'done';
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
        $prev = (int) Configuration::get('SEVIMOTOR_LAST_TICK');
        Configuration::updateValue('SEVIMOTOR_LAST_TICK', (int) $now_ts);
        Configuration::updateValue('SEVIMOTOR_LAST_TICK_SOURCE', $this->source);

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
     * Petición a una URL hija. Devuelve array(http_code, curl_error).
     */
    protected function fetchUrl($url)
    {
        $ch = curl_init();
        curl_setopt($ch, CURLOPT_URL, $url);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_TIMEOUT, 90);
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 15);
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);
        curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 2);
        curl_setopt($ch, CURLOPT_FOLLOWLOCATION, true);
        curl_setopt($ch, CURLOPT_USERAGENT, 'SevimotorCrons/7.0 (+PrestaShop cron dispatcher)');
        curl_exec($ch);
        $http_code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curl_error = curl_error($ch);
        curl_close($ch);

        return array($http_code, $curl_error);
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
        $last_purge = (int) Configuration::get('SEVIMOTOR_LAST_PURGE');
        if ($now_ts - $last_purge < self::PURGE_EVERY_SECONDS) {
            return;
        }
        Configuration::updateValue('SEVIMOTOR_LAST_PURGE', (int) $now_ts);
        $this->purgeOldLogEntries((int) Configuration::get('SEVIMOTOR_LOG_RETENTION_DAYS'));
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
    protected function sendAlertEmail(array $alerts)
    {
        $to = trim((string) Configuration::get('SEVIMOTOR_CRON_EMAIL'));
        if ($to === '' || !Validate::isEmail($to)) {
            return false;
        }

        // En línea de comandos no existe HTTP_HOST: se usa el dominio de la tienda.
        $domain = (string) Configuration::get('PS_SHOP_DOMAIN');
        if ($domain === '' && isset($_SERVER['HTTP_HOST'])) {
            $domain = $_SERVER['HTTP_HOST'];
        }
        if ($domain === '') {
            $domain = 'localhost';
        }
        $bare = preg_replace('/^www\./i', '', $domain);

        $subject = sprintf('[Sevimotor Crons] Incidencias en %s - %s', $domain, date('d/m/Y H:i'));
        $body = 'Se han detectado incidencias en los crons de ' . $domain . ' el ' . date('d/m/Y H:i:s') . ":\n\n";
        $body .= '- ' . implode("\n- ", $alerts) . "\n\n";
        $body .= 'Lanzado por: ' . self::sourceLabel($this->source) . "\n";
        $body .= "Este aviso proviene del módulo Sevimotor Gestor Avanzado de Crons.\n";

        $headers = 'From: no-reply@' . $bare . "\r\n";
        $headers .= "Content-Type: text/plain; charset=UTF-8\r\n";
        $headers .= "Content-Transfer-Encoding: 8bit\r\n";

        return @mail($to, '=?UTF-8?B?' . base64_encode($subject) . '?=', $body, $headers);
    }
}
