<?php

declare(strict_types=1);

namespace AbandonedCartReminder\Tests\Integration\Domain\Service;

use AbandonedCartReminder\AbandonedCartReminder;
use AbandonedCartReminder\Domain\Service\ReminderConfiguration;
use AbandonedCartReminder\Hook\Theme\CartEmailCaptureThemeHook;
use Thelia\Test\IntegrationTestCase;

final class VisitorCaptureSettingTest extends IntegrationTestCase
{
    public function testAShopThatNeverChoseKeepsAskingVisitors(): void
    {
        self::assertTrue((new ReminderConfiguration())->asksVisitorsForTheirEmail());
    }

    public function testAShopThatTurnedItOffShowsNothingOnTheCartPage(): void
    {
        AbandonedCartReminder::setConfigValue(AbandonedCartReminder::ASK_VISITORS_FOR_THEIR_EMAIL, '0');

        self::assertFalse((new ReminderConfiguration())->asksVisitorsForTheirEmail());
        self::assertSame('', $this->getService(CartEmailCaptureThemeHook::class)->render('cart.bottom', []));
    }
}
