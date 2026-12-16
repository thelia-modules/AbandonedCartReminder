<?php

declare(strict_types=1);

namespace AbandonedCartReminder\Tests\Integration\Command;

use AbandonedCartReminder\AbandonedCartReminder;
use AbandonedCartReminder\Command\RemindAbandonedCartsCommand;
use AbandonedCartReminder\Domain\Service\AbandonedCartDetector;
use AbandonedCartReminder\Domain\Service\AbandonedCartTracker;
use AbandonedCartReminder\Domain\Service\CartRecoveryLink;
use AbandonedCartReminder\Domain\Service\ReminderConfiguration;
use AbandonedCartReminder\Domain\Service\ReminderConsent;
use AbandonedCartReminder\Domain\Service\ReminderMailer;
use AbandonedCartReminder\Domain\Service\ReminderPrerequisites;
use AbandonedCartReminder\Domain\Service\ReminderRun;
use AbandonedCartReminder\Domain\Service\ReminderScheduler;
use AbandonedCartReminder\Model\AbandonedCart;
use AbandonedCartReminder\Tests\Support\RecordingMailer;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\LockInterface;
use Symfony\Component\Lock\Store\FlockStore;
use Symfony\Component\Lock\Store\SemaphoreStore;
use Symfony\Component\Scheduler\Attribute\AsPeriodicTask;
use Thelia\Model\ConfigQuery;
use Thelia\Test\IntegrationTestCase;

final class RemindAbandonedCartsCommandTest extends IntegrationTestCase
{
    private const string FREQUENCY_VARIABLE = 'ABANDONED_CART_REMINDER_FREQUENCY';

    private RecordingMailer $mailer;
    private CommandTester $tester;

    protected function setUp(): void
    {
        parent::setUp();

        ConfigQuery::write('one_domain_foreach_lang', '0');
        ConfigQuery::write('url_site', 'https://shop.test');
        AbandonedCartReminder::setConfigValue(AbandonedCartReminder::FIRST_REMINDER_DELAY_IN_HOURS, '4');
        AbandonedCartReminder::setConfigValue(AbandonedCartReminder::SECOND_REMINDER_DELAY_IN_HOURS, '24');
        AbandonedCartReminder::setConfigValue(AbandonedCartReminder::THIRD_REMINDER_DELAY_IN_HOURS, '72');

        $this->mailer = new RecordingMailer();
        $configuration = new ReminderConfiguration();

        $command = new RemindAbandonedCartsCommand(
            new ReminderRun(
                new AbandonedCartDetector(),
                new AbandonedCartTracker(new ReminderConsent()),
                new ReminderScheduler($configuration),
                new ReminderMailer($this->mailer, $configuration, new CartRecoveryLink('test-secret', $configuration), new ReminderConsent('test-secret')),
                $configuration,
            ),
            new ReminderPrerequisites($configuration),
        );
        $command->setContainer(self::getContainer());

        $this->tester = new CommandTester($command);
    }

    public function testARunWhileAnotherOneHoldsTheLockSendsNothing(): void
    {
        $tracked = $this->trackedDueCart();

        // Lock name = command name (LockableTrait); same store the trait picks, flock when semaphores are unsupported.
        $otherRun = $this->otherRunLock();
        self::assertTrue($otherRun->acquire());

        try {
            $exitCode = $this->tester->execute([]);
        } finally {
            $otherRun->release();
        }

        self::assertSame(Command::SUCCESS, $exitCode);
        self::assertSame([], $this->mailer->customerMessages);
        $tracked->reload();
        self::assertSame(0, $tracked->getRemindersSent());
    }

    public function testARunAfterTheLockIsReleasedSendsTheDueReminder(): void
    {
        $tracked = $this->trackedDueCart();

        $otherRun = $this->otherRunLock();
        self::assertTrue($otherRun->acquire());

        try {
            $this->tester->execute([]);
        } finally {
            $otherRun->release();
        }

        self::assertSame([], $this->mailer->customerMessages);

        self::assertSame(Command::SUCCESS, $this->tester->execute([]));
        self::assertCount(1, $this->mailer->customerMessages);
        $tracked->reload();
        self::assertSame(1, $tracked->getRemindersSent());
    }

    public function testADryRunWhileAnotherOneHoldsTheLockRunsAndSendsNothing(): void
    {
        $tracked = $this->trackedDueCart();

        $otherRun = $this->otherRunLock();
        self::assertTrue($otherRun->acquire());

        try {
            $exitCode = $this->tester->execute(['--dry-run' => true]);
        } finally {
            $otherRun->release();
        }

        self::assertSame(Command::SUCCESS, $exitCode);
        self::assertSame([], $this->mailer->customerMessages);
        $tracked->reload();
        self::assertSame(0, $tracked->getRemindersSent());
    }

    public function testTheLockIsReleasedAfterARunEvenWhenPrerequisitesFail(): void
    {
        self::assertSame(Command::SUCCESS, $this->tester->execute([]));
        self::assertSame(Command::SUCCESS, $this->tester->execute([]));
        $this->assertLockIsFree();

        ConfigQuery::write('url_site', '');
        self::assertSame(Command::FAILURE, $this->tester->execute([]));
        $this->assertLockIsFree();
        self::assertSame(Command::FAILURE, $this->tester->execute([]));
    }

    public function testTheCommandIsRegisteredAsAPeriodicTaskOnTheTheliaSchedule(): void
    {
        self::assertSame('thelia', $this->periodicTask()->schedule);
    }

    /**
     * @return iterable<string, array{?string, string}>
     */
    public static function frequencies(): iterable
    {
        yield 'variable missing' => [null, '1 hour'];
        yield 'variable empty' => ['', '1 hour'];
        yield 'variable set' => ['30 minutes', '30 minutes'];
    }

    #[DataProvider('frequencies')]
    public function testTheScheduledFrequencyFallsBackToEveryHour(?string $environmentValue, string $expectedFrequency): void
    {
        $container = new ContainerBuilder();
        $container->setParameter('abandoned_cart_reminder.default_frequency', self::getContainer()->getParameter('abandoned_cart_reminder.default_frequency'));
        $container->setParameter('frequency', $this->periodicTask()->frequency);

        $previous = [$_ENV[self::FREQUENCY_VARIABLE] ?? null, $_SERVER[self::FREQUENCY_VARIABLE] ?? null, getenv(self::FREQUENCY_VARIABLE)];
        $this->setFrequencyVariable($environmentValue, $environmentValue, $environmentValue ?? false);
        try {
            $container->compile(true);
        } finally {
            $this->setFrequencyVariable(...$previous);
        }

        self::assertSame($expectedFrequency, $container->getParameter('frequency'));
    }

    private function periodicTask(): AsPeriodicTask
    {
        $attributes = (new \ReflectionClass(RemindAbandonedCartsCommand::class))->getAttributes(AsPeriodicTask::class);
        self::assertCount(1, $attributes);

        return $attributes[0]->newInstance();
    }

    private function setFrequencyVariable(?string $env, ?string $server, string|false $process): void
    {
        if (null === $env) {
            unset($_ENV[self::FREQUENCY_VARIABLE]);
        } else {
            $_ENV[self::FREQUENCY_VARIABLE] = $env;
        }
        if (null === $server) {
            unset($_SERVER[self::FREQUENCY_VARIABLE]);
        } else {
            $_SERVER[self::FREQUENCY_VARIABLE] = $server;
        }
        putenv(false === $process ? self::FREQUENCY_VARIABLE : self::FREQUENCY_VARIABLE.'='.$process);
    }

    private function assertLockIsFree(): void
    {
        $otherRun = $this->otherRunLock();
        self::assertTrue($otherRun->acquire());
        $otherRun->release();
    }

    private function otherRunLock(): LockInterface
    {
        // Lock name = command name (LockableTrait); same store the trait picks, flock when semaphores are unsupported.
        return (new LockFactory(SemaphoreStore::isSupported() ? new SemaphoreStore() : new FlockStore()))
            ->createLock('remind:abandoned-carts');
    }

    private function trackedDueCart(): AbandonedCart
    {
        $fixtures = $this->createFixtureFactory();
        $cart = $fixtures->cart($fixtures->customer($fixtures->customerTitle()));
        $fixtures->cartItem($cart, $fixtures->product($fixtures->category(), $fixtures->taxRule(), $fixtures->currency()));
        $cart->setUpdatedAt(new \DateTime('-5 hours'));
        $cart->save($this->getPropelConnection());

        $tracked = (new AbandonedCartTracker(new ReminderConsent('test-secret')))->track($cart);
        self::assertInstanceOf(AbandonedCart::class, $tracked);

        return $tracked;
    }
}
