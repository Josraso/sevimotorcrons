<?php
if (!defined('_PS_VERSION_')) {
    exit;
}

require_once dirname(__FILE__) . '/classes/SevimotorcronsUpdater.php';
require_once dirname(__FILE__) . '/classes/SevimotorCronScheduler.php';
require_once dirname(__FILE__) . '/classes/SevimotorCronRunner.php';

class Sevimotorcrons extends Module
{
    /** @var array|null lo enviado en el formulario cuando no se pudo guardar, para no perderlo */
    private $posted = null;

    public function __construct()
    {
        $this->name = 'sevimotorcrons';
        $this->tab = 'administration';
        $this->version = '7.3.0';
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
        return implode("\n", array_slice($lines, -$max_lines));
    }

    /* ================================================================== */
    /*  Guardado                                                           */
    /* ================================================================== */

    public function getContent()
    {
        if (Tools::getValue('sevimotor_run_now')) {
            $this->ajaxRunNow();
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
            $raw_urls = Tools::getValue('cron_url', array());
            $raw_name = Tools::getValue('cron_name', array());
            $raw_enabled = Tools::getValue('cron_enabled', array());
            $raw_freq = Tools::getValue('cron_freq', array());
            $raw_interval = Tools::getValue('cron_interval', array());
            $raw_time = Tools::getValue('cron_time', array());
            $raw_weekday = Tools::getValue('cron_weekday', array());
            $raw_monthday = Tools::getValue('cron_monthday', array());
            $raw_timeout = Tools::getValue('cron_timeout', array());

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

            // Todos los campos de una fila comparten la MISMA clave, nunca la
            // posición: añadir o quitar filas no puede desparejar nada.
            $clean_urls = array();
            $posted_rows = array();
            if (is_array($raw_urls)) {
                foreach ($raw_urls as $key => $url) {
                    $url = is_string($url) ? trim($url) : '';
                    if ($url === '') {
                        continue;
                    }
                    $row = SevimotorCronScheduler::normalize(array(
                        'url' => $url,
                        'name' => isset($raw_name[$key]) ? $raw_name[$key] : '',
                        'enabled' => isset($raw_enabled[$key]) && $raw_enabled[$key] == '1',
                        'freq' => isset($raw_freq[$key]) ? $raw_freq[$key] : SevimotorCronScheduler::FREQ_ALWAYS,
                        'interval' => isset($raw_interval[$key]) ? (int) $raw_interval[$key] : 15,
                        'time' => isset($raw_time[$key]) ? $raw_time[$key] : '03:00',
                        'weekday' => isset($raw_weekday[$key]) ? (int) $raw_weekday[$key] : 1,
                        'monthday' => isset($raw_monthday[$key]) ? (int) $raw_monthday[$key] : 1,
                        'timeout' => isset($raw_timeout[$key]) ? (int) $raw_timeout[$key] : 90,
                    ));
                    $posted_rows[] = $row;
                    // Validate::isUrl rechaza direcciones buenas (con [ ] o !) y admite otras sin http
                    if (!preg_match('#^https?://[^\s<>"\'/?\#]+([/?\#][^\s<>"]*)?$#i', $url)) {
                        $errors[] = sprintf($this->l('La URL "%s" no es válida: tiene que empezar por http:// o https:// y no llevar espacios.'), Tools::safeOutput($url));
                        continue;
                    }
                    $clean_urls[] = $row;
                }
            }

            if (empty($errors)) {
                // Se calcula antes de guardar: compara la lista nueva con la que había
                $status_map = $this->buildStatusMap($clean_urls);
                Configuration::updateGlobalValue('SEVIMOTOR_CRON_URLS', SevimotorCronRunner::encode($clean_urls));
                Configuration::updateGlobalValue('SEVIMOTOR_CRON_EMAIL', $email);
                Configuration::updateGlobalValue('SEVIMOTOR_CRON_RETRIES', $retries);
                Configuration::updateGlobalValue('SEVIMOTOR_CRON_RETRY_WAIT', $retry_wait);
                Configuration::updateGlobalValue('SEVIMOTOR_LOG_RETENTION_DAYS', $log_retention_days);
                Configuration::updateGlobalValue('SEVIMOTOR_TICK_MINUTES', $tick_minutes);
                Configuration::updateGlobalValue('SEVIMOTOR_NOTIFY_MISSED', $notify_missed);

                Configuration::updateGlobalValue('SEVIMOTOR_CRON_STATUS', SevimotorCronRunner::encode($status_map));

                $output .= $this->displayConfirmation($this->l('Configuración guardada correctamente.'));
            } else {
                $output .= $this->displayError($this->l('No se ha guardado nada. Corrige esto y vuelve a pulsar Guardar:') . ' ' . implode(' ', $errors));
                // El formulario se vuelve a pintar con lo que se había escrito
                $this->posted = array(
                    'rows' => $posted_rows,
                    'SEVIMOTOR_CRON_EMAIL' => $email,
                    'SEVIMOTOR_CRON_RETRIES' => $retries,
                    'SEVIMOTOR_CRON_RETRY_WAIT' => $retry_wait,
                    'SEVIMOTOR_LOG_RETENTION_DAYS' => $log_retention_days,
                    'SEVIMOTOR_TICK_MINUTES' => $tick_minutes,
                    'SEVIMOTOR_NOTIFY_MISSED' => $notify_missed,
                );
            }
        }

        $forms = $this->renderForm()
            . $this->renderSetupPanel()
            . $this->renderLogPanel()
            . $this->renderScript();
        $info = $updater->getInfo();
        $panel = $updater->renderPanel();

        return !empty($info['update_available'])
            ? $output . $panel . $forms
            : $output . $forms . $panel;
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

        while (ob_get_level() > 0) {
            ob_end_clean();
        }
        header('Content-Type: application/json; charset=UTF-8');
        die(json_encode(array('ok' => $result[0], 'text' => $result[1]), JSON_PARTIAL_OUTPUT_ON_ERROR));
    }

    /** Valor de un campo: lo recién enviado si no se pudo guardar; si no, lo guardado */
    private function fieldValue($key)
    {
        return $this->posted !== null ? $this->posted[$key] : SevimotorCronRunner::conf($key);
    }

    /* ================================================================== */
    /*  Piezas de la interfaz                                              */
    /* ================================================================== */

    private function statusLabel($info, $enabled = true)
    {
        if (!$enabled) {
            return '<span class="label label-default">' . $this->l('Desactivada') . '</span>';
        }
        // 'skipped' lo guardaban las versiones anteriores a la 7.1.0
        if (empty($info) || empty($info['status']) || $info['status'] === 'skipped') {
            return '<span class="label label-default">' . $this->l('Sin ejecutar todavía') . '</span>';
        }

        if ($info['status'] === 'ok') {
            $badge = '<span class="label label-success">OK</span>';
        } else {
            $badge = '<span class="label label-danger">ERROR' . (!empty($info['http_code']) ? ' ' . (int) $info['http_code'] : '') . '</span>';
        }

        $when = !empty($info['last_run']) ? Tools::safeOutput($info['last_run']) : '';
        $detail = !empty($info['message']) ? ' — ' . Tools::safeOutput($info['message']) : '';

        return $badge . ($when ? ' <span class="text-muted">' . $when . $detail . '</span>' : '');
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
            return '<div class="alert alert-warning" style="margin-bottom:0;">'
                . $this->l('Todavía no ha llegado ningún latido del cron maestro. Prográmalo en el servidor siguiendo las instrucciones del panel "Programar el cron en el servidor", más abajo.')
                . '</div>';
        }

        $ago = time() - $last;
        $when = date('d/m/Y H:i:s', $last);
        $via = $source === 'cli' ? $this->l('script PHP') : $this->l('URL');

        if ($ago > ($tick * 60 * 3) + 60) {
            return '<div class="alert alert-danger" style="margin-bottom:0;">'
                . sprintf(
                    $this->l('El cron maestro no se ejecuta desde el %s (%s). Debería latir cada %d minutos: revisa la tarea programada en el servidor.'),
                    $when,
                    $this->humanAgo($ago),
                    $tick
                )
                . '</div>';
        }

        return '<p class="form-control-static"><span class="label label-success">' . $this->l('Funcionando') . '</span> '
            . sprintf($this->l('Último latido: %s (%s), lanzado por %s.'), $when, $this->humanAgo($ago), '<strong>' . $via . '</strong>')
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

    private function renderUrlsTable()
    {
        $urls = SevimotorCronRunner::withKeys($this->posted !== null ? $this->posted['rows'] : SevimotorCronRunner::getUrlsList());
        $status_map = SevimotorCronRunner::getStatusMap();

        $html = '<div class="table-responsive" style="overflow-x:auto;">';
        $html .= '<table class="table" id="sevimotor_urls_table" style="table-layout:fixed;width:100%;margin-bottom:10px;">';
        $html .= '<thead><tr>';
        $html .= '<th style="width:110px;">' . $this->l('Activa') . '</th>';
        $html .= '<th>' . $this->l('Nombre, URL y programación') . '</th>';
        $html .= '<th class="text-right" style="width:150px;">' . $this->l('Acciones') . '</th>';
        $html .= '</tr></thead><tbody id="sevimotor_urls_list">';

        if (empty($urls)) {
            $html .= '<tr id="sevimotor_empty_row"><td colspan="3" class="text-center text-muted" style="padding:20px;">'
                . $this->l('Todavía no has añadido ninguna URL. Usa el botón de abajo para añadir la primera.')
                . '</td></tr>';
        } else {
            $key = 0;
            foreach ($urls as $row) {
                $info = isset($status_map[$row['key']]) ? $status_map[$row['key']] : null;
                $html .= $this->renderUrlRow($key, $row, $info);
                $key++;
            }
        }

        $html .= '</tbody></table></div>';
        $html .= '<button type="button" id="sevimotor_add_row" class="btn btn-default"><i class="icon-plus"></i> ' . $this->l('Añadir URL') . '</button>';

        $empty_row = SevimotorCronScheduler::normalize(array('url' => '', 'enabled' => true));
        $html .= '<template id="sevimotor_row_template">' . trim($this->renderUrlRow('__ROWKEY__', $empty_row, null)) . '</template>';

        return $html;
    }

    private function renderScheduleControls($key, $row)
    {
        $weekdays = $this->getWeekdayNames();

        $freq_options = array(
            SevimotorCronScheduler::FREQ_ALWAYS => $this->l('En cada latido del cron maestro'),
            SevimotorCronScheduler::FREQ_MINUTES => $this->l('Cada X minutos'),
            SevimotorCronScheduler::FREQ_HOURS => $this->l('Cada X horas'),
            SevimotorCronScheduler::FREQ_DAILY => $this->l('Todos los días a una hora'),
            SevimotorCronScheduler::FREQ_WEEKLY => $this->l('Una vez por semana'),
            SevimotorCronScheduler::FREQ_MONTHLY => $this->l('Una vez al mes'),
        );

        $inline = 'display:inline-block;width:auto;vertical-align:middle;';

        $html = '<div class="sm-schedule" style="margin-top:8px;">';
        $html .= '<select name="cron_freq[' . $key . ']" class="form-control sm-freq" style="' . $inline . '">';
        foreach ($freq_options as $value => $label) {
            $html .= '<option value="' . $value . '"' . ($row['freq'] === $value ? ' selected="selected"' : '') . '>' . $label . '</option>';
        }
        $html .= '</select> ';

        $html .= '<span class="sm-f sm-f-interval" style="display:none;"> '
            . '<input type="number" min="1" max="1440" name="cron_interval[' . $key . ']" class="form-control" value="' . (int) $row['interval'] . '" style="display:inline-block;width:80px;vertical-align:middle;" />'
            . ' <span class="sm-f-unit"></span></span>';

        $html .= '<span class="sm-f sm-f-weekday" style="display:none;"> <select name="cron_weekday[' . $key . ']" class="form-control" style="' . $inline . '">';
        foreach ($weekdays as $num => $name) {
            $html .= '<option value="' . $num . '"' . ((int) $row['weekday'] === $num ? ' selected="selected"' : '') . '>' . $name . '</option>';
        }
        $html .= '</select></span>';

        $html .= '<span class="sm-f sm-f-monthday" style="display:none;"> ' . $this->l('el día') . ' <select name="cron_monthday[' . $key . ']" class="form-control" style="' . $inline . '">';
        for ($d = 1; $d <= 31; $d++) {
            $html .= '<option value="' . $d . '"' . ((int) $row['monthday'] === $d ? ' selected="selected"' : '') . '>' . $d . '</option>';
        }
        $html .= '</select></span>';

        $html .= '<span class="sm-f sm-f-time" style="display:none;"> ' . $this->l('a las') . ' '
            . '<input type="time" name="cron_time[' . $key . ']" class="form-control" value="' . Tools::safeOutput($row['time']) . '" style="display:inline-block;width:110px;vertical-align:middle;" /></span>';

        $html .= ' <span style="display:inline-block;" title="' . $this->l('Si la URL tarda más, se da por no terminada y se avisa. Mientras se espera, las demás URLs hacen cola.') . '"> ' . $this->l('esperar como máximo')
            . ' <select name="cron_timeout[' . $key . ']" class="form-control" style="' . $inline . '">';
        foreach (SevimotorCronScheduler::getTimeouts() as $seconds) {
            $html .= '<option value="' . $seconds . '"' . ((int) $row['timeout'] === $seconds ? ' selected="selected"' : '') . '>'
                . ($seconds < 120 ? sprintf($this->l('%d segundos'), $seconds) : sprintf($this->l('%d minutos'), $seconds / 60)) . '</option>';
        }
        $html .= '</select></span>';

        $html .= '</div>';

        return $html;
    }

    private function renderUrlRow($key, $row, $info)
    {
        $row_key = isset($row['key']) ? $row['key'] : '';
        $row = SevimotorCronScheduler::normalize($row);
        $url = $row['url'];

        $test_link = '';
        if ($url !== '') {
            $test_link = '<a href="' . Tools::safeOutput($url) . '" target="_blank" rel="noopener" class="btn btn-default" title="' . $this->l('Abrir esta URL en una pestaña nueva') . '"><i class="icon-external-link"></i></a> ';
        }

        // Solo en filas guardadas: se ejecuta lo que hay en la base de datos
        $run_button = '';
        if ($row_key !== '' && $this->posted === null) {
            $run_button = '<button type="button" class="btn btn-default sm-run-now" data-key="' . htmlspecialchars($row_key, ENT_QUOTES, 'UTF-8') . '" title="'
                . $this->l('Ejecutar ahora, sin cambiar su programación') . '"><i class="icon-play"></i></button> ';
        }

        // Próxima ejecución, alineada al latido real en que se lanzará.
        $next_html = '';
        if ($url !== '' && !empty($row['enabled'])) {
            $last_run_ts = isset($info['last_run_ts']) ? (int) $info['last_run_ts'] : 0;
            $next_ts = SevimotorCronScheduler::nextRun($row, $last_run_ts, time());
            if ($next_ts !== null) {
                $next_ts = SevimotorCronScheduler::alignToTick(max($next_ts, time()), SevimotorCronRunner::getTickMinutes());
                $next_html = ' <span class="text-muted"><i class="icon-time"></i> '
                    . sprintf($this->l('Próxima: %s'), date('d/m/Y H:i', $next_ts)) . '</span>';
            }
        }

        return '
        <tr class="sm-url-row">
            <td>' . $this->renderToggle($key, !empty($row['enabled'])) . '</td>
            <td>
                <input type="text" name="cron_name[' . $key . ']" class="form-control" maxlength="80" value="' . htmlspecialchars($row['name'], ENT_QUOTES, 'UTF-8') . '" placeholder="' . $this->l('Nombre de la tarea (opcional)') . '" style="margin-bottom:6px;font-weight:bold;" />
                <input type="text" name="cron_url[' . $key . ']" class="form-control sm-url-input" value="' . Tools::safeOutput($url) . '" placeholder="https://..." />
                ' . $this->renderScheduleControls($key, $row) . '
                <div style="margin-top:6px;">' . $this->statusLabel($info, !empty($row['enabled'])) . $next_html . '</div>
                <div class="sm-run-result" style="margin-top:6px;"></div>
            </td>
            <td class="text-right">
                ' . $run_button . $test_link . '<button type="button" class="btn btn-default sevimotor-remove-row" title="' . $this->l('Quitar esta URL') . '"><i class="icon-trash"></i></button>
            </td>
        </tr>';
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
                    'title' => $this->l('Gestor de crons'),
                    'icon' => 'icon-time',
                ),
                'input' => array(
                    array(
                        'type' => 'html',
                        'name' => 'sevimotor_heartbeat',
                        'label' => $this->l('Estado del cron maestro'),
                        'html_content' => $this->renderHeartbeatStatus(),
                    ),
                    array(
                        'type' => 'html',
                        'name' => 'sevimotor_urls_table',
                        'html_content' => $this->renderUrlsTable(),
                        // Sin 'label', PrestaShop añade col-lg-offset-3: 9 + 3 = 12.
                        'col' => 9,
                    ),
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
        $helper->submit_action = 'submitSevimotorCrons';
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
                'sevimotor_heartbeat' => '',
                'sevimotor_urls_table' => '',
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
        $html .= '<p>' . sprintf(
            $this->l('Solo necesitas UNA tarea en el servidor, que se ejecute %s. Esa tarea es el "latido": en cada uno, el módulo revisa la lista y lanza únicamente las URLs a las que les toca.'),
            '<strong>' . ($tick === 1 ? $this->l('cada minuto') : sprintf($this->l('cada %d minutos'), $tick)) . '</strong>'
        ) . '</p>';

        $html .= '<ul class="nav nav-tabs sm-tabs" style="margin-top:15px;">';
        foreach ($tabs as $id => $label) {
            $html .= '<li' . ($id === $active ? ' class="active"' : '') . '><a href="#sm-tab-' . $id . '" data-sm-tab="' . $id . '">' . $label
                . (($id === 'plesk' && $is_plesk) || ($id === 'cpanel' && $is_cpanel) ? ' <span class="badge">' . $this->l('tu servidor') . '</span>' : '')
                . '</a></li>';
        }
        $html .= '</ul>';
        $html .= '<div class="tab-content" style="padding:15px 5px 0;">';

        /* ---------- Plesk ---------- */
        $html .= '<div class="tab-pane sm-tab-pane' . ($active === 'plesk' ? ' active' : '') . '" id="sm-tab-plesk">';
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

        $html .= '<div class="tab-pane sm-tab-pane' . ($active === 'cpanel' ? ' active' : '') . '" id="sm-tab-cpanel">';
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
        $html .= '<div class="tab-pane sm-tab-pane' . ($active === 'url' ? ' active' : '') . '" id="sm-tab-url">';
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
        $html .= '</div>'; // panel

        return $html;
    }

    private function renderLogPanel()
    {
        $log_tail = $this->readLogTail(200);

        $html = '<div class="panel">';
        $html .= '<div class="panel-heading"><i class="icon-list"></i> ' . $this->l('Log de ejecuciones') . '</div>';
        $html .= '<pre style="background:#2b2f38;color:#7ddd7d;padding:15px;border-radius:4px;max-height:350px;overflow:auto;white-space:pre-wrap;font-size:12px;margin:0;">'
            . htmlspecialchars($log_tail, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</pre>';
        $html .= '</div>';

        return $html;
    }

    private function renderScript()
    {
        $confirm_text = addslashes($this->l('¿Quitar esta URL de la lista?'));
        $unit_minutes = addslashes($this->l('minutos'));
        $unit_hours = addslashes($this->l('horas'));
        $js = JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT;
        $run_url = json_encode($this->getModuleUrl(), $js);
        $run_wait = json_encode('Ejecutando…');
        $run_unsaved = json_encode('Has cambiado esta URL: guarda antes de ejecutarla.');
        $run_lost = json_encode('El servidor ha dejado de esperar, pero la URL puede seguir en marcha. Recarga la página dentro de un rato para ver el resultado.');
        $copied_text = addslashes($this->l('Copiado'));

        return '
        <script type="text/javascript">
            (function () {
                /* ---------- Filas de URLs ---------- */
                var addBtn = document.getElementById("sevimotor_add_row");
                var list = document.getElementById("sevimotor_urls_list");
                var tplHolder = document.getElementById("sevimotor_row_template");
                var emptyRow = document.getElementById("sevimotor_empty_row");
                var nextRowKey = 1000000;

                function applyFreq(row) {
                    var select = row.querySelector(".sm-freq");
                    if (!select) { return; }
                    var freq = select.value;
                    var show = {
                        interval: (freq === "minutes" || freq === "hours"),
                        weekday: (freq === "weekly"),
                        monthday: (freq === "monthly"),
                        time: (freq === "daily" || freq === "weekly" || freq === "monthly")
                    };
                    row.querySelectorAll(".sm-f").forEach(function (el) {
                        var kind = null;
                        if (el.classList.contains("sm-f-interval")) { kind = "interval"; }
                        else if (el.classList.contains("sm-f-weekday")) { kind = "weekday"; }
                        else if (el.classList.contains("sm-f-monthday")) { kind = "monthday"; }
                        else if (el.classList.contains("sm-f-time")) { kind = "time"; }
                        el.style.display = (kind && show[kind]) ? "inline-block" : "none";
                    });
                    var unit = row.querySelector(".sm-f-unit");
                    if (unit) {
                        unit.textContent = (freq === "hours") ? "' . $unit_hours . '" : "' . $unit_minutes . '";
                    }
                }

                function bindRow(row) {
                    var btn = row.querySelector(".sevimotor-remove-row");
                    if (btn) {
                        btn.addEventListener("click", function () {
                            var input = row.querySelector(".sm-url-input");
                            if (input && input.value.trim() !== "" && !window.confirm("' . $confirm_text . '")) {
                                return;
                            }
                            row.parentNode.removeChild(row);
                        });
                    }
                    var select = row.querySelector(".sm-freq");
                    if (select) {
                        select.addEventListener("change", function () { applyFreq(row); });
                    }
                    applyFreq(row);
                }

                if (list) {
                    list.querySelectorAll("tr.sm-url-row").forEach(bindRow);
                }

                if (addBtn && tplHolder && list) {
                    addBtn.addEventListener("click", function () {
                        if (emptyRow && emptyRow.parentNode) {
                            emptyRow.parentNode.removeChild(emptyRow);
                            emptyRow = null;
                        }
                        var key = nextRowKey++;
                        var row = tplHolder.content.cloneNode(true).querySelector(".sm-url-row");
                        row.innerHTML = row.innerHTML.split("__ROWKEY__").join(key);
                        list.appendChild(row);
                        bindRow(row);
                        var input = row.querySelector(".sm-url-input");
                        if (input) { input.focus(); }
                    });
                }

                /* ---------- "Ejecutar ahora" ---------- */
                function runResult(box, css, text) {
                    box.innerHTML = "";
                    var label = document.createElement("span");
                    label.className = css;
                    label.textContent = text;
                    box.appendChild(label);
                }
                document.querySelectorAll(".sm-run-now").forEach(function (btn) {
                    btn.addEventListener("click", function () {
                        var row = btn.closest("tr");
                        var box = row.querySelector(".sm-run-result");
                        var input = row.querySelector(".sm-url-input");
                        if (input.value !== input.defaultValue) {
                            runResult(box, "text-warning", ' . $run_unsaved . ');
                            return;
                        }
                        btn.disabled = true;
                        runResult(box, "text-muted", ' . $run_wait . ');
                        var xhr = new XMLHttpRequest();
                        xhr.open("POST", ' . $run_url . ');
                        xhr.setRequestHeader("Content-Type", "application/x-www-form-urlencoded");
                        xhr.setRequestHeader("X-Requested-With", "XMLHttpRequest");
                        xhr.onloadend = function () {
                            btn.disabled = false;
                            var data = null;
                            try { data = JSON.parse(xhr.responseText); } catch (err) {}
                            if (data && data.text) {
                                runResult(box, data.ok ? "text-success" : "text-danger", data.text);
                            } else {
                                runResult(box, "text-warning", ' . $run_lost . ' + " (HTTP " + xhr.status + ")");
                            }
                        };
                        xhr.send("sevimotor_run_now=1&sevimotor_key=" + encodeURIComponent(btn.getAttribute("data-key")));
                    });
                });

                /* ---------- Pestañas de instrucciones ---------- */
                document.querySelectorAll(".sm-tabs a[data-sm-tab]").forEach(function (link) {
                    link.addEventListener("click", function (e) {
                        e.preventDefault();
                        var id = link.getAttribute("data-sm-tab");
                        document.querySelectorAll(".sm-tabs li").forEach(function (li) { li.classList.remove("active"); });
                        link.parentNode.classList.add("active");
                        document.querySelectorAll(".sm-tab-pane").forEach(function (p) {
                            p.classList.toggle("active", p.id === "sm-tab-" + id);
                        });
                    });
                });

                /* ---------- Botones "Copiar" ---------- */
                document.querySelectorAll(".sm-copy-btn").forEach(function (btn) {
                    btn.addEventListener("click", function () {
                        var group = btn.closest(".input-group");
                        var src = group ? group.querySelector(".sm-copy-src") : null;
                        if (!src) { return; }
                        var done = function () {
                            var original = btn.innerHTML;
                            btn.innerHTML = "<i class=\"icon-check\"></i> ' . $copied_text . '";
                            setTimeout(function () { btn.innerHTML = original; }, 1500);
                        };
                        if (navigator.clipboard && window.isSecureContext) {
                            navigator.clipboard.writeText(src.value).then(done);
                        } else {
                            src.select();
                            try { document.execCommand("copy"); done(); } catch (err) {}
                        }
                    });
                });
            })();
        </script>';
    }
}
