<?php

declare(strict_types=1);

namespace Drupal\social_auth_vallic\Settings;

use Drupal\social_auth\Settings\SettingsBase;
use Drupal\social_auth_vallic\Issuer;

/**
 * The Vallic Cloud network's settings: the client, and its console.
 */
class VallicAuthSettings extends SettingsBase implements VallicAuthSettingsInterface {

  /**
   * {@inheritdoc}
   */
  public function getIssuer(): string {
    return Issuer::normalise($this->config->get('issuer'));
  }

}
