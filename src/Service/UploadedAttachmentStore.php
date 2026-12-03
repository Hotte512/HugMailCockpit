<?php

declare(strict_types=1);

namespace Hug\MailCockpit\Service;

use Hug\MailCockpit\Exception\MailCockpitException;
use Shopware\Core\Content\Media\MediaCollection;
use Shopware\Core\Content\Media\MediaEntity;
use Shopware\Core\Content\Media\MediaService;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\Uuid\Uuid;

/**
 * Stores compose-modal uploads as PRIVATE media in the plugin's attachment
 * folder and turns them back into binary mail attachments at dispatch time.
 *
 * Private media live on the private filesystem and have no public URL. Core's
 * `mediaIds` mail option can only read the public filesystem, so uploads are
 * handed to MailService as `binAttachments` (same shape as documents) instead.
 */
class UploadedAttachmentStore
{
    private const MAX_TITLE_LENGTH = 255;

    private const FALLBACK_MIME_TYPE = 'application/octet-stream';

    /**
     * @param EntityRepository<MediaCollection> $mediaRepository
     */
    public function __construct(
        private readonly MediaService $mediaService,
        private readonly EntityRepository $mediaRepository,
        private readonly MediaAttachmentGuard $attachmentGuard,
    ) {
    }

    /**
     * @return array{id: string, fileName: string}
     */
    public function store(string $content, string $originalFileName, ?string $mimeType, Context $context): array
    {
        $fileName = $this->sanitizeFileName($originalFileName);
        $extension = mb_strtolower(pathinfo($fileName, \PATHINFO_EXTENSION));

        if ($extension === '') {
            throw MailCockpitException::invalidAttachmentUpload('file name has no extension');
        }

        if ($content === '') {
            throw MailCockpitException::invalidAttachmentUpload('file is empty');
        }

        return $context->scope(
            Context::SYSTEM_SCOPE,
            function (Context $systemContext) use ($content, $fileName, $extension, $mimeType): array {
                $folderId = $this->attachmentGuard->getAttachmentFolderId($systemContext);

                if ($folderId === null) {
                    throw MailCockpitException::attachmentFolderMissing();
                }

                $mediaId = Uuid::randomHex();

                $this->mediaRepository->create([[
                    'id' => $mediaId,
                    'private' => true,
                    'mediaFolderId' => $folderId,
                    // The original name is only kept as title: it is what the
                    // recipient sees as attachment name.
                    'translations' => [
                        Defaults::LANGUAGE_SYSTEM => ['title' => mb_substr($fileName, 0, self::MAX_TITLE_LENGTH)],
                    ],
                ]], $systemContext);

                try {
                    // The stored file is named after the media id: always a valid
                    // file name and never in conflict with an earlier upload of
                    // the same file (core rejects duplicate names per visibility).
                    $this->mediaService->saveFile(
                        $content,
                        $extension,
                        $mimeType ?? self::FALLBACK_MIME_TYPE,
                        $mediaId,
                        $systemContext,
                        null,
                        $mediaId,
                        true,
                    );
                } catch (\Throwable $exception) {
                    // Do not leave an empty media row behind (e.g. extension
                    // not allowed for private media).
                    $this->mediaRepository->delete([['id' => $mediaId]], $systemContext);

                    throw $exception;
                }

                return ['id' => $mediaId, 'fileName' => $fileName];
            },
        );
    }

    /**
     * @param list<string> $mediaIds
     *
     * @return list<array{content: string, fileName: string, mimeType: string}>
     */
    public function resolve(array $mediaIds, Context $context): array
    {
        if ($mediaIds === []) {
            return [];
        }

        // Only files from the plugin's own upload folder may be attached —
        // otherwise arbitrary media could be exfiltrated (loaded system-scoped).
        $this->attachmentGuard->assertAllowed($mediaIds, $context);

        return $context->scope(Context::SYSTEM_SCOPE, function (Context $systemContext) use ($mediaIds): array {
            $mediaCollection = $this->mediaRepository->search(new Criteria($mediaIds), $systemContext)->getEntities();

            $attachments = [];

            foreach ($mediaIds as $mediaId) {
                $media = $mediaCollection->get($mediaId);

                if (!$media instanceof MediaEntity || !$media->hasFile()) {
                    throw MailCockpitException::mediaAttachmentNotAllowed($mediaId);
                }

                $attachments[] = [
                    'content' => $this->mediaService->loadFile($mediaId, $systemContext),
                    'fileName' => $this->attachmentFileName($media),
                    'mimeType' => $media->getMimeType() ?? self::FALLBACK_MIME_TYPE,
                ];
            }

            return $attachments;
        });
    }

    private function attachmentFileName(MediaEntity $media): string
    {
        $title = $media->getTranslation('title') ?? $media->getTitle();

        if (\is_string($title) && trim($title) !== '') {
            return $title;
        }

        // Uploads from before 1.0.3 carry no title; their stored name is the
        // original one.
        return $media->getFileName() . '.' . $media->getFileExtension();
    }

    private function sanitizeFileName(string $fileName): string
    {
        // Strip any client-side path and control characters (header injection).
        $fileName = basename(str_replace('\\', '/', $fileName));
        $fileName = (string) preg_replace('/[\x00-\x1F\x7F]/u', '', $fileName);

        return trim($fileName);
    }
}
