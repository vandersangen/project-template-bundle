<?php

declare(strict_types=1);

namespace VanDerSangen\ProjectTemplateBundle\Tests\Functional\Auth;

use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Response;
use VanDerSangen\ProjectTemplateBundle\User\Service\UserService;

/**
 * A user type the project's resolver returns but the config lacks is a configuration error: it stays loud (500), but
 * a registration does not leave a user behind, so a retry after the fix does not answer that the address exists.
 */
class UnknownTwoFactorUserTypeTest extends WebTestCase
{
    public function testRegisterOfAnUnconfiguredUserTypeFailsWithoutCreatingTheUser(): void
    {
        $client = static::createClient();
        $email = sprintf('unknown-%s@example.nl', uniqid());

        $body = (string) json_encode([
            'email' => $email,
            'password' => 'SecurePassword123!',
            'firstName' => 'Unknown',
            'lastName' => 'Type',
        ]);

        $client->request('POST', '/api/auth/register', [], [], ['CONTENT_TYPE' => 'application/json'], $body);

        self::assertResponseStatusCodeSame(Response::HTTP_INTERNAL_SERVER_ERROR);

        $userService = static::getContainer()->get(UserService::class);
        self::assertNull($userService->findByEmail($email));
    }
}
