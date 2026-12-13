<?php

declare(strict_types=1);

namespace VanDerSangen\ProjectTemplateBundle\Auth\Controller;

use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use VanDerSangen\ProjectTemplateBundle\Auth\Exception\NoTwoFactorEmailAddressException;
use VanDerSangen\ProjectTemplateBundle\Auth\Exception\TooManyTwoFactorAttemptsException;
use VanDerSangen\ProjectTemplateBundle\Auth\Exception\TooManyTwoFactorCodesException;
use VanDerSangen\ProjectTemplateBundle\Auth\Exception\TwoFactorCodeNotSentException;
use VanDerSangen\ProjectTemplateBundle\Auth\Exception\TwoFactorCodeResendTooSoonException;

/**
 * The error answers of the two-factor routes, shared by AuthController and TwoFactorController so a status or a
 * message is changed in one place. For a controller that extends AbstractController.
 */
trait TwoFactorErrorResponseTrait
{
    private function notAvailableResponse(): JsonResponse
    {
        return $this->json(
            ['error' => 'Two-factor authentication is not available for this account'],
            Response::HTTP_FORBIDDEN,
        );
    }

    private function methodNotAllowedResponse(): JsonResponse
    {
        return $this->json(
            ['error' => 'This two-factor method is not available for this account'],
            Response::HTTP_FORBIDDEN,
        );
    }

    private function alreadyEnabledResponse(): JsonResponse
    {
        return $this->json(['error' => 'Two-factor authentication is already enabled'], Response::HTTP_CONFLICT);
    }

    private function notEnabledResponse(): JsonResponse
    {
        return $this->json(['error' => 'Two-factor authentication is not enabled'], Response::HTTP_CONFLICT);
    }

    private function noMethodAvailableResponse(): JsonResponse
    {
        return $this->json(
            ['error' => 'No two-factor method is available for this account'],
            Response::HTTP_CONFLICT,
        );
    }

    private function noEmailMethodResponse(): JsonResponse
    {
        return $this->json(['error' => 'Two-factor by mail is not enabled'], Response::HTTP_CONFLICT);
    }

    /**
     * Answers a code by mail that was not sent: no address (422), too soon or too many (429 with Retry-After), or a
     * mail that could not go out (503).
     *
     * @return JsonResponse The error answer.
     */
    private function codeMailErrorResponse(
        NoTwoFactorEmailAddressException
        | TwoFactorCodeResendTooSoonException
        | TooManyTwoFactorCodesException
        | TwoFactorCodeNotSentException $exception,
    ): JsonResponse {
        return match (true) {
            $exception instanceof NoTwoFactorEmailAddressException => $this->noEmailAddressResponse(),
            $exception instanceof TwoFactorCodeNotSentException => $this->codeNotSentResponse(),
            default => $this->retryLaterResponse($exception->retryAfterSeconds),
        };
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

    /**
     * @param TooManyTwoFactorAttemptsException $exception The refused attempt, with the wait.
     */
    private function tooManyAttemptsResponse(TooManyTwoFactorAttemptsException $exception): JsonResponse
    {
        return $this->json(
            ['error' => 'Too many attempts, try again later', 'retryAfter' => $exception->retryAfterSeconds],
            Response::HTTP_TOO_MANY_REQUESTS,
            ['Retry-After' => (string) $exception->retryAfterSeconds],
        );
    }

    private function codeNotSentResponse(): JsonResponse
    {
        return $this->json(
            ['error' => 'The code could not be mailed, try again later'],
            Response::HTTP_SERVICE_UNAVAILABLE,
        );
    }
}
