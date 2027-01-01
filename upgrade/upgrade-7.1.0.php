<?php
if (!defined('_PS_VERSION_')) {
    exit;
}

/**
 * Engancha el actualizador, reúne los ajustes que en multitienda estaban por
 * tienda y protege el log que ya hubiera.
 */
function upgrade_module_7_1_0($module)
{
    SevimotorCronRunner::unifyShops();
    SevimotorCronRunner::prepareLogsDir();

    return $module->getUpdater()->registerHooks();
}
