<?php

declare(strict_types=1);

namespace Drupal\social_auth_vallic\Settings;

use Drupal\social_auth\Settings\SettingsInterface;

/**
 * What the Vallic Cloud network is configured with.
 */
interface VallicAuthSettingsInterface extends SettingsInterface {

  /**
   * The console that signs people in, with no trailing slash.
   */
  public function getIssuer(): string;

}
