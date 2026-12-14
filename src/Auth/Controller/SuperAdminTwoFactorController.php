<?php

declare(strict_types=1);

namespace VanDerSangen\ProjectTemplateBundle\Auth\Controller;

use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use VanDerSangen\ProjectTemplateBundle\Auth\Enum\TwoFactorOwnerType;
use VanDerSangen\ProjectTemplateBundle\Auth\Service\TwoFactorResetService;
use VanDerSangen\ProjectTemplateBundle\Auth\Service\TwoFactorSubjectService;
use VanDerSangen\ProjectTemplateBundle\Auth\TwoFactorSubject;
use VanDerSangen\ProjectTemplateBundle\SuperAdmin\Entity\SuperAdminUser;

/**
 * Two-factor for a super admin: resetting an account that lost its second factor.
 *
 * Like the other routes under /api/super-admin, it needs a stateless firewall of the project on ^/api/super-admin,
 * before the ^/api one, whose user has ROLE_SUPER_ADMIN (docs/two-factor.md, docs/feature-flags.md).
 */
#[Route('/api/super-admin/two-factor', name: 'super_admin_two_factor_')]
#[IsGranted('ROLE_SUPER_ADMIN')]
final class SuperAdminTwoFactorController extends AbstractController
{
    /**
     * @param TwoFactorSubjectService $subjectService Finds the account by its email address.
     * @param TwoFactorResetService   $resetService   Removes the setting and the codes.
     */
    public function __construct(
        private readonly TwoFactorSubjectService $subjectService,
        private readonly TwoFactorResetService $resetService,
    ) {
    }

    /**
     * Switches two-factor off for a user or another super admin, without a code: the setting (confirmed or not) with
     * its backup codes, and every code sent by mail. A super admin cannot reset their own, so a stolen session of a
     * super admin cannot switch off the second factor it would be asked for at the next login.
     *
     * @param Request $request A JSON body {"ownerType": "user"|"super_admin", "identifier": email address}.
     *
     * @return JsonResponse 204 when reset; 400 for an invalid body, 403 for the caller's own account, 404 for an
     *                      unknown account.
     */
    #[Route('/reset', name: 'reset', methods: ['POST'])]
    public function resetTwoFactor(Request $request): JsonResponse
    {
        $body = $this->decode($request);
        $ownerType = is_string($body['ownerType'] ?? null) ? TwoFactorOwnerType::tryFrom($body['ownerType']) : null;
        $identifier = $body['identifier'] ?? null;

        if ($ownerType === null || !is_string($identifier) || $identifier === '') {
            return $this->json(
                ['error' => 'ownerType (user or super_admin) and identifier are required'],
                Response::HTTP_BAD_REQUEST,
            );
        }

        $subject = $this->subjectService->findSubjectByEmail($ownerType, $identifier);

        if ($subject === null) {
            return $this->json(['error' => 'No account found'], Response::HTTP_NOT_FOUND);
        }

        if ($this->isTheCaller($subject)) {
            return $this->json(
                ['error' => 'A super admin cannot reset their own two-factor authentication here'],
                Response::HTTP_FORBIDDEN,
            );
        }

        $this->resetService->resetTwoFactorOf($subject);

        return new JsonResponse(null, Response::HTTP_NO_CONTENT);
    }

    /**
     * @param TwoFactorSubject $subject The account to reset.
     *
     * @return bool Whether the account is the super admin who is signed in.
     */
    private function isTheCaller(TwoFactorSubject $subject): bool
    {
        $caller = $this->getUser();

        return $caller instanceof SuperAdminUser
            && $subject instanceof SuperAdminUser
            && $caller->getId() === $subject->getId();
    }

    /**
     * @param Request $request The request.
     *
     * @return array<string, mixed> The JSON body, or an empty array when it is no JSON object.
     */
    private function decode(Request $request): array
    {
        $data = json_decode($request->getContent(), true);

        return is_array($data) ? $data : [];
    }
}
