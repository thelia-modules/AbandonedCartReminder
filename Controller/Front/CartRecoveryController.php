<?php

declare(strict_types=1);

namespace AbandonedCartReminder\Controller\Front;

use AbandonedCartReminder\Domain\Service\CartRecovery;
use AbandonedCartReminder\Domain\Service\CartRecoveryLink;
use AbandonedCartReminder\Domain\Service\RecoveryLinkLimiter;
use AbandonedCartReminder\Model\AbandonedCart;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Exception\RouteNotFoundException;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Thelia\Core\HttpFoundation\Session\Session;
use Thelia\Tools\URL;

final class CartRecoveryController
{
    private const CART_ROUTE = 'checkout_cart';

    public function __construct(
        private readonly CartRecoveryLink $recoveryLink,
        private readonly RecoveryLinkLimiter $limiter,
        private readonly CartRecovery $cartRecovery,
        private readonly UrlGeneratorInterface $urlGenerator,
    ) {
    }

    #[Route('/back-to-cart/{token}', name: 'abandoned_cart_reminder_recover', methods: ['GET'])]
    public function recover(string $token, Request $request): RedirectResponse
    {
        if (!$this->limiter->allows($token)) {
            return $this->refuse();
        }

        $trackedCart = $this->recoveryLink->findTrackedCartForToken($token);

        if (!$trackedCart instanceof AbandonedCart) {
            return $this->refuse();
        }

        $session = $request->getSession();

        if (!$session instanceof Session || !$this->cartRecovery->recover($trackedCart, $session)) {
            return $this->refuse();
        }

        $this->recoveryLink->consume($trackedCart);

        return new RedirectResponse($this->cartUrl());
    }

    private function refuse(): RedirectResponse
    {
        return new RedirectResponse(URL::getInstance()->getBaseUrl());
    }

    private function cartUrl(): string
    {
        try {
            return $this->urlGenerator->generate(self::CART_ROUTE, [], UrlGeneratorInterface::ABSOLUTE_URL);
        } catch (RouteNotFoundException) {
            return URL::getInstance()->getBaseUrl();
        }
    }
}
