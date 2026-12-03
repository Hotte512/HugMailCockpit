<?php

declare(strict_types=1);

namespace Hug\MailCockpit\Command;

use Hug\MailCockpit\Service\AttachmentStorageMigrator;
use Shopware\Core\Framework\Context;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Manual entry point for the attachment migration that also runs on plugin
 * install/update: moves uploads still on the public filesystem to the private
 * one. Safe to run repeatedly.
 */
#[AsCommand(
    name: 'hug-mail-cockpit:attachments:migrate',
    description: 'Moves Mail-Cockpit attachments from the public to the private filesystem',
)]
class MigrateAttachmentsCommand extends Command
{
    public function __construct(private readonly AttachmentStorageMigrator $migrator)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption(
            'dry-run',
            null,
            InputOption::VALUE_NONE,
            'Only list attachments that are still public, change nothing',
        );
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $context = Context::createCLIContext();

        if ($input->getOption('dry-run') === true) {
            $public = $this->migrator->findPublicAttachments($context);

            if ($public === []) {
                $io->success('All Mail-Cockpit attachments are private.');

                return self::SUCCESS;
            }

            $io->table(
                ['Media-ID', 'File', 'Path'],
                array_map(static fn (array $media): array => [$media['id'], $media['fileName'], $media['path']], $public),
            );
            $io->warning(\sprintf('%d attachment(s) are still public. Run without --dry-run to move them.', \count($public)));

            return self::SUCCESS;
        }

        $result = $this->migrator->migrate($context);

        if ($result['failed'] !== []) {
            $io->listing($result['failed']);
            $io->error(\sprintf(
                '%d attachment(s) moved, %d could not be moved and are STILL PUBLIC (media ids above). Check the file extension against shopware.filesystem.private_allowed_extensions or delete them in the database.',
                $result['moved'],
                \count($result['failed']),
            ));

            return self::FAILURE;
        }

        $io->success(\sprintf('%d attachment(s) moved to the private filesystem. All attachments are private.', $result['moved']));

        return self::SUCCESS;
    }
}
