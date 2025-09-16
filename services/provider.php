<?php
/**
 * @package     Joomla.Plugin
 * @subpackage  System.ergonetcache
 *
 * @copyright   (C) 2025 Ergonet srl <info@ergonet.it>
 * @license     GNU General Public License version 2 or later; see LICENSE.txt
 */

namespace Ergonet\Plugin\System\Ergonetcache\Extension;

defined('_JEXEC') or die;

use Joomla\CMS\Extension\PluginInterface;
use Joomla\CMS\Factory;
use Joomla\CMS\Plugin\PluginHelper;
use Joomla\DI\Container;
use Joomla\DI\ServiceProviderInterface;
use Joomla\Event\DispatcherInterface;
use Ergonet\Plugin\System\Ergonetcache\Plugin\ErgonetcachePlugin;

/**
 * Service provider for the plugin
 *
 * @since  2.0
 */
return new class implements ServiceProviderInterface
{
    /**
     * Registers the service provider with a DI container.
     *
     * @param   Container  $container  The DI container.
     *
     * @return  void
     *
     * @since   2.0
     */
    public function register(Container $container)
    {
        $container->set(
            PluginInterface::class,
            function (Container $container) {
                $subject = $container->get(DispatcherInterface::class);
                $config  = (array) PluginHelper::getPlugin('system', 'ergonetcache');
                $plugin = new ErgonetcachePlugin($subject, $config);
                $plugin->setApplication(Factory::getApplication());

                return $plugin;
            }
        );
    }
};
