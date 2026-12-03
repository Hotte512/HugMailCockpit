<?php

declare(strict_types=1);

namespace Hug\MailCockpit\Service;

use League\Flysystem\FilesystemOperator;
use Shopware\Core\Content\Media\Aggregate\MediaFolder\MediaFolderCollection;
use Shopware\Core\Content\Media\Aggregate\MediaFolder\MediaFolderEntity;
use Shopware\Core\Content\Media\Aggregate\MediaFolderConfiguration\MediaFolderConfigurationCollection;
use Shopware\Core\Content\Media\Aggregate\MediaThumbnail\MediaThumbnailCollection;
use Shopware\Core\Content\Media\MediaCollection;
use Shopware\Core\Content\Media\MediaEntity;
use Shopware\Core\Content\Media\Upload\MediaUploadService;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;

/**
 * Makes the attachment folder private and moves uploads stored by earlier
 * versions (public filesystem, reachable without login via /media/...) to the
 * private filesystem. Idempotent — runs on every install/update.
 *
 * Wired by hand in the plugin lifecycle (only public core services), because
 * the plugin's own container services are not reliably available there. Also
 * registered as service for the `hug-mail-cockpit:attachments:migrate` command.
 */
class AttachmentStorageMigrator
{
    /**
     * @param EntityRepository<MediaCollection> $mediaRepository
     * @param EntityRepository<MediaThumbnailCollection> $mediaThumbnailRepository
     * @param EntityRepository<MediaFolderCollection> $mediaFolderRepository
     * @param EntityRepository<MediaFolderConfigurationCollection> $mediaFolderConfigurationRepository
     */
    public function __construct(
        private readonly EntityRepository $mediaRepository,
        private readonly EntityRepository $mediaThumbnailRepository,
        private readonly EntityRepository $mediaFolderRepository,
        private readonly EntityRepository $mediaFolderConfigurationRepository,
        private readonly FilesystemOperator $publicFilesystem,
        private readonly FilesystemOperator $privateFilesystem,
    ) {
    }

    /**
     * @return array{moved: int, failed: list<string>} failed = media ids that are still public
     */
    public function migrate(Context $context): array
    {
        return $context->scope(Context::SYSTEM_SCOPE, function (Context $systemContext): array {
            $folder = $this->loadAttachmentFolder($systemContext);

            if ($folder === null) {
                return ['moved' => 0, 'failed' => []];
            }

            $this->markFolderPrivate($folder, $systemContext);

            $moved = 0;
            $failed = [];

            foreach ($this->loadPublicAttachments($folder, $systemContext) as $media) {
                try {
                    $this->moveToPrivateStorage($media, $systemContext);
                    ++$moved;
                } catch (\Throwable) {
                    // One unmovable file must not break the plugin update; it
                    // stays public and is reported to the caller.
                    $failed[] = $media->getId();
                }
            }

            return ['moved' => $moved, 'failed' => $failed];
        });
    }

    /**
     * Read-only: attachments that are still on the public filesystem.
     *
     * @return list<array{id: string, fileName: string, path: string}>
     */
    public function findPublicAttachments(Context $context): array
    {
        return $context->scope(Context::SYSTEM_SCOPE, function (Context $systemContext): array {
            $folder = $this->loadAttachmentFolder($systemContext);

            if ($folder === null) {
                return [];
            }

            $result = [];

            foreach ($this->loadPublicAttachments($folder, $systemContext) as $media) {
                $result[] = [
                    'id' => $media->getId(),
                    'fileName' => trim(($media->getFileName() ?? '') . '.' . ($media->getFileExtension() ?? ''), '.'),
                    'path' => $media->getPath(),
                ];
            }

            return $result;
        });
    }

    private function loadPublicAttachments(MediaFolderEntity $folder, Context $context): MediaCollection
    {
        $criteria = new Criteria();
        $criteria->addFilter(new EqualsFilter('mediaFolderId', $folder->getId()));
        $criteria->addFilter(new EqualsFilter('private', false));
        $criteria->addAssociation('thumbnails');

        return $this->mediaRepository->search($criteria, $context)->getEntities();
    }

    private function loadAttachmentFolder(Context $context): ?MediaFolderEntity
    {
        $criteria = new Criteria();
        $criteria->addFilter(new EqualsFilter('defaultFolder.entity', MediaAttachmentGuard::ATTACHMENT_FOLDER_ENTITY));

        return $this->mediaFolderRepository->search($criteria, $context)->getEntities()->first();
    }

    private function markFolderPrivate(MediaFolderEntity $folder, Context $context): void
    {
        $configurationId = $folder->getConfigurationId();

        if ($folder->getUseParentConfiguration() || $configurationId === null) {
            // Never flip a configuration shared with other folders.
            $this->mediaFolderRepository->update([[
                'id' => $folder->getId(),
                'useParentConfiguration' => false,
                'configuration' => ['private' => true],
            ]], $context);

            return;
        }

        $this->mediaFolderConfigurationRepository->update([[
            'id' => $configurationId,
            'private' => true,
        ]], $context);
    }

    private function moveToPrivateStorage(MediaEntity $media, Context $context): void
    {
        $path = $media->getPath();
        $isOnPublicStorage = $media->hasFile()
            && $path !== ''
            && !MediaUploadService::isExternalUrl($path)
            && $this->publicFilesystem->fileExists($path);
        $copied = false;

        if ($isOnPublicStorage) {
            if (!$this->privateFilesystem->fileExists($path)) {
                $this->privateFilesystem->writeStream($path, $this->publicFilesystem->readStream($path));
                $copied = true;
            }

            // Thumbnails are public copies of the file. Deleting the rows while
            // the media is still public makes the core remove their files from
            // the public filesystem.
            $thumbnailIds = array_values($media->getThumbnails()?->getIds() ?? []);

            if ($thumbnailIds !== []) {
                $this->mediaThumbnailRepository->delete(
                    array_map(static fn (string $id): array => ['id' => $id], $thumbnailIds),
                    $context,
                );
            }
        }

        try {
            $this->mediaRepository->update([['id' => $media->getId(), 'private' => true]], $context);
        } catch (\Throwable $exception) {
            // Keep the public original; drop our copy so nothing is orphaned.
            if ($copied) {
                $this->privateFilesystem->delete($path);
            }

            throw $exception;
        }

        if ($isOnPublicStorage) {
            $this->publicFilesystem->delete($path);
        }
    }
}
