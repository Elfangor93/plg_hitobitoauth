<?php
/**
 * @package     Joomla.Plugin
 * @subpackage  System.HitobitoOAuth
 *
 * @author      Manuel Häusler (Schlumpf)
 * @copyright   Copyright (C) tech.spuur.ch
 * @license     GNU General Public License version 2 or later
 */

namespace Schlumpf\Plugin\System\Hitobitoauth\Field;

\defined('_JEXEC') || die();

use Joomla\CMS\Factory;
use Joomla\CMS\Form\FormField;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Uri\Uri;

class PopupimageField extends FormField
{
  /**
   * The form field type.
   *
   * @var    string
   * @since  1.7.0
   */
  protected $type = 'Popupimage';

  /**
   * Hide the label when rendering the form field.
   *
   * @var    boolean
   * @since  4.0.0
   */
  protected $hiddenLabel = false;

  /**
   * Hide the description when rendering the form field.
   *
   * @var    boolean
   * @since  4.0.0
   */
  protected $hiddenDescription = false;

  /**
   * Translate the label for the example image field.
   *
   * @return string The translated label.
   */
  protected function getLabel()
  {
    return Text::_($this->element['label']);
  }

  /**
   * Load the popup assets and render the button for the configured image.
   *
   * @return string The example image button markup.
   * @since   1.6
   */
  protected function getInput()
  {
    // Add text strings to Javascript
    Text::script('PLG_SYSTEM_HITOBITOAUTH_API_TOKEN_NEEDED');
    Text::script('PLG_SYSTEM_HITOBITOAUTH_API_ERROR_CORS');
    Text::script('PLG_SYSTEM_HITOBITOAUTH_AVAILABLE_ROLES');
    Text::script('PLG_SYSTEM_HITOBITOAUTH_NO_AVAILABLE_ROLES');
    Text::script('PLG_SYSTEM_HITOBITOAUTH_EXAMPLE_IMAGE');

    /** @var Joomla\CMS\WebAsset\WebAssetManager $wa */
    $wa = Factory::getApplication()->getDocument()->getWebAssetManager();
    $wa->registerAndUseScript('hitobitoauth.script', 'plg_system_hitobitoauth/hitobitoauth.js');

    // Build the example image URL and popup button.
    $path = Uri::root() . 'media/plg_system_hitobitoauth/images/' . $this->element['value'];
    $html = '<button class="btn btn-outline-secondary" onclick="popupImage(event, \'' . $path . '\')">' . Text::_('PLG_SYSTEM_HITOBITOAUTH_SHOW_IMAGE') . '</button>';

    return $html;
  }
}
