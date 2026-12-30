<?php
/**
 * @package     Joomla.Plugin
 * @subpackage  System.HitobitoOAuth
 *
 * @author      Manuel Häusler (Schlumpf)
 * @copyright   Copyright (C) tech.spuur.ch
 * @license     GNU General Public License version 2 or later
 */



use Joomla\CMS\Application\AdministratorApplication;
use Joomla\CMS\Installer\InstallerAdapter;
use Joomla\CMS\Installer\InstallerScriptInterface;
use Joomla\CMS\Language\Text;
use Joomla\Database\DatabaseInterface;
use Joomla\DI\Container;
use Joomla\DI\ServiceProviderInterface;

\defined('_JEXEC') || die;

return new class () implements ServiceProviderInterface
{
  /**
   * Register the plugin installer with Joomla.
   *
   * @param Container $container Joomla's dependency container.
   * @return void
   */
  public function register(Container $container)
  {
    // Register the installer script and supply its dependencies.
    $container->set(
      InstallerScriptInterface::class,
      new class ($container->get(AdministratorApplication::class), $container->get(DatabaseInterface::class)) implements InstallerScriptInterface
      {
        private AdministratorApplication $app;
        private DatabaseInterface $db;

        private string $minimumJoomla = '5.0.0';
        private string $minimumPhp    = '8.0.0';

        /**
         * Store the installer dependencies.
         *
         * @param AdministratorApplication $app The administrator application.
         * @param DatabaseInterface $db The Joomla database connection.
         */
        public function __construct(AdministratorApplication $app, DatabaseInterface $db)
        {
          $this->app = $app;
          $this->db  = $db;
        }

        /**
         * Render the installation confirmation and configuration link.
         *
         * @param InstallerAdapter $parent The adapter for this installation.
         * @return bool True after rendering the confirmation.
         */
        public function install(InstallerAdapter $parent): bool
        {
          // Render the install notice and action links.
          ?>
          <div class="text-center">
            <div class="alert alert-light">
              <h3><?php echo Text::sprintf('PLG_SYSTEM_HITOBITOAUTH_SUCCESS_INSTALL', $parent->getManifest()->version); ?></h3>
              <p><?php echo Text::_('PLG_SYSTEM_HITOBITOAUTH_SUCCESS_INSTALL_TXT'); ?></p>
              <p>
                <a title="<?php echo Text::_('PLG_SYSTEM_HITOBITOAUTH_CONFIGURE_BTN'); ?>" class="btn btn-success" onclick="location.href='index.php?option=com_plugins&view=plugins&filter[search]=hitobito'; return false;" href="#"><?php echo Text::_('PLG_SYSTEM_HITOBITOAUTH_CONFIGURE_BTN'); ?></a>
                <a class="btn btn-outline-primary" href="https://www.paypal.com/cgi-bin/webscr?cmd=_s-xclick&hosted_button_id=C28HUM53S6EC2" target="_blank"><?php echo Text::_('PLG_SYSTEM_HITOBITOAUTH_DONATE'); ?></a>
              </p>
            </div>
          </div>
          <?php

          return true;
        }

        /**
         * Render the update confirmation and configuration link.
         *
         * @param InstallerAdapter $parent The adapter for this update.
         * @return bool True after rendering the confirmation.
         */
        public function update(InstallerAdapter $parent): bool
        {
          // Render the update notice and action links.
          ?>
          <div class="text-center">
            <div class="alert alert-light">
              <h3><?php echo Text::sprintf('PLG_SYSTEM_HITOBITOAUTH_SUCCESS_UPDATE', $parent->getManifest()->version); ?></h3>
              <p><?php echo Text::_('PLG_SYSTEM_HITOBITOAUTH_SUCCESS_UPDATE_TXT'); ?></p>
              <p>
                <a title="<?php echo Text::_('PLG_SYSTEM_HITOBITOAUTH_CONFIGURE_BTN'); ?>" class="btn btn-success" onclick="location.href='index.php?option=com_plugins&view=plugins&filter[search]=hitobito'; return false;" href="#"><?php echo Text::_('PLG_SYSTEM_HITOBITOAUTH_CONFIGURE_BTN'); ?></a>
                <a class="btn btn-outline-primary" href="https://www.paypal.com/cgi-bin/webscr?cmd=_s-xclick&hosted_button_id=C28HUM53S6EC2" target="_blank"><?php echo Text::_('PLG_SYSTEM_HITOBITOAUTH_DONATE'); ?></a>
              </p>
            </div>
          </div>
          <?php

          return true;
        }

        /**
         * Allow Joomla to continue uninstalling the plugin.
         *
         * @param InstallerAdapter $parent The adapter for this uninstall.
         * @return bool True to continue.
         */
        public function uninstall(InstallerAdapter $parent): bool
        {
          return true;
        }

        /**
         * Check the minimum PHP and Joomla versions before installation work.
         *
         * @param string $type The installer operation.
         * @param InstallerAdapter $adapter The adapter for the operation.
         * @return bool True when both version requirements are met.
         */
        public function preflight(string $type, InstallerAdapter $adapter): bool
        {
          // Reject an unsupported PHP version.
          if(version_compare(PHP_VERSION, $this->minimumPhp, '<'))
          {
            $this->app->enqueueMessage(\sprintf(Text::_('JLIB_INSTALLER_MINIMUM_PHP'), $this->minimumPhp), 'error');

            return false;
          }

          // Reject an unsupported Joomla version.
          if(version_compare(JVERSION, $this->minimumJoomla, '<'))
          {
            $this->app->enqueueMessage(\sprintf(Text::_('JLIB_INSTALLER_MINIMUM_JOOMLA'), $this->minimumJoomla), 'error');

            return false;
          }

          return true;
        }

        /**
         * Confirm completion of the installer operation.
         *
         * @param string $type The completed installer operation.
         * @param InstallerAdapter $parent The adapter for the operation.
         * @return bool True to confirm completion.
         */
        public function postflight(string $type, InstallerAdapter $parent): bool
        {
          return true;
        }
      }
    );
  }
};
