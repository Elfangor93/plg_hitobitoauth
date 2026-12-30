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
   * Start Hitobito authorization or exchange a validated callback code for a token.
   *
   * @return array<string, mixed>|false The token response, or false when no code was exchanged.
   * @throws UnexpectedResponseException If the token endpoint returns a non-success status.
   * @throws \RuntimeException If authorization or token validation fails.
   * @throws \JsonException If the token response contains invalid JSON.
   * @since   1.0
   */
  public function authenticate()
  {
    $dataCode = $this->input->get('code', null, 'raw');
    $state    = $this->input->get('state', null, 'raw');
    $error    = $this->input->get('error', null, 'raw');

    // Validate an incoming authorization callback.
    if($dataCode !== null || $state !== null || $error !== null)
    {
      $transaction = $this->application->getUserState('hitobitauth.transaction');

      // Match the callback to the pending session transaction.
      if(!\is_array($transaction) || !\is_string($state)
        || !isset($transaction['state']) || !hash_equals($transaction['state'], $state))
      {
        throw new \RuntimeException('PLG_SYSTEM_HITOBITOAUTH_OAUTH_INVALID_STATE');
      }

      // Consume before any token request, including failed exchanges and denied consent.
      $this->application->setUserState('hitobitauth.transaction', null);

      // Check expiry and the original OAuth settings.
      if(($transaction['expires'] ?? 0) <= time()
        || ($transaction['redirect_uri'] ?? null) !== $this->getOption('redirecturi')
        || ($transaction['client_id'] ?? null) !== $this->getOption('clientid')
        || ($transaction['token_url'] ?? null) !== $this->getOption('tokenurl')
        || !\is_string($transaction['verifier'] ?? null))
      {
        throw new \RuntimeException('PLG_SYSTEM_HITOBITOAUTH_OAUTH_INVALID_STATE');
      }

      // Reject denied consent and missing authorization codes.
      if($error !== null || !\is_string($dataCode) || $dataCode === '')
      {
        throw new \RuntimeException('PLG_SYSTEM_HITOBITOAUTH_OAUTH_FAILED');
      }

      // Restore the initiating context; callback parameters cannot change it.
      $this->application->setUserState('hitobitauth.client', $transaction['client']);
    }
    // Prepare a new authorization request.
    else
    {
      $state     = 'hitobito.' . bin2hex(random_bytes(32));
      $verifier  = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
      $challenge = rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');
      $client    = $this->input->get('from', 'site');
      $client    = $client === 'administrator' ? 'administrator' : 'site';

      $this->application->setUserState('hitobitauth.client', $client);
      // Store the pending transaction in the Joomla session.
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

    // Exchange the authorization code for a token.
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

    // Redirect to Hitobito when header output is enabled.
    if($this->getOption('sendheaders'))
    {
      // Require an application that supports redirects.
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

  /**
   * Refresh the provider token and verify that it contains a usable ID token for logout.
   *
   * @param string $refreshToken The current Hitobito refresh token.
   * @return array<string, mixed> The refreshed tokens including the ID token.
   * @throws UnexpectedResponseException If the token endpoint returns a non-success status.
   * @throws \RuntimeException If the token response cannot be used for logout.
   * @throws \JsonException If the token response contains invalid JSON.
   */
  public function refreshForLogout(string $refreshToken): array
  {
    // Exchange the refresh token for fresh credentials.
    $token = $this->requestToken([
      'grant_type'    => 'refresh_token',
      'refresh_token' => $refreshToken,
      'client_id'     => $this->getOption('clientid'),
      'client_secret' => $this->getOption('clientsecret'),
    ]);

    // Require a usable ID token for the logout request.
    if(!\is_string($token['id_token'] ?? null) || $token['id_token'] === ''
      || preg_match('/[^\x21-\x7e]/', $token['id_token']))
    {
      throw new \RuntimeException('PLG_SYSTEM_HITOBITOAUTH_PROVIDER_LOGOUT_FAILED');
    }

    return $token;
  }

  /**
   * Send a token request and validate the provider's response.
   *
   * @param array<string, string> $data The grant parameters sent to the token endpoint.
   * @return array<string, mixed> The validated token data.
   * @throws UnexpectedResponseException If the provider returns a non-success status.
   * @throws \RuntimeException If the token data is unusable.
   * @throws \JsonException If the token response contains invalid JSON.
   */
  protected function requestToken(array $data): array
  {
    // Send the grant to the provider's token endpoint.
    $response = $this->http->post($this->getOption('tokenurl'), $data, ['Accept' => 'application/json'], self::REQUEST_TIMEOUT);

    // Reject non-success HTTP responses.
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

    // Decode a JSON token response.
    if(array_filter(
      $response->getHeader('Content-Type'),
      /**
       * Recognize JSON in a provider Content-Type header.
       *
       * @param string $v The header value.
       * @return bool Whether the value identifies JSON.
       */
      fn($v) => stripos($v, 'application/json') !== false
    ))
    {
      $token = json_decode((string) $response->getBody(), true, 512, JSON_THROW_ON_ERROR);
    }
    // Parse the form-encoded response fallback.
    else
    {
      parse_str((string) $response->getBody(), $token);
    }

    // Require a usable Bearer token.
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

    // Validate the advertised expiry when present.
    if(\array_key_exists('expires_in', $token))
    {
      $expires = $token['expires_in'];

      // Reject an invalid or nonpositive expiry.
      if((!\is_int($expires) && !(\is_string($expires) && ctype_digit($expires)))
        || filter_var($expires, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) === false)
      {
        throw new \RuntimeException('PLG_SYSTEM_HITOBITOAUTH_OAUTH_FAILED');
      }
      $token['expires_in'] = (int) $expires;
    }

    $token['created'] = time();
    $this->setToken($token);

    // Discard a token that is already unusable.
    if(!$this->isAuthenticated())
    {
      $this->setToken([]);
      throw new \RuntimeException('PLG_SYSTEM_HITOBITOAUTH_OAUTH_FAILED');
    }

    return $token;
  }

  /**
   * Fetch and validate the Hitobito profile and its roles.
   *
   * @param string $url The Hitobito profile endpoint.
   * @return array<string, mixed> The validated profile with normalized roles.
   * @throws \RuntimeException If authentication, the profile request, or validation fails.
   */
  public function getProfile(string $url): array
  {
    $token = $this->getToken();

    // Require an authenticated client before fetching the profile.
    if(!$this->isAuthenticated())
    {
      throw new \RuntimeException('PLG_SYSTEM_HITOBITOAUTH_PROFILE_FAILED');
    }

    // Fetch the profile with the current Bearer token.
    try
    {
      $response = $this->http->get($url, [
        'Authorization' => 'Bearer ' . $token['access_token'],
        'X-Scope' => 'with_roles',
        'Accept-Language' => 'de',
        'Accept' => 'application/json',
      ], self::REQUEST_TIMEOUT);

      // Reject non-success profile responses.
      if($response->getStatusCode() < 200 || $response->getStatusCode() >= 300)
      {
        throw new \RuntimeException('Unexpected profile HTTP status.');
      }

      $profile = json_decode((string) $response->getBody(), false, 512, JSON_THROW_ON_ERROR);

      // Require a valid identity and roles list.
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

      // Normalize the provider's role objects.
      foreach($profile->roles as $role)
      {
        // Reject incomplete or invalid role data.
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
    // Wrap provider and validation errors for the login flow.
    catch (\Throwable $e)
    {
      throw new \RuntimeException('PLG_SYSTEM_HITOBITOAUTH_PROFILE_FAILED', 0, $e);
    }
  }
}
