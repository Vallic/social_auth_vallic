<?php

declare(strict_types=1);

namespace Drupal\social_auth_vallic;

use Drupal\Core\Config\ConfigFactoryInterface;

/**
 * The Vallic Cloud console that signs people in.
 *
 * Named exactly as the console names itself, with no trailing slash: the
 * `iss` it sends back and the ID token's `iss` are compared with it, byte for
 * byte.
 */
final class Issuer {

  /**
   * Production's console, when the settings name none.
   */
  public const string PRODUCTION = 'https://console.vallic.com';

  public function __construct(
    private readonly ConfigFactoryInterface $configFactory,
  ) {}

  /**
   * The issuer, as configured.
   */
  public function url(): string {
    return self::normalise($this->configFactory->get('social_auth_vallic.settings')->get('issuer'));
  }

  /**
   * One of the console's addresses, such as `/oauth/userinfo`.
   */
  public function endpoint(string $path): string {
    return $this->url() . $path;
  }

  /**
   * A configured issuer as the console spells it, or production's.
   */
  public static function normalise(mixed $issuer): string {
    $issuer = is_string($issuer) ? trim($issuer) : '';

    return rtrim($issuer !== '' ? $issuer : self::PRODUCTION, '/');
  }

}
