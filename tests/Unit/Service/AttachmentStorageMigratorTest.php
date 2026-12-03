<?php

declare(strict_types=1);

namespace Hug\MailCockpit\Tests\Unit\Service;

use Hug\MailCockpit\Service\AttachmentStorageMigrator;
use League\Flysystem\Filesystem;
use League\Flysystem\InMemory\InMemoryFilesystemAdapter;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Media\Aggregate\MediaFolder\MediaFolderCollection;
use Shopware\Core\Content\Media\Aggregate\MediaFolder\MediaFolderEntity;
use Shopware\Core\Content\Media\Aggregate\MediaFolderConfiguration\MediaFolderConfigurationCollection;
use Shopware\Core\Content\Media\Aggregate\MediaThumbnail\MediaThumbnailCollection;
use Shopware\Core\Content\Media\Aggregate\MediaThumbnail\MediaThumbnailEntity;
use Shopware\Core\Content\Media\MediaCollection;
use Shopware\Core\Content\Media\MediaEntity;
use Shopware\Core\Framework\Api\Context\AdminApiSource;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Event\EntityWrittenContainerEvent;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\EntitySearchResult;
use Shopware\Core\Framework\Uuid\Uuid;

class AttachmentStorageMigratorTest extends TestCase
{
    /**
     * @var EntityRepository<MediaCollection>&MockObject
     */
    private EntityRepository&MockObject $mediaRepository;

    /**
     * @var EntityRepository<MediaThumbnailCollection>&MockObject
     */
    private EntityRepository&MockObject $thumbnailRepository;

    /**
     * @var EntityRepository<MediaFolderCollection>&MockObject
     */
    private EntityRepository&MockObject $folderRepository;

    /**
     * @var EntityRepository<MediaFolderConfigurationCollection>&MockObject
     */
    private EntityRepository&MockObject $configurationRepository;

    private Filesystem $publicFilesystem;

    private Filesystem $privateFilesystem;

    private Context $context;

    protected function setUp(): void
    {
        $this->mediaRepository = $this->createMock(EntityRepository::class);
        $this->thumbnailRepository = $this->createMock(EntityRepository::class);
        $this->folderRepository = $this->createMock(EntityRepository::class);
        $this->configurationRepository = $this->createMock(EntityRepository::class);
        $this->publicFilesystem = new Filesystem(new InMemoryFilesystemAdapter());
        $this->privateFilesystem = new Filesystem(new InMemoryFilesystemAdapter());
        $this->context = new Context(new AdminApiSource(Uuid::randomHex()));
    }

    private function migrator(): AttachmentStorageMigrator
    {
        return new AttachmentStorageMigrator(
            $this->mediaRepository,
            $this->thumbnailRepository,
            $this->folderRepository,
            $this->configurationRepository,
            $this->publicFilesystem,
            $this->privateFilesystem,
        );
    }

    private function written(): EntityWrittenContainerEvent
    {
        return $this->createStub(EntityWrittenContainerEvent::class);
    }

    private function folder(bool $useParentConfiguration = false, ?string $configurationId = 'config-id'): MediaFolderEntity
    {
        $folder = new MediaFolderEntity();
        $folder->setId(Uuid::randomHex());
        $folder->setUseParentConfiguration($useParentConfiguration);
        $folder->setConfigurationId($configurationId);

        return $folder;
    }

    private function givenFolder(?MediaFolderEntity $folder): void
    {
        $this->folderRepository->method('search')
            ->willReturnCallback(fn (Criteria $criteria, Context $context): EntitySearchResult => new EntitySearchResult(
                'media_folder',
                $folder === null ? 0 : 1,
                new MediaFolderCollection($folder === null ? [] : [$folder]),
                null,
                $criteria,
                $context,
            ));
    }

    /**
     * @param list<MediaEntity> $media
     */
    private function givenPublicMedia(array $media): void
    {
        $this->mediaRepository->method('search')
            ->willReturnCallback(function (Criteria $criteria, Context $context) use ($media): EntitySearchResult {
                static::assertSame(Context::SYSTEM_SCOPE, $context->getScope());

                return new EntitySearchResult('media', \count($media), new MediaCollection($media), null, $criteria, $context);
            });
    }

    private function publicMedia(string $path, int $thumbnails = 0): MediaEntity
    {
        $media = new MediaEntity();
        $media->setId(Uuid::randomHex());
        $media->setFileName('vertrag');
        $media->setFileExtension('pdf');
        $media->setMimeType('application/pdf');
        $media->setPath($path);
        $media->setPrivate(false);

        $collection = new MediaThumbnailCollection();
        for ($i = 0; $i < $thumbnails; ++$i) {
            $thumbnail = new MediaThumbnailEntity();
            $thumbnail->setId(Uuid::randomHex());
            $collection->add($thumbnail);
        }
        $media->setThumbnails($collection);

        $this->publicFilesystem->write($path, 'secret-content');

        return $media;
    }

    public function testMovesPublicUploadsToPrivateStorage(): void
    {
        $this->givenFolder($this->folder());
        $media = $this->publicMedia('media/ab/cd/vertrag.pdf', 2);
        $this->givenPublicMedia([$media]);

        $this->configurationRepository->expects(static::once())
            ->method('update')
            ->with([['id' => 'config-id', 'private' => true]])
            ->willReturn($this->written());

        $thumbnailIds = array_values($media->getThumbnails()?->getIds() ?? []);
        $this->thumbnailRepository->expects(static::once())
            ->method('delete')
            ->with(array_map(static fn (string $id): array => ['id' => $id], $thumbnailIds))
            ->willReturnCallback(function (): EntityWrittenContainerEvent {
                // Thumbnails go while the media is still public (core then
                // deletes their files from the public filesystem).
                static::assertTrue($this->publicFilesystem->fileExists('media/ab/cd/vertrag.pdf'));

                return $this->written();
            });

        $this->mediaRepository->expects(static::once())
            ->method('update')
            ->with([['id' => $media->getId(), 'private' => true]])
            ->willReturn($this->written());

        $result = $this->migrator()->migrate($this->context);

        static::assertSame(['moved' => 1, 'failed' => []], $result);
        static::assertFalse($this->publicFilesystem->fileExists('media/ab/cd/vertrag.pdf'));
        static::assertSame('secret-content', $this->privateFilesystem->read('media/ab/cd/vertrag.pdf'));
    }

    public function testKeepsPublicFileAndReportsMediaThatCannotBeMadePrivate(): void
    {
        $this->givenFolder($this->folder());
        $media = $this->publicMedia('media/ab/cd/vertrag.pdf');
        $this->givenPublicMedia([$media]);
        $this->configurationRepository->method('update')->willReturn($this->written());

        $this->mediaRepository->method('update')
            ->willThrowException(new \RuntimeException('extension not allowed for private media'));

        $result = $this->migrator()->migrate($this->context);

        static::assertSame(['moved' => 0, 'failed' => [$media->getId()]], $result);
        static::assertTrue($this->publicFilesystem->fileExists('media/ab/cd/vertrag.pdf'));
        static::assertFalse($this->privateFilesystem->fileExists('media/ab/cd/vertrag.pdf'));
    }

    public function testFlagsMediaWithoutPhysicalFileAsPrivate(): void
    {
        $this->givenFolder($this->folder());
        $media = new MediaEntity();
        $media->setId(Uuid::randomHex());
        $media->setPrivate(false);
        $this->givenPublicMedia([$media]);
        $this->configurationRepository->method('update')->willReturn($this->written());

        $this->thumbnailRepository->expects(static::never())->method('delete');
        $this->mediaRepository->expects(static::once())
            ->method('update')
            ->with([['id' => $media->getId(), 'private' => true]])
            ->willReturn($this->written());

        static::assertSame(['moved' => 1, 'failed' => []], $this->migrator()->migrate($this->context));
    }

    public function testGivesFolderItsOwnPrivateConfigurationInsteadOfChangingTheParents(): void
    {
        $folder = $this->folder(true, 'shared-parent-config');
        $this->givenFolder($folder);
        $this->givenPublicMedia([]);

        $this->configurationRepository->expects(static::never())->method('update');
        $this->folderRepository->expects(static::once())
            ->method('update')
            ->with([[
                'id' => $folder->getId(),
                'useParentConfiguration' => false,
                'configuration' => ['private' => true],
            ]])
            ->willReturn($this->written());

        $this->migrator()->migrate($this->context);
    }

    public function testIsANoopWithoutAttachmentFolder(): void
    {
        $this->givenFolder(null);

        $this->mediaRepository->expects(static::never())->method('search');
        $this->configurationRepository->expects(static::never())->method('update');

        static::assertSame(['moved' => 0, 'failed' => []], $this->migrator()->migrate($this->context));
    }

    public function testFindPublicAttachmentsListsWithoutChangingAnything(): void
    {
        $this->givenFolder($this->folder());
        $media = $this->publicMedia('media/ab/cd/vertrag.pdf');
        $this->givenPublicMedia([$media]);

        $this->configurationRepository->expects(static::never())->method('update');
        $this->mediaRepository->expects(static::never())->method('update');

        static::assertSame(
            [['id' => $media->getId(), 'fileName' => 'vertrag.pdf', 'path' => 'media/ab/cd/vertrag.pdf']],
            $this->migrator()->findPublicAttachments($this->context),
        );
        static::assertTrue($this->publicFilesystem->fileExists('media/ab/cd/vertrag.pdf'));
    }
}
