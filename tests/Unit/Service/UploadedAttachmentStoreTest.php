<?php

declare(strict_types=1);

namespace Hug\MailCockpit\Tests\Unit\Service;

use Hug\MailCockpit\Exception\MailCockpitException;
use Hug\MailCockpit\Service\MediaAttachmentGuard;
use Hug\MailCockpit\Service\UploadedAttachmentStore;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Media\MediaCollection;
use Shopware\Core\Content\Media\MediaEntity;
use Shopware\Core\Content\Media\MediaService;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Api\Context\AdminApiSource;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Event\EntityWrittenContainerEvent;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\EntitySearchResult;
use Shopware\Core\Framework\Uuid\Uuid;

class UploadedAttachmentStoreTest extends TestCase
{
    private MediaService&MockObject $mediaService;

    /**
     * @var EntityRepository<MediaCollection>&MockObject
     */
    private EntityRepository&MockObject $mediaRepository;

    private MediaAttachmentGuard&MockObject $guard;

    private Context $context;

    private string $folderId;

    protected function setUp(): void
    {
        $this->mediaService = $this->createMock(MediaService::class);
        $this->mediaRepository = $this->createMock(EntityRepository::class);
        $this->guard = $this->createMock(MediaAttachmentGuard::class);
        $this->context = new Context(new AdminApiSource(Uuid::randomHex()));
        $this->folderId = Uuid::randomHex();
    }

    private function store(): UploadedAttachmentStore
    {
        return new UploadedAttachmentStore($this->mediaService, $this->mediaRepository, $this->guard);
    }

    public function testStoresUploadAsPrivateMediaInAttachmentFolder(): void
    {
        $this->guard->method('getAttachmentFolderId')->willReturn($this->folderId);

        $created = null;
        $this->mediaRepository->expects(static::once())
            ->method('create')
            ->willReturnCallback(function (array $data, Context $context) use (&$created) {
                // Private media are invisible outside the system scope.
                static::assertSame(Context::SYSTEM_SCOPE, $context->getScope());
                $created = $data[0];

                return $this->createStub(EntityWrittenContainerEvent::class);
            });

        $savedFileName = null;
        $this->mediaService->expects(static::once())
            ->method('saveFile')
            ->willReturnCallback(function (string $blob, string $extension, string $contentType, string $filename, Context $context, ?string $folder, ?string $mediaId, bool $private) use (&$savedFileName): string {
                static::assertSame('%PDF', $blob);
                static::assertSame('pdf', $extension);
                static::assertSame('application/pdf', $contentType);
                static::assertTrue($private);
                $savedFileName = $filename;

                return (string) $mediaId;
            });

        $result = $this->store()->store('%PDF', 'Vertrag Müller.PDF', 'application/pdf', $this->context);

        static::assertIsArray($created);
        static::assertTrue($created['private']);
        static::assertSame($this->folderId, $created['mediaFolderId']);
        static::assertSame('Vertrag Müller.PDF', $created['translations'][Defaults::LANGUAGE_SYSTEM]['title']);
        // Stored under the media id → unique and always a valid file name.
        static::assertSame($created['id'], $savedFileName);
        static::assertSame(['id' => $created['id'], 'fileName' => 'Vertrag Müller.PDF'], $result);
    }

    public function testStripsClientPathAndControlCharactersFromFileName(): void
    {
        $this->guard->method('getAttachmentFolderId')->willReturn($this->folderId);
        $this->mediaService->method('saveFile')->willReturn('id');

        $result = $this->store()->store('x', "C:\\Users\\max\\evil\r\nname.txt", 'text/plain', $this->context);

        static::assertSame('evilname.txt', $result['fileName']);
    }

    public function testRejectsFileWithoutExtension(): void
    {
        $this->mediaRepository->expects(static::never())->method('create');

        $this->expectException(MailCockpitException::class);

        $this->store()->store('x', 'README', 'text/plain', $this->context);
    }

    public function testRejectsEmptyFile(): void
    {
        $this->mediaRepository->expects(static::never())->method('create');

        $this->expectException(MailCockpitException::class);

        $this->store()->store('', 'a.pdf', 'application/pdf', $this->context);
    }

    public function testFailsWhenAttachmentFolderIsMissing(): void
    {
        $this->guard->method('getAttachmentFolderId')->willReturn(null);
        $this->mediaRepository->expects(static::never())->method('create');

        $this->expectException(MailCockpitException::class);
        $this->expectExceptionMessageMatches('/attachment folder does not exist/');

        $this->store()->store('x', 'a.pdf', 'application/pdf', $this->context);
    }

    public function testRemovesMediaRowWhenFileCannotBeStored(): void
    {
        $this->guard->method('getAttachmentFolderId')->willReturn($this->folderId);

        $createdId = null;
        $this->mediaRepository->method('create')
            ->willReturnCallback(function (array $data) use (&$createdId) {
                $createdId = $data[0]['id'];

                return $this->createStub(EntityWrittenContainerEvent::class);
            });
        $this->mediaService->method('saveFile')->willThrowException(new \RuntimeException('extension not allowed'));

        $deleted = null;
        $this->mediaRepository->expects(static::once())
            ->method('delete')
            ->willReturnCallback(function (array $ids) use (&$deleted) {
                $deleted = $ids;

                return $this->createStub(EntityWrittenContainerEvent::class);
            });

        try {
            $this->store()->store('x', 'a.exe', 'application/octet-stream', $this->context);
            static::fail('Expected exception');
        } catch (\RuntimeException $exception) {
            static::assertSame('extension not allowed', $exception->getMessage());
        }

        static::assertSame([['id' => $createdId]], $deleted);
    }

    public function testResolvesUploadsToBinaryAttachmentsWithOriginalName(): void
    {
        $titled = $this->media('Vertrag Müller.pdf', 'b0b0', 'pdf', 'application/pdf');
        $legacy = $this->media(null, 'flyer', 'png', 'image/png');

        $this->guard->expects(static::once())
            ->method('assertAllowed')
            ->with([$titled->getId(), $legacy->getId()], $this->context);

        $this->mediaRepository->method('search')
            ->willReturnCallback(fn (Criteria $criteria, Context $context): EntitySearchResult => new EntitySearchResult(
                'media',
                2,
                new MediaCollection([$titled, $legacy]),
                null,
                $criteria,
                $context,
            ));

        $this->mediaService->method('loadFile')
            ->willReturnCallback(function (string $mediaId, Context $context) use ($titled): string {
                static::assertSame(Context::SYSTEM_SCOPE, $context->getScope());

                return $mediaId === $titled->getId() ? 'pdf-bytes' : 'png-bytes';
            });

        $attachments = $this->store()->resolve([$titled->getId(), $legacy->getId()], $this->context);

        static::assertSame([
            ['content' => 'pdf-bytes', 'fileName' => 'Vertrag Müller.pdf', 'mimeType' => 'application/pdf'],
            ['content' => 'png-bytes', 'fileName' => 'flyer.png', 'mimeType' => 'image/png'],
        ], $attachments);
    }

    public function testResolveDoesNotLoadFilesWhenGuardRejects(): void
    {
        $this->guard->method('assertAllowed')
            ->willThrowException(MailCockpitException::mediaAttachmentNotAllowed('foreign'));
        $this->mediaService->expects(static::never())->method('loadFile');

        $this->expectException(MailCockpitException::class);

        $this->store()->resolve(['foreign'], $this->context);
    }

    public function testResolveRejectsMediaWithoutFile(): void
    {
        $mediaId = Uuid::randomHex();

        $this->mediaRepository->method('search')
            ->willReturnCallback(fn (Criteria $criteria, Context $context): EntitySearchResult => new EntitySearchResult(
                'media',
                0,
                new MediaCollection(),
                null,
                $criteria,
                $context,
            ));
        $this->mediaService->expects(static::never())->method('loadFile');

        $this->expectException(MailCockpitException::class);

        $this->store()->resolve([$mediaId], $this->context);
    }

    public function testResolveWithoutMediaIsANoop(): void
    {
        $this->guard->expects(static::never())->method('assertAllowed');

        static::assertSame([], $this->store()->resolve([], $this->context));
    }

    private function media(?string $title, string $fileName, string $extension, string $mimeType): MediaEntity
    {
        $media = new MediaEntity();
        $media->setId(Uuid::randomHex());
        $media->setFileName($fileName);
        $media->setFileExtension($extension);
        $media->setMimeType($mimeType);
        $media->setPrivate(true);
        $media->setTranslated($title === null ? [] : ['title' => $title]);

        return $media;
    }
}
