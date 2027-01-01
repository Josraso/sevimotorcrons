<?php
if (!defined('_PS_VERSION_')) {
    exit;
}

/**
 * Al subir esta versión sobre una instalación existente, PrestaShop no vuelve a
 * ejecutar install(): aquí se crean los ajustes nuevos con su valor por defecto.
 */
function upgrade_module_7_0_0($module)
{
    if (Configuration::get('SEVIMOTOR_TICK_MINUTES') === false) {
        Configuration::updateValue('SEVIMOTOR_TICK_MINUTES', 5);
    }
    if (Configuration::get('SEVIMOTOR_NOTIFY_MISSED') === false) {
        Configuration::updateValue('SEVIMOTOR_NOTIFY_MISSED', 1);
    }

    return true;
}
