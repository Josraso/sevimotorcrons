<?php
if (!defined('_PS_VERSION_')) {
    exit;
}

require_once _PS_MODULE_DIR_ . 'sevimotorcrons/classes/SevimotorCronRunner.php';

/**
 * Lanzador por URL. Toda la lógica está en SevimotorCronRunner, compartida con
 * el lanzador por línea de comandos (cron_cli.php).
 */
class SevimotorcronsCronModuleFrontController extends ModuleFrontController
{
    public function initContent()
    {
        // No se llama a parent::initContent(): este endpoint no pinta ninguna
        // página de la tienda, y saltárselo evita cargar carrito, cliente y
        // variables del tema en cada latido, que es carga inútil para el servidor.

        $token = Configuration::get('SEVIMOTOR_CRON_TOKEN');
        $given_token = (string) Tools::getValue('token');

        if (!$token || !hash_equals((string) $token, $given_token)) {
            $this->outputPage(403, $this->t('Acceso no autorizado'), '<p>' . $this->t('El token de la URL no es válido.') . '</p>');
        }

        $runner = new SevimotorCronRunner('web');
        $result = $runner->run();

        if ($result['state'] === 'error') {
            $this->outputPage(500, $this->t('Error'), '<pre>' . htmlspecialchars(implode("\n", $result['lines'])) . '</pre>');
        }

        if ($result['state'] === 'locked') {
            $this->outputPage(200, $this->t('Ejecución en curso'), '<p>' . $this->t('La ejecución anterior sigue en marcha; este latido se ha omitido.') . '</p>');
        }

        $this->outputResults($result);
    }

    /** En mantenimiento el cron sigue latiendo, igual que por línea de comandos */
    protected function displayMaintenancePage()
    {
    }

    /** El bloqueo por países es para visitas, no para el cron */
    protected function displayRestrictedCountryPage()
    {
    }

    private function t($string)
    {
        return $this->module->l($string, 'cron');
    }

    /**
     * Página mínima y legible para cuando una persona abre la URL a mano
     * ("Probar ahora"). Plesk solo mira el código HTTP.
     */
    private function outputPage($http_status, $title, $body_html)
    {
        if (!headers_sent()) {
            http_response_code($http_status);
            header('Content-Type: text/html; charset=UTF-8');
            header('Cache-Control: no-store, no-cache, must-revalidate');
            header('X-Robots-Tag: noindex, nofollow');
        }

        echo '<!DOCTYPE html><html lang="es"><head><meta charset="UTF-8"><title>' . htmlspecialchars($title) . '</title>';
        echo '<style>
            body{font-family:-apple-system,Segoe UI,Roboto,Arial,sans-serif;background:#f4f5f7;color:#2b2f38;margin:0;padding:30px;}
            .sm-box{max-width:760px;margin:0 auto;background:#fff;border-radius:6px;padding:24px 30px;box-shadow:0 1px 3px rgba(0,0,0,.08);}
            h1{font-size:18px;margin-top:0;}
            pre{background:#2b2f38;color:#7ddd7d;padding:12px;border-radius:4px;overflow-x:auto;white-space:pre-wrap;font-size:12px;}
        </style></head><body><div class="sm-box"><h1>' . htmlspecialchars($title) . '</h1>' . $body_html . '</div></body></html>';
        exit;
    }

    private function outputResults(array $result)
    {
        $counts = array('ok' => 0, 'error' => 0, 'pending' => 0, 'skipped' => 0);
        foreach ($result['results'] as $r) {
            if (isset($counts[$r['status']])) {
                $counts[$r['status']]++;
            }
        }

        $rows_html = '';
        foreach ($result['results'] as $r) {
            if ($r['status'] === 'ok') {
                $badge = '<span style="color:#2FA935;font-weight:bold;">OK</span>';
            } elseif ($r['status'] === 'skipped') {
                $badge = '<span style="color:#8a8f9c;">' . $this->t('Desactivada') . '</span>';
            } elseif ($r['status'] === 'pending') {
                $badge = '<span style="color:#5b8dd6;">' . $this->t('No toca') . '</span>';
            } else {
                $badge = '<span style="color:#D8332A;font-weight:bold;">ERROR</span>';
            }
            $rows_html .= '<tr><td style="padding:6px 8px;border-bottom:1px solid #eee;white-space:nowrap;">' . $badge . '</td>';
            $rows_html .= '<td style="padding:6px 8px;border-bottom:1px solid #eee;font-family:monospace;word-break:break-all;">' . htmlspecialchars($r['url']) . '</td>';
            $rows_html .= '<td style="padding:6px 8px;border-bottom:1px solid #eee;color:#666;">' . htmlspecialchars($r['detail']) . '</td></tr>';
        }

        $summary = sprintf(
            $this->t('%d OK · %d con error · %d aún no tocaban · %d desactivadas'),
            $counts['ok'],
            $counts['error'],
            $counts['pending'],
            $counts['skipped']
        );

        $body = '<p>' . htmlspecialchars($summary) . '</p>';
        $body .= '<table style="width:100%;border-collapse:collapse;font-size:13px;margin-bottom:20px;">' . $rows_html . '</table>';
        $body .= '<details><summary style="cursor:pointer;">' . $this->t('Ver el log de este latido') . '</summary>';
        $body .= '<pre>' . htmlspecialchars(implode("\n", $result['lines'])) . '</pre></details>';

        $this->outputPage(200, $this->t('Latido del cron completado'), $body);
    }
}
