<?php

declare(strict_types=1);

namespace Drupal\social_auth_vallic;

/**
 * The checks an ID token from the console's token endpoint must pass.
 *
 * OpenID Connect Core 1.0, §3.1.3.7. The token arrives over TLS straight
 * from the token endpoint, in answer to this site's own request with its own
 * secret, so the TLS server check stands in for the signature (point 6 of
 * that section). Every other check is made: who issued it, for whom, until
 * when, and the nonce this browser was given.
 */
final class IdToken {

  /**
   * Seconds of clock difference forgiven on `exp`.
   */
  public const int LEEWAY = 60;

  /**
   * The token's claims, once they pass.
   *
   * @return array<string, mixed>
   *   The claims; `sub` is a non-empty string.
   *
   * @throws \UnexpectedValueException
   *   Saying which check failed.
   */
  public static function claims(mixed $token, string $issuer, string $clientId, string $nonce, int $now): array {
    if (!is_string($token) || substr_count($token, '.') !== 2) {
      throw new \UnexpectedValueException('The console sent no ID token.');
    }

    $payload = explode('.', $token)[1];
    $json = base64_decode(strtr($payload, '-_', '+/') . str_repeat('=', (4 - strlen($payload) % 4) % 4), TRUE);
    $claims = is_string($json) ? json_decode($json, TRUE) : NULL;

    if (!is_array($claims)) {
      throw new \UnexpectedValueException('The ID token could not be read.');
    }

    if (($claims['iss'] ?? NULL) !== $issuer) {
      throw new \UnexpectedValueException('The ID token names another issuer.');
    }

    $audience = $claims['aud'] ?? NULL;
    $audiences = is_array($audience) ? $audience : [$audience];
    if (!in_array($clientId, $audiences, TRUE)) {
      throw new \UnexpectedValueException('The ID token is for another client.');
    }
    if (count($audiences) > 1 && ($claims['azp'] ?? NULL) !== $clientId) {
      throw new \UnexpectedValueException('The ID token was issued to another client.');
    }

    if (!is_int($claims['exp'] ?? NULL) || $claims['exp'] + self::LEEWAY < $now) {
      throw new \UnexpectedValueException('The ID token has expired.');
    }

    if (!is_string($claims['nonce'] ?? NULL) || !hash_equals($nonce, $claims['nonce'])) {
      throw new \UnexpectedValueException('The ID token was not issued for this sign-in.');
    }

    if (!is_string($claims['sub'] ?? NULL) || $claims['sub'] === '') {
      throw new \UnexpectedValueException('The ID token names nobody.');
    }

    return $claims;
  }

}
