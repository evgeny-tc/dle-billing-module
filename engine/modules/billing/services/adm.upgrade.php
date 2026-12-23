<?php
/**
 * DLE Billing
 *
 * @link          https://github.com/evgeny-tc/dle-billing-module/
 * @author        dle-billing.ru <evgeny.tc@gmail.com>
 * @copyright     Copyright (c) 2012-2024
 */

namespace Billing\Services\Admin;

use \Billing\Dashboard;

Class Upgrade
{
    public Dashboard $Dashboard;

    /**
     * @throws \Exception
     */
    public function mainPage() : void
	{
		$List = array_diff( scandir( MODULE_PATH . '/upgrades/' ), array(".", "..", "index.php", ".htaccess") );

		# Обновления применяются по очереди, от младшей версии к старшей
		#
		usort( $List, fn( $a, $b ) => version_compare( basename($a, '.php'), basename($b, '.php') ) );

		foreach( $List as $name )
		{
			if( version_compare( basename($name, '.php'), $this->Dashboard->config['version'], '>' ) )
			{
                include MODULE_PATH . '/upgrades/' . $name;

				return;
			}
		}

        throw new \Exception($this->Dashboard->lang['main_error_upgrade_file']);
	}
}
