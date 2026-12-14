<?php

declare(strict_types=1);

namespace Drupal\social_auth_vallic\Plugin\Network;

use Drupal\social_auth\Plugin\Network\NetworkBase;
use Drupal\social_auth\Plugin\Network\NetworkInterface;
use Drupal\social_auth_vallic\Settings\VallicAuthSettingsInterface;
use Drupal\social_auth_vallic\VallicAuthManager;
use League\OAuth2\Client\Provider\AbstractProvider;

/**
 * Sign in with Vallic Cloud: the console as an OpenID Connect provider.
 *
 * League's generic provider, pointed at the console's endpoints.
 *
 * @Network(
 *   id = "social_auth_vallic",
 *   short_name = "vallic",
 *   social_network = "Vallic Cloud",
 *   img_path = "img/vallic_cloud.svg",
 *   type = "social_auth",
 *   class_name = "\League\OAuth2\Client\Provider\GenericProvider",
 *   auth_manager = "\Drupal\social_auth_vallic\VallicAuthManager",
 *   routes = {
 *     "redirect": "social_auth.network.redirect",
 *     "callback": "social_auth.network.callback",
 *     "settings_form": "social_auth_vallic.settings_form",
 *   },
 *   handlers = {
 *     "settings": {
 *       "class": "\Drupal\social_auth_vallic\Settings\VallicAuthSettings",
 *       "config_id": "social_auth_vallic.settings"
 *     }
 *   }
 * )
 */
class VallicAuth extends NetworkBase implements NetworkInterface {

  /**
   * {@inheritdoc}
   *
   * @return array<string, mixed>
   *   The console's endpoints, and PKCE: the console requires it.
   */
  protected function getExtraSdkSettings(): array {
    $settings = $this->settings;
    $issuer = $settings instanceof VallicAuthSettingsInterface ? $settings->getIssuer() : '';

    return [
      'urlAuthorize' => $issuer . '/oauth/authorize',
      'urlAccessToken' => $issuer . '/oauth/token',
      'urlResourceOwnerDetails' => $issuer . '/oauth/userinfo',
      'scopes' => VallicAuthManager::SCOPES,
      'scopeSeparator' => ' ',
      'pkceMethod' => AbstractProvider::PKCE_METHOD_S256,
      // The console names an account by `sub`, its UUID.
      'responseResourceOwnerId' => 'sub',
    ];
  }

}
