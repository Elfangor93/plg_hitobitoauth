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

class JsgroupsField extends FormField
{
  /**
   * The form field type.
   *
   * @var    string
   * @since  1.7.0
   */
  protected $type = 'Jsgroups';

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
   * Style the field label and render the button that fetches available groups.
   *
   * @return string The group lookup button markup.
   */
  protected function getLabel()
  {
    /** @var Joomla\CMS\WebAsset\WebAssetManager $wa */
    $wa = Factory::getApplication()->getDocument()->getWebAssetManager();

    // Widen the label column for the group lookup button.
    $css = '.form-horizontal .control-label {width: 300px;}';
    $wa->addInlineStyle($css);

    return '<button class="btn btn-primary" onclick="getGroups(event)">' . Text::_($this->element['label']) . '</button>';
  }

  /**
   * Load translations and the script used for the group lookup.
   *
   * @return string An empty string because the button is rendered as the label.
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

    // Load the group lookup script.
    $wa->registerAndUseScript('hitobitoauth.script', 'plg_system_hitobitoauth/hitobitoauth.js');

    return '';
  }
}
