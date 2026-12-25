<?php

declare(strict_types=1);

namespace MauticPlugin\MauticAdvancedTemplatesBundle\EventListener;

use Mautic\CoreBundle\CoreEvents;
use Mautic\CoreBundle\Event\CustomAssetsEvent;
use Mautic\CoreBundle\Helper\PathsHelper;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Adds builder plugin scripts to every Mautic backend page (/s/...):
 *  - Assets/js/block-copy.js  registers block-copy (MJML email builder): Ctrl/Cmd+C/V also
 *    copies a single block, and a stale clipboard is never pasted. Works around
 *    mautic/mautic#17590 (core:copy only copies sections in MJML mode) independently of
 *    the GrapesJsBuilderBundle build, so it survives Mautic updates.
 *
 * The script registers in window.MauticGrapesJsPlugins, which GrapesJsBuilderBundle reads
 * whenever the builder opens.
 * A short content hash busts browser caches when the file changes.
 */
final class BuilderAssetsSubscriber implements EventSubscriberInterface
{
    private const ASSET_PATHS = [
        'MauticAdvancedTemplatesBundle/Assets/js/block-copy.js',
    ];

    public function __construct(
        private RequestStack $requestStack,
        private PathsHelper $pathsHelper,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [
            CoreEvents::VIEW_INJECT_CUSTOM_ASSETS => ['injectAssets', 0],
        ];
    }

    public function injectAssets(CustomAssetsEvent $assetsEvent): void
    {
        if (!$this->isMauticAdministrationPage()) {
            return;
        }

        foreach (self::ASSET_PATHS as $assetPath) {
            $file = $this->pathsHelper->getPluginsPath().'/'.$assetPath;
            if (!is_file($file)) {
                continue;
            }

            $hash = substr((string) md5_file($file), 0, 8);
            $assetsEvent->addScript('plugins/'.$assetPath.'?tp='.$hash);
        }
    }

    private function isMauticAdministrationPage(): bool
    {
        $request = $this->requestStack->getCurrentRequest();

        return null !== $request && 1 === preg_match('/^\/s\//', $request->getPathInfo());
    }
}
