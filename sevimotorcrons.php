<?php
if (!defined('_PS_VERSION_')) {
    exit;
}

require_once dirname(__FILE__) . '/classes/SevimotorcronsUpdater.php';
require_once dirname(__FILE__) . '/classes/SevimotorCronScheduler.php';
require_once dirname(__FILE__) . '/classes/SevimotorCronRunner.php';

class Sevimotorcrons extends Module
{
    /** @var array|null ajustes enviados cuando no se pudieron guardar, para no perderlos */
    private $posted = null;

    /** @var array|null crons enviados cuando no se pudieron guardar, cada uno con su 'bad' */
    private $posted_rows = null;

    public function __construct()
    {
        $this->name = 'sevimotorcrons';
        $this->tab = 'administration';
        $this->version = '7.4.0';
        $this->author = 'josra';
        $this->need_instance = 0;
        $this->bootstrap = true;
        parent::__construct();
        $this->displayName = $this->l('Sevimotor Gestor Avanzado de Crons');
        $this->description = $this->l('Ejecuta múltiples URLs de cron desde una sola tarea del servidor (script PHP o URL), cada una con su propia frecuencia, con reintentos, log, detección de latidos perdidos y aviso por email.');
        $this->ps_versions_compliancy = array('min' => '1.7.0.0', 'max' => _PS_VERSION_);
    }

    public function install()
    {
        if (!parent::install()) {
            return false;
        }

        $ok = Configuration::updateGlobalValue('SEVIMOTOR_CRON_TOKEN', Tools::passwdGen(32))
            && Configuration::updateGlobalValue('SEVIMOTOR_CRON_URLS', '[]')
            && Configuration::updateGlobalValue('SEVIMOTOR_CRON_STATUS', '[]')
            && Configuration::updateGlobalValue('SEVIMOTOR_CRON_EMAIL', '')
            && Configuration::updateGlobalValue('SEVIMOTOR_CRON_RETRIES', 3)
            && Configuration::updateGlobalValue('SEVIMOTOR_CRON_RETRY_WAIT', 5)
            && Configuration::updateGlobalValue('SEVIMOTOR_LOG_RETENTION_DAYS', 30)
            && Configuration::updateGlobalValue('SEVIMOTOR_TICK_MINUTES', 5)
            && Configuration::updateGlobalValue('SEVIMOTOR_NOTIFY_MISSED', 1);

        SevimotorCronRunner::prepareLogsDir();

        return $ok && $this->getUpdater()->registerHooks();
    }

    public function uninstall()
    {
        $this->getUpdater()->notifyUninstall();

        $updater_keys = array('SEVIMOTORCRONS_UPD_TS', 'SEVIMOTORCRONS_UPD_INFO', 'SEVIMOTORCRONS_UPD_SU', 'SEVIMOTORCRONS_UPD_LT');
        foreach (array_merge(SevimotorCronRunner::getConfigKeys(), $updater_keys) as $key) {
            Configuration::deleteByName($key);
        }
        return parent::uninstall();
    }

    public function getUpdater()
    {
        return new SevimotorcronsUpdater($this);
    }

    /** Aviso periódico al servidor de actualizaciones (solo en el back-office) */
    public function hookActionAdminControllerSetMedia($params)
    {
        $this->getUpdater()->maybePing();
    }

    /** PS 8.1+: la versión nueva aparece en Gestor de módulos > Actualizaciones */
    public function hookActionListModules($params)
    {
        return $this->getUpdater()->getNativeModuleList();
    }

    /**
     * URL completa de esta configuración. En PS 8/9 se abre por ruta Symfony y una
     * dirección relativa da 404; en 9, además, el POST tiene que ir a esa ruta.
     */
    private function getModuleUrl()
    {
        if (version_compare(_PS_VERSION_, '9.0.0', '>=')) {
            return $this->context->link->getAdminLink('AdminModules', true, array(
                'route' => 'admin_module_configure_action',
                'module_name' => $this->name,
            ));
        }

        return Tools::getShopDomainSsl(true) . __PS_BASE_URI__ . basename(_PS_ADMIN_DIR_)
            . '/index.php?controller=AdminModules&configure=' . $this->name
            . '&token=' . Tools::getAdminTokenLite('AdminModules');
    }

    private function readLogTail($max_lines = 200)
    {
        $file = SevimotorCronRunner::getLogFile();
        if (!file_exists($file)) {
            return $this->l('Sin ejecuciones registradas todavía.');
        }
        $lines = file($file, FILE_IGNORE_NEW_LINES);
        if ($lines === false) {
            return $this->l('No se pudo leer el fichero de log.');
        }

        // Lo más reciente arriba; dentro de cada ejecución, en su orden
        $blocks = array('');
        foreach (array_slice($lines, -$max_lines) as $line) {
            if (strpos($line, '=== Ejecución iniciada: ') === 0) {
                $blocks[] = '';
            }
            $blocks[count($blocks) - 1] .= $line . "\n";
        }

        return trim(implode('', array_reverse($blocks)));
    }

    /* ================================================================== */
    /*  Guardado                                                           */
    /* ================================================================== */

    public function getContent()
    {
        if (Tools::getValue('sevimotor_run_now')) {
            $this->ajaxRunNow();
        }
        if (Tools::getValue('sevimotor_toggle')) {
            $this->ajaxToggle();
        }

        $updater = $this->getUpdater();
        $output = $updater->processRequest();

        SevimotorCronRunner::unifyShops();
        $logs_dir = SevimotorCronRunner::prepareLogsDir();
        if (!is_dir($logs_dir) || !is_writable($logs_dir)) {
            $output .= $this->displayError(sprintf(
                $this->l('No se puede escribir en la carpeta %s: sin ella el cron no puede ejecutarse ni dejar registro. Revisa sus permisos.'),
                Tools::safeOutput($logs_dir)
            ));
        }

        if (Tools::isSubmit('submitSevimotorCrons')) {
            $output .= $this->saveCrons();
        } elseif (Tools::isSubmit('submitSevimotorConfig')) {
            $output .= $this->saveConfig();
        }

        $info = $updater->getInfo();
        $panel = $updater->renderPanel();
        $has_update = !empty($info['update_available']);
        $in_config = Tools::isSubmit('submitSevimotorConfig') || Tools::isSubmit('josraupd_check')
            || Tools::isSubmit('josraupd_install') || Tools::getValue('josraupd_done');

        return $output
            . ($has_update ? $panel : '')
            . $this->renderPage($in_config ? 'config' : 'crons', $has_update ? '' : $panel);
    }

    /** Guarda la lista de crons. Devuelve el mensaje. */
    private function saveCrons()
    {
        $raw_urls = Tools::getValue('cron_url', array());
        $raw_name = Tools::getValue('cron_name', array());
        $raw_enabled = Tools::getValue('cron_enabled', array());
        $raw_freq = Tools::getValue('cron_freq', array());
        $raw_interval = Tools::getValue('cron_interval', array());
        $raw_time = Tools::getValue('cron_time', array());
        $raw_weekday = Tools::getValue('cron_weekday', array());
        $raw_monthday = Tools::getValue('cron_monthday', array());
        $raw_timeout = Tools::getValue('cron_timeout', array());

        $errors = array();
        // Último campo del formulario: si falta, PHP ha descartado parte de lo enviado
        if (!Tools::getIsset('cron_rows_end')) {
            return $this->displayError(sprintf(
                $this->l('No se ha guardado nada: el servidor solo admite %d campos por formulario y ha descartado el resto. Sube max_input_vars en la configuración de PHP.'),
                (int) ini_get('max_input_vars')
            ));
        }

        // Todos los campos de una fila comparten la MISMA clave, nunca la
        // posición: añadir o quitar filas no puede desparejar nada.
        $clean_urls = array();
        $posted_rows = array();
        if (is_array($raw_urls)) {
            // En pantalla van primero los que fallan; se guardan en su orden de siempre
            ksort($raw_urls, SORT_NUMERIC);
            foreach ($raw_urls as $key => $url) {
                $url = is_string($url) ? trim($url) : '';
                $name = isset($raw_name[$key]) && is_string($raw_name[$key]) ? trim($raw_name[$key]) : '';
                if ($url === '' && $name === '') {
                    continue;
                }
                $row = SevimotorCronScheduler::normalize(array(
                    'url' => $url,
                    'name' => $name,
                    'enabled' => isset($raw_enabled[$key]) && $raw_enabled[$key] == '1',
                    'freq' => isset($raw_freq[$key]) ? $raw_freq[$key] : SevimotorCronScheduler::FREQ_ALWAYS,
                    'interval' => isset($raw_interval[$key]) ? (int) $raw_interval[$key] : 15,
                    'time' => isset($raw_time[$key]) ? $raw_time[$key] : '03:00',
                    'weekday' => isset($raw_weekday[$key]) ? (int) $raw_weekday[$key] : 1,
                    'monthday' => isset($raw_monthday[$key]) ? (int) $raw_monthday[$key] : 1,
                    'timeout' => isset($raw_timeout[$key]) ? (int) $raw_timeout[$key] : 90,
                ));
                // Validate::isUrl rechaza direcciones buenas (con [ ] o !) y admite otras sin http
                if (!preg_match('#^https?://[^\s<>"\'/?\#]+([/?\#][^\s<>"]*)?$#i', $url)) {
                    $posted_rows[] = $row + array('bad' => true);
                    $errors[] = $url === '' ? sprintf($this->l('Al cron "%s" le falta la URL.'), Tools::safeOutput($name)) : sprintf($this->l('La URL "%s" no es válida: tiene que empezar por http:// o https:// y no llevar espacios.'), Tools::safeOutput($url));
                    continue;
                }
                $posted_rows[] = $row;
                $clean_urls[] = $row;
            }
        }

        if (!empty($errors)) {
            // La lista se vuelve a pintar con lo que se había escrito
            $this->posted_rows = $posted_rows;

            return $this->saveError($errors);
        }

        $this->storeCrons($clean_urls);

        return $this->displayConfirmation($this->l('Crons guardados correctamente.'));
    }

    private function storeCrons(array $rows)
    {
        // Se calcula antes de guardar: compara la lista nueva con la que había
        $status_map = $this->buildStatusMap($rows);
        Configuration::updateGlobalValue('SEVIMOTOR_CRON_URLS', SevimotorCronRunner::encode($rows));
        Configuration::updateGlobalValue('SEVIMOTOR_CRON_STATUS', SevimotorCronRunner::encode($status_map));
    }

    /** Guarda los ajustes generales. Devuelve el mensaje. */
    private function saveConfig()
    {
        $email = trim(Tools::getValue('SEVIMOTOR_CRON_EMAIL'));
        $retries = (int) Tools::getValue('SEVIMOTOR_CRON_RETRIES');
        $retry_wait = (int) Tools::getValue('SEVIMOTOR_CRON_RETRY_WAIT');
        $log_retention_days = (int) Tools::getValue('SEVIMOTOR_LOG_RETENTION_DAYS');
        $tick_minutes = (int) Tools::getValue('SEVIMOTOR_TICK_MINUTES');
        $notify_missed = (int) Tools::getValue('SEVIMOTOR_NOTIFY_MISSED') ? 1 : 0;

        $errors = array();
        if ($email !== '' && !Validate::isEmail($email)) {
            $errors[] = $this->l('El email introducido no es válido.');
        }
        if ($retries < 0 || $retries > 10) {
            $errors[] = $this->l('El número de reintentos debe estar entre 0 y 10.');
        }
        if ($retry_wait < 0 || $retry_wait > 60) {
            $errors[] = $this->l('La espera entre reintentos debe estar entre 0 y 60 segundos.');
        }
        if ($log_retention_days < 0 || $log_retention_days > 365) {
            $errors[] = $this->l('Los días de conservación del log deben estar entre 0 y 365 (0 = no borrar nunca por antigüedad).');
        }
        if (!in_array($tick_minutes, SevimotorCronRunner::getAllowedTicks(), true)) {
            $errors[] = $this->l('La frecuencia del cron maestro no es válida.');
        }

        $values = array(
            'SEVIMOTOR_CRON_EMAIL' => $email,
            'SEVIMOTOR_CRON_RETRIES' => $retries,
            'SEVIMOTOR_CRON_RETRY_WAIT' => $retry_wait,
            'SEVIMOTOR_LOG_RETENTION_DAYS' => $log_retention_days,
            'SEVIMOTOR_TICK_MINUTES' => $tick_minutes,
            'SEVIMOTOR_NOTIFY_MISSED' => $notify_missed,
        );
        if (!empty($errors)) {
            $this->posted = $values;

            return $this->saveError($errors);
        }
        foreach ($values as $key => $value) {
            Configuration::updateGlobalValue($key, $value);
        }

        return $this->displayConfirmation($this->l('Configuración guardada correctamente.'));
    }

    private function saveError(array $errors)
    {
        return $this->displayError($this->l('No se ha guardado nada. Corrige esto y vuelve a pulsar Guardar:') . ' ' . implode(' ', $errors));
    }

    /**
     * Estados de las filas que siguen en la lista. Las de hora fija que son nuevas,
     * cambian de horario o se vuelven a activar parten de ahora: una diaria de las
     * 03:00 añadida a mediodía espera a las 03:00, no se lanza en el latido siguiente.
     */
    private function buildStatusMap(array $new_rows)
    {
        $old_status = SevimotorCronRunner::getStatusMap();
        $old_rows = array();
        foreach (SevimotorCronRunner::withKeys(SevimotorCronRunner::getUrlsList()) as $row) {
            $old_rows[$row['key']] = $row;
        }

        $status_map = array();
        foreach (SevimotorCronRunner::withKeys($new_rows) as $row) {
            $key = $row['key'];
            $info = isset($old_status[$key]) ? $old_status[$key] : array();
            $old = isset($old_rows[$key]) ? $old_rows[$key] : null;
            $changed = $old === null
                || (empty($old['enabled']) && !empty($row['enabled']))
                || !SevimotorCronScheduler::sameSchedule($old, $row);
            if ($changed && SevimotorCronScheduler::isFixedTime($row)) {
                $last = isset($info['last_run_ts']) ? (int) $info['last_run_ts'] : 0;
                $info['last_run_ts'] = max($last, time());
            }
            if (!empty($info)) {
                $status_map[$key] = $info;
            }
        }

        return $status_map;
    }

    /** Botón "Ejecutar ahora": lanza una URL guardada y responde en JSON */
    private function ajaxRunNow()
    {
        // Sin esto, una URL lenta dejaría bloqueado el resto del back-office
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }

        if (!$this->active) {
            $result = array(false, $this->l('El módulo está desactivado.'));
        } else {
            SevimotorCronRunner::unifyShops();
            $runner = new SevimotorCronRunner('web');
            $result = $runner->runOne((string) Tools::getValue('sevimotor_key'));
        }

        $this->ajaxAnswer($result[0], $result[1]);
    }

    /** Interruptor de la lista: activa o desactiva un cron guardado, al momento */
    private function ajaxToggle()
    {
        SevimotorCronRunner::unifyShops();
        $key = (string) Tools::getValue('sevimotor_key');
        $rows = SevimotorCronRunner::withKeys(SevimotorCronRunner::getUrlsList());
        $found = false;
        foreach ($rows as $i => $row) {
            if ($row['key'] === $key) {
                $rows[$i]['enabled'] = (bool) (int) Tools::getValue('sevimotor_on');
                $found = true;
            }
            unset($rows[$i]['key']);
        }
        if (!$found) {
            $this->ajaxAnswer(false, $this->l('Este cron ya no está guardado. Recarga la página.'));
        }

        $this->storeCrons($rows);
        $this->ajaxAnswer(true, '');
    }

    /** Responde en JSON, con las celdas del cron ya actualizadas, y termina */
    private function ajaxAnswer($ok, $text)
    {
        $answer = array('ok' => $ok, 'text' => $text);
        $key = (string) Tools::getValue('sevimotor_key');
        $status_map = SevimotorCronRunner::getStatusMap();
        foreach (SevimotorCronRunner::withKeys(SevimotorCronRunner::getUrlsList()) as $row) {
            if ($row['key'] === $key) {
                $answer['cells'] = $this->cronCells($row, isset($status_map[$key]) ? $status_map[$key] : array());
            }
        }

        while (ob_get_level() > 0) {
            ob_end_clean();
        }
        header('Content-Type: application/json; charset=UTF-8');
        die(json_encode($answer, JSON_PARTIAL_OUTPUT_ON_ERROR));
    }

    /** Valor de un campo: lo recién enviado si no se pudo guardar; si no, lo guardado */
    private function fieldValue($key)
    {
        return $this->posted !== null ? $this->posted[$key] : SevimotorCronRunner::conf($key);
    }

    /* ================================================================== */
    /*  Piezas de la interfaz                                              */
    /* ================================================================== */

    /**
     * Página completa: estado del cron maestro y las tres pestañas.
     */
    private function renderPage($active, $updates_panel)
    {
        $tabs = array(
            'crons' => array('icon-time', $this->l('Crons'), $this->renderCronsPanel()),
            'log' => array('icon-list', $this->l('Log'), $this->renderLogPanel()),
            'config' => array('icon-cogs', $this->l('Configuración'), $this->renderForm() . $this->renderSetupPanel() . $updates_panel),
        );
        $config = array(
            'url' => $this->getModuleUrl(),
            'tab' => $active,
            'text' => array(
                'copied' => 'Copiado',
                'copy' => '(copia)',
                'minutes' => 'minutos',
                'hours' => 'horas',
                'cron' => 'cron',
                'crons' => 'crons',
                'off1' => 'desactivado',
                'off' => 'desactivados',
                'withError' => 'con error',
                'remove' => '¿Quitar este cron? Se guarda al momento.',
                'removeNew' => '¿Descartar este cron sin guardar?',
                'unsaved' => 'Tiene cambios sin guardar: guárdalos antes de ejecutarlo.',
                'running' => 'Ejecutando…',
                'lost' => 'El servidor ha dejado de esperar, pero la URL puede seguir en marcha. Recarga la página dentro de un rato para ver el resultado.',
                'toggleLost' => 'No se ha podido guardar: el servidor no ha respondido bien. Recarga la página.',
            ),
        );
        $assets = __PS_BASE_URI__ . 'modules/' . $this->name . '/views/';

        $html = '<link rel="stylesheet" href="' . $assets . 'css/admin.css?v=' . $this->version . '" />';
        $html .= '<div id="sevimotor_root" data-config="' . htmlspecialchars(json_encode($config), ENT_QUOTES, 'UTF-8') . '">';
        $html .= $this->renderHeartbeatStatus();
        $html .= '<ul class="nav nav-tabs sm-tabs">';
        foreach ($tabs as $id => $tab) {
            $html .= '<li' . ($id === $active ? ' class="active"' : '') . '><a href="#sm-main-' . $id . '" data-sm-main="1"><i class="' . $tab[0] . '"></i> ' . $tab[1] . '</a></li>';
        }
        $html .= '</ul><div class="tab-content">';
        foreach ($tabs as $id => $tab) {
            $html .= '<div class="tab-pane' . ($id === $active ? ' active' : '') . '" id="sm-main-' . $id . '">' . $tab[2] . '</div>';
        }
        $html .= '</div></div>';
        $html .= '<script src="' . $assets . 'js/admin.js?v=' . $this->version . '"></script>';

        return $html;
    }

    /** Fecha corta: solo la hora si es de hoy */
    private function shortDate($ts)
    {
        if (date('Y-m-d', $ts) === date('Y-m-d')) {
            return date('H:i', $ts);
        }

        return date(date('Y', $ts) === date('Y') ? 'd/m H:i' : 'd/m/Y H:i', $ts);
    }

    /** Programación de un cron en pocas palabras */
    private function scheduleText($row)
    {
        $n = (int) $row['interval'];
        switch ($row['freq']) {
            case SevimotorCronScheduler::FREQ_MINUTES:
                return $n === 1 ? $this->l('Cada minuto') : sprintf($this->l('Cada %d min'), $n);
            case SevimotorCronScheduler::FREQ_HOURS:
                return $n === 1 ? $this->l('Cada hora') : sprintf($this->l('Cada %d horas'), $n);
            case SevimotorCronScheduler::FREQ_DAILY:
                return sprintf($this->l('Cada día, %s'), $row['time']);
            case SevimotorCronScheduler::FREQ_WEEKLY:
                $days = $this->getWeekdayNames();

                return sprintf($this->l('Cada %s, %s'), $days[$row['weekday']], $row['time']);
            case SevimotorCronScheduler::FREQ_MONTHLY:
                return sprintf($this->l('Día %d de mes, %s'), $row['monthday'], $row['time']);
            default:
                return $this->l('En cada latido');
        }
    }

    /**
     * Lo que enseña la línea de un cron: estado (ok, error, new, off) y el HTML
     * de cada celda. Lo usan la página y las respuestas de los botones.
     */
    private function cronCells($row, $info)
    {
        $row = SevimotorCronScheduler::normalize($row);
        $status = isset($info['status']) ? $info['status'] : '';
        // 'skipped' lo guardaban las versiones anteriores a la 7.1.0
        if ($status !== 'ok' && $status !== 'error') {
            $status = 'new';
        }

        $when = '';
        $problem = '';
        if ($status !== 'new' && !empty($info['last_run'])) {
            $date = DateTime::createFromFormat('d/m/Y H:i:s', $info['last_run']);
            $detail = $info['last_run'] . (!empty($info['message']) ? ' — ' . $info['message'] : '');
            $when = ' <span class="text-muted" title="' . htmlspecialchars($detail, ENT_QUOTES, 'UTF-8') . '">'
                . ($date ? $this->shortDate($date->getTimestamp()) : htmlspecialchars($info['last_run'], ENT_QUOTES, 'UTF-8')) . '</span>';
        }
        if ($status === 'ok') {
            $last = '<span class="label label-success">OK</span>';
        } elseif ($status === 'error') {
            $last = '<span class="label label-danger">ERROR' . (!empty($info['http_code']) ? ' ' . (int) $info['http_code'] : '') . '</span>';
            $problem = htmlspecialchars(
                (!empty($info['message']) ? $info['message'] : '') . (!empty($info['fail_since']) ? ' · ' . sprintf('falla desde el %s', $info['fail_since']) : ''),
                ENT_QUOTES,
                'UTF-8'
            );
        } else {
            $last = '<span class="text-muted">' . $this->l('Sin ejecutar') . '</span>';
        }

        $next = '—';
        if (!empty($row['enabled'])) {
            // Alineada al latido real en que se lanzará
            $next_ts = SevimotorCronScheduler::nextRun($row, isset($info['last_run_ts']) ? (int) $info['last_run_ts'] : 0, time());
            $next = $this->shortDate(SevimotorCronScheduler::alignToTick(max((int) $next_ts, time()), SevimotorCronRunner::getTickMinutes()));
        }

        return array(
            'state' => empty($row['enabled']) ? 'off' : $status,
            'when' => htmlspecialchars($this->scheduleText($row), ENT_QUOTES, 'UTF-8'),
            'last' => $last . $when,
            'next' => $next,
            'problem' => $problem,
        );
    }

    /** Nombre del cron o, si no tiene, la parte de la URL que lo distingue */
    private function cronTitle($row)
    {
        if ($row['name'] !== '') {
            return '<strong>' . htmlspecialchars($row['name'], ENT_QUOTES, 'UTF-8') . '</strong>';
        }
        $short = $row['url'];
        $host = preg_replace('/^www\./i', '', Tools::getShopDomainSsl(false));
        if (preg_match('#^https?://(?:www\.)?' . preg_quote($host, '#') . '(/.+)$#i', $short, $m)) {
            $short = $m[1];
        }

        return htmlspecialchars($short, ENT_QUOTES, 'UTF-8');
    }

    /**
     * Switch con el markup exacto de los campos 'switch' de PrestaShop
     * (helpers/form/form.tpl), para que lo estilice el tema de admin.
     */
    private function renderToggle($key, $checked)
    {
        $name = 'cron_enabled[' . $key . ']';
        $id_on = 'cron_enabled_' . $key . '_on';
        $id_off = 'cron_enabled_' . $key . '_off';

        return '
        <span class="switch prestashop-switch fixed-width-lg">
            <input type="radio" name="' . $name . '" id="' . $id_on . '" value="1"' . ($checked ? ' checked="checked"' : '') . ' />
            <label for="' . $id_on . '">' . $this->l('Sí') . '</label>
            <input type="radio" name="' . $name . '" id="' . $id_off . '" value="0"' . (!$checked ? ' checked="checked"' : '') . ' />
            <label for="' . $id_off . '">' . $this->l('No') . '</label>
            <a class="slide-button btn"></a>
        </span>';
    }

    /**
     * Caja de solo lectura con botón "Copiar", con componentes nativos
     * (input-group de Bootstrap), para rutas, comandos y URLs.
     */
    private function renderCopyField($value, $monospace = true)
    {
        return '<div class="input-group" style="margin:6px 0 10px;">'
            . '<input type="text" class="form-control sm-copy-src" value="' . Tools::safeOutput($value) . '" readonly="readonly" onclick="this.select();"'
            . ($monospace ? ' style="font-family:Consolas,Monaco,monospace;font-size:12px;"' : '') . ' />'
            . '<span class="input-group-btn"><button type="button" class="btn btn-default sm-copy-btn"><i class="icon-copy"></i> ' . $this->l('Copiar') . '</button></span>'
            . '</div>';
    }

    private function humanAgo($seconds)
    {
        if ($seconds < 60) {
            return $this->l('hace menos de un minuto');
        }
        $minutes = (int) floor($seconds / 60);
        if ($minutes < 120) {
            return sprintf($this->l('hace %d min'), $minutes);
        }
        $hours = (int) floor($minutes / 60);
        if ($hours < 48) {
            return sprintf($this->l('hace %d horas'), $hours);
        }
        return sprintf($this->l('hace %d días'), (int) floor($hours / 24));
    }

    /** ¿Han llegado latidos hace poco? */
    private function isBeating()
    {
        $last = (int) SevimotorCronRunner::conf('SEVIMOTOR_LAST_TICK');

        return $last > 0 && time() - $last <= (SevimotorCronRunner::getTickMinutes() * 60 * 3) + 60;
    }

    /**
     * Estado del cron maestro: si está latiendo, cuándo fue el último latido y
     * si llegó por script PHP o por URL.
     */
    private function renderHeartbeatStatus()
    {
        $last = (int) SevimotorCronRunner::conf('SEVIMOTOR_LAST_TICK');
        $source = (string) SevimotorCronRunner::conf('SEVIMOTOR_LAST_TICK_SOURCE');
        $tick = SevimotorCronRunner::getTickMinutes();

        if ($last <= 0) {
            return '<div class="alert alert-warning">'
                . $this->l('Todavía no ha llegado ningún latido del cron maestro. Prográmalo en el servidor siguiendo las instrucciones de la pestaña Configuración.')
                . '</div>';
        }

        $ago = time() - $last;
        $when = date('d/m/Y H:i:s', $last);
        $via = $source === 'cli' ? $this->l('script PHP') : $this->l('URL');

        if (!$this->isBeating()) {
            return '<div class="alert alert-danger">'
                . sprintf(
                    $this->l('El cron maestro no se ejecuta desde el %s (%s). Debería latir cada %d minutos: revisa la tarea programada en el servidor.'),
                    $when,
                    $this->humanAgo($ago),
                    $tick
                )
                . '</div>';
        }

        return '<p style="margin:0 0 15px;"><strong>' . $this->l('Cron maestro:') . '</strong> <span class="label label-success">' . $this->l('Funcionando') . '</span> '
            . sprintf($this->l('último latido: %s (%s), lanzado por %s.'), $when, $this->humanAgo($ago), '<strong>' . $via . '</strong>')
            . '</p>';
    }

    private function getWeekdayNames()
    {
        return array(
            1 => $this->l('lunes'),
            2 => $this->l('martes'),
            3 => $this->l('miércoles'),
            4 => $this->l('jueves'),
            5 => $this->l('viernes'),
            6 => $this->l('sábado'),
            7 => $this->l('domingo'),
        );
    }

    private function renderCronsPanel()
    {
        $retry = $this->posted_rows !== null;
        $rows = SevimotorCronRunner::withKeys($retry ? $this->posted_rows : SevimotorCronRunner::getUrlsList());
        $status_map = SevimotorCronRunner::getStatusMap();

        // Los que fallan, arriba. Cada uno conserva su número, que es su orden al guardar
        $failing = '';
        $rest = '';
        foreach ($rows as $i => $row) {
            $cells = $this->cronCells($row, isset($status_map[$row['key']]) ? $status_map[$row['key']] : array());
            $html = $this->renderCron($i, $row, $cells, $retry);
            if ($cells['state'] === 'error') {
                $failing .= $html;
            } else {
                $rest .= $html;
            }
        }

        $html = '<form method="post" id="sevimotor_crons_form" class="form-horizontal" action="' . htmlspecialchars($this->getModuleUrl(), ENT_QUOTES, 'UTF-8') . '" novalidate="novalidate">';
        $html .= '<input type="hidden" name="submitSevimotorCrons" value="1" />';
        $html .= '<div class="panel"><div class="panel-heading"><i class="icon-time"></i> ' . $this->l('Crons') . '</div>';
        $html .= '<div class="sm-toolbar">'
            . '<button type="button" id="sevimotor_add_row" class="btn btn-primary"><i class="icon-plus"></i> ' . $this->l('Añadir cron') . '</button> '
            . '<input type="text" id="sevimotor_search" class="form-control" placeholder="' . $this->l('Buscar por nombre o URL') . '" style="width:240px;" /> '
            . '<select id="sevimotor_filter" class="form-control">'
            . '<option value="">' . $this->l('Todos') . '</option>'
            . '<option value="error">' . $this->l('Con error') . '</option>'
            . '<option value="off">' . $this->l('Desactivados') . '</option>'
            . '</select> <span class="sm-count" id="sevimotor_count"></span></div>';

        $html .= '<div class="table-responsive"><table class="table" id="sevimotor_urls_table"><thead><tr>'
            . '<th style="width:105px;">' . $this->l('Activo') . '</th>'
            . '<th>' . $this->l('Nombre') . '</th>'
            . '<th style="width:160px;">' . $this->l('Cuándo') . '</th>'
            . '<th style="width:150px;">' . $this->l('Última') . '</th>'
            . '<th style="width:105px;">' . $this->l('Próxima') . '</th>'
            . '<th class="text-right" style="width:165px;">' . $this->l('Acciones') . '</th>'
            . '</tr></thead>' . $failing . $rest
            . '<tbody id="sevimotor_no_match" style="display:none;"><tr><td colspan="6" class="text-center text-muted" style="padding:20px;">' . $this->l('Ningún cron coincide con la búsqueda.') . '</td></tr></tbody>'
            . '<tbody id="sevimotor_empty_row" style="display:none;"><tr><td colspan="6" class="text-center text-muted" style="padding:20px;">' . $this->l('Todavía no hay ningún cron. Pulsa «Añadir cron» para crear el primero.') . '</td></tr></tbody>'
            . '</table></div></div>';
        $html .= '<input type="hidden" name="cron_rows_end" value="1" /></form>';

        $empty = SevimotorCronScheduler::normalize(array('url' => '', 'enabled' => true));
        $cells = array('state' => 'new', 'when' => '', 'last' => '<span class="label label-warning">' . $this->l('Sin guardar') . '</span>', 'next' => '', 'problem' => '');
        $html .= '<template id="sevimotor_row_template"><table>' . $this->renderCron('__ROWKEY__', $empty, $cells, true) . '</table></template>';

        return $html;
    }

    /**
     * Un cron: la línea que se ve siempre y, debajo, sus campos plegados.
     *
     * @param bool $unsaved lo que se pinta no está guardado (nuevo o con errores)
     */
    private function renderCron($key, $row, $cells, $unsaved)
    {
        $id = isset($row['key']) ? $row['key'] : '';
        $open = !empty($row['bad']) || $row['url'] === '';
        $esc = function ($text) {
            return htmlspecialchars($text, ENT_QUOTES, 'UTF-8');
        };
        $button = function ($class, $icon, $title) {
            return '<button type="button" class="btn btn-default ' . $class . '" title="' . $title . '"><i class="' . $icon . '"></i></button> ';
        };

        return '
        <tbody class="sm-cron" data-state="' . $cells['state'] . '"' . ($unsaved ? ' data-retry="1"' : ' data-key="' . $esc($id) . '"') . '>
            <tr class="sm-row">
                <td>' . $this->renderToggle($key, !empty($row['enabled'])) . '</td>
                <td>
                    <span class="sm-name sm-open sm-dim" title="' . $esc($row['url']) . '">' . ($row['url'] !== '' ? $this->cronTitle($row) : $this->l('Cron nuevo')) . '</span>
                    <span class="sm-msg text-danger sm-c-problem">' . $cells['problem'] . '</span>
                    <span class="sm-msg sm-run-result"></span>
                </td>
                <td class="sm-dim sm-c-when">' . $cells['when'] . '</td>
                <td class="sm-dim sm-c-last">' . $cells['last'] . '</td>
                <td class="sm-dim sm-c-next">' . $cells['next'] . '</td>
                <td class="text-right sm-actions">'
                    . ($unsaved ? '' : $button('sm-run-now', 'icon-play', $this->l('Ejecutar ahora, sin cambiar su programación')))
                    . $button('sm-open', 'icon-pencil', $this->l('Editar'))
                    . $button('sm-duplicate', 'icon-copy', $this->l('Duplicar'))
                    . $button('sm-remove', 'icon-trash', $this->l('Quitar')) . '
                </td>
            </tr>
            <tr class="sm-edit"' . ($open ? '' : ' style="display:none;"') . '>
                <td colspan="6">
                    <div class="form-group">
                        <label class="control-label col-lg-2">' . $this->l('Nombre') . '</label>
                        <div class="col-lg-9"><input type="text" data-f="name" name="cron_name[' . $key . ']" class="form-control" maxlength="80" value="' . $esc($row['name']) . '" placeholder="' . $this->l('Opcional') . '" /></div>
                    </div>
                    <div class="form-group">
                        <label class="control-label col-lg-2">' . $this->l('URL') . '</label>
                        <div class="col-lg-9"><div class="input-group">
                            <input type="text" data-f="url" name="cron_url[' . $key . ']" class="form-control" value="' . $esc($row['url']) . '" placeholder="https://..." />
                            <span class="input-group-btn"><button type="button" class="btn btn-default sm-visit" title="' . $this->l('Abrir esta URL en una pestaña nueva') . '"><i class="icon-external-link"></i></button></span>
                        </div></div>
                    </div>
                    <div class="form-group">
                        <label class="control-label col-lg-2">' . $this->l('Cuándo') . '</label>
                        <div class="col-lg-9">' . $this->renderScheduleControls($key, $row) . '</div>
                    </div>
                    <div class="form-group">
                        <label class="control-label col-lg-2">' . $this->l('Espera máxima') . '</label>
                        <div class="col-lg-9">' . $this->renderTimeoutSelect($key, $row) . '
                            <p class="help-block">' . $this->l('Si la URL tarda más, se da por no terminada y se avisa. Mientras se espera, las demás hacen cola.') . '</p>
                        </div>
                    </div>
                    <div class="col-lg-offset-2">
                        <button type="submit" class="btn btn-primary">' . $this->l('Guardar') . '</button>
                        <button type="button" class="btn btn-default sm-cancel">' . $this->l('Cancelar') . '</button>
                    </div>
                </td>
            </tr>
        </tbody>';
    }

    private function renderOptions(array $options, $selected)
    {
        $html = '';
        foreach ($options as $value => $label) {
            $html .= '<option value="' . $value . '"' . ((string) $value === (string) $selected ? ' selected="selected"' : '') . '>' . $label . '</option>';
        }

        return $html;
    }

    private function renderScheduleControls($key, $row)
    {
        $freqs = array(
            SevimotorCronScheduler::FREQ_ALWAYS => $this->l('En cada latido del cron maestro'),
            SevimotorCronScheduler::FREQ_MINUTES => $this->l('Cada X minutos'),
            SevimotorCronScheduler::FREQ_HOURS => $this->l('Cada X horas'),
            SevimotorCronScheduler::FREQ_DAILY => $this->l('Todos los días a una hora'),
            SevimotorCronScheduler::FREQ_WEEKLY => $this->l('Una vez por semana'),
            SevimotorCronScheduler::FREQ_MONTHLY => $this->l('Una vez al mes'),
        );

        return '<select data-f="freq" name="cron_freq[' . $key . ']" class="form-control sm-inline">' . $this->renderOptions($freqs, $row['freq']) . '</select>
            <span data-show="interval"><input type="number" data-f="interval" min="1" max="1440" name="cron_interval[' . $key . ']" class="form-control sm-inline" value="' . (int) $row['interval'] . '" style="width:80px;" /> <span class="sm-f-unit"></span></span>
            <span data-show="weekday"><select data-f="weekday" name="cron_weekday[' . $key . ']" class="form-control sm-inline">' . $this->renderOptions($this->getWeekdayNames(), $row['weekday']) . '</select></span>
            <span data-show="monthday">' . $this->l('el día') . ' <select data-f="monthday" name="cron_monthday[' . $key . ']" class="form-control sm-inline">' . $this->renderOptions(array_combine(range(1, 31), range(1, 31)), $row['monthday']) . '</select></span>
            <span data-show="time">' . $this->l('a las') . ' <input type="time" data-f="time" name="cron_time[' . $key . ']" class="form-control sm-inline" value="' . htmlspecialchars($row['time'], ENT_QUOTES, 'UTF-8') . '" style="width:120px;" /></span>';
    }

    private function renderTimeoutSelect($key, $row)
    {
        $options = array();
        foreach (SevimotorCronScheduler::getTimeouts() as $seconds) {
            $options[$seconds] = $seconds < 120 ? sprintf($this->l('%d segundos'), $seconds) : sprintf($this->l('%d minutos'), $seconds / 60);
        }

        return '<select data-f="timeout" name="cron_timeout[' . $key . ']" class="form-control sm-inline">' . $this->renderOptions($options, $row['timeout']) . '</select>';
    }

    /**
     * El formulario lo genera PrestaShop con HelperForm: panel, rejilla,
     * campos y botón de guardar salen con las clases de la versión instalada.
     */
    private function renderForm()
    {
        $tick_options = array();
        foreach (SevimotorCronRunner::getAllowedTicks() as $m) {
            $tick_options[] = array(
                'id' => $m,
                'name' => $m === 1 ? $this->l('Cada minuto') : sprintf($this->l('Cada %d minutos'), $m),
            );
        }

        $fields_form = array(
            'form' => array(
                'legend' => array(
                    'title' => $this->l('Configuración'),
                    'icon' => 'icon-cogs',
                ),
                'input' => array(
                    array(
                        'type' => 'select',
                        'label' => $this->l('El cron maestro se ejecuta'),
                        'name' => 'SEVIMOTOR_TICK_MINUTES',
                        'options' => array('query' => $tick_options, 'id' => 'id', 'name' => 'name'),
                        'class' => 'fixed-width-xl',
                        'desc' => $this->l('Pon aquí la misma frecuencia que tenga la tarea en el servidor. Recomendado: cada 5 minutos. Se usa para calcular la hora real de cada URL, para las instrucciones de abajo y para detectar latidos perdidos.'),
                    ),
                    array(
                        'type' => 'text',
                        'label' => $this->l('Email para avisos'),
                        'name' => 'SEVIMOTOR_CRON_EMAIL',
                        'desc' => $this->l('Recibirás un correo cuando una URL empiece a fallar y otro cuando se recupere, no uno por cada fallo. Si lo activas abajo, también por los latidos perdidos.'),
                        'class' => 'fixed-width-xxl',
                        'placeholder' => 'tu@email.com',
                    ),
                    array(
                        'type' => 'switch',
                        'label' => $this->l('Avisar si el cron maestro deja de ejecutarse'),
                        'name' => 'SEVIMOTOR_NOTIFY_MISSED',
                        'is_bool' => true,
                        'values' => array(
                            array('id' => 'sevimotor_notify_missed_on', 'value' => 1, 'label' => $this->l('Sí')),
                            array('id' => 'sevimotor_notify_missed_off', 'value' => 0, 'label' => $this->l('No')),
                        ),
                        'desc' => $this->l('Cuando llega un latido después de un hueco (el servidor no lanzó la tarea, dio un error 500/503, etc.) se anota en el log y se envía el aviso.'),
                    ),
                    array(
                        'type' => 'text',
                        'label' => $this->l('Reintentos antes de dar una URL por fallida'),
                        'name' => 'SEVIMOTOR_CRON_RETRIES',
                        'class' => 'fixed-width-sm',
                        'desc' => $this->l('Entre 0 y 10.'),
                    ),
                    array(
                        'type' => 'text',
                        'label' => $this->l('Espera entre reintentos'),
                        'name' => 'SEVIMOTOR_CRON_RETRY_WAIT',
                        'class' => 'fixed-width-sm',
                        'suffix' => $this->l('segundos'),
                        'desc' => $this->l('Entre 0 y 60.'),
                    ),
                    array(
                        'type' => 'text',
                        'label' => $this->l('Borrar entradas del log después de'),
                        'name' => 'SEVIMOTOR_LOG_RETENTION_DAYS',
                        'class' => 'fixed-width-sm',
                        'suffix' => $this->l('días'),
                        'desc' => $this->l('Pon 0 para no borrar nunca por antigüedad. Como límite de seguridad, el log también se recorta si supera 2 MB.'),
                    ),
                ),
                'submit' => array(
                    'title' => $this->l('Guardar'),
                ),
            ),
        );

        $helper = new HelperForm();
        $helper->show_toolbar = false;
        $helper->table = $this->table;
        $helper->module = $this;
        $helper->default_form_language = (int) Configuration::get('PS_LANG_DEFAULT');
        $helper->identifier = $this->identifier;
        $helper->submit_action = 'submitSevimotorConfig';
        // La URL ya lleva su token
        $helper->currentIndex = $this->getModuleUrl();
        $helper->token = '';
        $helper->tpl_vars = array(
            'fields_value' => array(
                'SEVIMOTOR_CRON_EMAIL' => $this->fieldValue('SEVIMOTOR_CRON_EMAIL'),
                'SEVIMOTOR_CRON_RETRIES' => (int) $this->fieldValue('SEVIMOTOR_CRON_RETRIES'),
                'SEVIMOTOR_CRON_RETRY_WAIT' => (int) $this->fieldValue('SEVIMOTOR_CRON_RETRY_WAIT'),
                'SEVIMOTOR_LOG_RETENTION_DAYS' => (int) $this->fieldValue('SEVIMOTOR_LOG_RETENTION_DAYS'),
                'SEVIMOTOR_TICK_MINUTES' => $this->posted !== null ? $this->posted['SEVIMOTOR_TICK_MINUTES'] : SevimotorCronRunner::getTickMinutes(),
                'SEVIMOTOR_NOTIFY_MISSED' => $this->posted !== null ? $this->posted['SEVIMOTOR_NOTIFY_MISSED'] : (SevimotorCronRunner::isMissedNotifyEnabled() ? 1 : 0),
            ),
            'languages' => Language::getLanguages(false),
            'id_language' => $this->context->language->id,
        );

        return $helper->generateForm(array($fields_form));
    }

    /**
     * Instrucciones para programar la tarea en el servidor, con las rutas y
     * versiones de ESTA instalación ya rellenas para copiar y pegar.
     */
    private function renderSetupPanel()
    {
        $tick = SevimotorCronRunner::getTickMinutes();
        $cron_expr = $tick === 1 ? '* * * * *' : '*/' . $tick . ' * * * *';
        $minute_field = $tick === 1 ? '*' : '*/' . $tick;

        $cli_path = realpath(dirname(__FILE__) . '/cron_cli.php');
        if ($cli_path === false) {
            $cli_path = dirname(__FILE__) . '/cron_cli.php';
        }

        // En Plesk la ruta del script es relativa a la carpeta de la suscripción.
        $plesk_path = null;
        if (preg_match('#^/var/www/vhosts/[^/]+/(.+)$#', $cli_path, $m)) {
            $plesk_path = $m[1];
        }
        $is_plesk = $plesk_path !== null;
        $is_cpanel = (bool) preg_match('#^/home\d*/[^/]+/#', $cli_path);

        $php_version = PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION;
        $cpanel_ea_php = '/opt/cpanel/ea-php' . PHP_MAJOR_VERSION . PHP_MINOR_VERSION . '/root/usr/bin/php';

        $token = SevimotorCronRunner::conf('SEVIMOTOR_CRON_TOKEN');
        $cron_url = Context::getContext()->link->getModuleLink($this->name, 'cron', array('token' => $token));

        $active = $is_cpanel ? 'cpanel' : 'plesk';
        $tabs = array(
            'plesk' => $this->l('Plesk'),
            'cpanel' => $this->l('cPanel'),
            'url' => $this->l('Por URL (instalaciones pequeñas)'),
        );

        $html = '<div class="panel" id="sevimotor_setup">';
        $html .= '<div class="panel-heading"><i class="icon-cogs"></i> ' . $this->l('Programar el cron en el servidor') . '</div>';
        // Plegadas si ya funciona: solo hacen falta la primera vez
        $html .= '<details' . ($this->isBeating() ? '' : ' open="open"') . '><summary>' . $this->l('Ver las instrucciones para Plesk, cPanel o por URL') . '</summary>';
        $html .= '<p style="margin-top:10px;">' . sprintf(
            $this->l('Solo necesitas UNA tarea en el servidor, que se ejecute %s. Esa tarea es el "latido": en cada uno, el módulo revisa la lista y lanza únicamente las URLs a las que les toca.'),
            '<strong>' . ($tick === 1 ? $this->l('cada minuto') : sprintf($this->l('cada %d minutos'), $tick)) . '</strong>'
        ) . '</p>';

        $html .= '<ul class="nav nav-tabs sm-tabs" style="margin-top:15px;">';
        foreach ($tabs as $id => $label) {
            $html .= '<li' . ($id === $active ? ' class="active"' : '') . '><a href="#sm-tab-' . $id . '">' . $label
                . (($id === 'plesk' && $is_plesk) || ($id === 'cpanel' && $is_cpanel) ? ' <span class="badge">' . $this->l('tu servidor') . '</span>' : '')
                . '</a></li>';
        }
        $html .= '</ul>';
        $html .= '<div class="tab-content" style="padding:15px 5px 0;">';

        /* ---------- Plesk ---------- */
        $html .= '<div class="tab-pane' . ($active === 'plesk' ? ' active' : '') . '" id="sm-tab-plesk">';
        $html .= '<p><span class="label label-success">' . $this->l('Recomendado') . '</span> '
            . $this->l('Tarea de tipo "Ejecutar un script PHP": PHP se ejecuta directamente, sin pasar por el servidor web. El latido no ocupa ningún proceso de la web mientras dura, así que no compite con las visitas ni con los crons de los demás dominios del servidor.') . '</p>';
        $html .= '<ol style="padding-left:20px;line-height:1.7;">';
        $html .= '<li>' . $this->l('Entra en Plesk, ve a "Sitios web y dominios", abre el dominio de esta tienda y pulsa "Tareas programadas" y luego "Añadir tarea".')
            . ' <span class="text-muted">' . $this->l('Hazlo desde el dominio y no desde "Herramientas y configuración": así la tarea se ejecuta con el mismo usuario que la web y no hay problemas de permisos con el log.') . '</span></li>';
        $html .= '<li>' . $this->l('En "Tipo de tarea" elige "Ejecutar un script PHP".') . '</li>';
        $html .= '<li>' . $this->l('En "Ruta del script" pon esta ruta (también puedes buscarla con el icono de la carpeta):')
            . $this->renderCopyField($is_plesk ? $plesk_path : $cli_path) . '</li>';
        $html .= '<li>' . sprintf(
            $this->l('Deja "Argumentos" vacío y en "Usar PHP versión" elige la misma que usa la tienda: %s.'),
            '<strong>PHP ' . $php_version . '</strong>'
        ) . '</li>';
        $html .= '<li>' . $this->l('En "Ejecutar" elige "Estilo cron" y pega esto:') . $this->renderCopyField($cron_expr) . '</li>';
        $html .= '<li>' . $this->l('En "Notificar" elige "Solo errores" y pulsa "Aceptar".') . '</li>';
        $html .= '<li>' . $this->l('Pulsa "Ejecutar ahora" en la tarea que acabas de crear: Plesk te mostrará el resultado del latido, y al recargar esta página, "Estado del cron maestro" debería decir "lanzado por script PHP".') . '</li>';
        $html .= '</ol>';
        $html .= '<div class="alert alert-warning">' . $this->l('Si tenías una tarea de tipo "Obtener URL" con la URL maestra de este módulo, bórrala al crear esta: con las dos activas, el cron latiría por partida doble.') . '</div>';
        $html .= '</div>';

        /* ---------- cPanel ---------- */
        $cpanel_cmd = '/usr/local/bin/php ' . $cli_path . ' >/dev/null';
        $cpanel_cmd_ea = $cpanel_ea_php . ' ' . $cli_path . ' >/dev/null';

        $html .= '<div class="tab-pane' . ($active === 'cpanel' ? ' active' : '') . '" id="sm-tab-cpanel">';
        $html .= '<p><span class="label label-success">' . $this->l('Recomendado') . '</span> '
            . $this->l('Igual que en Plesk: el cron ejecuta PHP directamente, sin pasar por el servidor web.') . '</p>';
        $html .= '<ol style="padding-left:20px;line-height:1.7;">';
        $html .= '<li>' . $this->l('Entra en cPanel y abre "Trabajos de cron" (en la sección "Avanzado").') . '</li>';
        $html .= '<li>' . sprintf(
            $this->l('En "Añadir nuevo trabajo de cron" rellena los campos de tiempo así: Minuto %s, Hora %s, Día %s, Mes %s, Día de la semana %s.'),
            '<code>' . $minute_field . '</code>',
            '<code>*</code>',
            '<code>*</code>',
            '<code>*</code>',
            '<code>*</code>'
        ) . ($tick === 5 ? ' <span class="text-muted">' . $this->l('Es lo mismo que elegir "Una vez cada cinco minutos" en "Configuración común".') . '</span>' : '') . '</li>';
        $html .= '<li>' . $this->l('En "Comando" pega esto:') . $this->renderCopyField($cpanel_cmd) . '</li>';
        $html .= '<li>' . $this->l('Pulsa "Añadir nuevo trabajo de cron".') . '</li>';
        $html .= '</ol>';
        $html .= '<p class="help-block">' . sprintf(
            $this->l('Si la tienda usa una versión de PHP distinta de la del sistema (esta tienda usa PHP %s), usa el PHP de EasyApache en su lugar:'),
            $php_version
        ) . '</p>' . $this->renderCopyField($cpanel_cmd_ea);
        $html .= '<p class="help-block">' . $this->l('El ">/dev/null" del final evita que cPanel te envíe un correo en cada latido. Los errores graves te seguirán llegando, y las incidencias de las URLs te las avisa el propio módulo.') . '</p>';
        $html .= '</div>';

        /* ---------- URL ---------- */
        $html .= '<div class="tab-pane' . ($active === 'url' ? ' active' : '') . '" id="sm-tab-url">';
        $html .= '<div class="alert alert-info">' . $this->l('Pensado para tiendas con pocas tareas o alojamientos que no permiten ejecutar PHP desde el cron. Cada latido es una visita a la web que ocupa un proceso durante toda la ejecución, incluidas las esperas de los reintentos. Con muchas tareas, o varios dominios en el mismo servidor, puede saturarlo: en ese caso usa el script PHP.') . '</div>';
        $html .= '<p><strong>' . $this->l('URL maestra:') . '</strong></p>';
        $html .= '<div class="input-group" style="margin:6px 0 15px;">'
            . '<input type="text" class="form-control sm-copy-src" value="' . Tools::safeOutput($cron_url) . '" readonly="readonly" onclick="this.select();" style="font-family:Consolas,Monaco,monospace;font-size:12px;" />'
            . '<span class="input-group-btn">'
            . '<button type="button" class="btn btn-default sm-copy-btn"><i class="icon-copy"></i> ' . $this->l('Copiar') . '</button>'
            . '<a href="' . Tools::safeOutput($cron_url) . '" target="_blank" rel="noopener" class="btn btn-default"><i class="icon-external-link"></i> ' . $this->l('Probar ahora') . '</a>'
            . '</span></div>';
        $html .= '<p><strong>Plesk:</strong> ' . $this->l('en "Tareas programadas" añade una tarea de tipo "Obtener URL", pega la URL maestra, en "Ejecutar" elige "Estilo cron" con el valor de abajo y en "Notificar" elige "Solo errores".') . '</p>';
        $html .= $this->renderCopyField($cron_expr);
        $html .= '<p><strong>cPanel:</strong> ' . sprintf(
            $this->l('en "Trabajos de cron" usa los mismos campos de tiempo (Minuto %s y el resto %s) y este comando:'),
            '<code>' . $minute_field . '</code>',
            '<code>*</code>'
        ) . '</p>';
        $html .= $this->renderCopyField('wget -q -O /dev/null "' . $cron_url . '"');
        $html .= '</div>';

        $html .= '</div>'; // tab-content
        $html .= '</details>';
        $html .= '</div>'; // panel

        return $html;
    }

    private function renderLogPanel()
    {
        $log_tail = $this->readLogTail(200);

        $html = '<div class="panel">';
        $html .= '<div class="panel-heading"><i class="icon-list"></i> ' . $this->l('Log de ejecuciones') . ' <small>' . $this->l('(lo más reciente, arriba)') . '</small></div>';
        $html .= '<pre class="sm-log">'
            . htmlspecialchars($log_tail, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</pre>';
        $html .= '</div>';

        return $html;
    }
}
