<?php

declare(strict_types=1);

/*
 * Service wiring parked on the SDK v1 integration branch: the original 0.0.x definitions of the
 * classes listed in sdk_v1_pending.php. Nothing loads this file. Each migration PR moves the
 * blocks it ports back into services.php, rewritten for v1, and deletes them here.
 */

use Swag\AgenticCommerce\Ucp\Embedded\ShopwareEmbeddedPageRenderer;
use Symfony\Component\DependencyInjection\Loader\Configurator\ServicesConfigurator;
use Ucp\Sdk\Symfony\Bridge\EmbeddedPageRendererInterface;

return static function (ServicesConfigurator $services, bool $allowHttpLocalWebhookOverride): void {
    $services->alias(EmbeddedPageRendererInterface::class, ShopwareEmbeddedPageRenderer::class);
};
