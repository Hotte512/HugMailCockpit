<?php

declare(strict_types=1);

namespace Hug\MailCockpit;

use Doctrine\DBAL\Connection;
use Hug\MailCockpit\Service\AttachmentStorageMigrator;
use League\Flysystem\FilesystemOperator;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
use Shopware\Core\Framework\Plugin;
use Shopware\Core\Framework\Plugin\Context\InstallContext;
use Shopware\Core\Framework\Plugin\Context\UninstallContext;
use Shopware\Core\Framework\Plugin\Context\UpdateContext;

class HugMailCockpit extends Plugin
{
    public function install(InstallContext $installContext): void
    {
        parent::install($installContext);

        $this->upsertAttachmentMediaFolder($installContext->getContext());
        $this->createAttachmentStorageMigrator()->migrate($installContext->getContext());
    }

    public function update(UpdateContext $updateContext): void
    {
        parent::update($updateContext);

        $this->upsertAttachmentMediaFolder($updateContext->getContext());
        // Up to 1.0.2 the folder was public: move existing uploads to the
        // private filesystem so they lose their public /media URL.
        $this->createAttachmentStorageMigrator()->migrate($updateContext->getContext());
    }

    public function uninstall(UninstallContext $uninstallContext): void
    {
        parent::uninstall($uninstallContext);

        if ($uninstallContext->keepUserData()) {
            return;
        }

        $this->dropTables();
    }

    /**
     * Dedicated media folder for compose-modal uploads (konzept.md §6).
     * Registered as default folder for hug_mail_reference so
     * the folder can be resolved by entity. PRIVATE folder: uploads may hold
     * personal data and must never get a public URL. They are stored via
     * UploadedAttachmentStore and attached as binary at dispatch time.
     */
    private function upsertAttachmentMediaFolder(Context $context): void
    {
        $defaultFolderRepository = $this->container?->get('media_default_folder.repository');
        \assert($defaultFolderRepository instanceof EntityRepository);

        $criteria = new Criteria();
        $criteria->addFilter(new EqualsFilter('entity', 'hug_mail_reference'));

        if ($defaultFolderRepository->searchIds($criteria, $context)->getTotal() > 0) {
            return;
        }

        $defaultFolderRepository->create([
            [
                'entity' => 'hug_mail_reference',
                'associationFields' => [],
                'folder' => [
                    'name' => 'Mail-Cockpit Anhänge',
                    'useParentConfiguration' => false,
                    'configuration' => ['private' => true],
                ],
            ],
        ], $context);
    }

    private function createAttachmentStorageMigrator(): AttachmentStorageMigrator
    {
        $container = $this->container;
        \assert($container !== null);

        $mediaRepository = $container->get('media.repository');
        $thumbnailRepository = $container->get('media_thumbnail.repository');
        $folderRepository = $container->get('media_folder.repository');
        $configurationRepository = $container->get('media_folder_configuration.repository');
        $publicFilesystem = $container->get('shopware.filesystem.public');
        $privateFilesystem = $container->get('shopware.filesystem.private');

        \assert($mediaRepository instanceof EntityRepository);
        \assert($thumbnailRepository instanceof EntityRepository);
        \assert($folderRepository instanceof EntityRepository);
        \assert($configurationRepository instanceof EntityRepository);
        \assert($publicFilesystem instanceof FilesystemOperator);
        \assert($privateFilesystem instanceof FilesystemOperator);

        return new AttachmentStorageMigrator(
            $mediaRepository,
            $thumbnailRepository,
            $folderRepository,
            $configurationRepository,
            $publicFilesystem,
            $privateFilesystem,
        );
    }

    private function dropTables(): void
    {
        $connection = $this->container?->get(Connection::class);
        \assert($connection instanceof Connection);

        $connection->executeStatement('DROP TABLE IF EXISTS `hug_mail_text_snippet`');
        $connection->executeStatement('DROP TABLE IF EXISTS `hug_mail_reference`');
    }
}
