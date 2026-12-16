<?php

namespace App\Security;

use App\Entity\Author;
use App\Repository\AuthorRepository;
use App\SmartId\PendingAuthentication;
use App\SmartId\SmartIdService;
use Psr\Http\Client\ClientExceptionInterface;
use Psr\Log\LoggerInterface;
use Sk\SmartId\Exception\SmartIdException;
use Sk\SmartId\Model\AuthenticationIdentity;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\FlashBagAwareSessionInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Exception\AuthenticationException;
use Symfony\Component\Security\Core\Exception\CustomUserMessageAuthenticationException;
use Symfony\Component\Security\Http\Authenticator\AbstractAuthenticator;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\CsrfTokenBadge;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\UserBadge;
use Symfony\Component\Security\Http\Authenticator\Passport\Passport;
use Symfony\Component\Security\Http\Authenticator\Passport\SelfValidatingPassport;
use Symfony\Component\Security\Http\EntryPoint\AuthenticationEntryPointInterface;

final class SmartIdAuthenticator extends AbstractAuthenticator implements AuthenticationEntryPointInterface
{
    public const CSRF_TOKEN_ID = 'smart_id_login';

    public function __construct(
        private readonly SmartIdService $smartId,
        private readonly AuthorRepository $authors,
        private readonly UrlGeneratorInterface $urlGenerator,
        private readonly Security $security,
        private readonly LoggerInterface $logger,
    ) {
    }

    public function supports(Request $request): ?bool
    {
        return match ($request->attributes->get('_route')) {
            'login_complete' => $request->isMethod('POST'),
            'login_callback' => $request->isMethod('GET') && null === $this->security->getUser(),
            default => false,
        };
    }

    public function authenticate(Request $request): Passport
    {
        $returnedFromApp = 'login_callback' === $request->attributes->get('_route');

        $pending = $request->getSession()->remove(PendingAuthentication::SESSION_KEY);

        if (!$pending instanceof PendingAuthentication) {
            throw new CustomUserMessageAuthenticationException($returnedFromApp
                ? 'There is no sign-in waiting for this link. It may have been used already, or started in another browser: please try again from your default browser.'
                : 'There is no finished Smart-ID sign-in to complete. Please start again.');
        }

        try {
            $identity = $returnedFromApp
                ? $this->smartId->validateReturnFromApp(
                    $pending,
                    $request->query->getString('value'),
                    $request->query->getString('sessionSecretDigest'),
                    $request->query->getString('userChallengeVerifier'),
                )
                : $this->validateCompleted($pending);
        } catch (SmartIdException|ClientExceptionInterface $e) {
            $this->logger->warning('Smart-ID sign-in was rejected: {message}', ['message' => $e->getMessage(), 'exception' => $e]);

            throw new CustomUserMessageAuthenticationException($this->smartId->describeFailure($e), [], 0, $e);
        }

        $username = \sprintf('PNO%s-%s', $identity->getCountry(), $identity->getIdentityCode());

        $badges = $returnedFromApp
            ? []
            : [new CsrfTokenBadge(self::CSRF_TOKEN_ID, $request->getPayload()->getString('_csrf_token'))];

        return new SelfValidatingPassport(
            new UserBadge($username, fn (string $username): Author => $this->findOrCreateAuthor($username, $identity)),
            $badges,
        );
    }

    public function onAuthenticationSuccess(Request $request, TokenInterface $token, string $firewallName): ?Response
    {
        return new RedirectResponse($this->urlGenerator->generate('blog'));
    }

    public function onAuthenticationFailure(Request $request, AuthenticationException $exception): ?Response
    {
        $session = $request->getSession();
        if ($session instanceof FlashBagAwareSessionInterface) {
            $session->getFlashBag()->add('error', strtr($exception->getMessageKey(), $exception->getMessageData()));
        }

        return new RedirectResponse($this->urlGenerator->generate('login'));
    }

    public function start(Request $request, ?AuthenticationException $authException = null): Response
    {
        return new RedirectResponse($this->urlGenerator->generate('login'));
    }

    private function validateCompleted(PendingAuthentication $pending): AuthenticationIdentity
    {
        if (!$pending->isCompleted()) {
            throw new CustomUserMessageAuthenticationException('There is no finished Smart-ID sign-in to complete. Please start again.');
        }

        return $this->smartId->validate($pending);
    }

    private function findOrCreateAuthor(string $username, AuthenticationIdentity $identity): Author
    {
        $author = $this->authors->findOneByUsername($username);

        if (null === $author) {
            $author = (new Author())
                ->setUsername($username)
                ->setTitle('Smart-ID user')
                ->setCompany('Development')
                ->setShortBio('I write PHP')
                ->setPhone('070000000');
        }

        $author->setName($identity->getFullName());
        $this->authors->save($author);

        return $author;
    }
}
