<?php

namespace ErnestDefoe\Kiosk\Extend;

use Flarum\Extend\ExtenderInterface;
use Flarum\Extension\Extension;
use Illuminate\Contracts\Container\Container;

/**
 * Let another extension meter posting in some tags:
 *
 *     new \ErnestDefoe\Kiosk\Extend\MeteredPosting(MeteredTags::class)
 *
 * The class is invokable and returns the tag ids it meters (list<int>). In those tags Kiosk
 * neither locks posting for members without a credit nor spends a credit on every new or
 * moved discussion: the metering extension decides when a credit is needed, asks
 * Credits::holding() and calls Credits::spend() itself. A posting pass still covers
 * everything (spend() returns true without spending it). Put the extender inside
 * Extend\Conditional()->whenExtensionEnabled('ernestdefoe-kiosk', …).
 */
class MeteredPosting implements ExtenderInterface
{
    /** @param class-string $class */
    public function __construct(private string $class)
    {
    }

    public function extend(Container $container, ?Extension $extension = null): void
    {
        $container->extend('kiosk.metered_posting', fn (array $classes) => [...$classes, $this->class]);
    }
}
