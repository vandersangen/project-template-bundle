<?php

declare(strict_types=1);

namespace VanDerSangen\ProjectTemplateBundle\Queue\Handler;

use DateTimeImmutable;
use RuntimeException;
use VanDerSangen\ProjectTemplateBundle\Cron\Entity\Cron;
use VanDerSangen\ProjectTemplateBundle\Cron\Repository\CronRepository;
use VanDerSangen\ProjectTemplateBundle\Cron\Service\CronScheduleResolver;
use VanDerSangen\ProjectTemplateBundle\Queue\Message\RunCronMessage;
use VanDerSangen\ProjectTemplateBundle\Queue\ProcessRunnerInterface;
use VanDerSangen\ProjectTemplateBundle\Queue\QueueJobLogContext;
use VanDerSangen\ProjectTemplateBundle\Queue\Repository\QueueJobLogRepository;
use Symfony\Component\HttpKernel\KernelInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\Process;
use Throwable;

/**
 * Runs the cron's command. What it prints goes into the message's own queue_job_logs line while it runs, about once a
 * second, so a run can be followed live (less often for large output). The ProcessRunner cuts the output past
 * project_template.queue.max_cron_output_bytes (default 1 MB), so the end (the result) always stays. A failure to
 * write the output is logged and never stops the cron.
 */
#[AsMessageHandler]
class RunCronMessageHandler implements AsyncMessageHandlerInterface
{
    public function __construct(
        private readonly CronRepository $cronRepository,
        private readonly CronScheduleResolver $cronScheduleResolver,
        private readonly KernelInterface $kernel,
        private readonly ProcessRunnerInterface $processRunner,
        private readonly QueueJobLogContext $queueJobLogContext,
        private readonly QueueJobLogRepository $queueJobLogRepository,
        private readonly LoggerInterface $logger,
        #[Autowire(param: 'project_template.queue.cron_timeout_seconds')]
        private readonly int $timeoutSeconds = 3600,
    ) {
    }

    public function __invoke(RunCronMessage $message): void
    {
        $cron = $this->cronRepository->find($message->getCronId());
        if (!$cron instanceof Cron) {
            throw new RuntimeException(sprintf('Cron with ID %d not found.', $message->getCronId()));
        }

        $commandLine = [
            \PHP_BINARY,
            $this->kernel->getProjectDir() . '/bin/console',
            $cron->getCommand(),
        ];
        $args = $cron->getCommandArguments();
        if (is_array($args)) {
            foreach ($args as $key => $value) {
                if (is_int($key)) {
                    $commandLine[] = (string) $value;
                    continue;
                }

                $commandLine[] = '--' . $key . '=' . $value;
            }
        }
        $process = new Process($commandLine);
        // A command that hangs (e.g. on a database connection that died on the way) would otherwise hold the only
        // worker for good: no other cron or message is handled until it is stopped by hand.
        $process->setTimeout($this->timeoutSeconds > 0 ? $this->timeoutSeconds : null);

        try {
            $succeeded = $this->processRunner->run($process, $this->writeOutputToTheLog(...));
        } catch (ProcessTimedOutException) {
            throw new RuntimeException(sprintf(
                'Cron command timed out: stopped after %d seconds.',
                $this->timeoutSeconds,
            ));
        }

        if (!$succeeded) {
            try {
                $errorOutput = $process->getErrorOutput();
            } catch (\Exception) {
                $errorOutput = '(output not available)';
            }
            throw new RuntimeException('Cron command failed: ' . $errorOutput);
        }

        $now = new DateTimeImmutable();
        $cron->setLastRunAt($now);
        $cron->setNextRunAt($this->cronScheduleResolver->getNextRunAt($cron, $now));
        $this->cronRepository->save($cron, true);
    }

    /**
     * Writes the output so far into the log line of the message that is being handled.
     *
     * @param string $output The output so far, already cut by the ProcessRunner.
     *
     * @return void
     */
    private function writeOutputToTheLog(string $output): void
    {
        $queueJobLog = $this->queueJobLogContext->current();

        if ($queueJobLog === null || $queueJobLog->getId() === null) {
            return;
        }

        $queueJobLog->setStdout($output);

        try {
            $this->queueJobLogRepository->saveOutputSoFar($queueJobLog->getId(), $output);
        } catch (Throwable $exception) {
            $this->logger->warning(
                'Cron output could not be written to queue_job_logs.',
                ['queueJobLogId' => $queueJobLog->getId(), 'exception' => $exception]
            );
        }
    }
}
