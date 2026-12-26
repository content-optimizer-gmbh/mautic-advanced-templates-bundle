<?php

declare(strict_types=1);

namespace MauticPlugin\MauticAdvancedTemplatesBundle\Helper;

use MauticPlugin\MauticAdvancedTemplatesBundle\Event\TemplateVariablesEvent;
use Psr\EventDispatcher\EventDispatcherInterface;

/** Asks other plugins for more variables. */
class TemplateVariables
{
    public function __construct(private EventDispatcherInterface $dispatcher)
    {
    }

    /**
     * @param array<string, mixed> $variables
     *
     * @return array<string, mixed>
     */
    public function extend(array $variables, string $template, mixed $contactId, mixed $source = []): array
    {
        if (!TemplateProcessor::hasTwigBlock($template)) {
            return $variables;
        }
        $event = new TemplateVariablesEvent($variables, $template, $contactId ? (int) $contactId : null, is_array($source) ? $source : []);
        $this->dispatcher->dispatch($event);

        return $event->all();
    }
}
