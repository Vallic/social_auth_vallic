<?php

declare(strict_types=1);

namespace Drupal\social_auth_vallic;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\social_auth\AuthManager\OAuth2ManagerInterface;
use Drupal\social_auth\User\SocialAuthUser;
use Drupal\social_auth\User\SocialAuthUserInterface;
use GuzzleHttp\Exception\GuzzleException;
use League\OAuth2\Client\Provider\AbstractProvider;
use League\OAuth2\Client\Provider\Exception\IdentityProviderException;
use League\OAuth2\Client\Token\AccessToken;
use League\OAuth2\Client\Token\AccessTokenInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * The Vallic Cloud side of a sign-in.
 *
 * The console's authorize URL, the code exchange, and who signed in. Built by
 * social_auth's controller with exactly these three arguments, like every
 * network's manager, so the session is reached through the request.
 *
 * What it checks beyond what the other networks do:
 *
 * - **PKCE.** The verifier League makes for the authorize URL is kept in this
 *   browser's session and presented with the code. The console refuses a code
 *   without it.
 * - **`iss` on the way back** (RFC 9207). The console names itself in the
 *   redirect; a callback naming anybody else is refused before the code is
 *   sent anywhere.
 * - **The ID token** (IdToken): issuer, audience, expiry and the nonce this
 *   browser was given. Userinfo must name the same `sub`.
 * - **A confirmed address.** Nobody is returned unless the console says
 *   `email_verified`: social_auth links an existing account by its address,
 *   so an unconfirmed one would let somebody take over an account here by
 *   typing its address into a new Vallic Cloud account.
 *
 * It implements social_auth's interface rather than extending contrib's
 * `OAuth2Manager`, whose constructor (social_api 4.0.2) raises a PHP 8.4
 * deprecation every time the class loads. Nothing of that class is needed:
 * no settings-driven scopes or endpoints.
 */
class VallicAuthManager implements OAuth2ManagerInterface {

  /**
   * What is asked for: who, and their verified address and name.
   */
  public const array SCOPES = ['openid', 'email', 'profile'];

  /**
   * The session key the verifier and nonce wait under, between the requests.
   */
  public const string SESSION = 'social_auth_vallic';

  /**
   * The League client, configured by the network plugin.
   */
  private ?AbstractProvider $client = NULL;

  /**
   * The token the code was exchanged for.
   */
  private ?AccessTokenInterface $accessToken = NULL;

  /**
   * Who signed in, once asked.
   */
  private ?SocialAuthUserInterface $user = NULL;

  /**
   * The ID token's claims, once it passed.
   *
   * @var array<string, mixed>
   */
  private array $claims = [];

  /**
   * The request this sign-in step arrived with.
   */
  private readonly ?Request $request;

  /**
   * The module's log channel.
   */
  private readonly LoggerInterface $logger;

  /**
   * The console that signs people in.
   */
  private readonly Issuer $issuer;

  public function __construct(
    private readonly ConfigFactoryInterface $configFactory,
    LoggerChannelFactoryInterface $logger_factory,
    RequestStack $request_stack,
  ) {
    $this->request = $request_stack->getCurrentRequest();
    $this->logger = $logger_factory->get('social_auth_vallic');
    $this->issuer = new Issuer($configFactory);
  }

  /**
   * {@inheritdoc}
   */
  public function setClient(mixed $client): static {
    if (!$client instanceof AbstractProvider) {
      throw new \InvalidArgumentException('The Vallic Cloud network needs a League OAuth 2 provider.');
    }

    $this->client = $client;

    return $this;
  }

  /**
   * {@inheritdoc}
   */
  public function getClient(): ?AbstractProvider {
    return $this->client;
  }

  /**
   * {@inheritdoc}
   */
  public function getAuthorizationUrl(): string {
    $nonce = bin2hex(random_bytes(16));
    $url = $this->client()->getAuthorizationUrl(['scope' => self::SCOPES, 'nonce' => $nonce]);
    $this->request?->getSession()->set(self::SESSION, [
      'verifier' => $this->client()->getPkceCode(),
      'nonce' => $nonce,
    ]);

    return $url;
  }

  /**
   * {@inheritdoc}
   */
  public function getState(): string {
    return $this->client()->getState();
  }

  /**
   * {@inheritdoc}
   */
  public function authenticate(): void {
    if ($this->request === NULL) {
      return;
    }

    $session = $this->request->getSession();
    $pending = $session->get(self::SESSION);
    $session->remove(self::SESSION);
    $query = $this->request->query->all();
    $issuer = $query['iss'] ?? NULL;
    $verifier = is_array($pending) ? ($pending['verifier'] ?? NULL) : NULL;
    $nonce = is_array($pending) ? ($pending['nonce'] ?? NULL) : NULL;

    if (!is_string($verifier) || $verifier === '' || !is_string($nonce) || $nonce === '') {
      $this->logger->warning('A Vallic Cloud callback arrived without a sign-in started in this browser.');

      return;
    }

    if ($issuer !== $this->issuer->url()) {
      $this->logger->warning('A Vallic Cloud callback named another issuer: @iss.', ['@iss' => is_string($issuer) ? mb_substr($issuer, 0, 200) : '(none)']);

      return;
    }

    $code = $query['code'] ?? NULL;

    try {
      $this->client()->setPkceCode($verifier);
      $token = $this->client()->getAccessToken('authorization_code', [
        'code' => is_string($code) ? $code : '',
      ]);
      $this->claims = IdToken::claims(
        $token->getValues()['id_token'] ?? NULL,
        $this->issuer->url(),
        (string) $this->configFactory->get('social_auth_vallic.settings')->get('client_id'),
        $nonce,
        time(),
      );
      $this->accessToken = $token;
    }
    catch (IdentityProviderException | GuzzleException | \UnexpectedValueException $e) {
      $this->logger->error('The console refused the sign-in: @message', ['@message' => $e->getMessage()]);
    }
  }

  /**
   * {@inheritdoc}
   */
  public function getAccessToken(): ?AccessTokenInterface {
    return $this->accessToken;
  }

  /**
   * {@inheritdoc}
   */
  public function setAccessToken(mixed $access_token): static {
    $this->accessToken = $access_token instanceof AccessTokenInterface ? $access_token : NULL;

    return $this;
  }

  /**
   * {@inheritdoc}
   */
  public function getUserInfo(): ?SocialAuthUserInterface {
    if ($this->user instanceof SocialAuthUserInterface || !$this->accessToken instanceof AccessToken) {
      return $this->user;
    }

    try {
      $info = $this->client()->getResourceOwner($this->accessToken)->toArray();
    }
    catch (IdentityProviderException | GuzzleException | \UnexpectedValueException $e) {
      $this->logger->error('The console did not say who signed in: @message', ['@message' => $e->getMessage()]);

      return NULL;
    }

    $sub = $info['sub'] ?? NULL;

    // OpenID Connect Core §5.3.2: userinfo must be about whoever the ID token
    // was issued for.
    if (!is_string($sub) || $sub === '' || $sub !== ($this->claims['sub'] ?? NULL)) {
      $this->logger->error('The console\'s userinfo named somebody other than its ID token.');

      return NULL;
    }

    $email = $info['email'] ?? NULL;

    if (!is_string($email) || $email === '' || ($info['email_verified'] ?? FALSE) !== TRUE) {
      $this->logger->notice('A Vallic Cloud account without a confirmed address tried to sign in.');

      return NULL;
    }

    $name = is_string($info['name'] ?? NULL) && $info['name'] !== '' ? $info['name'] : $email;

    return $this->user = new SocialAuthUser($name, $sub, $this->accessToken->getToken(), $email);
  }

  /**
   * {@inheritdoc}
   *
   * @param string $method
   *   The HTTP method.
   * @param string $path
   *   The path, after the domain.
   * @param string|null $domain
   *   The domain; the console's when NULL.
   * @param array<string, mixed> $options
   *   Request options.
   */
  public function requestEndPoint(string $method, string $path, ?string $domain = NULL, array $options = []): mixed {
    if ($this->accessToken === NULL) {
      return NULL;
    }

    $url = ($domain ?? $this->issuer->url()) . $path;

    try {
      return $this->client()->getParsedResponse($this->client()->getAuthenticatedRequest($method, $url, $this->accessToken, $options));
    }
    catch (IdentityProviderException | GuzzleException | \UnexpectedValueException $e) {
      $this->logger->error('The console refused @url: @message', ['@url' => $url, '@message' => $e->getMessage()]);
    }

    return NULL;
  }

  /**
   * {@inheritdoc}
   *
   * @return array<string, mixed>|null
   *   Nothing: the console has no extra endpoints to read.
   */
  public function getExtraDetails(string $method = 'GET', ?string $domain = NULL): ?array {
    return NULL;
  }

  /**
   * {@inheritdoc}
   */
  public function getScopes(): string {
    // No extra scopes from settings: SCOPES is the whole request.
    return '';
  }

  /**
   * {@inheritdoc}
   */
  public function getEndPoints(): string {
    return '';
  }

  /**
   * The client, which social_auth sets before anything else is asked.
   */
  private function client(): AbstractProvider {
    return $this->client ?? throw new \LogicException('The Vallic Cloud network has no client yet.');
  }

}
