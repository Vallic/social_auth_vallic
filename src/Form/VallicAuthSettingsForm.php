<?php

declare(strict_types=1);

namespace Drupal\social_auth_vallic\Form;

use Drupal\Core\Form\FormStateInterface;
use Drupal\social_auth\Form\SocialAuthSettingsForm;
use Drupal\social_auth\Plugin\Network\NetworkInterface;
use Drupal\social_auth_vallic\Issuer;

/**
 * Settings form for Social Auth Vallic Cloud.
 *
 * Social Auth's own form, with the console this site signs in with and what
 * the "?" beside the button says.
 */
class VallicAuthSettingsForm extends SocialAuthSettingsForm {

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'social_auth_vallic_settings';
  }

  /**
   * {@inheritdoc}
   *
   * @return list<string>
   *   The configuration this form saves.
   */
  protected function getEditableConfigNames(): array {
    return array_merge(parent::getEditableConfigNames(), ['social_auth_vallic.settings']);
  }

  /**
   * {@inheritdoc}
   *
   * @param array<string, mixed> $form
   *   The form.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   Its state.
   * @param \Drupal\social_auth\Plugin\Network\NetworkInterface|null $network
   *   Unused: always the Vallic Cloud network.
   *
   * @return array<string, mixed>
   *   The built form.
   */
  public function buildForm(array $form, FormStateInterface $form_state, ?NetworkInterface $network = NULL): array {
    $network = $this->networkManager->createInstance('social_auth_vallic');
    assert($network instanceof NetworkInterface);
    $form = parent::buildForm($form, $form_state, $network);

    $config = $this->config('social_auth_vallic.settings');

    $form['network']['#description'] = $this->t('Register this site on the Vallic Cloud console it signs in with. A Vallic Cloud operator runs <code>drush vc-oauth:client:add CLIENT_ID "Site name" --redirect-uri=REDIRECT_URL</code> there, with the redirect URL below, and gives you the client ID and the secret it prints once.');

    $form['network']['issuer'] = [
      '#type' => 'url',
      '#title' => $this->t('Vallic Cloud console'),
      '#default_value' => $config->get('issuer') ?: Issuer::PRODUCTION,
      '#required' => TRUE,
      '#description' => $this->t('Exactly as the console names itself, such as %production. A sign-in naming another issuer is refused.', ['%production' => Issuer::PRODUCTION]),
      '#weight' => -10,
    ];

    $form['network']['advanced']['scopes']['#access'] = FALSE;
    $form['network']['advanced']['endpoints']['#access'] = FALSE;

    $form['network']['help'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Show a "?" beside the button that says what signing in with Vallic Cloud is'),
      '#default_value' => (bool) $config->get('help'),
    ];

    $form['network']['product'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Site name in the "?"'),
      '#default_value' => $config->get('product'),
      '#description' => $this->t("Leave empty for the site's name."),
      '#states' => ['visible' => [':input[name="help"]' => ['checked' => TRUE]]],
    ];

    return $form;
  }

  /**
   * {@inheritdoc}
   *
   * @param array $form
   *   The form.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   Its state.
   */
  public function validateForm(array &$form, FormStateInterface $form_state): void {
    parent::validateForm($form, $form_state);

    $issuer = (string) $form_state->getValue('issuer');
    $host = (string) parse_url($issuer, PHP_URL_HOST);
    $local = in_array($host, ['localhost', '127.0.0.1', '[::1]'], TRUE) || str_ends_with($host, '.ddev.site');

    if (!str_starts_with($issuer, 'https://') && !($local && str_starts_with($issuer, 'http://'))) {
      $form_state->setErrorByName('issuer', $this->t('The console must be reached over HTTPS.'));
    }
  }

  /**
   * {@inheritdoc}
   *
   * @param array $form
   *   The form.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   Its state.
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
    parent::submitForm($form, $form_state);

    $this->config('social_auth_vallic.settings')
      ->set('issuer', Issuer::normalise($form_state->getValue('issuer')))
      ->set('help', (bool) $form_state->getValue('help'))
      ->set('product', trim((string) $form_state->getValue('product')))
      ->save();
  }

}
