<?php

declare(strict_types=1);

namespace VanDerSangen\ProjectTemplateBundle\Auth\Controller;

use VanDerSangen\ProjectTemplateBundle\Auth\Enum\TwoFactorMethodType;
use VanDerSangen\ProjectTemplateBundle\Auth\Exception\InvalidTwoFactorCodeException;
use VanDerSangen\ProjectTemplateBundle\Auth\Exception\NoEmailTwoFactorMethodException;
use VanDerSangen\ProjectTemplateBundle\Auth\Exception\NoTwoFactorEmailAddressException;
use VanDerSangen\ProjectTemplateBundle\Auth\Exception\TooManyTwoFactorCodesException;
use VanDerSangen\ProjectTemplateBundle\Auth\Exception\TwoFactorAlreadyEnabledException;
use VanDerSangen\ProjectTemplateBundle\Auth\Exception\TwoFactorCodeNotSentException;
use VanDerSangen\ProjectTemplateBundle\Auth\Exception\TwoFactorCodeResendTooSoonException;
use VanDerSangen\ProjectTemplateBundle\Auth\Exception\TwoFactorNotAvailableException;
use VanDerSangen\ProjectTemplateBundle\Auth\Exception\TwoFactorSetupNotStartedException;
use VanDerSangen\ProjectTemplateBundle\Auth\Service\TwoFactorLoginService;
use VanDerSangen\ProjectTemplateBundle\Auth\Service\TwoFactorSetupService;
use VanDerSangen\ProjectTemplateBundle\User\Entity\User;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Two-factor setup for the signed-in user: an authenticator app (TOTP) or a code by mail.
 *
 * A setup is a two-step handshake: setup() (or email/setup()) starts it, and enable() (or email/enable()) confirms
 * the user can produce a valid code before two-factor is switched on and the one-time backup codes are returned. All
 * routes live under the JWT-protected /api firewall.
 */
class TwoFactorController extends AbstractController
{
    /**
     * @param TwoFactorSetupService $setupService Sets up and switches off a method.
     * @param TwoFactorLoginService $loginService Mails a login code for the method by mail.
     */
    public function __construct(
        private readonly TwoFactorSetupService $setupService,
        private readonly TwoFactorLoginService $loginService,
    ) {
    }

    #[Route('/api/profile/2fa/status', name: 'profile_2fa_status', methods: ['GET'])]
    public function status(): JsonResponse
    {
        $user = $this->requireUser();

        if (!$user instanceof User) {
            return $this->authenticationRequiredResponse();
        }

        $method = $this->setupService->findConfirmedMethodOf($user);

        return $this->json(['enabled' => $method !== null, 'method' => $method?->getMethod()->value]);
    }

    #[Route('/api/profile/2fa/setup', name: 'profile_2fa_setup', methods: ['POST'])]
    public function setup(): JsonResponse
    {
        $user = $this->requireUser();

        if (!$user instanceof User) {
            return $this->authenticationRequiredResponse();
        }

        try {
            $start = $this->setupService->startSetup($user, TwoFactorMethodType::TOTP);
        } catch (TwoFactorNotAvailableException) {
            return $this->notAvailableResponse();
        } catch (TwoFactorAlreadyEnabledException) {
            return $this->alreadyEnabledResponse();
        }

        return $this->json([
            'secret' => $start->secret,
            'otpauthUri' => $start->otpauthUri,
        ]);
    }

    #[Route('/api/profile/2fa/enable', name: 'profile_2fa_enable', methods: ['POST'])]
    public function enable(Request $request): JsonResponse
    {
        return $this->confirmSetup($request);
    }

    #[Route('/api/profile/2fa/email/setup', name: 'profile_2fa_email_setup', methods: ['POST'])]
    public function setupEmail(): Response
    {
        $user = $this->requireUser();

        if (!$user instanceof User) {
            return $this->authenticationRequiredResponse();
        }

        try {
            $this->setupService->startSetup($user, TwoFactorMethodType::EMAIL);
        } catch (TwoFactorNotAvailableException) {
            return $this->notAvailableResponse();
        } catch (TwoFactorAlreadyEnabledException) {
            return $this->alreadyEnabledResponse();
        } catch (NoTwoFactorEmailAddressException) {
            return $this->noEmailAddressResponse();
        } catch (TwoFactorCodeResendTooSoonException | TooManyTwoFactorCodesException $exception) {
            return $this->retryLaterResponse($exception->retryAfterSeconds);
        } catch (TwoFactorCodeNotSentException) {
            return $this->codeNotSentResponse();
        }

        return new Response(null, Response::HTTP_NO_CONTENT);
    }

    #[Route('/api/profile/2fa/email/enable', name: 'profile_2fa_email_enable', methods: ['POST'])]
    public function enableEmail(Request $request): JsonResponse
    {
        return $this->confirmSetup($request);
    }

    #[Route('/api/profile/2fa/email/code', name: 'profile_2fa_email_code', methods: ['POST'])]
    public function sendEmailCode(): Response
    {
        $user = $this->requireUser();

        if (!$user instanceof User) {
            return $this->authenticationRequiredResponse();
        }

        try {
            $this->loginService->sendLoginCodeByMail($user);
        } catch (NoEmailTwoFactorMethodException) {
            return $this->json(['error' => 'Two-factor by mail is not enabled'], Response::HTTP_CONFLICT);
        } catch (NoTwoFactorEmailAddressException) {
            return $this->noEmailAddressResponse();
        } catch (TwoFactorCodeResendTooSoonException | TooManyTwoFactorCodesException $exception) {
            return $this->retryLaterResponse($exception->retryAfterSeconds);
        } catch (TwoFactorCodeNotSentException) {
            return $this->codeNotSentResponse();
        }

        return new Response(null, Response::HTTP_NO_CONTENT);
    }

    #[Route('/api/profile/2fa/disable', name: 'profile_2fa_disable', methods: ['POST'])]
    public function disable(Request $request): JsonResponse
    {
        $user = $this->requireUser();

        if (!$user instanceof User) {
            return $this->authenticationRequiredResponse();
        }

        if ($this->setupService->findConfirmedMethodOf($user) === null) {
            return $this->json(['enabled' => false]);
        }

        $code = (string) ($this->decode($request)['code'] ?? '');

        if ($code === '') {
            return $this->json(['error' => 'Code is required'], Response::HTTP_BAD_REQUEST);
        }

        // Require a valid current code (or a backup code) to switch 2FA off, so a
        // stolen but still-authenticated session cannot silently disable it.
        if (!$this->setupService->disable($user, $code)) {
            return $this->json(['error' => 'Invalid code'], Response::HTTP_BAD_REQUEST);
        }

        return $this->json(['enabled' => false]);
    }

    /**
     * Confirms the started setup, whichever method it is for.
     *
     * @param Request $request The request with the code.
     *
     * @return JsonResponse The backup codes, or the error.
     */
    private function confirmSetup(Request $request): JsonResponse
    {
        $user = $this->requireUser();

        if (!$user instanceof User) {
            return $this->authenticationRequiredResponse();
        }

        $code = (string) ($this->decode($request)['code'] ?? '');

        if ($code === '') {
            return $this->json(['error' => 'Code is required'], Response::HTTP_BAD_REQUEST);
        }

        try {
            $backupCodes = $this->setupService->confirmSetup($user, $code);
        } catch (TwoFactorAlreadyEnabledException) {
            return $this->alreadyEnabledResponse();
        } catch (TwoFactorSetupNotStartedException) {
            return $this->json(['error' => 'Start setup before enabling'], Response::HTTP_BAD_REQUEST);
        } catch (InvalidTwoFactorCodeException) {
            return $this->json(['error' => 'Invalid code'], Response::HTTP_BAD_REQUEST);
        }

        // Backup codes are returned exactly once; the plaintext is never stored.
        return $this->json(['backupCodes' => $backupCodes]);
    }

    private function authenticationRequiredResponse(): JsonResponse
    {
        return $this->json(['error' => 'Authentication required'], Response::HTTP_UNAUTHORIZED);
    }

    private function notAvailableResponse(): JsonResponse
    {
        return $this->json(
            ['error' => 'Two-factor authentication is not available for this account'],
            Response::HTTP_FORBIDDEN,
        );
    }

    private function alreadyEnabledResponse(): JsonResponse
    {
        return $this->json(['error' => 'Two-factor authentication is already enabled'], Response::HTTP_CONFLICT);
    }

    private function noEmailAddressResponse(): JsonResponse
    {
        return $this->json(
            ['error' => 'The account has no mail address for a code'],
            Response::HTTP_UNPROCESSABLE_ENTITY,
        );
    }

    /**
     * @param int $retryAfterSeconds How many seconds until a new code can be sent.
     */
    private function retryLaterResponse(int $retryAfterSeconds): JsonResponse
    {
        return $this->json(
            ['error' => 'Too many codes, try again later', 'retryAfter' => $retryAfterSeconds],
            Response::HTTP_TOO_MANY_REQUESTS,
            ['Retry-After' => (string) $retryAfterSeconds],
        );
    }

    private function codeNotSentResponse(): JsonResponse
    {
        return $this->json(
            ['error' => 'The code could not be mailed, try again later'],
            Response::HTTP_SERVICE_UNAVAILABLE,
        );
    }

    private function requireUser(): ?User
    {
        $user = $this->getUser();

        return $user instanceof User ? $user : null;
    }

    /**
     * @return array<string, mixed>
     */
    private function decode(Request $request): array
    {
        $data = json_decode($request->getContent(), true);

        return is_array($data) ? $data : [];
    }
}
