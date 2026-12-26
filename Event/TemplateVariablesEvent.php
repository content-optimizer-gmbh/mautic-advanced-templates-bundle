<?php

declare(strict_types=1);

namespace MauticPlugin\MauticAdvancedTemplatesBundle\Event;

use Symfony\Contracts\EventDispatcher\Event;

/**
 * Other plugins add their own variables for the Twig blocks of a mail, a page or dynamic content. Dispatched by class name,
 * and only when there is a Twig block at all.
 */
final class TemplateVariablesEvent extends Event
{
    /**
     * @param array<string, mixed>  $variables what the templates get so far
     * @param string                $template  subject and content, to look for the names a listener offers
     * @param array<int|string, mixed> $source where it is shown, such as ['campaign.event', 12] or ['page', 3]
     */
    public function __construct(
        private array $variables,
        public readonly string $template,
        public readonly ?int $contactId,
        public readonly array $source = [],
    ) {
    }

    /** Spares a listener its queries. A segment send asks once per recipient. */
    public function uses(string $name): bool
    {
        return 1 === preg_match('/\b'.preg_quote($name, '/').'\b/', $this->template);
    }

    /** Scalars and arrays only, the sandbox blocks objects. */
    public function add(string $name, array|string|int|float|bool|null $value): void
    {
        if (array_key_exists($name, $this->variables)) {
            throw new \LogicException(sprintf('Template variable "%s" is already defined.', $name));
        }
        if (is_array($value)) {
            array_walk_recursive($value, static function (mixed $item) use ($name): void {
                if (null !== $item && !is_scalar($item)) {
                    throw new \LogicException(sprintf('Template variable "%s" may hold scalars and arrays only.', $name));
                }
            });
        }
        $this->variables[$name] = $value;
    }

    /** @return array<string, mixed> */
    public function all(): array
    {
        return $this->variables;
    }
}
