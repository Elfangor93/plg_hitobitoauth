<?php
/**
 * @package     Joomla.Plugin
 * @subpackage  System.HitobitoOAuth
 *
 * @author      Manuel Häusler (Schlumpf)
 * @copyright   Copyright (C) tech.spuur.ch
 * @license     GNU General Public License version 2 or later
 */

namespace Schlumpf\Plugin\System\Hitobitoauth\Oauth;

use Joomla\Application\WebApplicationInterface;
use Joomla\Http\Exception\UnexpectedResponseException;
use Joomla\OAuth2\Client as OAuth2Client;

/**
 * Joomla Framework class for interacting with an OAuth 2.0 server.
 *
 * @since  1.0
 */
class Customclient extends OAuth2Client
{
  /** Explicit timeout in seconds for each provider request. */
  public const REQUEST_TIMEOUT = 15;
  /**
   * Get the access token or redirect to the authentication URL.
   *
   * @return  array|boolean  The access token or false on failure
   *
   * @since   1.0
   * @throws  UnexpectedResponseException
   * @throws  \RuntimeException
   */
  public function authenticate()
  {
    $dataCode = $this->input->get('code', null, 'raw');
    $state    = $this->input->get('state', null, 'raw');
    $error    = $this->input->get('error', null, 'raw');

    if($dataCode !== null || $state !== null || $error !== null)
    {
      $transaction = $this->application->getUserState('hitobitauth.transaction');

      if(!\is_array($transaction) || !\is_string($state)
        || !isset($transaction['state']) || !hash_equals($transaction['state'], $state))
      {
        throw new \RuntimeException('PLG_SYSTEM_HITOBITOAUTH_OAUTH_INVALID_STATE');
      }

      // Consume before any token request, including failed exchanges and denied consent.
      $this->application->setUserState('hitobitauth.transaction', null);

      if(($transaction['expires'] ?? 0) <= time()
        || ($transaction['redirect_uri'] ?? null) !== $this->getOption('redirecturi')
        || ($transaction['client_id'] ?? null) !== $this->getOption('clientid')
        || ($transaction['token_url'] ?? null) !== $this->getOption('tokenurl')
        || !\is_string($transaction['verifier'] ?? null))
      {
        throw new \RuntimeException('PLG_SYSTEM_HITOBITOAUTH_OAUTH_INVALID_STATE');
      }

      if($error !== null || !\is_string($dataCode) || $dataCode === '')
      {
        throw new \RuntimeException('PLG_SYSTEM_HITOBITOAUTH_OAUTH_FAILED');
      }

      // Restore the initiating context; callback parameters cannot change it.
      $this->application->setUserState('hitobitauth.client', $transaction['client']);
    }
    else
    {
      $state     = 'hitobito.' . bin2hex(random_bytes(32));
      $verifier  = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
      $challenge = rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');
      $client    = $this->input->get('from', 'site');
      $client    = $client === 'administrator' ? 'administrator' : 'site';

      $this->application->setUserState('hitobitauth.client', $client);
      $this->application->setUserState('hitobitauth.transaction', [
        'state'        => $state,
        'verifier'     => $verifier,
        'expires'      => time() + 600,
        'redirect_uri' => $this->getOption('redirecturi'),
        'client_id'    => $this->getOption('clientid'),
        'token_url'    => $this->getOption('tokenurl'),
        'client'       => $client,
      ]);
      $this->setOption('requestparams', array_merge($this->getOption('requestparams', []), [
        'state'                 => $state,
        'code_challenge'        => $challenge,
        'code_challenge_method' => 'S256',
      ]));
    }

    if($dataCode !== null)
    {
      $data = [
        'grant_type'    => 'authorization_code',
        'redirect_uri'  => $this->getOption('redirecturi'),
        'client_id'     => $this->getOption('clientid'),
        'client_secret' => $this->getOption('clientsecret'),
        'code'          => $dataCode,
        'code_verifier' => $transaction['verifier'],
      ];

      return $this->requestToken($data);
    }

    if($this->getOption('sendheaders'))
    {
      if(!($this->application instanceof WebApplicationInterface))
      {
        throw new \RuntimeException(
          \sprintf('A "%s" implementation is required to process authentication.', WebApplicationInterface::class)
        );
      }

      $this->application->redirect($this->createUrl());
    }

    return false;
  }

  /** Refresh only when provider logout is requested, since Hitobito rejects expired ID tokens. */
  public function refreshForLogout(string $refreshToken): array
  {
    $token = $this->requestToken([
      'grant_type'    => 'refresh_token',
      'refresh_token' => $refreshToken,
      'client_id'     => $this->getOption('clientid'),
      'client_secret' => $this->getOption('clientsecret'),
    ]);

    if(!\is_string($token['id_token'] ?? null) || $token['id_token'] === ''
      || preg_match('/[^\x21-\x7e]/', $token['id_token']))
    {
      throw new \RuntimeException('PLG_SYSTEM_HITOBITOAUTH_PROVIDER_LOGOUT_FAILED');
    }

    return $token;
  }

  /** Apply the same response validation and timeout to code and refresh exchanges. */
  protected function requestToken(array $data): array
  {
    $response = $this->http->post($this->getOption('tokenurl'), $data, ['Accept' => 'application/json'], self::REQUEST_TIMEOUT);

    if($response->getStatusCode() < 200 || $response->getStatusCode() >= 300)
    {
      throw new UnexpectedResponseException(
        $response,
        \sprintf(
          'Error code %s received requesting access token.',
          $response->getStatusCode()
        )
      );
    }

    if(array_filter($response->getHeader('Content-Type'), fn($v) => stripos($v, 'application/json') !== false))
    {
      $token = json_decode((string) $response->getBody(), true, 512, JSON_THROW_ON_ERROR);
    }
    else
    {
      parse_str((string) $response->getBody(), $token);
    }

    if(!\is_array($token) || \array_key_exists('error', $token)
      || !\is_string($token['access_token'] ?? null) || $token['access_token'] === ''
      || preg_match('/[^\x21-\x7e]/', $token['access_token'])
      || !\is_string($token['token_type'] ?? null) || strcasecmp($token['token_type'], 'Bearer') !== 0)
    {
      throw new \RuntimeException('PLG_SYSTEM_HITOBITOAUTH_OAUTH_FAILED');
    }

    // Normalize the legacy expiry alias before validating its type.
    if(!\array_key_exists('expires_in', $token) && \array_key_exists('expires', $token))
    {
      $token['expires_in'] = $token['expires'];
      unset($token['expires']);
    }

    if(\array_key_exists('expires_in', $token))
    {
      $expires = $token['expires_in'];

      if((!\is_int($expires) && !(\is_string($expires) && ctype_digit($expires)))
        || filter_var($expires, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) === false)
      {
        throw new \RuntimeException('PLG_SYSTEM_HITOBITOAUTH_OAUTH_FAILED');
      }
      $token['expires_in'] = (int) $expires;
    }

    $token['created'] = time();
    $this->setToken($token);

    if(!$this->isAuthenticated())
    {
      $this->setToken([]);
      throw new \RuntimeException('PLG_SYSTEM_HITOBITOAUTH_OAUTH_FAILED');
    }

    return $token;
  }

  /** Fetch and validate the profile before any identity lookup or group synchronization. */
  public function getProfile(string $url): array
  {
    $token = $this->getToken();

    if(!$this->isAuthenticated())
    {
      throw new \RuntimeException('PLG_SYSTEM_HITOBITOAUTH_PROFILE_FAILED');
    }

    try
    {
      $response = $this->http->get($url, [
        'Authorization' => 'Bearer ' . $token['access_token'],
        'X-Scope' => 'with_roles',
        'Accept-Language' => 'de',
        'Accept' => 'application/json',
      ], self::REQUEST_TIMEOUT);

      if($response->getStatusCode() < 200 || $response->getStatusCode() >= 300)
      {
        throw new \RuntimeException('Unexpected profile HTTP status.');
      }

      $profile = json_decode((string) $response->getBody(), false, 512, JSON_THROW_ON_ERROR);

      if(!$profile instanceof \stdClass || property_exists($profile, 'error')
        || !\is_int($profile->id ?? null) || $profile->id <= 0
        || !\is_string($profile->email ?? null) || !filter_var($profile->email, FILTER_VALIDATE_EMAIL)
        || !\is_string($profile->first_name ?? null) || !\is_string($profile->last_name ?? null)
        || trim($profile->first_name . ' ' . $profile->last_name) === ''
        || !\is_array($profile->roles ?? null))
      {
        throw new \RuntimeException('Invalid profile fields.');
      }

      $roles = [];

      foreach($profile->roles as $role)
      {
        if(!$role instanceof \stdClass || !\is_int($role->group_id ?? null) || $role->group_id <= 0
          || !\is_string($role->role_class ?? null) || trim($role->role_class) === '')
        {
          throw new \RuntimeException('Invalid profile role.');
        }
        $roles[] = (array) $role;
      }

      $profile          = (array) $profile;
      $profile['roles'] = $roles;

      return $profile;
    }
    catch (\Throwable $e)
    {
      throw new \RuntimeException('PLG_SYSTEM_HITOBITOAUTH_PROFILE_FAILED', 0, $e);
    }
  }
}
