<?php

declare(strict_types=1);
/*
 * (c) shopware AG <info@shopware.com>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Swag\AgenticCommerce\Content\ProductExport\Service;

use League\Flysystem\FilesystemOperator;
use League\Flysystem\UnableToDeleteFile;
use Psr\Log\LoggerInterface;
use Shopware\Core\Content\ProductExport\Error\Error;
use Shopware\Core\Content\ProductExport\Error\ErrorMessage;
use Shopware\Core\Content\ProductExport\ProductExportEntity;
use Shopware\Core\Content\ProductExport\Service\ProductExportFileHandlerInterface;
use Shopware\Core\Content\ProductExport\Service\ProductExportValidatorInterface;
use Shopware\Core\Content\ProductExport\Struct\ExportBehavior;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
use Shopware\Core\Framework\Log\Package;

/**
 * Validates an agentic feed assembled by the scheduled export before core publishes it, the check
 * core only runs on the live path. A feed that fails is not published.
 *
 * @internal
 */
#[Package('discovery')]
final class ValidatingProductExportFileHandler implements ProductExportFileHandlerInterface
{
    private const MAX_LOGGED_ERRORS = 5;

    /**
     * @param EntityRepository<\Shopware\Core\Content\ProductExport\ProductExportCollection> $productExportRepository
     */
    public function __construct(
        private readonly ProductExportFileHandlerInterface $inner,
        private readonly FilesystemOperator $fileSystem,
        private readonly EntityRepository $productExportRepository,
        private readonly ProductExportValidatorInterface $validator,
        private readonly LoggerInterface $logger,
        private readonly string $exportDirectory,
    ) {
    }

    public function getFilePath(ProductExportEntity $productExport, bool $partialGeneration = false): string
    {
        return $this->inner->getFilePath($productExport, $partialGeneration);
    }

    public function writeProductExportContent(string $content, string $filePath, bool $append = false): bool
    {
        return $this->inner->writeProductExportContent($content, $filePath, $append);
    }

    public function isValidFile(string $filePath, ExportBehavior $behavior, ProductExportEntity $productExport): bool
    {
        return $this->inner->isValidFile($filePath, $behavior, $productExport);
    }

    public function finalizePartialProductExport(string $partialFilePath, string $finalFilePath, string $headerContent, string $footerContent): bool
    {
        if (!$this->fileSystem->fileExists($partialFilePath)) {
            return $this->inner->finalizePartialProductExport($partialFilePath, $finalFilePath, $headerContent, $footerContent);
        }

        $productExport = $this->loadAgenticProductExport($finalFilePath);
        if (null === $productExport) {
            return $this->inner->finalizePartialProductExport($partialFilePath, $finalFilePath, $headerContent, $footerContent);
        }

        $errors = $this->validator->validate(
            $productExport,
            $headerContent.$this->fileSystem->read($partialFilePath).$footerContent,
        );

        if ([] === $errors) {
            return $this->inner->finalizePartialProductExport($partialFilePath, $finalFilePath, $headerContent, $footerContent);
        }

        try {
            $this->fileSystem->delete($partialFilePath);
        } catch (UnableToDeleteFile) {
            // The next run's first batch overwrites the partial file, and it is never served, so a leftover is harmless.
        }

        $this->logger->error('Scheduled product export {fileName} failed validation and was not published.', [
            'productExportId' => $productExport->getId(),
            'fileName' => $productExport->getFileName(),
            'provider' => $productExport->get('provider'),
            'errorCount' => \count($errors),
            'errors' => array_map(
                static fn (Error $error): array => [
                    'message' => $error->getMessage(),
                    'details' => array_values(array_map(
                        static fn (ErrorMessage $message): string => $message->getMessage(),
                        // @phpstan-ignore instanceof.alwaysTrue (6.5 and 6.6 declare array<string, mixed>)
                        array_filter($error->getErrorMessages(), static fn (mixed $message): bool => $message instanceof ErrorMessage),
                    )),
                ],
                \array_slice($errors, 0, self::MAX_LOGGED_ERRORS),
            ),
        ]);

        // Returning true lets core clear is_running and schedule the next run; false would leave it set.
        return true;
    }

    private function loadAgenticProductExport(string $finalFilePath): ?ProductExportEntity
    {
        $prefix = $this->exportDirectory.'/';
        if (!str_starts_with($finalFilePath, $prefix)) {
            return null;
        }

        $criteria = new Criteria();
        $criteria->addFilter(new EqualsFilter('fileName', substr($finalFilePath, \strlen($prefix))));
        $criteria->setLimit(1);

        $productExport = $this->productExportRepository->search($criteria, Context::createDefaultContext())->getEntities()->first();
        if (!$productExport instanceof ProductExportEntity || !$productExport->has('provider')) {
            return null;
        }

        $provider = $productExport->get('provider');

        return \is_string($provider) && '' !== $provider ? $productExport : null;
    }
}
