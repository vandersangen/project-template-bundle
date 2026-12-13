<?php

declare(strict_types=1);

namespace VanDerSangen\ProjectTemplateBundle\Auth\Controller;

use VanDerSangen\ProjectTemplateBundle\Auth\Enum\TwoFactorMethodType;
use VanDerSangen\ProjectTemplateBundle\Auth\Exception\InvalidTwoFactorActionException;
use VanDerSangen\ProjectTemplateBundle\Auth\Exception\InvalidTwoFactorCodeException;
use VanDerSangen\ProjectTemplateBundle\Auth\Exception\NoEmailTwoFactorMethodException;
use VanDerSangen\ProjectTemplateBundle\Auth\Exception\NoTwoFactorEmailAddressException;
use VanDerSangen\ProjectTemplateBundle\Auth\Exception\TooManyTwoFactorAttemptsException;
use VanDerSangen\ProjectTemplateBundle\Auth\Exception\TooManyTwoFactorCodesException;
use VanDerSangen\ProjectTemplateBundle\Auth\Exception\TwoFactorAlreadyEnabledException;
use VanDerSangen\ProjectTemplateBundle\Auth\Exception\TwoFactorCodeNotSentException;
use VanDerSangen\ProjectTemplateBundle\Auth\Exception\TwoFactorCodeResendTooSoonException;
use VanDerSangen\ProjectTemplateBundle\Auth\Exception\TwoFactorMethodNotAllowedException;
use VanDerSangen\ProjectTemplateBundle\Auth\Exception\TwoFactorNotAvailableException;
use VanDerSangen\ProjectTemplateBundle\Auth\Exception\TwoFactorNotEnabledException;
use VanDerSangen\ProjectTemplateBundle\Auth\Exception\TwoFactorSetupNotStartedException;
use VanDerSangen\ProjectTemplateBundle\Auth\Service\TwoFactorConfirmationService;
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
 * the user can produce a valid code before two-factor is switched on and the one-time backup codes are returned.
 * confirm/start and confirm hand out a proof that the user confirmed an action with the second factor, which the
 * project checks with TwoFactorConfirmationService::assertConfirmed(). All routes live under the JWT-protected /api
 * firewall.
 */
class TwoFactorController extends AbstractController
{
    use TwoFactorErrorResponseTrait;

    /**
     * @param TwoFactorSetupService        $setupService        Sets up and switches off a method.
     * @param TwoFactorLoginService        $loginService        Mails a login code for the method by mail.
     * @param TwoFactorConfirmationService $confirmationService Confirms an action with the second factor.
     */
    public function __construct(
        private readonly TwoFactorSetupService $setupService,
        private readonly TwoFactorLoginService $loginService,
        private readonly TwoFactorConfirmationService $confirmationService,
    ) {
    }

    #[Route('/api/profile/2fa/status', name: 'profile_2fa_status', methods: ['GET'])]
    public function status(): JsonResponse
    {
        $user = $this->requireUser();

        if (!$user instanceof User) {
            return $this->authenticationRequiredResponse();
        }

        $setting = $this->setupService->findConfirmedSettingOf($user);

        return $this->json(['enabled' => $setting !== null, 'method' => $setting?->getMethod()->value]);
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
        } catch (TwoFactorMethodNotAllowedException) {
            return $this->methodNotAllowedResponse();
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
        } catch (TwoFactorMethodNotAllowedException) {
            return $this->methodNotAllowedResponse();
        } catch (TwoFactorAlreadyEnabledException) {
            return $this->alreadyEnabledResponse();
        } catch (
            NoTwoFactorEmailAddressException
            | TwoFactorCodeResendTooSoonException
            | TooManyTwoFactorCodesException
            | TwoFactorCodeNotSentException $exception
        ) {
            return $this->codeMailErrorResponse($exception);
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
            return $this->noEmailMethodResponse();
        } catch (
            NoTwoFactorEmailAddressException
            | TwoFactorCodeResendTooSoonException
            | TooManyTwoFactorCodesException
            | TwoFactorCodeNotSentException $exception
        ) {
            return $this->codeMailErrorResponse($exception);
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

        if ($this->setupService->findConfirmedSettingOf($user) === null) {
            return $this->json(['enabled' => false]);
        }

        $code = (string) ($this->decode($request)['code'] ?? '');

        if ($code === '') {
            return $this->json(['error' => 'Code is required'], Response::HTTP_BAD_REQUEST);
        }

        // Require a valid current code (or a backup code) to switch 2FA off, so a
        // stolen but still-authenticated session cannot silently disable it.
        try {
            $disabled = $this->setupService->disable($user, $code);
        } catch (TooManyTwoFactorAttemptsException $exception) {
            return $this->tooManyAttemptsResponse($exception);
        }

        if (!$disabled) {
            return $this->json(['error' => 'Invalid code'], Response::HTTP_BAD_REQUEST);
        }

        return $this->json(['enabled' => false]);
    }

    /**
     * Starts confirming an action: mails a code for the method by mail; with an authenticator app nothing is sent.
     *
     * @param Request $request A JSON body {"action": name}.
     *
     * @return JsonResponse {method}: the method whose code confirm() asks for, or the error.
     */
    #[Route('/api/profile/2fa/confirm/start', name: 'profile_2fa_confirm_start', methods: ['POST'])]
    public function startConfirmation(Request $request): JsonResponse
    {
        $user = $this->requireUser();

        if (!$user instanceof User) {
            return $this->authenticationRequiredResponse();
        }

        $action = $this->decode($request)['action'] ?? null;

        if (!is_string($action)) {
            return $this->invalidActionResponse();
        }

        try {
            $method = $this->confirmationService->start($user, $action);
        } catch (InvalidTwoFactorActionException) {
            return $this->invalidActionResponse();
        } catch (TwoFactorNotEnabledException) {
            return $this->notEnabledResponse();
        } catch (
            NoTwoFactorEmailAddressException
            | TwoFactorCodeResendTooSoonException
            | TooManyTwoFactorCodesException
            | TwoFactorCodeNotSentException $exception
        ) {
            return $this->codeMailErrorResponse($exception);
        }

        return $this->json(['method' => $method->value]);
    }

    /**
     * Confirms an action with a code of the method or a backup code, counted by verify_limit.
     *
     * @param Request $request A JSON body {"action": name, "code": code}.
     *
     * @return JsonResponse {confirmationToken}: the proof, valid for five minutes and accepted once; or the error.
     */
    #[Route('/api/profile/2fa/confirm', name: 'profile_2fa_confirm', methods: ['POST'])]
    public function confirmAction(Request $request): JsonResponse
    {
        $user = $this->requireUser();

        if (!$user instanceof User) {
            return $this->authenticationRequiredResponse();
        }

        $body = $this->decode($request);
        $action = $body['action'] ?? null;
        $code = (string) ($body['code'] ?? '');

        if (!is_string($action)) {
            return $this->invalidActionResponse();
        }

        if ($code === '') {
            return $this->json(['error' => 'Code is required'], Response::HTTP_BAD_REQUEST);
        }

        try {
            $confirmationToken = $this->confirmationService->confirm($user, $action, $code);
        } catch (InvalidTwoFactorActionException) {
            return $this->invalidActionResponse();
        } catch (TwoFactorNotEnabledException) {
            return $this->notEnabledResponse();
        } catch (TooManyTwoFactorAttemptsException $exception) {
            return $this->tooManyAttemptsResponse($exception);
        } catch (InvalidTwoFactorCodeException) {
            return $this->json(['error' => 'Invalid code'], Response::HTTP_BAD_REQUEST);
        }

        return $this->json(['confirmationToken' => $confirmationToken]);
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

    private function invalidActionResponse(): JsonResponse
    {
        return $this->json(['error' => 'A valid action is required'], Response::HTTP_BAD_REQUEST);
    }

    private function authenticationRequiredResponse(): JsonResponse
    {
        return $this->json(['error' => 'Authentication required'], Response::HTTP_UNAUTHORIZED);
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
