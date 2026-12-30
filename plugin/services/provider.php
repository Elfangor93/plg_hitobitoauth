<?php
/**
 * @package     Joomla.Plugin
 * @subpackage  System.HitobitoOAuth
 *
 * @author      Manuel Häusler (Schlumpf)
 * @copyright   Copyright (C) tech.spuur.ch
 * @license     GNU General Public License version 2 or later
 */

\defined('_JEXEC') || die;

use Joomla\CMS\Extension\PluginInterface;
use Joomla\CMS\Factory;
use Joomla\CMS\Plugin\PluginHelper;
use Joomla\DI\Container;
use Joomla\DI\ServiceProviderInterface;
use Joomla\Event\DispatcherInterface;
use Schlumpf\Plugin\System\Hitobitoauth\Extension\Hitobitoauth;

return new class implements ServiceProviderInterface
{
  /**
   * Register the Hitobito Auth plugin service.
   *
   * @param Container $container Joomla's dependency container.
   * @return void
   */
  public function register(Container $container)
  {
    // Register the plugin factory.
    $container->set(
      PluginInterface::class,
      /**
       * Create the plugin with its configuration, dispatcher, and application.
       *
       * @param Container $container Joomla's dependency container.
       * @return Hitobitoauth The configured plugin instance.
       */
      function (Container $container) {
        // Load the plugin settings and dispatcher.
        $config  = (array)PluginHelper::getPlugin('system', 'hitobitoauth');
        $subject = $container->get(DispatcherInterface::class);

        // Create the plugin and attach the Joomla application.
        /** @var \Joomla\CMS\Plugin\CMSPlugin $plugin */
        $plugin = new Hitobitoauth($subject, $config);
        $plugin->setApplication(Factory::getApplication());

        return $plugin;
      }
    );
  }
};
