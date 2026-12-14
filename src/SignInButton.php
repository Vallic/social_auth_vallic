<?php

declare(strict_types=1);

namespace Drupal\social_auth_vallic;

use Drupal\Component\Utility\Html;
use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\Core\StringTranslation\TranslationInterface;
use Drupal\Core\Url;

/**
 * The "Continue with Vallic Cloud" button, and the "?" that says what it is.
 *
 * For a site that draws its own sign-in buttons rather than Social Auth's
 * login block. The "?" opens a native popover: it needs no script, Escape and
 * a click elsewhere close it, and a browser without popovers still has the
 * button.
 */
final class SignInButton {

  use StringTranslationTrait;

  /**
   * The handbook's page on signing in with Vallic Cloud.
   */
  public const string DOCS = 'https://docs.vallic.com/sso';

  public function __construct(
    private readonly ConfigFactoryInterface $configFactory,
    TranslationInterface $translation,
  ) {
    $this->setStringTranslation($translation);
  }

  /**
   * Whether the site has a client: an ID and a secret.
   */
  public function isConfigured(): bool {
    $config = $this->configFactory->get('social_auth_vallic.settings');

    return trim((string) $config->get('client_id')) !== '' && trim((string) $config->get('client_secret')) !== '';
  }

  /**
   * The button, with the "?" beside it unless the settings turn it off.
   *
   * @param list<string> $classes
   *   The site's own classes for the button, added to the module's.
   *
   * @return array<string, mixed>
   *   A render array.
   */
  public function build(array $classes = []): array {
    $config = $this->configFactory->get('social_auth_vallic.settings');
    $site = $this->configFactory->get('system.site');

    $build = [
      '#type' => 'container',
      '#attributes' => ['class' => ['social-auth-vallic']],
      '#attached' => ['library' => ['social_auth_vallic/button']],
      'continue' => [
        '#type' => 'link',
        '#title' => $this->t('Continue with Vallic Cloud'),
        '#url' => Url::fromRoute('social_auth.network.redirect', ['network' => 'vallic']),
        '#attributes' => ['class' => array_merge(['social-auth-vallic__button'], $classes)],
      ],
    ];
    CacheableMetadata::createFromObject($config)->merge(CacheableMetadata::createFromObject($site))->applyTo($build);

    if (!$config->get('help')) {
      return $build;
    }

    $product = trim((string) $config->get('product'));
    $product = $product !== '' ? $product : (string) $site->get('name');
    $id = Html::getUniqueId('social-auth-vallic-help');

    $build['help'] = [
      '#type' => 'html_tag',
      '#tag' => 'button',
      '#value' => '?',
      '#attributes' => [
        'type' => 'button',
        'class' => ['social-auth-vallic__help'],
        'popovertarget' => $id,
        'aria-label' => $this->t('What is signing in with Vallic Cloud?'),
      ],
    ];

    $build['popover'] = [
      '#type' => 'container',
      '#attributes' => [
        'id' => $id,
        'popover' => '',
        'class' => ['social-auth-vallic__popover'],
      ],
      'title' => [
        '#type' => 'html_tag',
        '#tag' => 'p',
        '#value' => $this->t('Your Vallic Cloud account'),
        '#attributes' => ['class' => ['social-auth-vallic__popover-title']],
      ],
      'what' => [
        '#type' => 'html_tag',
        '#tag' => 'p',
        '#value' => $this->t('Sign in with the account you already use for Vallic Cloud, with no new password. @product receives your name and email address, never your teams or projects.', ['@product' => $product]),
      ],
      'perks' => [
        '#type' => 'html_tag',
        '#tag' => 'p',
        '#value' => $this->t('As a Vallic Cloud customer, you could be eligible for discounts on @product.', ['@product' => $product]),
      ],
      'docs' => [
        '#type' => 'link',
        '#title' => $this->t('How signing in with Vallic Cloud works'),
        '#url' => Url::fromUri(self::DOCS),
        '#attributes' => ['target' => '_blank', 'rel' => 'noopener'],
      ],
    ];

    return $build;
  }

}
