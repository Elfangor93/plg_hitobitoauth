<?php
/**
 * @package     Joomla.Plugin
 * @subpackage  System.HitobitoOAuth
 *
 * @author      Manuel Häusler (Schlumpf)
 * @copyright   Copyright (C) tech.spuur.ch
 * @license     GNU General Public License version 2 or later
 */

namespace Schlumpf\Plugin\System\Hitobitoauth\Extension;

\defined('_JEXEC') || die;

// Plugin events
use Joomla\CMS\Access\Access;
use Joomla\CMS\Authentication\Authentication;
use Joomla\CMS\Authentication\AuthenticationResponse as AuthResponse;
use Joomla\CMS\Event\CoreEventAware;
use Joomla\CMS\Event\User\BeforeSaveEvent;
use Joomla\CMS\Factory;
use Joomla\CMS\Form\Form;
use Joomla\CMS\Language\Text;

// Other sources
use Joomla\CMS\Log\Log;
use Joomla\CMS\Plugin\CMSPlugin;
use Joomla\CMS\Plugin\PluginHelper;
use Joomla\CMS\Router\Route;
use Joomla\CMS\Session\Session;
use Joomla\CMS\Uri\Uri;
use Joomla\CMS\User\User;
use Joomla\CMS\User\UserFactoryInterface;
use Joomla\CMS\User\UserHelper;
use Joomla\Database\DatabaseInterface;
use Joomla\Event\DispatcherInterface;
use Joomla\Event\Event;
use Joomla\Event\SubscriberInterface;
use Joomla\Http\HttpFactory;
use Joomla\Plugin\System\Webauthn\PluginTraits\EventReturnAware;
use Joomla\Registry\Registry;
use Joomla\Utilities\ArrayHelper;
use Schlumpf\Plugin\System\Hitobitoauth\Oauth\Customclient as OAuth2ClientCustom;

/**
 * Hitobito OAuth2 Login plugin
 *
 * Plugin to login into Joomla CMS with OAuth2 provided by Hitobito
 *
 * @since  1.0.0
 */
class Hitobitoauth extends CMSPlugin implements SubscriberInterface
{
  // Utility traits
  use CoreEventAware;
  use EventReturnAware;

  /**
   * Load plugin language files automatically
   *
   * @var    boolean
   * @since  1.0.0
   */
  protected $autoloadLanguage = true;

  /**
   * Should I try to detect and register legacy event listeners?
   *
   * @var    boolean
   * @since  1.0.0
   *
   * @deprecated
   */
  protected $allowLegacyListeners = false;

  /**
   * JOAuth2Client class
   *
   * @var    object
   * @since  1.0.0
   */
  protected $oauth_client;

  /**
   * OAuth token
   *
   * @var    string
   * @since  1.0.0
   */
  protected $token = '';

  /**
   * User credentials from hitobito
   *
   * @var    array
   * @since  1.0.0
   */
  protected $credentials = [];

  /**
   * User roles based on selected group
   *
   * @var    array
   * @since  1.0.0
   */
  protected $roles = [];

  /**
   * User credentials from hitobito
   *
   * @var    User object
   * @since  1.0.0
   */
  protected $hitobito_user = false;

  /**
   * State of login
   *
   * @var    bool
   * @since  2.0.0
   */
  protected $login_success = false;

  /**
   * True only after this request successfully validated an OAuth callback.
   *
   * @var    bool
   * @since  2.2.0
   */
  private bool $oauthValidated = false;

  /** Allow only this plugin's provisioning code to set frontend identity links.
   *
   * @var    bool
   * @since  2.2.0
   */
  private bool $syncingHitobitoUser = false;

  /** Request-local logout data survives destruction of the Joomla session.
   *
   * @var    array
   * @since  2.2.0
   */
  private ?array $pendingProviderLogout = null;

  /** Redirect-local logout data survives destruction of the Joomla session.
   *
   * @var    string
   * @since  2.2.0
   */
  private ?string $providerLogoutRedirect = null;

  /**
   * Error during login process
   *
   * @var    bool
   * @since  1.0.0
   */
  protected $error = false;

  /**
   * Allowed contexts
   *
   * @var    array
   * @since  1.0.0
   */
  private $allowedContext = [
    'com_users.profile',
    'com_users.user',
    'com_users.registration',
    'com_admin.profile',
  ];

  /**
   * Initialize the plugin and check its OAuth configuration.
   *
   * @param DispatcherInterface $subject The Joomla event dispatcher.
   * @param array<string, mixed> $config The plugin configuration.
   */
  public function __construct(&$subject, array $config = [])
  {
    parent::__construct($subject, $config);

    // Stop initialization when OAuth settings are incomplete.
    if( !$this->params->get('clientid', false) ||
        !$this->params->get('clientsecret', false) ||
        !$this->params->get('redirecturi', false) ||
        !$this->params->get('clienthost', false)
    )
    {
      return false;
    }
  }

  /**
   * List the events handled in the site and administrator applications.
   *
   * @return array<string, string> Event names mapped to handler names.
   * @since   1.0.0
   */
  public static function getSubscribedEvents(): array
  {
    // Find the active Joomla application.
    try
    {
      $app = Factory::getApplication();
    }
    // Skip registration when no application is available.
    catch (\Exception $e)
    {
      return [];
    }

    // Limit these handlers to web applications.
    if(!$app->isClient('site') && !$app->isClient('administrator'))
    {
      return [];
    }

    // Map Joomla events to their handlers.
    return [
      'onAfterRoute'          => 'onAfterRoute',
      'onContentPrepareForm'  => 'onContentPrepareForm',
      'onUserLoginButtons'    => 'onUserLoginButtons',
      'onUserBeforeSave'      => 'onUserBeforeSave',
      'onAfterRender'         => 'onAfterRender',
      'onUserAfterLogout'     => 'onUserAfterLogout',
      'onUserLogoutFailure'   => 'onUserLogoutFailure',
      'onBeforeRespond'       => 'onBeforeRespond',
    ];
  }

  /**
   * Route Hitobito login, credential checks, and provider logout callbacks.
   *
   * @return void
   */
  public function onAfterRoute()
  {
    // This feature only applies in the site and administrator applications
    if( !$this->getApplication()->isClient('site') &&
        !$this->getApplication()->isClient('administrator')
    )
    {
      return;
    }

    // Stop routing once a provider logout return is handled.
    if($this->finishProviderLogout())
    {
      return;
    }

    // Capture any logout opt-in before Joomla clears the session.
    $this->captureProviderLogout();

    // Refresh the opener and close the frontend popup.
    if( $this->getApplication()->getUserState('hitobitauth.state', null) === true &&
        $this->getApplication()->getUserState('hitobitauth.client', null) == 'site' &&
        ( $this->getApplication()->getInput()->get('oauth', null) == 'success' ||
          $this->getApplication()->getInput()->get('oauth', null) == 'failure' )
    )
    {
      $script  = 'localStorage.setItem("hitobito_oauth_refresh", "true");';
      $script .= 'window.close();';

      // Reset the user state
      $this->getApplication()->setUserState('hitobitauth.state', false);

      echo '<script>' . $script . '</script>';

      return;
    }

    // Show the successful administrator credential check.
    if($this->getApplication()->getUserState('hitobitauth.state', null) === true &&
       $this->getApplication()->getUserState('hitobitauth.client', null) == 'administrator' &&
       $this->getApplication()->getInput()->get('oauth', null) == 'success')
    {
      echo Text::_('PLG_SYSTEM_HITOBITOAUTH_CHECK_CREDITS_SUCCESS');

      $this->getApplication()->setUserState('hitobitauth.state', false);
      die;
    }

    // Only our state prefix (or an outstanding transaction) identifies an OAuth callback.
    $input       = $this->getApplication()->getInput();
    $state       = $input->get('state', null, 'raw');
    $hasResponse = $input->get('code', null, 'raw') !== null || $input->get('error', null, 'raw') !== null;
    $isCallback  = (\is_string($state) && (str_starts_with($state, 'hitobito.') || $state === 'oauth')) ||
                   ($hasResponse && $this->getApplication()->getUserState('hitobitauth.transaction') !== null);

    // Handle Hitobito initiation and callbacks.
    if(($input->get('task') === 'oauth' && $input->get('app') === 'hitobito') || $isCallback)
    {
      $this->getApplication()->setUserState('hitobitauth.state', true);

      // Start authorization or exchange the callback code.
      try
      {
        $oauth_client = $this->createOAuthClient();
        $oauth_client->authenticate();
      }
      // Show a safe OAuth failure message.
      catch(\Throwable $e)
      {
        $key = $e->getMessage() === 'PLG_SYSTEM_HITOBITOAUTH_OAUTH_INVALID_STATE' ? 'PLG_SYSTEM_HITOBITOAUTH_OAUTH_INVALID_STATE' : 'PLG_SYSTEM_HITOBITOAUTH_OAUTH_FAILED';
        $this->setMessage(Text::_($key), 'warning');
        $this->redirectOAuthResult(false);

        return;
      }

      // Initiation redirects without producing a token.
      if(!$oauth_client->isAuthenticated())
      {
        return;
      }

      // Record the validated client and token.
      $this->oauthValidated = true;
      $this->token          = $oauth_client->getToken()['access_token'];
      $this->oauth_client   = $oauth_client;

      // Continue with a usable access token.
      if($oauth_client->isAuthenticated())
      {
        // Retrieve the profile and prepare the account.
        try
        {
          $profile = $oauth_client->getProfile($this->params->get('clienthost', 'https://demo.hitobito.com') . '/oauth/profile');

          // Finish the administrator credential check.
          if($this->getApplication()->getUserState('hitobitauth.client', null) === 'administrator')
          {
            // The credential check also requires a usable profile, not just a token.
            $this->redirectOAuthResult(true);

            return;
          }

          $response = $this->prepareUser($profile);
        }
        // Clear partial authentication state on failure.
        catch (\Throwable $e)
        {
          $this->error          = true;
          $this->oauthValidated = false;
          $this->login_success  = false;
          $this->credentials    = [];
          $this->roles          = [];
          $this->hitobito_user  = false;
          $this->token          = '';
          $oauth_client->setToken([]);
          $keys = ['PLG_SYSTEM_HITOBITOAUTH_PROFILE_FAILED', 'PLG_SYSTEM_HITOBITOAUTH_USER_SAVE_FAILED'];
          $key  = \in_array($e->getMessage(), $keys, true) ? $e->getMessage() : 'PLG_SYSTEM_HITOBITOAUTH_OAUTH_FAILED';
          $this->setMessage(Text::_($key), 'warning');
          $this->redirectOAuthResult(false);

          return;
        }

        // Start Joomla login for the prepared account.
        if($response->status === Authentication::STATUS_SUCCESS && $this->hitobito_user instanceof User && !$this->error)
        {
          $options = ['action' => 'core.login.' . ($this->getApplication()->isClient('site') ? 'site' : 'admin'), 'autoregister' => false];
          $this->login($options, $response);

          // Save provider logout credentials after login.
          if($this->login_success)
          {
            $this->rememberProviderLogout($oauth_client->getToken());
          }
        }

        if(!$this->login_success)
        {
          // Login failed
          $this->redirectOAuthResult(false);
        }
        // Signal success to the popup.
        else
        {
          $this->redirectOAuthResult(true);
        }
      }
    }

    // Output messages from user state if available
    if(!empty($this->getApplication()->getUserState('hitobitauth.msg', [])))
    {
      $this->printMessages();

      // Clear the popup session state after completion.
      if($this->getApplication()->getUserState('hitobitauth.state', null) === false)
      {
        // End OAuth authetication process
        $this->resetUserSate();
      }
    }
  }

  /**
   * Configure a Hitobito OAuth client with HTTP redirects disabled.
   *
   * @return OAuth2ClientCustom The configured provider client.
   */
  protected function createOAuthClient(): OAuth2ClientCustom
  {
    // Disable redirects on provider HTTP requests.
    $http = (new HttpFactory())->getHttp(['follow_location' => false]);

    // Apply the grant, scope, and endpoint settings.
    $oauth_client = new OAuth2ClientCustom([], $http, $this->getApplication()->getInput(), $this->getApplication());
    $oauth_client->setOption('sendheaders', true);
    $oauth_client->setOption('client_id', 'token');
    $oauth_client->setOption('scope', ['openid', 'with_roles']);
    $oauth_client->setOption('requestparams', ['access_type' => 'offline']);
    $oauth_client->setOption('clientid', $this->params->get('clientid', false));
    $oauth_client->setOption('clientsecret', $this->params->get('clientsecret', false));
    $oauth_client->setOption('redirecturi', Uri::root());
    $oauth_client->setOption('authurl', $this->params->get('clienthost', 'https://demo.hitobito.com') . '/oauth/authorize');
    $oauth_client->setOption('tokenurl', $this->params->get('clienthost', 'https://demo.hitobito.com') . '/oauth/token');

    return $oauth_client;
  }

  /**
   * Redirect the popup to the local Joomla result page.
   *
   * @param bool $success Whether the OAuth operation succeeded.
   * @return void
   */
  protected function redirectOAuthResult(bool $success): void
  {
    $this->getApplication()->redirect(Route::_('index.php?oauth=' . ($success ? 'success' : 'failure')));
  }

  /**
   * Store provider logout credentials for the authenticated user and client.
   *
   * @param array<string, mixed> $token The token response from Hitobito.
   * @return void
   */
  protected function rememberProviderLogout(array $token): void
  {
    $credentials = null;

    // Save credentials only when both logout tokens are available.
    if( \is_string($token['id_token'] ?? null) && $token['id_token'] !== '' &&
        \is_string($token['refresh_token'] ?? null) && $token['refresh_token'] !== ''
    )
    {
      $credentials = [
        'user_id'       => (int) $this->hitobito_user->id,
        'provider'      => rtrim($this->params->get('clienthost', ''), '/'),
        'client_id'     => $this->params->get('clientid', ''),
        'redirect_uri'  => $this->oauth_client->getOption('redirecturi'),
        'refresh_token' => $token['refresh_token'],
        'id_token'      => $token['id_token'],
      ];
    }

    $this->getApplication()->setUserState('hitobitauth.logout', $credentials);
  }

  /**
   * Read the logout credentials for the current frontend identity.
   *
   * @return array<string, mixed>|null Matching credentials or null when unavailable.
   */
  protected function getProviderLogoutCredentials(): ?array
  {
    $app = $this->getApplication();

    // Require an authenticated frontend identity.
    if(!$app->isClient('site') || !($identity = $app->getIdentity()) || $identity->guest)
    {
      return null;
    }
    $data = $app->getUserState('hitobitauth.logout');

    // Check that the credentials still match this user and provider.
    if( !\is_array($data) || ($data['user_id'] ?? 0) !== (int) $app->getIdentity()->id ||
        ($data['provider'] ?? null) !== rtrim($this->params->get('clienthost', ''), '/') ||
        ($data['client_id'] ?? null) !== $this->params->get('clientid', '') ||
        !\is_string($data['refresh_token'] ?? null) || $data['refresh_token'] === ''
    )
    {
      return null;
    }

    return $data;
  }

  /**
   * Check for an explicit provider logout choice in a valid Joomla logout POST.
   *
   * @return bool Whether the request opted in and passed the CSRF check.
   */
  protected function isProviderLogoutRequested(): bool
  {
    $input = $this->getApplication()->getInput();

    return $input->getCmd('option') === 'com_users' && $input->getCmd('task') === 'user.logout'
      && $input->getMethod() === 'POST' && $input->post->getInt('hitobito_logout', 0) === 1
      && Session::checkToken('request');
  }

  /**
   * Capture the provider credentials before Joomla clears the session.
   *
   * @return void
   */
  protected function captureProviderLogout(): void
  {
    $this->pendingProviderLogout = null;
    $data                        = $this->getProviderLogoutCredentials();

    // Retain credentials for a validated logout request.
    if($data !== null && $this->isProviderLogoutRequested())
    {
      $this->pendingProviderLogout = $data;
    }
  }

  /**
   * Prepare a provider redirect after Joomla successfully logs the user out.
   *
   * @param Event $event The logout event containing the logged-out user.
   * @return void
   */
  public function onUserAfterLogout(Event $event): void
  {
    $data                        = $this->pendingProviderLogout;
    $this->pendingProviderLogout = null;

    // Match the logout event to the captured request.
    if( !$this->getApplication()->isClient('site') || $data === null ||
        (int) ($event->getArgument('subject', [])['id'] ?? 0) !== $data['user_id']
    )
    {
      return;
    }

    // Refresh the token and prepare the provider redirect.
    try
    {
      $provider = new Uri($data['provider']);

      // Reject malformed or unsupported provider URLs.
      if( !$provider->getHost() || (string) $provider->getUser() !== '' || (string) $provider->getPass() !== '' ||
          (string) $provider->getQuery() !== '' || (string) $provider->getFragment() !== '' ||
          ($provider->getScheme() !== 'https' && !($provider->getScheme() === 'http' &&
          \in_array($provider->getHost(), ['localhost', '127.0.0.1', '[::1]'], true)))
      )
      {
        throw new \RuntimeException('Invalid provider logout host.');
      }

      $token                        = $this->createOAuthClient()->refreshForLogout($data['refresh_token']);
      $this->providerLogoutRedirect = $data['provider'] . '/oidc/logout?' . http_build_query([
        'id_token_hint'            => $token['id_token'],
        'post_logout_redirect_uri' => $data['redirect_uri'],
      ], '', '&', PHP_QUERY_RFC3986);
    }
    // Report provider logout failure after local logout.
    catch (\Throwable $e)
    {
      $this->providerLogoutRedirect = null;
      $this->getApplication()->enqueueMessage(Text::_('PLG_SYSTEM_HITOBITOAUTH_PROVIDER_LOGOUT_FAILED'), 'warning');
    }
  }

  /**
   * Clear pending provider logout state after a Joomla logout failure.
   *
   * @param Event $event The Joomla logout failure event.
   * @return void
   */
  public function onUserLogoutFailure(Event $event): void
  {
    $this->pendingProviderLogout  = null;
    $this->providerLogoutRedirect = null;
  }

  /**
   * Replace Joomla's local logout redirect with the Hitobito logout redirect.
   *
   * @param Event $event The Joomla response event.
   * @return void
   */
  public function onBeforeRespond(Event $event): void
  {
    // Require a prepared frontend redirect.
    if($this->providerLogoutRedirect === null || !$this->getApplication()->isClient('site'))
    {
      return;
    }
    $app = $this->getApplication();

    // Find Joomla's local logout destination.
    foreach($app->getHeaders() as $header)
    {
      // Preserve the destination and send the browser to Hitobito.
      if(strcasecmp($header['name'], 'Location') === 0 && $this->isLocalLogoutUrl($header['value']))
      {
        // The provider accepts only registered callback URLs. Restore Joomla's chosen
        // destination after returning through that callback, using a fresh guest-session state.
        $state = 'hitobito-logout.' . bin2hex(random_bytes(32));
        $app->setUserState('hitobitauth.logout_return', ['state' => $state, 'return' => $header['value'], 'expires' => time() + 600]);
        $url = new Uri($this->providerLogoutRedirect);
        $url->setVar('state', $state);
        $app->setHeader('Location', $url->toString(), true);
        $app->setHeader('Cache-Control', 'no-store', true);
        $app->setHeader('Referrer-Policy', 'no-referrer', true);
        $this->providerLogoutRedirect = null;

        return;
      }
    }
  }


  /**
   * Restore Joomla's logout destination after a valid provider callback.
   *
   * @return bool Whether the callback redirected to the saved destination.
   */
  protected function finishProviderLogout(): bool
  {
    $app   = $this->getApplication();
    $state = $app->getInput()->get('state', null, 'raw');

    // Recognize the provider logout callback.
    if(!$app->isClient('site') || !\is_string($state) || !str_starts_with($state, 'hitobito-logout.'))
    {
      return false;
    }
    $data = $app->getUserState('hitobitauth.logout_return');

    // Match the callback to the saved session state.
    if(!\is_array($data) || !\is_string($data['state'] ?? null) || !hash_equals($data['state'], $state))
    {
      return false;
    }
    // Consume the matched callback state.
    $app->setUserState('hitobitauth.logout_return', null);

    // Reject expired state or an invalid destination.
    if(($data['expires'] ?? 0) <= time() || !\is_string($data['return'] ?? null) || !$this->isLocalLogoutUrl($data['return']))
    {
      return false;
    }
    $app->redirect($data['return']);

    return true;
  }

  /**
   * Check whether a logout URL points to the Joomla site.
   *
   * @param string $url The form action or redirect destination.
   * @return bool Whether the destination is local.
   */
  protected function isLocalLogoutUrl(string $url): bool
  {
    // Reject ambiguous and unsafe URL forms.
    if(str_contains($url, \chr(92)) || preg_match('/[\x00-\x20]/', $url) || str_starts_with($url, '//'))
    {
      return false;
    }
    $parts = parse_url($url);

    // Reject unparseable destinations.
    if($parts === false)
    {
      return false;
    }

    // Accept relative destinations without a scheme.
    if(!isset($parts['host']))
    {
      return !isset($parts['scheme']);
    }

    return Uri::isInternal($url);
  }

  /**
   * Add the provider logout option to eligible frontend HTML responses.
   *
   * @param Event $event The Joomla render event.
   * @return void
   */
  public function onAfterRender(Event $event): void
  {
    $app = $this->getApplication();

    // Restrict checkbox injection to eligible HTML responses.
    if($this->getProviderLogoutCredentials() === null || $app->getDocument()->getType() !== 'html')
    {
      return;
    }
    $app->setBody($this->addProviderLogoutCheckbox($app->getBody()));
  }

  /**
   * Insert the provider logout checkbox into rendered Joomla logout forms.
   *
   * @param string $html The rendered response body.
   * @return string The response body with eligible forms updated.
   */
  protected function addProviderLogoutCheckbox(string $html): string
  {
    // Resolve the configured or translated checkbox label.
    $label = trim($this->params->get('logout_checkbox_label', ''));
    $label = $label !== '' ? $label : Text::_('PLG_SYSTEM_HITOBITOAUTH_LOGOUT_CHECKBOX');

    /**
     * Add the checkbox to a matching local logout form.
     *
     * @param list<string> $match The matched HTML form.
     * @return string The original or updated form markup.
     */
    return preg_replace_callback('~<form\b[^>]*>.*?</form\s*>~is', function ($match) use ($label) {
      $previous = libxml_use_internal_errors(true);
      // Parse the form with temporary libxml error handling.
      try
      {
        $dom = new \DOMDocument('1.0', 'UTF-8');
        $dom->loadHTML('<?xml encoding="UTF-8">' . $match[0], LIBXML_NONET | LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD);
        $form = $dom->getElementsByTagName('form')->item(0);

        // Leave nonlocal or non-POST forms alone.
        if( !$form || strtolower($form->getAttribute('method')) !== 'post' ||
            !$this->isLocalLogoutUrl($form->getAttribute('action'))
        )
        {
          return $match[0];
        }

        parse_str((new Uri(html_entity_decode($form->getAttribute('action'), ENT_QUOTES, 'UTF-8')))->getQuery(), $query);

        // Read routing parameters from the form fields.
        foreach($form->getElementsByTagName('input') as $input)
        {
          // Avoid adding a duplicate checkbox.
          if($input->getAttribute('name') === 'hitobito_logout')
          {
            return $match[0];
          }

          // Prefer submitted routing values.
          if(\in_array($input->getAttribute('name'), ['option', 'task'], true))
          {
            $query[$input->getAttribute('name')] = $input->getAttribute('value');
          }
        }

        // Skip forms for other actions.
        if(($query['task'] ?? '') !== 'user.logout' || ($query['option'] ?? 'com_users') !== 'com_users')
        {
          return $match[0];
        }
        $button = null;

        // Find the first submit button.
        foreach($form->getElementsByTagName('button') as $candidate)
        {
          // Use this button as the insertion point.
          if(\in_array(strtolower($candidate->getAttribute('type')), ['', 'submit'], true))
          {
            $button = $candidate;
            break;
          }
        }

        // Leave forms without a submit button alone.
        if($button === null)
        {
          return $match[0];
        }

        // Build the checkbox and its container.
        $id      = 'hitobito-logout-' . bin2hex(random_bytes(6));
        $wrapper = $dom->createElement('div');
        $wrapper->setAttribute('class', 'hitobito-logout-option form-check d-flex align-items-center mb-3');
        $checkbox = $dom->createElement('input');

        // Set the checkbox attributes.
        foreach([
          'type'    => 'checkbox', 'name' => 'hitobito_logout', 'value' => '1', 'id' => $id,
          'checked' => 'checked', 'class' => 'form-check-input mb-2'] as $name => $value)
        {
          $checkbox->setAttribute($name, $value);
        }

        // Add the text label and insert the control before the button.
        $text = $dom->createElement('label');
        $text->setAttribute('for', $id);
        $text->setAttribute('class', 'form-check-label ms-2');
        $text->appendChild($dom->createTextNode($label));
        $wrapper->appendChild($checkbox);
        $wrapper->appendChild($text);
        $button->parentNode->insertBefore($wrapper, $button);

        return $dom->saveHTML($form);
      }
      // Restore libxml error handling.
      finally
      {
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
      }
    }, $html);
  }

  /**
   * Register the Hitobito login button and its assets on the frontend.
   *
   * @param Event $event The login buttons event receiving the button definition.
   * @return void
   * @see     AuthenticationHelper::getLoginButtons()
   * @since   4.0.0
   */
  public function onUserLoginButtons(Event $event): void
  {
    // Add the OAuth login option on the frontend.
    if($this->getApplication()->isClient('site'))
    {
      /** @var Joomla\CMS\WebAsset\WebAssetManager $wa */
      $wa = $this->getApplication()->getDocument()->getWebAssetManager();

      // Add js and css
      $css = ':root { --hitobito_bgcolor: ' . $this->params->get('hitobito_bgcolor', '#99bf62') . '; --hitobito_color: ' . $this->params->get('hitobito_color', '#fff') . ';}';
      $wa->addInlineStyle($css, ['position' => 'before'], [], ['hitobitoauth.style']);
      $wa->registerAndUseStyle('hitobitoauth.style', 'plg_system_hitobitoauth/hitobitoauth.css');
      $wa->registerAndUseScript('hitobitoauth.script', 'plg_system_hitobitoauth/hitobitoauth.js');

      // Unique ID for this button (allows display of multiple modules on the page)
      $randomId = 'hitobito_btn-' . UserHelper::genRandomPassword(5);

      // Get button icon
      $default_img = Uri::root() . 'media/plg_system_hitobitoauth/images/hitobito_logo.png';
      $img_html    = '<span class="icon"><img src="' . $this->params->get('hitobito_logo', $default_img) . '" alt="Hitobito Logo" width="20" height="15"></span>';

      $this->returnFromEvent($event, [
        [
          'label'   => Text::sprintf('PLG_SYSTEM_HITOBITOAUTH_LOGIN_WITH', $this->params->get('hitobito_name', 'Hitobito')),
          'id'      => $randomId,
          'image'   => $img_html,
          'class'   => 'btn btn-hitobito w-100',
          'onclick' => 'getOAuthToken(event, \'' . Uri::root() . '\', \'site\')',
        ],
      ]);
    }
  }

  /**
   * Load the Hitobito ID field and restrict frontend editing.
   *
   * @param Event $event The form preparation event.
   * @return void
   * @since   4.0.0
   */
  public function onContentPrepareForm(Event $event): void
  {
    /**
     * @var   Form  $form The form to be altered.
     */
    extract($event->getArguments());
    $form = $event->getForm();

    // Check we are manipulating a valid form
    if(!($form instanceof Form))
    {
      $this->setError($event, 'JERROR_NOT_A_FORM');
      $this->setResult($event, true);

      return;
    }

    // Modify only forms that have the correct context
    $context = $form->getName();

    // Skip forms outside the supported user contexts.
    if(!\in_array($context, $this->allowedContext))
    {
      $this->setResult($event, true);

      return;
    }

    // This feature only applies in the site and administrator applications
    if( !$this->getApplication()->isClient('site') &&
        !$this->getApplication()->isClient('administrator')
    )
    {
      $this->setResult($event, true);

      return;
    }

    Form::addFormPath(JPATH_PLUGINS . '/' . $this->_type . '/' . $this->_name . '/forms');
    $form->loadFile('user-form', false);

    // Apply frontend-specific field restrictions.
    if($this->getApplication()->isClient('site'))
    {
      // Hide the link field during registration.
      if($context === 'com_users.registration')
      {
        $form->removeField('hitobito_id', 'params');
      }
      // Protect the link field in frontend profile edits.
      else
      {
        $form->setFieldAttribute('hitobito_id', 'readonly', 'true', 'params');
      }
    }

    $this->setResult($event, true);

    return;
  }

  /**
   * Block frontend changes to the linked Hitobito identity.
   *
   * @param BeforeSaveEvent $event The user data and proposed changes.
   * @return void
   */
  public function onUserBeforeSave(BeforeSaveEvent $event): void
  {
    // Allow administrator edits and internal synchronization.
    if(!$this->getApplication()->isClient('site') || $this->syncingHitobitoUser)
    {
      return;
    }

    // Compare the stored link with the submitted link.
    $old = new Registry($event->getUser()['params'] ?? '');
    $new = new Registry($event->getData()['params'] ?? '');

    // Reject a changed Hitobito ID.
    if((int) $old->get('hitobito_id', 0) !== (int) $new->get('hitobito_id', 0))
    {
      $this->getApplication()->enqueueMessage(Text::_('PLG_SYSTEM_HITOBITOAUTH_ID_READONLY'), 'warning');
      $event->addResult(false);
    }
  }

  /**
   * Populate Joomla's authentication response from the validated Hitobito profile.
   *
   * @param array<string, mixed> $options The Joomla authentication options.
   * @param AuthResponse $response The response to populate.
   * @return bool|null True on success, false on rejection, or null when OAuth was not validated.
   */
  public function onUserAuthenticate($options, &$response)
  {
    // Use only a validated OAuth profile.
    if($this->oauthValidated)
    {
      $response->type = 'JOAuth';

      // Reject missing accounts and disallowed groups.
      if( $this->hitobito_user === false ||
         ($this->params->get('grouprestriction', false) && !\in_array($this->params->get('hitobito_groupid', 0), $this->groups))
      )
      {
        // authentication failed
        $response->status = Authentication::STATUS_FAILURE;

        if($this->hitobito_user === false)
        {
          // user not found in CMS
          $response->error_message = Text::_('PLG_SYSTEM_HITOBITOAUTH_AUTH_USERNOTFOUND');
        }
        else
        {
          // other failure
          $response->error_message = Text::_('PLG_SYSTEM_HITOBITOAUTH_AUTH_ERROR_DEFAULT');
        }

        return false;
      }
      // Build the response for a new Joomla account.
      elseif($this->hitobito_user === true)
      {
        // authentification successful, joomla user dont exist
        // hitobito_id was not found in #__users params row
        $params = '{"admin_style":"","admin_language":"","language":"","editor":"","timezone":"","hitobito_id":' . $this->credentials['id'] . '}';

        // create response
        $response->status        = Authentication::STATUS_SUCCESS;
        $response->username      = $this->credentials['email'];
        $response->email         = $this->credentials['email'];
        $response->fullname      = $this->credentials['first_name'] . ' ' . $this->credentials['last_name'];
        $response->params        = $params;
        $response->language      = '';
        $response->error_message = '';

        return true;
      }


      // authentification successful, joomla user exists
      // hitobito_id was found in #__users params row

      // update username
      $this->hitobito_user->name = $this->credentials['first_name'] . ' ' . $this->credentials['last_name'];

      // create response
      $response->status        = Authentication::STATUS_SUCCESS;
      $response->username      = $this->hitobito_user->username;
      $response->email         = $this->hitobito_user->email;
      $response->fullname      = $this->hitobito_user->name;
      $response->params        = $this->hitobito_user->params;
      $response->error_message = '';

      // Select the administrator language.
      if($this->getApplication()->isClient('administrator'))
      {
        $response->language = $this->hitobito_user->getParam('admin_language');
      }
      // Select the frontend language.
      else
      {
        $response->language = $this->hitobito_user->getParam('language');
      }

      return true;
    }
  }

  /**
   * Dispatch Joomla login events and store the user in the session on success.
   *
   * @param array<string, mixed> $options The Joomla login options.
   * @param AuthResponse $response The prepared authentication response.
   * @return void
   */
  protected function login($options, $response)
  {
    PluginHelper::importPlugin('user');

    // Dispatch login for a successful authentication response.
    if($response->status === Authentication::STATUS_SUCCESS && !$this->error)
    {
      // OK, the credentials are authenticated and user is authorised from Oauth endpoint.
      // Let's fire the onLogin event.
      $class = self::getEventClassByEventName('onUserLogin');
      $event = new $class('onUserLogin', [(array) $response, $options]);
      $this->getApplication()->getDispatcher()->dispatch($event->getName(), $event);
      $results = $event->getArgument('result', []);

      /*
       * If any of the user plugins did not successfully complete the login routine
       * then the whole method fails.
       *
       * Any errors raised should be done in the plugin as this provides the ability
       * to provide much more information about why the routine may have failed.
       */
      $user = $this->hitobito_user;

      // Carry through Joomla's cookie login marker.
      if($response->type == 'Cookie')
      {
        $user->set('cookieLogin', true);
      }

      // If there is no boolean FALSE result from any plugin the login is successful.
      if(\in_array(false, $results, true) === false)
      {
        // Login successful
        // Set the user in the session, letting Joomla! know that we are logged in.
        $this->getApplication()->getSession()->set('user', $user);
        $this->login_success = true;

        // Trigger the onUserAfterLogin event
        $options['user']         = $user;
        $options['responseType'] = $response->type;

        // The user is successfully logged in. Run the after login events
        $class = self::getEventClassByEventName('onUserAfterLogin');
        $event = new $class('onUserAfterLogin', [$options, []]);
        $this->getApplication()->getDispatcher()->dispatch($event->getName(), $event);

        $this->getApplication()->enqueueMessage(Text::sprintf('PLG_SYSTEM_HITOBITOAUTH_AUTH_SUCCESS', $response->fullname), 'message');
        $this->setMessage(Text::sprintf('PLG_SYSTEM_HITOBITOAUTH_AUTH_SUCCESS', $response->fullname), 'message');

        return;
      }


      // Login failed
      //$this->getApplication()->enqueueMessage(Text::sprintf('PLG_SYSTEM_HITOBITOAUTH_USERLOGIN_FAILED', $response->fullname), 'error');
      $this->setMessage(Text::sprintf('PLG_SYSTEM_HITOBITOAUTH_USERLOGIN_FAILED', $response->fullname), 'error');

      // Check the user can login.
      if(!$user->authorise($options['action']))
      {
        $this->setMessage(Text::sprintf('PLG_SYSTEM_HITOBITOAUTH_USERLOGIN_FAILED_EXT', $response->fullname), 'error');
      }
    }
    // Report a failed authentication response.
    else
    {
      // Authentication failed
      $this->getApplication()->enqueueMessage($response->error_message, 'error');
      $this->setMessage($response->error_message, 'error');

      // Log the failure
      Log::add($response->error_message, Log::WARNING, 'jerror');
    }

    // If we are here the plugins marked a login failure. Trigger the onUserLoginFailure Event.
    $class = self::getEventClassByEventName('onUserLoginFailure');
    $event = new $class('onUserLoginFailure', [(array) $response, []]);
    $this->getApplication()->getDispatcher()->dispatch($event->getName(), $event);

    // Set the user state to false in order to break the messaging loop
    //$this->getApplication()->setUserState('hitobitauth.state', false);
  }

  /**
   * Find a Joomla user by the stored Hitobito ID.
   *
   * @param int $hitobito_id The ID returned by Hitobito.
   * @return User|bool The matching user, true if unlinked, or false for an invalid ID.
   */
  protected function getUserByHitobitoID($hitobito_id)
  {
    // Reject a missing or invalid ID.
    if(!isset($hitobito_id) || $hitobito_id < 0)
    {
      return false;
    }

    // Query for candidate user records by stored parameters.
    $db    = Factory::getContainer()->get(DatabaseInterface::class);
    $query = $db->getQuery(true);

    $query->select($db->quoteName(['id', 'params']));
    $query->from($db->quoteName('#__users'));
    $query->where($db->quoteName('params') . ' LIKE ' . $db->quote('%' . $hitobito_id . '%'));

    $db->setQuery($query);
    $users = $db->loadObjectList();

    $id = false;

    // Check each candidate for an exact Hitobito ID match.
    foreach($users as $user)
    {
      $params = json_decode($user->params);

      // Keep only an exact match for the stored identity.
      if(isset($params->hitobito_id) && \intval($params->hitobito_id) === $hitobito_id)
      {
        $id = $user->id;
      }
    }

    // Report that no account is linked.
    if(!$id)
    {
      return true;
    }

    return Factory::getContainer()->get(UserFactoryInterface::class)->loadUserById($id);
  }

  /**
   * Prepare the authentication response and synchronize the Joomla account when enabled.
   *
   * @param array<string, mixed> $profile The validated Hitobito profile.
   * @return AuthResponse The resulting Joomla authentication response.
   * @throws \RuntimeException If account synchronization fails.
   */
  protected function prepareUser(array $profile): AuthResponse
  {
    // Resolve the profile's roles and linked Joomla account.
    $this->credentials   = $profile;
    $this->roles         = $this->getRolesOfGroup($this->params->get('hitobito_groupid', 0));
    $this->hitobito_user = $this->getUserByHitobitoID($profile['id']);
    $response            = new AuthResponse();
    $this->onUserAuthenticate([], $response);

    // Reject profiles outside the configured group allowlist.
    if(!$this->isAllowedUsergroup())
    {
      $response->status = Authentication::STATUS_FAILURE;
      $this->setMessage(Text::_('PLG_SYSTEM_HITOBITOAUTH_AUTH_USERNOTINUSERGROUP'), 'warning');

      return $response;
    }

    // Synchronize only a successful authentication response.
    if($response->status === Authentication::STATUS_SUCCESS)
    {
      // Register an unlinked profile when enabled.
      if($this->hitobito_user === true && $this->params->get('registrationallowed', true))
      {
        $this->registerUser($response);
      }
      // Update a linked account when enabled.
      elseif($this->hitobito_user instanceof User && $this->params->get('updateallowed', true))
      {
        $this->updateUser();
      }
    }

    return $response;
  }

  /**
   * Save the linked Joomla user and always clear the synchronization flag.
   *
   * @param User $user The account to persist.
   * @param bool $updateOnly Whether saving is limited to an existing account.
   * @return void
   * @throws \RuntimeException If mapping or saving fails.
   */
  protected function saveHitobitoUser(User $user, bool $updateOnly = false): void
  {
    // Validate and save the linked account.
    try
    {
      // Stop if group mapping was rejected.
      if($this->error)
      {
        throw new \RuntimeException('Invalid user group mapping.');
      }

      $this->syncingHitobitoUser = true;

      // Treat a rejected save or missing user ID as a failure.
      if(!$user->save($updateOnly) || (int) $user->id <= 0)
      {
        throw new \RuntimeException('User save was rejected.');
      }
    }
    // Mark the account unusable for this login.
    catch (\Throwable $e)
    {
      $this->error         = true;
      $this->hitobito_user = false;
      throw new \RuntimeException('PLG_SYSTEM_HITOBITOAUTH_USER_SAVE_FAILED', 0, $e);
    }
    // Always clear the synchronization flag.
    finally
    {
      $this->syncingHitobitoUser = false;
    }
  }

  /**
   * Create a Joomla account from the authenticated Hitobito profile.
   *
   * @param AuthResponse $response The prepared identity and contact details.
   * @return void
   * @throws \RuntimeException If the account cannot be saved.
   */
  protected function registerUser($response)
  {
    // user object
    $instance = Factory::getContainer()->get(UserFactoryInterface::class)->loadUserById(0);

    // Get usergroups based on hitobito roles
    $usergroups = $this->getUsergroups();

    // fill user object
    $instance->id             = 0;
    $instance->name           = $response->fullname;
    $instance->username       = $response->username;
    $instance->password_clear = UserHelper::genRandomPassword();
    $instance->email          = $response->email;
    $instance->groups         = $usergroups;
    $instance->authProvider   = 'hitobito';

    $instance->setParam('hitobito_id', $this->credentials['id']);
    $instance->setParam('admin_language', '');
    $instance->setParam('language', '');

    $this->saveHitobitoUser($instance);
    $this->hitobito_user = $instance;
  }

  /**
   * Synchronize the user's name, groups, and Hitobito link.
   *
   * @return void
   * @throws \RuntimeException If the account cannot be saved.
   */
  protected function updateUser()
  {
    // update user object
    $this->hitobito_user->name   = $this->credentials['first_name'] . ' ' . $this->credentials['last_name'];
    $this->hitobito_user->groups = $this->getUsergroups();
    $this->hitobito_user->setParam('hitobito_id', $this->credentials['id']);

    $this->saveHitobitoUser($this->hitobito_user, true);
  }

  /**
   * Collect the user's role classes for the given Hitobito group.
   *
   * @param int|string $group_id The configured Hitobito group ID.
   * @return list<string> The matching role classes.
   */
  protected function getRolesOfGroup($group_id)
  {
    $group_roles = [];

    // Collect role classes for the configured group.
    foreach($this->credentials['roles'] as $key => $role)
    {
      // Keep roles belonging to that group.
      if($role['group_id'] == $group_id)
      {
        //array_push($group_roles, $role['name']);
        array_push($group_roles, $role['role_class']);
      }
    }

    return $group_roles;
  }

  /**
   * Map Hitobito roles to Joomla groups and fall back to the configured default.
   *
   * @return list<int|string> The Joomla group IDs.
   */
  protected function getUsergroups()
  {
    if($this->params->get('groupmapping', false) == false || empty($this->params->get('groupmapping', false)))
    {
      // Use default usergroup
      $usergroups = [\intval($this->params->get('cms_group_default', 0))];
    }
    else
    {
      // Perform mapping
      $usergroups = [];

      // Evaluate the configured role-to-group mappings.
      foreach($this->params->get('groupmapping', false) as $key => $map)
      {
        // Apply mappings for roles the user actually has.
        if(\in_array($map->hitobito_group, $this->roles))
        {
          if($this->checkSU($map->cms_group))
          {
            // try to map super user group
            $this->getApplication()->enqueueMessage(Text::_('PLG_SYSTEM_HITOBITOAUTH_SU_ERROR'), 'error');
            $this->setMessage(Text::_('PLG_SYSTEM_HITOBITOAUTH_SU_ERROR'), 'error');
            $this->error = true;
          }
          // Keep the permitted Joomla group.
          else
          {
            array_push($usergroups, $map->cms_group);
          }
        }
      }

      if(\count($usergroups) == 0)
      {
        // Use default usergroup if no matches in mapping
        $usergroups = [\intval($this->params->get('cms_group_default', 0))];
      }
    }

    return $usergroups;
  }

  /**
   * Check whether a Joomla group grants global administrator access.
   *
   * @param int|string $group_id The Joomla group ID.
   * @return bool Whether the group grants core.admin.
   */
  protected function checkSU($group_id)
  {
    return Access::checkGroup($group_id, 'core.admin');
  }

  /**
   * Clear the OAuth client context and queued session messages.
   *
   * @return void
   */
  protected function resetUserSate()
  {
    $this->getApplication()->setUserState('hitobitauth.client', null);
    $this->getApplication()->setUserState('hitobitauth.msg', null);
    //$this->getApplication()->setUserState('hitobitauth.state', null);
  }

  /**
   * Check the profile against the configured Hitobito group allowlist.
   *
   * @return bool Whether the user's group membership allows login.
   */
  protected function isAllowedUsergroup()
  {
    $allowed_ids = trim($this->params->get('hitobito_groupid_allowed', ''));

    if($allowed_ids === '')
    {
      // Empty field means everyone can login
      return true;
    }

    // Validate the param field
    $allowed_ids = explode(',', $allowed_ids);
    $allowed_ids = ArrayHelper::toInteger($allowed_ids);

    // Check the user's groups against the allowlist.
    foreach($this->credentials['roles'] as $role)
    {
      if(\in_array($role['group_id'], $allowed_ids))
      {
        // At least one group id matches
        return true;
      }
    }

    return false;
  }

  /**
   * Queue a message in the session for display after a redirect.
   *
   * @param string $msg The message text.
   * @param string $type The Joomla message type.
   * @return int The number of queued messages.
   */
  protected function setMessage($msg, $type = 'message')
  {
    // Get current messages
    $messages = $this->getApplication()->getUserState('hitobitauth.msg', []);

    // Add the message to user session
    $msg_obj = ['msg' => $msg, 'type' => $type];
    array_push($messages, $msg_obj);

    $this->getApplication()->setUserState('hitobitauth.msg', $messages);

    return \count($messages);
  }

  /**
   * Transfer queued session messages to Joomla in severity order.
   *
   * @return true|null True if the queue was empty or null after processing it.
   */
  protected function printMessages()
  {
    $messages = $this->getApplication()->setUserState('hitobitauth.msg', []);

    // Skip an empty message queue.
    if(empty($messages))
    {
      return true;
    }

    $order   = ['error', 'warning', 'message', 'notice'];
    $grouped = [];

    // Group messages by type
    foreach($messages as $item)
    {
      $grouped[$item['type']][] = $item['msg'];
    }

    // Enqueue messages in the required order
    foreach($order as $type)
    {
      // Combine messages of this severity in one notice.
      if(!empty($grouped[$type]))
      {
        Factory::getApplication()->enqueueMessage(implode('<br>', $grouped[$type]), $type);
      }
    }
  }

  /**
   * Record a plugin result using the event's supported result format.
   *
   * @param Event $event The event receiving the result.
   * @param mixed $value The value to record.
   * @param bool $array Whether legacy events store results in an array.
   * @return void
   */
  private function setResult(Event $event, $value, $array = true): void
  {
    // Use the event's native result API when available.
    if($event instanceof ResultAwareInterface)
    {
      $event->addResult($value);

      return;
    }

    // Append to the legacy result list.
    if($array)
    {
      $result   = $event->getArgument('result', []) ?: [];
      $result   = \is_array($result) ? $result : [];
      $result[] = $value;
    }
    // Record the legacy boolean result.
    else
    {
      $result = $event->getArgument('result', true) ?: true;
      $result = ($result == false) ? false : $value;
    }

    $event->setArgument('result', $result);
  }

  /**
   * Attach an error message to a compatible Joomla event.
   *
   * @param Event $event The event receiving the error.
   * @param mixed $message The error to attach.
   * @return void
   */
  private function setError(Event $event, $message): void
  {
    // Set the error details on supported events.
    if($event instanceof EventInterface)
    {
      $event->setArgument('error', $message);
      $event->setArgument('errorMessage', $message);

      return;
    }
  }
}
