<?php

declare(strict_types=1);

namespace Drupal\Tests\social_auth_vallic\Kernel;

use Drupal\KernelTests\KernelTestBase;
use Drupal\social_auth_vallic\SignInButton;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * The button, and the "?" that says what signing in with Vallic Cloud is.
 */
#[Group('social_auth_vallic')]
#[CoversClass(SignInButton::class)]
#[RunTestsInSeparateProcesses]
final class SignInButtonTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['system', 'user', 'social_api', 'social_auth', 'social_auth_vallic'];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    $this->installConfig(['system', 'social_auth', 'social_auth_vallic']);
    $this->config('system.site')->set('name', 'photos.sh')->save();
    $this->container->get('router.builder')->rebuild();
  }

  /**
   * The button goes to the network's redirect; the "?" opens its popover.
   */
  public function testTheButtonAndItsQuestionMark(): void {
    $build = $this->button()->build(['site-button']);
    $html = $this->render($build);

    $this->assertStringContainsString('Continue with Vallic Cloud', $html);
    $this->assertMatchesRegularExpression('#<a href="[^"]*/user/login/vallic" class="social-auth-vallic__button site-button"#', $html);
    $this->assertSame(1, preg_match('/popovertarget="([^"]+)"/', $html, $target));
    $this->assertStringContainsString('id="' . $target[1] . '" popover=""', $html);
    $this->assertStringContainsString('photos.sh receives your name and email address', $html);
    $this->assertStringContainsString('eligible for discounts on photos.sh', $html);
    $this->assertStringContainsString('href="' . SignInButton::DOCS . '"', $html);
  }

  /**
   * The settings name the site in the "?", or turn the "?" off.
   */
  public function testTheSettingsNameTheSiteOrTurnItOff(): void {
    $this->config('social_auth_vallic.settings')->set('product', 'VersionLock')->save();
    $build = $this->button()->build();
    $this->assertStringContainsString('eligible for discounts on VersionLock', $this->render($build));

    $this->config('social_auth_vallic.settings')->set('help', FALSE)->save();
    $build = $this->button()->build();
    $html = $this->render($build);
    $this->assertStringContainsString('Continue with Vallic Cloud', $html);
    $this->assertStringNotContainsString('popover', $html);
  }

  /**
   * A site is configured once it has a client ID and a secret.
   */
  public function testConfiguredOnceItHasClient(): void {
    $this->assertFalse($this->button()->isConfigured());

    $this->config('social_auth_vallic.settings')->set('client_id', 'photos')->save();
    $this->assertFalse($this->button()->isConfigured());

    $this->config('social_auth_vallic.settings')->set('client_secret', 'vcs_the-secret')->save();
    $this->assertTrue($this->button()->isConfigured());
  }

  /**
   * The button service.
   */
  private function button(): SignInButton {
    return $this->container->get(SignInButton::class);
  }

}
