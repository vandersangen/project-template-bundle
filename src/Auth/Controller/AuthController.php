<?php

declare(strict_types=1);

namespace VanDerSangen\ProjectTemplateBundle\Auth\Controller;

use VanDerSangen\ProjectTemplateBundle\Auth\Enum\TwoFactorMethodType;
use VanDerSangen\ProjectTemplateBundle\Auth\Exception\InvalidTwoFactorChallengeException;
use VanDerSangen\ProjectTemplateBundle\Auth\Exception\InvalidTwoFactorCodeException;
use VanDerSangen\ProjectTemplateBundle\Auth\Exception\NoEmailTwoFactorMethodException;
use VanDerSangen\ProjectTemplateBundle\Auth\Exception\NoTwoFactorEmailAddressException;
use VanDerSangen\ProjectTemplateBundle\Auth\Exception\TooManyTwoFactorCodesException;
use VanDerSangen\ProjectTemplateBundle\Auth\Exception\TwoFactorAlreadyEnabledException;
use VanDerSangen\ProjectTemplateBundle\Auth\Exception\TwoFactorCodeNotSentException;
use VanDerSangen\ProjectTemplateBundle\Auth\Exception\TwoFactorCodeResendTooSoonException;
use VanDerSangen\ProjectTemplateBundle\Auth\Exception\TwoFactorNotAvailableException;
use VanDerSangen\ProjectTemplateBundle\Auth\Exception\TwoFactorSetupNotStartedException;
use VanDerSangen\ProjectTemplateBundle\Auth\Service\AuthService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

class AuthController extends AbstractController
{
    public function __construct(
        private readonly AuthService $authService
    ) {
    }

    #[Route('/api/auth/login', name: 'auth_login', methods: ['POST'])]
    public function login(Request $request): JsonResponse
    {
        $data = json_decode($request->getContent(), true);

        $email = $data['email'] ?? '';
        $password = $data['password'] ?? '';

        if (empty($email) || empty($password)) {
            return $this->json(['error' => 'Email and password are required'], 400);
        }

        try {
            $result = $this->authService->login($email, $password);
        } catch (NoTwoFactorEmailAddressException) {
            return $this->noEmailAddressResponse();
        } catch (TooManyTwoFactorCodesException $exception) {
            return $this->retryLaterResponse($exception->retryAfterSeconds);
        } catch (TwoFactorCodeNotSentException) {
            return $this->codeNotSentResponse();
        }

        if (!$result) {
            return $this->json(['error' => 'Invalid credentials'], 401);
        }

        return $this->json($result);
    }

    #[Route('/api/auth/2fa/verify', name: 'auth_2fa_verify', methods: ['POST'])]
    public function verifyTwoFactor(Request $request): JsonResponse
    {
        $data = json_decode($request->getContent(), true);

        $challenge = $data['challenge'] ?? '';
        $code = $data['code'] ?? '';

        if (empty($challenge) || empty($code)) {
            return $this->json(['error' => 'Challenge and code are required'], 400);
        }

        $result = $this->authService->verifyTwoFactor($challenge, (string) $code);

        if (!$result) {
            return $this->json(['error' => 'Invalid or expired code'], 401);
        }

        return $this->json($result);
    }

    #[Route('/api/auth/2fa/resend', name: 'auth_2fa_resend', methods: ['POST'])]
    public function resendTwoFactorCode(Request $request): Response
    {
        $challenge = (string) ($this->decode($request)['challenge'] ?? '');

        if ($challenge === '') {
            return $this->json(['error' => 'Challenge is required'], Response::HTTP_BAD_REQUEST);
        }

        try {
            $this->authService->resendTwoFactorCode($challenge);
        } catch (InvalidTwoFactorChallengeException) {
            return $this->invalidChallengeResponse();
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

    #[Route('/api/auth/2fa/setup', name: 'auth_2fa_setup', methods: ['POST'])]
    public function startTwoFactorSetup(Request $request): JsonResponse
    {
        $data = $this->decode($request);
        $challenge = (string) ($data['challenge'] ?? '');

        if ($challenge === '') {
            return $this->json(['error' => 'Challenge is required'], Response::HTTP_BAD_REQUEST);
        }

        $method = TwoFactorMethodType::tryFrom((string) ($data['method'] ?? ''));

        if ($method === null) {
            return $this->json(['error' => 'Method must be totp or email'], Response::HTTP_BAD_REQUEST);
        }

        try {
            $start = $this->authService->startTwoFactorSetup($challenge, $method);
        } catch (InvalidTwoFactorChallengeException) {
            return $this->invalidChallengeResponse();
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

        if ($start->secret === null) {
            return $this->json(['method' => $start->method->value]);
        }

        return $this->json([
            'method' => $start->method->value,
            'secret' => $start->secret,
            'otpauthUri' => $start->otpauthUri,
        ]);
    }

    #[Route('/api/auth/2fa/setup/confirm', name: 'auth_2fa_setup_confirm', methods: ['POST'])]
    public function confirmTwoFactorSetup(Request $request): JsonResponse
    {
        $data = $this->decode($request);
        $challenge = (string) ($data['challenge'] ?? '');
        $code = (string) ($data['code'] ?? '');

        if ($challenge === '' || $code === '') {
            return $this->json(['error' => 'Challenge and code are required'], Response::HTTP_BAD_REQUEST);
        }

        try {
            $result = $this->authService->confirmTwoFactorSetup($challenge, $code);
        } catch (InvalidTwoFactorChallengeException) {
            return $this->invalidChallengeResponse();
        } catch (InvalidTwoFactorCodeException) {
            return $this->json(['error' => 'Invalid or expired code'], Response::HTTP_UNAUTHORIZED);
        } catch (TwoFactorSetupNotStartedException) {
            return $this->json(['error' => 'Start setup before confirming'], Response::HTTP_BAD_REQUEST);
        } catch (TwoFactorAlreadyEnabledException) {
            return $this->alreadyEnabledResponse();
        }

        if ($result === null) {
            return $this->invalidChallengeResponse();
        }

        // Backup codes are returned exactly once; the plaintext is never stored.
        return $this->json($result);
    }

    #[Route('/api/auth/register', name: 'auth_register', methods: ['POST'])]
    public function register(Request $request): JsonResponse
    {
        $data = json_decode($request->getContent(), true);

        $email = $data['email'] ?? '';
        $password = $data['password'] ?? '';
        $firstName = $data['firstName'] ?? '';
        $lastName = $data['lastName'] ?? '';

        if (empty($email) || empty($password) || empty($firstName) || empty($lastName)) {
            return $this->json(['error' => 'All fields are required'], 400);
        }

        $result = $this->authService->register($email, $password, $firstName, $lastName);

        if (!$result) {
            return $this->json(['error' => 'Email already exists'], 409);
        }

        return $this->json($result, 201);
    }

    #[Route('/api/auth/forgot-password', name: 'auth_forgot_password', methods: ['POST'])]
    public function forgotPassword(Request $request): JsonResponse
    {
        $data = json_decode($request->getContent(), true);
        $email = $data['email'] ?? '';

        if (empty($email)) {
            return $this->json(['error' => 'Email is required'], 400);
        }

        $this->authService->forgotPassword($email);

        return $this->json(['message' => 'If the email exists, a reset link has been sent']);
    }

    #[Route('/api/auth/reset-password', name: 'auth_reset_password', methods: ['POST'])]
    public function resetPassword(Request $request): JsonResponse
    {
        $data = json_decode($request->getContent(), true);
        $token = $data['token'] ?? '';
        $password = $data['password'] ?? '';

        if (empty($token) || empty($password)) {
            return $this->json(['error' => 'Token and password are required'], 400);
        }

        $success = $this->authService->resetPassword($token, $password);

        if (!$success) {
            return $this->json(['error' => 'Invalid or expired token'], 400);
        }

        return $this->json(['message' => 'Password has been reset successfully']);
    }

    private function invalidChallengeResponse(): JsonResponse
    {
        return $this->json(['error' => 'Invalid or expired challenge'], Response::HTTP_UNAUTHORIZED);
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

    /**
     * @return array<string, mixed>
     */
    private function decode(Request $request): array
    {
        $data = json_decode($request->getContent(), true);

        return is_array($data) ? $data : [];
    }
}
