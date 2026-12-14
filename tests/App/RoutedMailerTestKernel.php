<?php

declare(strict_types=1);

namespace VanDerSangen\ProjectTemplateBundle\Tests\App;

use Symfony\Component\Config\Loader\LoaderInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\Mailer\Messenger\SendEmailMessage;

/**
 * The test app as a project that queues its mail: the common recipe line routes SendEmailMessage to an async
 * transport, so MailerInterface::send() only puts the mail on the queue.
 */
class RoutedMailerTestKernel extends TestKernel
{
    public function registerContainerConfiguration(LoaderInterface $loader): void
    {
        parent::registerContainerConfiguration($loader);

        $loader->load(static function (ContainerBuilder $container): void {
            $container->loadFromExtension('framework', [
                'messenger' => [
                    'transports' => ['async' => 'in-memory://'],
                    'routing' => [SendEmailMessage::class => 'async'],
                ],
            ]);
        });
    }

    public function getCacheDir(): string
    {
        return parent::getCacheDir() . '/routed_mailer';
    }

    public function getBuildDir(): string
    {
        return parent::getBuildDir() . '/routed_mailer';
    }
}
