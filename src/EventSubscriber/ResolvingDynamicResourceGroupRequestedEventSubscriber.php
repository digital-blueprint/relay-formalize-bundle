<?php

declare(strict_types=1);

namespace Dbp\Relay\FormalizeBundle\EventSubscriber;

use Dbp\Relay\AuthorizationBundle\Event\ResolvingDynamicResourceGroupRequestedEvent;
use Dbp\Relay\FormalizeBundle\Authorization\AuthorizationService;
use Dbp\Relay\FormalizeBundle\Service\FormalizeService;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

readonly class ResolvingDynamicResourceGroupRequestedEventSubscriber implements EventSubscriberInterface
{
    public static function getSubscribedEvents(): array
    {
        return [
            ResolvingDynamicResourceGroupRequestedEvent::class => 'onResolvingDynamicResourceGroupRequested',
        ];
    }

    public function __construct(
        protected FormalizeService $formalizeService,
    ) {
    }

    public function onResolvingDynamicResourceGroupRequested(ResolvingDynamicResourceGroupRequestedEvent $event): void
    {
        // --------------------------------------------------------------------------------------------------------
        // dynamic submission group represents the submitted (!) submissions for a form identifier (= dynamic resource group identifier)
        if ($formIdentifiersToGetSubmissionIdentifiersFor =
            $event->getRequestedDynamicResourceGroupIdentifiers(
                AuthorizationService::SUBMISSION_RESOURCE_CLASS
            )
        ) {
            $formIdentifierToSubmissionIdentifiersMap =
                $this->formalizeService->getFormIdentifierToSubmittedSubmissionIdentifiersMap(
                    $formIdentifiersToGetSubmissionIdentifiersFor
                );
            foreach ($formIdentifiersToGetSubmissionIdentifiersFor as $formIdentifier) {
                $event->setMemberResourceIdentifiers(
                    AuthorizationService::SUBMISSION_RESOURCE_CLASS,
                    $formIdentifier,
                    $formIdentifierToSubmissionIdentifiersMap[$formIdentifier] ?? []
                );
            }
        }

        // --------------------------------------------------------------------------------------------------------
        // dynamic form group represents the forms with the given frontend key (= dynamic resource group identifier)
        if ($frontendKeysToGetFormIdentifiersFor =
            $event->getRequestedDynamicResourceGroupIdentifiers(
                AuthorizationService::FORM_RESOURCE_CLASS
            )
        ) {
            $frontendKeyToFormIdentifiersMap =
                $this->formalizeService->getFrontendKeyToFormIdentifiersMap(
                    $frontendKeysToGetFormIdentifiersFor
                );
            foreach ($frontendKeysToGetFormIdentifiersFor as $frontendKey) {
                $event->setMemberResourceIdentifiers(
                    AuthorizationService::FORM_RESOURCE_CLASS,
                    $frontendKey,
                    $frontendKeyToFormIdentifiersMap[$frontendKey] ?? []
                );
            }
        }
    }
}
