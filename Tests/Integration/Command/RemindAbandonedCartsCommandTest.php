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
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\LockInterface;
use Symfony\Component\Lock\Store\FlockStore;
use Symfony\Component\Lock\Store\SemaphoreStore;
use Symfony\Component\Scheduler\Attribute\AsPeriodicTask;
use Thelia\Model\ConfigQuery;
use Thelia\Test\IntegrationTestCase;

final class RemindAbandonedCartsCommandTest extends IntegrationTestCase
{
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

    public function testTheCommandIsRegisteredAsAPeriodicTaskOnTheTheliaScheduleWithAnEnvironmentFrequency(): void
    {
        $attributes = (new \ReflectionClass(RemindAbandonedCartsCommand::class))->getAttributes(AsPeriodicTask::class);

        self::assertCount(1, $attributes);
        $task = $attributes[0]->newInstance();
        self::assertSame('%env(ABANDONED_CART_REMINDER_FREQUENCY)%', $task->frequency);
        self::assertSame('thelia', $task->schedule);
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
