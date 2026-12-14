<?php

declare(strict_types=1);

namespace Drupal\Tests\social_auth_vallic\Kernel;

use Drupal\KernelTests\KernelTestBase;
use Drupal\social_auth_vallic\IdToken;
use Drupal\social_auth_vallic\Issuer;
use Drupal\social_auth_vallic\VallicAuthManager;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use League\OAuth2\Client\Provider\GenericProvider;
use League\OAuth2\Client\Token\AccessToken;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

/**
 * The Vallic Cloud network: what it asks the console for, and what it checks.
 *
 * The console is a mocked HTTP handler; the browser is a session carried
 * from the redirect to the callback, as Social Auth's controller carries it.
 */
#[Group('social_auth_vallic')]
#[CoversClass(VallicAuthManager::class)]
#[CoversClass(IdToken::class)]
#[CoversClass(Issuer::class)]
#[RunTestsInSeparateProcesses]
final class VallicSignInTest extends KernelTestBase {

  private const string ISSUER = 'https://console.example.test';

  private const string SITE = 'https://site.example.test';

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['system', 'user', 'social_api', 'social_auth', 'social_auth_vallic'];

  /**
   * The browser's session.
   */
  private Session $browser;

  /**
   * What the console was asked, in order.
   *
   * @var list<array{request: \Psr\Http\Message\RequestInterface}>
   */
  private array $asked = [];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    $this->installConfig(['social_auth', 'social_auth_vallic']);
    $this->config('social_auth_vallic.settings')
      ->set('client_id', 'photos')
      ->set('client_secret', 'vcs_the-secret')
      ->set('issuer', self::ISSUER . '/')
      ->save();
    $this->container->get('router.builder')->rebuild();

    $this->browser = new Session(new MockArraySessionStorage());
    $this->browser->start();
  }

  /**
   * The authorize URL asks for the right things: PKCE, OpenID, a nonce.
   */
  public function testRedirectAsksForPkceOpenIdAndNonce(): void {
    [$url, $verifier, $nonce] = $this->start();

    $this->assertStringStartsWith(self::ISSUER . '/oauth/authorize?', $url);
    parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
    $this->assertSame('code', $query['response_type']);
    $this->assertSame('photos', $query['client_id']);
    $this->assertSame('openid email profile', $query['scope']);
    $this->assertSame('S256', $query['code_challenge_method']);
    $this->assertSame(rtrim(strtr(base64_encode(hash('sha256', $verifier, TRUE)), '+/', '-_'), '='), $query['code_challenge']);
    $this->assertSame($nonce, $query['nonce']);
    $this->assertSame(32, strlen($nonce));
    $this->assertStringEndsWith('/user/login/vallic/callback', (string) $query['redirect_uri']);
  }

  /**
   * The callback presents the verifier and the secret, and reads userinfo.
   */
  public function testTheCallbackExchangesTheCodeWithItsVerifier(): void {
    [, $verifier, $nonce] = $this->start();

    $manager = $this->returnTo(['code' => 'vca_code', 'iss' => self::ISSUER], [
      $this->tokens($this->idToken(['nonce' => $nonce])),
      $this->json(['sub' => 'uuid-1', 'email' => 'owner@agency.example', 'email_verified' => TRUE, 'name' => 'Owner']),
    ]);
    $manager->authenticate();

    $this->assertInstanceOf(AccessToken::class, $manager->getAccessToken());
    parse_str((string) $this->asked[0]['request']->getBody(), $body);
    $this->assertSame(self::ISSUER . '/oauth/token', (string) $this->asked[0]['request']->getUri());
    $this->assertSame('authorization_code', $body['grant_type']);
    $this->assertSame('vca_code', $body['code']);
    $this->assertSame($verifier, $body['code_verifier']);
    $this->assertSame('vcs_the-secret', $body['client_secret']);
    $this->assertNull($this->browser->get(VallicAuthManager::SESSION), 'The verifier outlived its callback.');

    $user = $manager->getUserInfo();
    $this->assertNotNull($user);
    $this->assertSame('uuid-1', $user->getProviderId());
    $this->assertSame('owner@agency.example', $user->getEmail());
    $this->assertSame('Owner', $user->getName());
    $this->assertSame('at', $user->getToken());
    $this->assertSame('Bearer at', $this->asked[1]['request']->getHeaderLine('Authorization'));
  }

  /**
   * A callback naming another issuer, or none, sends the code nowhere.
   */
  public function testAnotherIssuerIsRefused(): void {
    foreach ([['iss' => 'https://attacker.example.test'], ['iss' => self::ISSUER . '/'], []] as $issuer) {
      $this->start();
      $manager = $this->returnTo(['code' => 'vca_code'] + $issuer, []);
      $manager->authenticate();

      $this->assertNull($manager->getAccessToken());
      $this->assertSame([], $this->asked);
    }
  }

  /**
   * A callback without a sign-in started in this browser is refused.
   */
  public function testNoStartNoExchange(): void {
    $manager = $this->returnTo(['code' => 'vca_code', 'iss' => self::ISSUER], []);
    $manager->authenticate();

    $this->assertNull($manager->getAccessToken());
    $this->assertSame([], $this->asked);
  }

  /**
   * An ID token that fails any check leaves the sign-in without a token.
   */
  public function testTheIdTokenIsChecked(): void {
    // Claims to change, or NULL for no ID token at all. The nonce is the
    // sign-in's own unless the case names another or none.
    $cases = [
      'missing' => NULL,
      'not a token' => 'x.y.z',
      'another issuer' => ['iss' => 'https://attacker.example.test'],
      'another client' => ['aud' => 'versionlock'],
      'shared, issued to another' => [
        'aud' => ['photos', 'versionlock'],
        'azp' => 'versionlock',
      ],
      'expired' => ['exp' => time() - IdToken::LEEWAY - 1],
      'another sign-in' => ['nonce' => 'another-sign-ins-nonce'],
      'no nonce' => ['nonce' => NULL],
      'nobody' => ['sub' => ''],
    ];

    foreach ($cases as $case => $claims) {
      [, , $nonce] = $this->start();
      $token = is_array($claims) ? $this->idToken(array_filter($claims + ['nonce' => $nonce], static fn ($claim): bool => $claim !== NULL)) : $claims;
      $manager = $this->returnTo(['code' => 'vca_code', 'iss' => self::ISSUER], [$this->tokens($token)]);
      $manager->authenticate();

      $this->assertNull($manager->getAccessToken(), $case);
      $this->assertNull($manager->getUserInfo(), $case);
    }
  }

  /**
   * Userinfo about anybody but the ID token's subject signs nobody in.
   */
  public function testUserinfoMustNameTheSameAccount(): void {
    [, , $nonce] = $this->start();
    $manager = $this->returnTo(['code' => 'vca_code', 'iss' => self::ISSUER], [
      $this->tokens($this->idToken(['nonce' => $nonce])),
      $this->json(['sub' => 'uuid-2', 'email' => 'owner@agency.example', 'email_verified' => TRUE]),
    ]);
    $manager->authenticate();

    $this->assertNotNull($manager->getAccessToken());
    $this->assertNull($manager->getUserInfo());
  }

  /**
   * An address the console has not seen confirmed signs nobody in.
   *
   * Social Auth links an existing account by its address, so an unconfirmed
   * one would hand over whichever account here has it.
   */
  public function testAnUnconfirmedAddressSignsNobodyIn(): void {
    foreach ([['email_verified' => FALSE], ['email_verified' => 'true'], []] as $verified) {
      [, , $nonce] = $this->start();
      $manager = $this->returnTo(['code' => 'vca_code', 'iss' => self::ISSUER], [
        $this->tokens($this->idToken(['nonce' => $nonce])),
        $this->json(['sub' => 'uuid-1', 'email' => 'owner@agency.example'] + $verified),
      ]);
      $manager->authenticate();

      $this->assertNull($manager->getUserInfo());
    }
  }

  /**
   * The issuer is the console's own name, without a trailing slash.
   */
  public function testIssuerIsTheConsolesOwnName(): void {
    $issuer = $this->container->get(Issuer::class);
    $this->assertSame(self::ISSUER, $issuer->url());
    $this->assertSame(self::ISSUER . '/oauth/userinfo', $issuer->endpoint('/oauth/userinfo'));

    $this->config('social_auth_vallic.settings')->set('issuer', '')->save();
    $this->assertSame(Issuer::PRODUCTION, $issuer->url());
  }

  /**
   * Starts a sign-in as Social Auth's redirect does.
   *
   * @return array{0: string, 1: string, 2: string}
   *   The authorize URL, and the verifier and nonce kept in the session.
   */
  private function start(): array {
    $this->push(Request::create(self::SITE . '/user/login/vallic'));
    $url = $this->manager()->getAuthorizationUrl();
    $pending = $this->browser->get(VallicAuthManager::SESSION);
    $this->assertIsArray($pending);
    $this->assertIsString($pending['verifier']);
    $this->assertIsString($pending['nonce']);

    return [$url, $pending['verifier'], $pending['nonce']];
  }

  /**
   * The manager for a callback, against a console that answers these.
   *
   * @param array<string, string> $query
   *   The callback's query.
   * @param list<\GuzzleHttp\Psr7\Response> $answers
   *   What the console answers, in order.
   */
  private function returnTo(array $query, array $answers): VallicAuthManager {
    $this->asked = [];
    $this->push(Request::create(self::SITE . '/user/login/vallic/callback', 'GET', $query));

    $stack = HandlerStack::create(new MockHandler($answers));
    $stack->push(Middleware::history($this->asked));

    $client = $this->sdk();
    $client->setHttpClient(new Client(['handler' => $stack]));

    return $this->manager()->setClient($client);
  }

  /**
   * A manager as Social Auth's controller builds one, with the network's SDK.
   */
  private function manager(): VallicAuthManager {
    $manager = new VallicAuthManager(
      $this->container->get('config.factory'),
      $this->container->get('logger.factory'),
      $this->container->get('request_stack'),
    );

    return $manager->setClient($this->sdk());
  }

  /**
   * The League client the network plugin configures.
   */
  private function sdk(): GenericProvider {
    $sdk = $this->container->get('plugin.network.manager')->createInstance('social_auth_vallic')->getSdk();
    $this->assertInstanceOf(GenericProvider::class, $sdk);

    return $sdk;
  }

  /**
   * An ID token as the console issues one, with these claims changed.
   *
   * @param array<string, mixed> $claims
   *   Claims to add or replace.
   */
  private function idToken(array $claims): string {
    $claims += [
      'iss' => self::ISSUER,
      'aud' => 'photos',
      'sub' => 'uuid-1',
      'exp' => time() + 300,
      'iat' => time(),
    ];
    $encode = static fn (array $part): string => rtrim(strtr(base64_encode(json_encode($part, JSON_THROW_ON_ERROR)), '+/', '-_'), '=');

    return $encode(['alg' => 'RS256', 'typ' => 'JWT']) . '.' . $encode($claims) . '.signature';
  }

  /**
   * The token endpoint's answer, with this ID token or none.
   */
  private function tokens(?string $idToken): Response {
    return $this->json(['access_token' => 'at', 'token_type' => 'Bearer', 'expires_in' => 300] + ($idToken === NULL ? [] : ['id_token' => $idToken]));
  }

  /**
   * A JSON answer from the console.
   *
   * @param array<string, mixed> $body
   *   What it says.
   */
  private function json(array $body): Response {
    return new Response(200, ['Content-Type' => 'application/json'], json_encode($body, JSON_THROW_ON_ERROR));
  }

  /**
   * Makes a request the browser's current one.
   */
  private function push(Request $request): void {
    $request->setSession($this->browser);
    $this->container->get('request_stack')->push($request);
  }

}
