<?php

declare(strict_types=1);

namespace Hug\MailCockpit\Tests\Unit\Command;

use Hug\MailCockpit\Command\MigrateAttachmentsCommand;
use Hug\MailCockpit\Service\AttachmentStorageMigrator;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

class MigrateAttachmentsCommandTest extends TestCase
{
    private AttachmentStorageMigrator&MockObject $migrator;

    protected function setUp(): void
    {
        $this->migrator = $this->createMock(AttachmentStorageMigrator::class);
    }

    private function tester(): CommandTester
    {
        return new CommandTester(new MigrateAttachmentsCommand($this->migrator));
    }

    public function testMigratesAndReportsSuccess(): void
    {
        $this->migrator->expects(static::once())->method('migrate')->willReturn(['moved' => 3, 'failed' => []]);

        $tester = $this->tester();

        static::assertSame(Command::SUCCESS, $tester->execute([]));
        static::assertStringContainsString('3 attachment(s) moved', $tester->getDisplay());
    }

    public function testFailsAndListsAttachmentsThatStayPublic(): void
    {
        $this->migrator->method('migrate')->willReturn(['moved' => 1, 'failed' => ['media-a', 'media-b']]);

        $tester = $this->tester();

        static::assertSame(Command::FAILURE, $tester->execute([]));
        static::assertStringContainsString('media-a', $tester->getDisplay());
        static::assertStringContainsString('STILL PUBLIC', $tester->getDisplay());
    }

    public function testDryRunOnlyListsPublicAttachments(): void
    {
        $this->migrator->expects(static::never())->method('migrate');
        $this->migrator->method('findPublicAttachments')->willReturn([
            ['id' => 'media-a', 'fileName' => 'Vertrag.pdf', 'path' => 'media/ab/cd/Vertrag.pdf'],
        ]);

        $tester = $this->tester();

        static::assertSame(Command::SUCCESS, $tester->execute(['--dry-run' => true]));
        static::assertStringContainsString('Vertrag.pdf', $tester->getDisplay());
        static::assertStringContainsString('1 attachment(s) are still public', $tester->getDisplay());
    }

    public function testDryRunConfirmsWhenEverythingIsPrivate(): void
    {
        $this->migrator->method('findPublicAttachments')->willReturn([]);

        $tester = $this->tester();

        static::assertSame(Command::SUCCESS, $tester->execute(['--dry-run' => true]));
        static::assertStringContainsString('All Mail-Cockpit attachments are private', $tester->getDisplay());
    }
}
