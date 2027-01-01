<?php
if (!defined('_PS_VERSION_')) {
    exit;
}

/**
 * Lógica de programación por URL, compartida entre el panel de administración
 * (para mostrar la próxima ejecución) y el motor del cron (para decidir si toca
 * lanzar cada URL). Una sola clase para que ambos lados no puedan discrepar.
 *
 * Todo se calcula en MINUTOS ENTEROS y anclado a la hora prevista:
 * - Una URL "cada 15 minutos" que se ejecutó a las 01:50:08 queda marcada como
 *   01:50, y a las 02:05:02 ya le toca. Antes se guardaban los segundos, el
 *   latido llegaba unos segundos antes de tiempo y la URL esperaba 5 minutos
 *   más: las tareas de 15 minutos acababan ejecutándose cada 20.
 * - Si un latido se pierde, la marca se queda en la rejilla prevista (02:05,
 *   02:20, 02:35...) en vez de desplazarse a la hora real de ejecución.
 */
class SevimotorCronScheduler
{
    const FREQ_ALWAYS = 'always';
    const FREQ_MINUTES = 'minutes';
    const FREQ_HOURS = 'hours';
    const FREQ_DAILY = 'daily';
    const FREQ_WEEKLY = 'weekly';
    const FREQ_MONTHLY = 'monthly';

    /** Segundos de espera que se pueden elegir para cada URL. */
    public static function getTimeouts()
    {
        return array(90, 180, 300, 600, 900, 1800);
    }

    public static function getFrequencies()
    {
        return array(
            self::FREQ_ALWAYS,
            self::FREQ_MINUTES,
            self::FREQ_HOURS,
            self::FREQ_DAILY,
            self::FREQ_WEEKLY,
            self::FREQ_MONTHLY,
        );
    }

    /**
     * Rellena y sanea una fila. Las filas guardadas por versiones antiguas no
     * tienen programación: se les asigna FREQ_ALWAYS, que es exactamente lo que
     * hacían antes (ejecutarse en cada latido).
     */
    public static function normalize($row)
    {
        if (!is_array($row)) {
            $row = array();
        }

        $out = array(
            'url' => isset($row['url']) ? trim($row['url']) : '',
            'name' => isset($row['name']) && is_string($row['name']) ? self::cleanName($row['name']) : '',
            'enabled' => !empty($row['enabled']),
            'freq' => isset($row['freq']) ? (string) $row['freq'] : self::FREQ_ALWAYS,
            'interval' => isset($row['interval']) ? (int) $row['interval'] : 15,
            'time' => isset($row['time']) ? (string) $row['time'] : '03:00',
            'weekday' => isset($row['weekday']) ? (int) $row['weekday'] : 1,
            'monthday' => isset($row['monthday']) ? (int) $row['monthday'] : 1,
            'timeout' => isset($row['timeout']) ? (int) $row['timeout'] : 90,
        );

        if (!in_array($out['freq'], self::getFrequencies(), true)) {
            $out['freq'] = self::FREQ_ALWAYS;
        }
        if (!in_array($out['timeout'], self::getTimeouts(), true)) {
            $out['timeout'] = 90;
        }
        if ($out['interval'] < 1) {
            $out['interval'] = 1;
        }
        if ($out['interval'] > 1440) {
            $out['interval'] = 1440;
        }
        if (!preg_match('/^([01][0-9]|2[0-3]):([0-5][0-9])$/', $out['time'])) {
            $out['time'] = '03:00';
        }
        if ($out['weekday'] < 1 || $out['weekday'] > 7) {
            $out['weekday'] = 1;
        }
        if ($out['monthday'] < 1 || $out['monthday'] > 31) {
            $out['monthday'] = 1;
        }

        return $out;
    }

    /**
     * ¿Se lanza a una hora fija (diaria, semanal o mensual)?
     */
    public static function isFixedTime($row)
    {
        return in_array($row['freq'], array(self::FREQ_DAILY, self::FREQ_WEEKLY, self::FREQ_MONTHLY), true);
    }

    /**
     * ¿Tienen las dos filas la misma programación? Solo cuentan los campos que
     * usa su frecuencia (el día de la semana da igual en una diaria).
     */
    public static function sameSchedule($a, $b)
    {
        $a = self::normalize($a);
        $b = self::normalize($b);
        if ($a['freq'] !== $b['freq']) {
            return false;
        }

        switch ($a['freq']) {
            case self::FREQ_ALWAYS:
                return true;
            case self::FREQ_MINUTES:
            case self::FREQ_HOURS:
                return $a['interval'] === $b['interval'];
            case self::FREQ_WEEKLY:
                return $a['time'] === $b['time'] && $a['weekday'] === $b['weekday'];
            case self::FREQ_MONTHLY:
                return $a['time'] === $b['time'] && $a['monthday'] === $b['monthday'];
            default:
                return $a['time'] === $b['time'];
        }
    }

    /** Nombre en una sola línea, sin etiquetas y de 80 caracteres como mucho. */
    private static function cleanName($name)
    {
        return trim(Tools::substr(trim(preg_replace('/[\x00-\x1F<>]+/', ' ', $name)), 0, 80));
    }

    /** Cómo se muestra una fila en el log, los correos y los resultados. */
    public static function label($row)
    {
        return !empty($row['name']) ? $row['name'] . ' (' . $row['url'] . ')' : $row['url'];
    }

    public static function floorMinute($ts)
    {
        $ts = (int) $ts;
        return $ts - ($ts % 60);
    }

    /**
     * Redondea hacia arriba al siguiente latido del cron maestro (los latidos
     * caen en múltiplos exactos de su frecuencia: :00, :05, :10...). Sirve para
     * mostrar la hora a la que REALMENTE se va a ejecutar una URL.
     */
    public static function alignToTick($ts, $tick_minutes)
    {
        $period = max(1, (int) $tick_minutes) * 60;
        return (int) (ceil($ts / $period) * $period);
    }

    private static function stepSeconds($row)
    {
        return $row['freq'] === self::FREQ_HOURS ? $row['interval'] * 3600 : $row['interval'] * 60;
    }

    private static function timeParts($time)
    {
        $bits = explode(':', $time);
        return array((int) $bits[0], (int) $bits[1]);
    }

    /**
     * Última hora prevista (diaria/semanal/mensual) que ya ha pasado.
     */
    public static function lastOccurrence($row, $now_ts)
    {
        $row = self::normalize($row);
        list($h, $m) = self::timeParts($row['time']);

        if ($row['freq'] === self::FREQ_DAILY) {
            $ts = mktime($h, $m, 0, (int) date('n', $now_ts), (int) date('j', $now_ts), (int) date('Y', $now_ts));
            if ($ts > $now_ts) {
                $ts = mktime($h, $m, 0, (int) date('n', $now_ts), (int) date('j', $now_ts) - 1, (int) date('Y', $now_ts));
            }
            return $ts;
        }

        if ($row['freq'] === self::FREQ_WEEKLY) {
            for ($i = 0; $i < 8; $i++) {
                // Por días de calendario: restar 86400 s se salta un día en el cambio de hora
                $day_ts = mktime(12, 0, 0, (int) date('n', $now_ts), (int) date('j', $now_ts) - $i, (int) date('Y', $now_ts));
                if ((int) date('N', $day_ts) !== $row['weekday']) {
                    continue;
                }
                $ts = mktime($h, $m, 0, (int) date('n', $day_ts), (int) date('j', $day_ts), (int) date('Y', $day_ts));
                if ($ts <= $now_ts) {
                    return $ts;
                }
            }
            return null;
        }

        if ($row['freq'] === self::FREQ_MONTHLY) {
            $year = (int) date('Y', $now_ts);
            $month = (int) date('n', $now_ts);
            for ($i = 0; $i < 3; $i++) {
                $yy = $year;
                $mm = $month - $i;
                while ($mm < 1) {
                    $mm += 12;
                    $yy--;
                }
                $ts = mktime($h, $m, 0, $mm, self::clampDay($row['monthday'], $mm, $yy), $yy);
                if ($ts <= $now_ts) {
                    return $ts;
                }
            }
            return null;
        }

        return null;
    }

    /**
     * Próxima hora prevista (diaria/semanal/mensual) a partir de ahora.
     */
    public static function nextOccurrence($row, $now_ts)
    {
        $row = self::normalize($row);
        list($h, $m) = self::timeParts($row['time']);

        if ($row['freq'] === self::FREQ_DAILY) {
            $ts = mktime($h, $m, 0, (int) date('n', $now_ts), (int) date('j', $now_ts), (int) date('Y', $now_ts));
            if ($ts <= $now_ts) {
                $ts = mktime($h, $m, 0, (int) date('n', $now_ts), (int) date('j', $now_ts) + 1, (int) date('Y', $now_ts));
            }
            return $ts;
        }

        if ($row['freq'] === self::FREQ_WEEKLY) {
            for ($i = 0; $i < 8; $i++) {
                $day_ts = mktime(12, 0, 0, (int) date('n', $now_ts), (int) date('j', $now_ts) + $i, (int) date('Y', $now_ts));
                if ((int) date('N', $day_ts) !== $row['weekday']) {
                    continue;
                }
                $ts = mktime($h, $m, 0, (int) date('n', $day_ts), (int) date('j', $day_ts), (int) date('Y', $day_ts));
                if ($ts > $now_ts) {
                    return $ts;
                }
            }
            return null;
        }

        if ($row['freq'] === self::FREQ_MONTHLY) {
            $year = (int) date('Y', $now_ts);
            $month = (int) date('n', $now_ts);
            for ($i = 0; $i < 3; $i++) {
                $yy = $year;
                $mm = $month + $i;
                while ($mm > 12) {
                    $mm -= 12;
                    $yy++;
                }
                $ts = mktime($h, $m, 0, $mm, self::clampDay($row['monthday'], $mm, $yy), $yy);
                if ($ts > $now_ts) {
                    return $ts;
                }
            }
            return null;
        }

        return null;
    }

    /**
     * Día 31 en un mes de 30 -> se usa el último día del mes en vez de
     * saltarse el mes entero (que es lo que haría el cron de Unix).
     */
    private static function clampDay($day, $month, $year)
    {
        $days_in_month = (int) date('t', mktime(0, 0, 0, $month, 1, $year));
        return min($day, $days_in_month);
    }

    /**
     * ¿Toca lanzar esta URL ahora mismo?
     */
    public static function isDue($row, $last_run_ts, $now_ts)
    {
        $row = self::normalize($row);
        $last_run_ts = (int) $last_run_ts;

        switch ($row['freq']) {
            case self::FREQ_ALWAYS:
                return true;

            case self::FREQ_MINUTES:
            case self::FREQ_HOURS:
                if ($last_run_ts <= 0) {
                    return true;
                }
                return self::floorMinute($now_ts) >= self::floorMinute($last_run_ts) + self::stepSeconds($row);

            default:
                // Si el servidor estaba parado a la hora prevista, se lanza en el
                // siguiente latido en vez de perderse.
                $occurrence = self::lastOccurrence($row, $now_ts);
                if ($occurrence === null) {
                    return false;
                }
                return $last_run_ts < $occurrence;
        }
    }

    /**
     * Marca que se guarda como "última ejecución" al lanzar una URL: la hora
     * prevista en la rejilla, no la hora real con segundos.
     */
    public static function runMark($row, $last_run_ts, $now_ts)
    {
        $row = self::normalize($row);
        $last_run_ts = (int) $last_run_ts;
        $now_min = self::floorMinute($now_ts);

        switch ($row['freq']) {
            case self::FREQ_ALWAYS:
                return $now_min;

            case self::FREQ_MINUTES:
            case self::FREQ_HOURS:
                if ($last_run_ts <= 0) {
                    return $now_min;
                }
                $base = self::floorMinute($last_run_ts);
                $step = self::stepSeconds($row);
                if ($now_min < $base + $step) {
                    return $now_min;
                }
                // Último punto de la rejilla que ya ha llegado. Si se perdieron
                // varios latidos se ejecuta UNA vez, no una por cada hueco.
                $k = (int) floor(($now_min - $base) / $step);
                return $base + ($k * $step);

            default:
                $occurrence = self::lastOccurrence($row, $now_ts);
                return $occurrence !== null ? $occurrence : $now_min;
        }
    }

    /**
     * Hora prevista de la próxima ejecución, o null si no aplica.
     */
    public static function nextRun($row, $last_run_ts, $now_ts)
    {
        $row = self::normalize($row);
        $last_run_ts = (int) $last_run_ts;

        switch ($row['freq']) {
            case self::FREQ_ALWAYS:
                return null;

            case self::FREQ_MINUTES:
            case self::FREQ_HOURS:
                return $last_run_ts > 0
                    ? self::floorMinute($last_run_ts) + self::stepSeconds($row)
                    : $now_ts;

            default:
                // Si la hora prevista ya pasó y no se ha ejecutado, sale en el próximo latido
                return self::isDue($row, $last_run_ts, $now_ts) ? $now_ts : self::nextOccurrence($row, $now_ts);
        }
    }
}
