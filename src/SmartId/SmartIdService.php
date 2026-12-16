<?php

namespace App\SmartId;

use Psr\Log\LoggerInterface;
use Sk\SmartId\DeviceLink\DeviceLinkAuthenticationResponse;
use Sk\SmartId\DeviceLink\DeviceLinkBuilder;
use Sk\SmartId\DeviceLink\DeviceLinkInteraction;
use Sk\SmartId\Enum\CertificateLevel;
use Sk\SmartId\Enum\SchemeName;
use Sk\SmartId\Exception\DocumentUnusableException;
use Sk\SmartId\Exception\InvalidParametersException;
use Sk\SmartId\Exception\RequiredInteractionNotSupportedException;
use Sk\SmartId\Exception\SessionNotFoundException;
use Sk\SmartId\Exception\SessionTimeoutException;
use Sk\SmartId\Exception\SmartIdException;
use Sk\SmartId\Exception\UnauthorizedException;
use Sk\SmartId\Exception\UnderMaintenanceException;
use Sk\SmartId\Exception\UserAccountException;
use Sk\SmartId\Exception\UserRefusedException;
use Sk\SmartId\Exception\ValidationException;
use Sk\SmartId\Exception\WrongVerificationCodeException;
use Sk\SmartId\Model\AuthenticationIdentity;
use Sk\SmartId\Model\SemanticsIdentifier;
use Sk\SmartId\Notification\NotificationInteraction;
use Sk\SmartId\Session\SessionStatus;
use Sk\SmartId\SmartIdClient;
use Sk\SmartId\Ssl\SslPinnedPublicKeyStore;
use Sk\SmartId\Util\CallbackUrlUtil;
use Sk\SmartId\Validation\AuthenticationResponseValidator;
use Sk\SmartId\Validation\TrustedCACertificateStore;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

final class SmartIdService
{
    private const int STATUS_TIMEOUT_MS = 1000;

    private const CertificateLevel CERTIFICATE_LEVEL = CertificateLevel::QUALIFIED;

    private const string DISPLAY_TEXT = 'Log in to the Smart-ID PHP demo';

    private const int STATUS_ATTEMPTS_AFTER_RETURN = 5;

    private ?SmartIdClient $client = null;

    public function __construct(
        #[Autowire(env: 'SMART_ID_ENVIRONMENT')]
        private readonly string $environment,
        #[Autowire(env: 'SMART_ID_HOST_URL')]
        private readonly string $hostUrl,
        #[Autowire(env: 'SMART_ID_RP_UUID')]
        private readonly string $relyingPartyUuid,
        #[Autowire(env: 'SMART_ID_RP_NAME')]
        private readonly string $relyingPartyName,
        #[Autowire(env: 'SMART_ID_SSL_PINS')]
        private readonly string $sslPins,
        private readonly LoggerInterface $logger,
    ) {
    }

    public function startDeviceLinkAuthentication(?string $callbackBaseUrl = null): PendingAuthentication
    {
        $request = $this->client()->createDeviceLinkAuthentication()
            ->withCertificateLevel(self::CERTIFICATE_LEVEL)
            ->withAllowedInteractionsOrder([
                DeviceLinkInteraction::displayTextAndPin(self::DISPLAY_TEXT),
            ]);

        $callback = null;
        if (null !== $callbackBaseUrl) {
            $callback = CallbackUrlUtil::createCallbackUrl($callbackBaseUrl);
            $request = $request->withCallbackUrl($callback['callbackUrl']);
        }

        $session = $request->initiate();
        $response = $session->getResponse();

        return new PendingAuthentication(
            flow: AuthenticationFlow::DeviceLink,
            sessionId: $session->getSessionId(),
            rpChallenge: $session->getRpChallenge(),
            interactionsBase64: $session->getInteractionsBase64(),
            startedAt: microtime(true),
            sessionToken: $response->getSessionToken(),
            sessionSecret: $response->getSessionSecret(),
            deviceLinkBase: $response->getDeviceLinkBase(),
            callbackUrl: $callback['callbackUrl'] ?? null,
            callbackToken: $callback['token'] ?? null,
        );
    }

    public function startNotificationAuthentication(string $country, string $identityCode): PendingAuthentication
    {
        try {
            $session = $this->client()->createNotificationAuthentication()
                ->withSemanticsIdentifier(SemanticsIdentifier::forPerson($country, $identityCode))
                ->withCertificateLevel(self::CERTIFICATE_LEVEL)
                ->withAllowedInteractionsOrder([
                    NotificationInteraction::confirmationMessageAndVerificationCodeChoice(self::DISPLAY_TEXT),
                    NotificationInteraction::displayTextAndPin(self::DISPLAY_TEXT),
                ])
                ->initiate();
        } catch (SessionNotFoundException $e) {
            throw new AccountNotFoundException('No Smart-ID account found for the given identity code.', 0, $e);
        }

        return new PendingAuthentication(
            flow: AuthenticationFlow::Notification,
            sessionId: $session->getSessionId(),
            rpChallenge: $session->getRpChallenge(),
            interactionsBase64: $session->getInteractionsBase64(),
            startedAt: microtime(true),
            verificationCode: $session->getVerificationCode(),
        );
    }

    public function buildQrCodeLink(PendingAuthentication $pending): string
    {
        return $this->deviceLinkBuilder($pending)
            ->withElapsedSeconds($pending->elapsedSeconds())
            ->buildQrCodeUrl();
    }

    public function buildAppLink(PendingAuthentication $pending): string
    {
        if (null === $pending->callbackUrl) {
            throw new \LogicException('An app link needs a session that was started with a callback URL.');
        }

        return $this->deviceLinkBuilder($pending)
            ->withCallbackUrl($pending->callbackUrl)
            ->buildWeb2AppUrl();
    }

    public function fetchStatus(PendingAuthentication $pending): SessionStatus
    {
        return $this->client()->getSessionStatusPoller()->poll($pending->sessionId);
    }

    public function validate(PendingAuthentication $pending): AuthenticationIdentity
    {
        $status = $pending->getCompletedStatus()
            ?? throw new \LogicException('The Smart-ID session has not completed yet.');

        if ($pending->wasConfirmedOnThisDevice()) {
            throw new ValidationException('A sign-in confirmed from an app link can only be finished through its callback URL.');
        }

        return $this->verifySignatureAndCertificate($this->validator(), $status, $pending, null);
    }

    public function validateReturnFromApp(
        PendingAuthentication $pending,
        string $value,
        string $sessionSecretDigest,
        string $userChallengeVerifier,
    ): AuthenticationIdentity {
        if (null === $pending->callbackUrl || null === $pending->callbackToken || null === $pending->sessionSecret) {
            throw new ValidationException('This sign-in was started without a callback URL.');
        }

        if (!hash_equals($pending->callbackToken, $value)) {
            throw new ValidationException('The callback URL does not belong to this sign-in.');
        }

        $validator = $this->validator();

        $validator->verifySessionSecret($pending->sessionSecret, $sessionSecretDigest);

        if (!$pending->isCompleted()) {
            $pending->complete($this->waitForStatus($pending));
        }
        $status = $pending->getCompletedStatus();

        if (!$pending->wasConfirmedOnThisDevice()) {
            throw new ValidationException('The callback URL was used, but the sign-in was not confirmed from an app link.');
        }

        $validator->verifyUserChallenge($userChallengeVerifier, (string) $status->getSignature()?->getUserChallenge());

        return $this->verifySignatureAndCertificate($validator, $status, $pending, $pending->callbackUrl);
    }

    public function describeFailure(\Throwable $failure): string
    {
        return match (true) {
            $failure instanceof UserRefusedException => 'You cancelled the sign-in in the Smart-ID app.',
            $failure instanceof SessionTimeoutException => 'The sign-in was not confirmed in time. Please try again.',
            $failure instanceof WrongVerificationCodeException => 'The wrong verification code was chosen in the Smart-ID app. Please try again.',
            $failure instanceof DocumentUnusableException => 'Your Smart-ID account cannot be used right now. Check the Smart-ID app for details.',
            $failure instanceof RequiredInteractionNotSupportedException => 'Your Smart-ID app needs to be updated before you can sign in here.',
            $failure instanceof UserAccountException && $failure->isNoSuitableAccount() => 'No Smart-ID account of the required level was found. A qualified Smart-ID account is needed.',
            $failure instanceof UserAccountException && $failure->isPersonShouldViewApp() => 'Open the Smart-ID app or self-service portal: there is something waiting for you there.',
            $failure instanceof UserAccountException && $failure->isClientTooOld() => 'Your Smart-ID app needs to be updated before you can sign in here.',
            $failure instanceof AccountNotFoundException => 'No Smart-ID account was found for this identity code.',
            $failure instanceof SessionNotFoundException => 'The sign-in has expired. Please start again.',
            $failure instanceof InvalidParametersException => 'Smart-ID did not accept the request. Check the country and identity code.',
            $failure instanceof UnauthorizedException => 'This application is not allowed to use Smart-ID. Check the relying party settings.',
            $failure instanceof UnderMaintenanceException => 'Smart-ID is under maintenance. Please try again later.',
            $failure instanceof ValidationException => 'The answer from Smart-ID could not be verified, so you were not signed in.',
            default => 'Signing in with Smart-ID failed. Please try again.',
        };
    }

    public function isDemoEnvironment(): bool
    {
        return 'production' !== $this->environment;
    }

    private function deviceLinkBuilder(PendingAuthentication $pending): DeviceLinkBuilder
    {
        if (
            AuthenticationFlow::DeviceLink !== $pending->flow
            || null === $pending->sessionToken
            || null === $pending->sessionSecret
            || null === $pending->deviceLinkBase
        ) {
            throw new \LogicException('Device links exist only for device link authentication.');
        }

        $response = new DeviceLinkAuthenticationResponse(
            $pending->sessionId,
            $pending->sessionToken,
            $pending->sessionSecret,
            $pending->deviceLinkBase,
        );

        return (new DeviceLinkBuilder($response, $pending->rpChallenge, $this->relyingPartyName, $pending->interactionsBase64))
            ->withSchemeName($this->schemeName());
    }

    private function waitForStatus(PendingAuthentication $pending): SessionStatus
    {
        for ($attempt = 0; $attempt < self::STATUS_ATTEMPTS_AFTER_RETURN; ++$attempt) {
            $status = $this->fetchStatus($pending);
            if ($status->isComplete()) {
                return $status;
            }
        }

        throw new SessionTimeoutException('The Smart-ID session was still running after the user returned from the app.');
    }

    private function validator(): AuthenticationResponseValidator
    {
        $validator = $this->client()->createAuthenticationResponseValidator();
        $this->trustedCaCertificates()->configureValidator($validator);

        return $validator;
    }

    private function verifySignatureAndCertificate(
        AuthenticationResponseValidator $validator,
        SessionStatus $status,
        PendingAuthentication $pending,
        ?string $signedCallbackUrl,
    ): AuthenticationIdentity {
        return $validator->validate(
            $status,
            $pending->rpChallenge,
            $this->relyingPartyName,
            $pending->interactionsBase64,
            $signedCallbackUrl,
            requiredCertificateLevel: self::CERTIFICATE_LEVEL,
            schemeName: $this->schemeName(),
        );
    }

    private function client(): SmartIdClient
    {
        if (null === $this->client) {
            $this->client = new SmartIdClient(
                relyingPartyUUID: $this->relyingPartyUuid,
                relyingPartyName: $this->relyingPartyName,
                hostUrl: $this->hostUrl,
                sslPinnedKeys: $this->sslPinnedKeys(),
                logger: $this->logger,
            );
            $this->client->setPollTimeoutMs(self::STATUS_TIMEOUT_MS);
        }

        return $this->client;
    }

    private function sslPinnedKeys(): SslPinnedPublicKeyStore
    {
        if ('' !== trim($this->sslPins)) {
            return SslPinnedPublicKeyStore::fromString($this->sslPins);
        }

        if ($this->isDemoEnvironment()) {
            return SslPinnedPublicKeyStore::loadDemo();
        }

        throw new \LogicException('Set SMART_ID_SSL_PINS to the public key pins of the production Smart-ID API.');
    }

    private function trustedCaCertificates(): TrustedCACertificateStore
    {
        return $this->isDemoEnvironment()
            ? TrustedCACertificateStore::loadTestCertificates()
            : TrustedCACertificateStore::loadFromDefaults();
    }

    private function schemeName(): SchemeName
    {
        return $this->isDemoEnvironment() ? SchemeName::DEMO : SchemeName::PRODUCTION;
    }
}
