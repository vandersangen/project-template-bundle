<?php

declare(strict_types=1);

namespace VanDerSangen\ProjectTemplateBundle\Auth\EventListener;

use Lexik\Bundle\JWTAuthenticationBundle\Services\JWTTokenManagerInterface;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use VanDerSangen\ProjectTemplateBundle\Auth\Enum\TwoFactorMode;
use VanDerSangen\ProjectTemplateBundle\Auth\Exception\UnknownTwoFactorUserTypeException;
use VanDerSangen\ProjectTemplateBundle\Auth\Service\TwoFactorPolicyService;
use VanDerSangen\ProjectTemplateBundle\Auth\Service\TwoFactorSetupService;
use VanDerSangen\ProjectTemplateBundle\Auth\TwoFactorSubject;

/**
 * Hands a fresh token back on every request signed in with a JWT, except to an account whose user type requires
 * two-factor and that has no confirmed method (after a disable or a reset): its current token simply runs out, and
 * the next login sets a method up first.
 */
#[AsEventListener(event: KernelEvents::RESPONSE, priority: 0)]
class JwtRefreshListener
{
    /**
     * @param JWTTokenManagerInterface $jwtManager    Issues the new token.
     * @param TokenStorageInterface    $tokenStorage  Holds the signed-in account.
     * @param TwoFactorPolicyService   $policyService The two-factor mode of the account's user type.
     * @param TwoFactorSetupService    $setupService  Finds the account's confirmed method.
     */
    public function __construct(
        private readonly JWTTokenManagerInterface $jwtManager,
        private readonly TokenStorageInterface $tokenStorage,
        private readonly TwoFactorPolicyService $policyService,
        private readonly TwoFactorSetupService $setupService,
    ) {
    }

    public function __invoke(ResponseEvent $event): void
    {
        $request = $event->getRequest();
        $response = $event->getResponse();

        // Only process if user is authenticated and we have a JWT token
        $token = $this->tokenStorage->getToken();
        if (!$token || !$token->getUser()) {
            return;
        }

        // Skip for login/register endpoints (they already return a token in the body)
        if (str_contains($request->getPathInfo(), '/api/auth/login') ||
            str_contains($request->getPathInfo(), '/api/auth/register')) {
            return;
        }

        // Check if this request was authenticated with JWT
        $originalPayload = $request->attributes->get('_jwt_payload');
        if (!$originalPayload) {
            return;
        }

        $user = $token->getUser();

        if ($user instanceof TwoFactorSubject && $this->lacksRequiredTwoFactor($user)) {
            return;
        }

        // Generate a new token with refreshed timestamp
        $newToken = $this->jwtManager->create($user);

        // Add the refreshed token to response headers
        $response->headers->set('X-Auth-Token', $newToken);
    }

    /**
     * @param TwoFactorSubject $subject The signed-in account.
     *
     * @return bool Whether the account's user type requires two-factor and the account has no confirmed method; an
     *              unknown user type counts as lacking it, as its login is refused too.
     */
    private function lacksRequiredTwoFactor(TwoFactorSubject $subject): bool
    {
        try {
            $mode = $this->policyService->modeFor($subject);
        } catch (UnknownTwoFactorUserTypeException) {
            return true;
        }

        return $mode === TwoFactorMode::REQUIRED && $this->setupService->findConfirmedSettingOf($subject) === null;
    }
}
