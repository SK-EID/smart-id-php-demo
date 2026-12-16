<?php

namespace App\Controller;

use App\Security\SmartIdAuthenticator;
use App\SmartId\AuthenticationFlow;
use App\SmartId\PendingAuthentication;
use App\SmartId\QrCodeRenderer;
use App\SmartId\SmartIdService;
use Psr\Http\Client\ClientExceptionInterface;
use Psr\Log\LoggerInterface;
use Sk\SmartId\Exception\SmartIdException;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

class LoginController extends AbstractController
{
    private const array COUNTRIES = [
        'EE' => 'Estonia',
        'LV' => 'Latvia',
        'LT' => 'Lithuania',
        'BE' => 'Belgium',
    ];

    public function __construct(
        private readonly SmartIdService $smartId,
        private readonly QrCodeRenderer $qrCodes,
        private readonly LoggerInterface $logger,
    ) {
    }

    #[Route('/', name: 'home', methods: ['GET'])]
    public function home(): Response
    {
        return $this->redirectToRoute(null === $this->getUser() ? 'login' : 'blog');
    }

    #[Route('/login', name: 'login', methods: ['GET'])]
    public function login(): Response
    {
        if (null !== $this->getUser()) {
            return $this->redirectToRoute('blog');
        }

        return $this->render('login/index.html.twig', [
            'countries' => self::COUNTRIES,
            'demo' => $this->smartId->isDemoEnvironment(),
        ]);
    }

    #[Route('/login/device-link', name: 'login_start_device_link', methods: ['POST'])]
    public function startDeviceLink(Request $request): JsonResponse
    {
        if (!$this->hasValidCsrfToken($request)) {
            return $this->failed('Your session has expired. Reload the page and try again.', Response::HTTP_FORBIDDEN);
        }

        $callbackBaseUrl = $request->isSecure()
            ? $this->generateUrl('login_callback', [], UrlGeneratorInterface::ABSOLUTE_URL)
            : null;

        try {
            $pending = $this->smartId->startDeviceLinkAuthentication($callbackBaseUrl);
        } catch (SmartIdException|ClientExceptionInterface $e) {
            return $this->failedWith($e);
        }

        $request->getSession()->set(PendingAuthentication::SESSION_KEY, $pending);

        return $this->json([
            'qrCode' => $this->renderQrCode($pending),
            'appLink' => null === $pending->callbackUrl ? null : $this->smartId->buildAppLink($pending),
        ]);
    }

    #[Route('/login/notification', name: 'login_start_notification', methods: ['POST'])]
    public function startNotification(Request $request): JsonResponse
    {
        if (!$this->hasValidCsrfToken($request)) {
            return $this->failed('Your session has expired. Reload the page and try again.', Response::HTTP_FORBIDDEN);
        }

        $country = strtoupper(trim($request->getPayload()->getString('country')));
        $identityCode = trim($request->getPayload()->getString('identityCode'));

        if (!isset(self::COUNTRIES[$country])) {
            return $this->failed('Choose a country from the list.', Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        if (1 !== preg_match('/^[0-9]{5,12}(-[0-9]{4,6})?$/', $identityCode)) {
            return $this->failed('Enter a valid national identity code.', Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        try {
            $pending = $this->smartId->startNotificationAuthentication($country, $identityCode);
        } catch (SmartIdException|ClientExceptionInterface $e) {
            return $this->failedWith($e);
        }

        $request->getSession()->set(PendingAuthentication::SESSION_KEY, $pending);

        return $this->json(['verificationCode' => $pending->verificationCode]);
    }

    #[Route('/login/qr-code', name: 'login_qr_code', methods: ['GET'])]
    public function qrCode(Request $request): JsonResponse
    {
        $pending = $request->getSession()->get(PendingAuthentication::SESSION_KEY);

        if (!$pending instanceof PendingAuthentication || AuthenticationFlow::DeviceLink !== $pending->flow) {
            return $this->failed('There is no QR code sign-in in progress.', Response::HTTP_NOT_FOUND);
        }

        return $this->json(['qrCode' => $this->renderQrCode($pending)]);
    }

    #[Route('/login/status', name: 'login_status', methods: ['GET'])]
    public function status(Request $request): JsonResponse
    {
        $session = $request->getSession();
        $pending = $session->get(PendingAuthentication::SESSION_KEY);

        if (!$pending instanceof PendingAuthentication) {
            if (null !== $this->getUser()) {
                return $this->json(['state' => 'SIGNED_IN']);
            }

            return $this->failed('There is no sign-in in progress.', Response::HTTP_NOT_FOUND);
        }

        if ($pending->isCompleted()) {
            return $this->json(['state' => $this->completedState($pending)]);
        }

        $session->save();

        try {
            $status = $this->smartId->fetchStatus($pending);
        } catch (SmartIdException|ClientExceptionInterface $e) {
            if ($this->isStillPending($request, $pending)) {
                $session->remove(PendingAuthentication::SESSION_KEY);
            }

            return $this->failedWith($e);
        }

        if (!$status->isComplete()) {
            return $this->json(['state' => 'RUNNING']);
        }

        if (!$this->isStillPending($request, $pending)) {
            return $this->json(['state' => 'RUNNING']);
        }

        $pending->complete($status);
        $session->set(PendingAuthentication::SESSION_KEY, $pending);

        return $this->json(['state' => $this->completedState($pending)]);
    }

    #[Route('/login/complete', name: 'login_complete', methods: ['POST'])]
    public function complete(): never
    {
        throw new \LogicException('This request should have been handled by SmartIdAuthenticator.');
    }

    #[Route('/login/callback', name: 'login_callback', methods: ['GET'])]
    public function callback(): Response
    {
        return $this->redirectToRoute('home');
    }

    #[Route('/logout', name: 'logout', methods: ['POST'])]
    public function logout(): never
    {
        throw new \LogicException('This request should have been handled by the logout listener.');
    }

    private function completedState(PendingAuthentication $pending): string
    {
        return $pending->wasConfirmedOnThisDevice() ? 'CONFIRMED_IN_APP' : 'COMPLETE';
    }

    private function renderQrCode(PendingAuthentication $pending): string
    {
        return $this->qrCodes->toDataUri($this->smartId->buildQrCodeLink($pending));
    }

    private function isStillPending(Request $request, PendingAuthentication $pending): bool
    {
        $current = $request->getSession()->get(PendingAuthentication::SESSION_KEY);

        return $current instanceof PendingAuthentication && $current->sessionId === $pending->sessionId;
    }

    private function hasValidCsrfToken(Request $request): bool
    {
        return $this->isCsrfTokenValid(SmartIdAuthenticator::CSRF_TOKEN_ID, $request->headers->get('X-CSRF-Token'));
    }

    private function failedWith(\Throwable $failure): JsonResponse
    {
        $this->logger->notice('Smart-ID sign-in failed: {message}', ['message' => $failure->getMessage(), 'exception' => $failure]);

        return $this->failed($this->smartId->describeFailure($failure));
    }

    private function failed(string $message, int $status = Response::HTTP_OK): JsonResponse
    {
        return $this->json(['state' => 'FAILED', 'message' => $message], $status);
    }
}
