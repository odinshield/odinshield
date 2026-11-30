<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 André Gommlich, www.odinshield.net
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace App\EventListener;

use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\FlashBagAwareSessionInterface;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * #260: someone deleted the record while another user had its edit form open. `#[MapEntity]`
 * then throws a 404 before the controller runs, and the user lands on an error page that does
 * not say what happened. On the edit routes of the entities that can be deleted at all, turn
 * that 404 into a redirect to the list with a warning instead.
 *
 * Only these routes: there the 404 can only come from the entity lookup. Show and modal routes
 * keep the 404 — a modal answers into a turbo-frame, where a redirect to a list does not fit.
 */
#[AsEventListener]
final readonly class DeletedRecordEditListener
{
    /**
     * Edit route → list route.
     */
    public const array EDIT_ROUTES = [
        'app_vulnerability_edit' => 'app_vulnerability_index',
        'app_user_group_edit' => 'app_user_group_index',
    ];

    public const string FLASH = 'common.record_deleted';

    public function __construct(
        private UrlGeneratorInterface $urlGenerator,
    ) {
    }

    public function __invoke(ExceptionEvent $event): void
    {
        if (!$event->getThrowable() instanceof NotFoundHttpException) {
            return;
        }

        $request = $event->getRequest();
        $listRoute = self::EDIT_ROUTES[$request->attributes->getString('_route')] ?? null;
        if (null === $listRoute || !$request->hasSession()) {
            return;
        }

        $session = $request->getSession();
        if ($session instanceof FlashBagAwareSessionInterface) {
            $session->getFlashBag()->add('warning', self::FLASH);
        }

        $event->setResponse(new RedirectResponse(
            $this->urlGenerator->generate($listRoute),
            Response::HTTP_SEE_OTHER,
        ));
    }
}
