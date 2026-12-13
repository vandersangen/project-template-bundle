<?php

declare(strict_types=1);

namespace VanDerSangen\ProjectTemplateBundle\Tests\Unit\Auth;

use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use VanDerSangen\ProjectTemplateBundle\Auth\Controller\AuthController;
use VanDerSangen\ProjectTemplateBundle\Auth\Exception\NoTwoFactorMethodAvailableException;
use VanDerSangen\ProjectTemplateBundle\Auth\Service\AuthService;

/**
 * A login or registration whose user type requires two-factor, but for which no method can be offered, answers 409
 * with a clear error instead of a setup step with no methods.
 */
class AuthControllerNoTwoFactorMethodTest extends TestCase
{
    public function testLoginAnswers409(): void
    {
        $authService = $this->createMock(AuthService::class);
        $authService->method('login')->willThrowException(new NoTwoFactorMethodAvailableException());

        $response = $this->controller($authService)->login($this->request(['email' => 'a@b.nl', 'password' => 'x']));

        $this->assertNoMethodResponse($response);
    }

    public function testRegisterAnswers409(): void
    {
        $authService = $this->createMock(AuthService::class);
        $authService->method('register')->willThrowException(new NoTwoFactorMethodAvailableException());

        $response = $this->controller($authService)->register($this->request([
            'email' => 'a@b.nl',
            'password' => 'x',
            'firstName' => 'A',
            'lastName' => 'B',
        ]));

        $this->assertNoMethodResponse($response);
    }

    private function assertNoMethodResponse(Response $response): void
    {
        $this->assertSame(Response::HTTP_CONFLICT, $response->getStatusCode());
        $this->assertSame(
            ['error' => 'No two-factor method is available for this account'],
            json_decode((string) $response->getContent(), true),
        );
    }

    private function controller(AuthService $authService): AuthController
    {
        $controller = new AuthController($authService);
        $controller->setContainer(new Container());

        return $controller;
    }

    /**
     * @param array<string, string> $body The JSON body.
     */
    private function request(array $body): Request
    {
        return new Request(content: (string) json_encode($body));
    }
}
