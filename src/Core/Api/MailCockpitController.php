<?php

declare(strict_types=1);

namespace Hug\MailCockpit\Core\Api;

use Hug\MailCockpit\Core\Content\MailReference\MailReferenceDefinition;
use Hug\MailCockpit\Exception\MailCockpitException;
use Hug\MailCockpit\Service\HugMailSender;
use Hug\MailCockpit\Service\MailArchiveGateway;
use Hug\MailCockpit\Service\MailContext;
use Hug\MailCockpit\Service\MailContextBuilder;
use Hug\MailCockpit\Service\MailLetterheadLoader;
use Hug\MailCockpit\Service\MailTemplateGateway;
use Hug\MailCockpit\Service\SendMailCommand;
use Hug\MailCockpit\Service\TemplatePreviewRenderer;
use Hug\MailCockpit\Service\TwigContentPolicy;
use Hug\MailCockpit\Service\UploadedAttachmentStore;
use Shopware\Core\Framework\Api\ApiException;
use Shopware\Core\Framework\Context;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Free mail dispatch is an abuse vector (konzept.md §7): every route enforces
 * its privileges server-side — either via the declarative `_acl` route default
 * (validated by the core AclAnnotationValidator) or imperatively where the
 * required privilege depends on the payload (send/preview/variables).
 */
#[Route(defaults: ['_routeScope' => ['api']])]
class MailCockpitController
{
    private const PRIVILEGE_VIEWER = 'hug_mail_cockpit.viewer';
    private const PRIVILEGE_SENDER = 'hug_mail_cockpit.sender';
    private const PRIVILEGE_FREE_SENDER = 'hug_mail_cockpit.free_sender';
    private const PRIVILEGE_TWIG_EDITOR = 'hug_mail_cockpit.twig_editor';
    private const PRIVILEGE_ORDER_READ = 'order:read';
    private const PRIVILEGE_CUSTOMER_READ = 'customer:read';

    public function __construct(
        private readonly HugMailSender $mailSender,
        private readonly MailContextBuilder $contextBuilder,
        private readonly TemplatePreviewRenderer $previewRenderer,
        private readonly TwigContentPolicy $twigContentPolicy,
        private readonly MailArchiveGateway $mailArchiveGateway,
        private readonly MailTemplateGateway $mailTemplateGateway,
        private readonly MailLetterheadLoader $letterheadLoader,
        private readonly UploadedAttachmentStore $uploadedAttachmentStore,
    ) {
    }

    #[Route(
        path: '/api/_action/hug-mail-cockpit/send',
        name: 'api.action.hug-mail-cockpit.send',
        defaults: ['auth_required' => true],
        methods: ['POST'],
    )]
    public function send(Request $request, Context $context): JsonResponse
    {
        $payload = $this->decodePayload($request);
        $source = $this->stringValue($payload, 'source') ?? MailReferenceDefinition::SOURCE_FREE;
        $documentIds = $this->stringList($payload, 'documentIds');

        // The required privilege depends on WHAT is dispatched, never on the
        // client-set `source` label: pure document dispatch (F3) needs `sender`
        // (which carries document:read), everything with free-form content or
        // uploads is a free mail (F1) requiring the stricter `free_sender`.
        $requiredPrivilege = $documentIds !== []
            ? self::PRIVILEGE_SENDER
            : self::PRIVILEGE_FREE_SENDER;

        if (!$context->isAllowed($requiredPrivilege)) {
            throw ApiException::missingPrivileges([$requiredPrivilege]);
        }

        $subject = $this->requireStringValue($payload, 'subject');
        $contentHtml = $this->requireStringValue($payload, 'contentHtml');

        $this->enforceTwigPolicy([$subject, $contentHtml], $context);

        $command = new SendMailCommand(
            orderId: $this->stringValue($payload, 'orderId'),
            customerId: $this->stringValue($payload, 'customerId'),
            recipients: $this->recipientMap($payload, 'recipients'),
            subject: $subject,
            contentHtml: $contentHtml,
            cc: $this->recipientMap($payload, 'cc', true),
            bcc: $this->recipientMap($payload, 'bcc', true),
            mailTemplateId: $this->stringValue($payload, 'mailTemplateId'),
            documentIds: $documentIds,
            mediaIds: $this->stringList($payload, 'mediaIds'),
            source: $source,
        );

        $this->ensureEntityReadAccess($command->orderId, $command->customerId, $context);

        $this->mailSender->send($command, $context);

        return new JsonResponse(null, Response::HTTP_NO_CONTENT);
    }

    /**
     * Stores a compose-modal upload as private media (never publicly
     * reachable). Replaces the generic media upload, which would place the
     * file on the public filesystem.
     */
    #[Route(
        path: '/api/_action/hug-mail-cockpit/attachment',
        name: 'api.action.hug-mail-cockpit.attachment',
        defaults: ['auth_required' => true],
        methods: ['POST'],
    )]
    public function uploadAttachment(Request $request, Context $context): JsonResponse
    {
        $this->ensureAnyPrivilege($context, [self::PRIVILEGE_FREE_SENDER, self::PRIVILEGE_SENDER]);

        $file = $request->files->get('file');

        if (!$file instanceof UploadedFile || !$file->isValid()) {
            throw MailCockpitException::invalidPayload('file');
        }

        $content = file_get_contents($file->getPathname());

        if ($content === false) {
            throw MailCockpitException::invalidPayload('file');
        }

        $attachment = $this->uploadedAttachmentStore->store(
            $content,
            $file->getClientOriginalName(),
            $file->getMimeType(),
            $context,
        );

        return new JsonResponse($attachment);
    }

    #[Route(
        path: '/api/_action/hug-mail-cockpit/preview',
        name: 'api.action.hug-mail-cockpit.preview',
        defaults: ['auth_required' => true],
        methods: ['POST'],
    )]
    public function preview(Request $request, Context $context): JsonResponse
    {
        $this->ensureAnyPrivilege($context, [self::PRIVILEGE_FREE_SENDER, self::PRIVILEGE_SENDER]);

        $payload = $this->decodePayload($request);
        $subject = $this->requireStringValue($payload, 'subject');
        $contentHtml = $this->requireStringValue($payload, 'contentHtml');

        // Without this check the preview would be a Twig oracle for users
        // that are not allowed to write Twig in the first place.
        $this->enforceTwigPolicy([$subject, $contentHtml], $context);

        $mailContext = $this->buildMailContext(
            $this->stringValue($payload, 'orderId'),
            $this->stringValue($payload, 'customerId'),
            $context,
        );

        // The preview must show exactly what will be sent — including the
        // sales channel letterhead that MailService wraps around the content.
        $letterhead = $this->letterheadLoader->getLetterhead($mailContext->salesChannelId, $mailContext->context);

        $result = $this->previewRenderer->render(
            $subject,
            $contentHtml,
            $mailContext->templateData,
            $mailContext->context,
            $letterhead['headerHtml'],
            $letterhead['footerHtml'],
            // F4 uses the lenient mode: templates expecting flow-event
            // variables still render, missing variables stay reported.
            ($payload['lenient'] ?? false) === true,
        );

        return new JsonResponse([
            'subject' => $result->subject,
            'contentHtml' => $result->contentHtml,
            'errors' => $result->errors,
        ]);
    }

    #[Route(
        path: '/api/_action/hug-mail-cockpit/render-template',
        name: 'api.action.hug-mail-cockpit.render-template',
        defaults: ['auth_required' => true],
        methods: ['POST'],
    )]
    public function renderTemplate(Request $request, Context $context): JsonResponse
    {
        $this->ensureAnyPrivilege($context, [self::PRIVILEGE_FREE_SENDER, self::PRIVILEGE_SENDER]);

        $payload = $this->decodePayload($request);
        $mailTemplateId = $this->requireStringValue($payload, 'mailTemplateId');

        $mailContext = $this->buildMailContext(
            $this->stringValue($payload, 'orderId'),
            $this->stringValue($payload, 'customerId'),
            $context,
        );

        // No twig *privilege* check here on purpose: the template content comes
        // from the database (maintained via the mail template module with its
        // own ACL), not from user input. The rendered result is returned
        // WITHOUT the letterhead so editing and re-sending never duplicates it.
        $template = $this->mailTemplateGateway->getTemplateContent($mailTemplateId, $mailContext->context);

        // Blocked variables are a data-protection rule, not a privilege one:
        // rendering them here would smuggle internal data into the editor and
        // from there into the customer mail as plain text.
        $this->enforceBlockedVariables([$template['subject'], $template['contentHtml']]);

        $result = $this->previewRenderer->render(
            $template['subject'],
            $template['contentHtml'],
            $mailContext->templateData,
            $mailContext->context,
        );

        return new JsonResponse([
            'subject' => $result->subject,
            'contentHtml' => $result->contentHtml,
            'errors' => $result->errors,
        ]);
    }

    #[Route(
        path: '/api/_action/hug-mail-cockpit/variables',
        name: 'api.action.hug-mail-cockpit.variables',
        defaults: ['auth_required' => true],
        methods: ['GET'],
    )]
    public function variables(Request $request, Context $context): JsonResponse
    {
        $this->ensureAnyPrivilege($context, [self::PRIVILEGE_FREE_SENDER, self::PRIVILEGE_SENDER]);

        $mailContext = $this->buildMailContext(
            $this->queryString($request, 'orderId'),
            $this->queryString($request, 'customerId'),
            $context,
        );

        return new JsonResponse([
            'variables' => $this->contextBuilder->getVariables($mailContext),
            'languageId' => $mailContext->languageId,
            'salesChannelId' => $mailContext->salesChannelId,
            'recipientEmail' => $mailContext->recipientEmail,
            'recipientName' => $mailContext->recipientName,
        ]);
    }

    #[Route(
        path: '/api/_action/hug-mail-cockpit/history',
        name: 'api.action.hug-mail-cockpit.history',
        defaults: ['auth_required' => true, '_acl' => [self::PRIVILEGE_VIEWER]],
        methods: ['GET'],
    )]
    public function history(Request $request, Context $context): JsonResponse
    {
        $orderId = $this->queryString($request, 'orderId');
        $customerId = $this->queryString($request, 'customerId');

        // The archive rows expose full mail bodies of the addressed order/customer —
        // gate them behind the same entity-read capability as the order/customer module.
        $this->ensureEntityReadAccess($orderId, $customerId, $context);

        // countOnly powers the tab label without loading any rows.
        if ($request->query->getBoolean('countOnly')) {
            return new JsonResponse([
                'entries' => [],
                'total' => $this->mailArchiveGateway->getHistoryCount($orderId, $customerId, $context),
            ]);
        }

        $entries = $this->mailArchiveGateway->getHistory($orderId, $customerId, $context);

        return new JsonResponse([
            'entries' => $entries,
            'total' => \count($entries),
        ]);
    }

    private function buildMailContext(?string $orderId, ?string $customerId, Context $context): MailContext
    {
        $this->ensureEntityReadAccess($orderId, $customerId, $context);

        if ($orderId !== null) {
            return $this->contextBuilder->buildOrderContext($orderId, $context);
        }

        if ($customerId !== null) {
            return $this->contextBuilder->buildCustomerContext($customerId, $context);
        }

        throw MailCockpitException::missingTarget();
    }

    /**
     * The cockpit privileges only grant "may use the cockpit"; reading an order's
     * or customer's data (PII, mail history, template preview) additionally
     * requires the standard entity-read capability. Without this a viewer/sender
     * could read arbitrary orders/customers by id, which their role never grants.
     */
    private function ensureEntityReadAccess(?string $orderId, ?string $customerId, Context $context): void
    {
        if ($orderId !== null && !$context->isAllowed(self::PRIVILEGE_ORDER_READ)) {
            throw ApiException::missingPrivileges([self::PRIVILEGE_ORDER_READ]);
        }

        if ($customerId !== null && !$context->isAllowed(self::PRIVILEGE_CUSTOMER_READ)) {
            throw ApiException::missingPrivileges([self::PRIVILEGE_CUSTOMER_READ]);
        }
    }

    /**
     * @param list<string> $privileges
     */
    private function ensureAnyPrivilege(Context $context, array $privileges): void
    {
        foreach ($privileges as $privilege) {
            if ($context->isAllowed($privilege)) {
                return;
            }
        }

        throw ApiException::missingPrivileges($privileges);
    }

    /**
     * @param list<string> $contents
     */
    private function enforceBlockedVariables(array $contents): void
    {
        foreach ($contents as $content) {
            $blocked = $this->twigContentPolicy->findBlockedVariable($content);

            if ($blocked !== null) {
                throw MailCockpitException::blockedVariable($blocked);
            }
        }
    }

    /**
     * @param list<string> $contents
     */
    private function enforceTwigPolicy(array $contents, Context $context): void
    {
        // Blocked variables are off limits for everyone — the twig editor
        // privilege buys expressive power, not access to internal data.
        $this->enforceBlockedVariables($contents);

        if ($context->isAllowed(self::PRIVILEGE_TWIG_EDITOR)) {
            return;
        }

        foreach ($contents as $content) {
            if ($this->twigContentPolicy->requiresTwigEditor($content)) {
                throw MailCockpitException::twigEditorPrivilegeRequired();
            }
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function decodePayload(Request $request): array
    {
        $payload = json_decode($request->getContent(), true);

        if (!\is_array($payload)) {
            throw MailCockpitException::invalidPayload('body');
        }

        return $payload;
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function stringValue(array $payload, string $key): ?string
    {
        $value = $payload[$key] ?? null;

        if ($value === null || $value === '') {
            return null;
        }

        if (!\is_string($value)) {
            throw MailCockpitException::invalidPayload($key);
        }

        return $value;
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function requireStringValue(array $payload, string $key): string
    {
        $value = $payload[$key] ?? null;

        if (!\is_string($value)) {
            throw MailCockpitException::invalidPayload($key);
        }

        return $value;
    }

    /**
     * @param array<string, mixed> $payload
     *
     * @return array<string, string> e-mail address => display name
     */
    private function recipientMap(array $payload, string $key, bool $optional = false): array
    {
        $value = $payload[$key] ?? ($optional ? [] : null);

        if (!\is_array($value)) {
            throw MailCockpitException::invalidPayload($key);
        }

        $map = [];
        foreach ($value as $email => $name) {
            if (!\is_string($email) || !\is_string($name)) {
                throw MailCockpitException::invalidPayload($key);
            }

            $map[$email] = $name;
        }

        return $map;
    }

    /**
     * @param array<string, mixed> $payload
     *
     * @return list<string>
     */
    private function stringList(array $payload, string $key): array
    {
        $value = $payload[$key] ?? [];

        if (!\is_array($value)) {
            throw MailCockpitException::invalidPayload($key);
        }

        $list = [];
        foreach ($value as $item) {
            if (!\is_string($item)) {
                throw MailCockpitException::invalidPayload($key);
            }

            $list[] = $item;
        }

        return $list;
    }

    private function queryString(Request $request, string $key): ?string
    {
        $value = $request->query->get($key);

        return \is_string($value) && $value !== '' ? $value : null;
    }
}
