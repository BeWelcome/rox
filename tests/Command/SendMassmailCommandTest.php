<?php

namespace App\Tests\Command;

use App\Command\SendMassmailCommand;
use App\Doctrine\MemberStatusType;
use App\Entity\BroadcastMessage;
use App\Entity\Member;
use App\Entity\Newsletter;
use App\Exception\UntranslatedNewsletterException;
use App\Service\Mailer;
use Doctrine\DBAL\Exception;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityRepository;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

class SendMassmailCommandTest extends TestCase
{
    public function testUntranslatedNewsletterKeepsMessageQueuedAndFails(): void
    {
        $newsletter = $this->createStub(Newsletter::class);
        $newsletter->method('getId')->willReturn(1);
        $newsletter->method('getTranslations')->willReturn([['body' => 'Hello']]);

        $first = $this->createBroadcastMessage($newsletter);
        $second = $this->createBroadcastMessage($newsletter);

        $repository = $this->createStub(EntityRepository::class);
        $repository->method('findBy')->willReturn([$first, $second]);

        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->method('getRepository')->willReturn($repository);
        // The message sent before the failure must be saved, so nobody gets it twice.
        $entityManager->expects($this->once())->method('flush');

        $mailer = $this->createMock(Mailer::class);
        $mailer->expects($this->exactly(2))
            ->method('sendNewsletterEmail')
            ->willReturnOnConsecutiveCalls(
                true,
                $this->throwException(new UntranslatedNewsletterException('No translation of "x".'))
            );

        $tester = new CommandTester(new SendMassmailCommand($entityManager, $mailer, 100));
        $exitCode = $tester->execute([]);

        $this->assertSame(1, $exitCode);
        $this->assertSame('Sent', $first->getStatus());
        $this->assertSame('ToSend', $second->getStatus());
    }

    public function testSendsAllMessagesAndSucceeds(): void
    {
        $newsletter = $this->createStub(Newsletter::class);
        $newsletter->method('getId')->willReturn(1);
        $newsletter->method('getTranslations')->willReturn([['body' => 'Hello']]);

        $first = $this->createBroadcastMessage($newsletter);
        $second = $this->createBroadcastMessage($newsletter);

        $repository = $this->createStub(EntityRepository::class);
        $repository->method('findBy')->willReturn([$first, $second]);

        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->method('getRepository')->willReturn($repository);
        $entityManager->expects($this->once())->method('flush');

        $mailer = $this->createMock(Mailer::class);
        $mailer->expects($this->exactly(2))
            ->method('sendNewsletterEmail')
            ->willReturn(true);

        $tester = new CommandTester(new SendMassmailCommand($entityManager, $mailer, 100));
        $exitCode = $tester->execute([]);

        $this->assertSame(Command::SUCCESS, $exitCode);
        $this->assertSame('Sent', $first->getStatus());
        $this->assertSame('Sent', $second->getStatus());
    }

    public function testDatabaseErrorKeepsMessageQueuedAndFails(): void
    {
        $newsletter = $this->createStub(Newsletter::class);
        $newsletter->method('getId')->willReturn(1);
        $newsletter->method('getTranslations')->willReturn([['body' => 'Hello']]);

        $first = $this->createBroadcastMessage($newsletter);
        $second = $this->createBroadcastMessage($newsletter);

        $repository = $this->createStub(EntityRepository::class);
        $repository->method('findBy')->willReturn([$first, $second]);

        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->method('getRepository')->willReturn($repository);
        // The message sent before the failure must be saved, so nobody gets it twice.
        $entityManager->expects($this->once())->method('flush');

        $mailer = $this->createMock(Mailer::class);
        $mailer->expects($this->exactly(2))
            ->method('sendNewsletterEmail')
            ->willReturnOnConsecutiveCalls(
                true,
                $this->throwException(new Exception('connection lost'))
            );

        $tester = new CommandTester(new SendMassmailCommand($entityManager, $mailer, 100));
        $exitCode = $tester->execute([]);

        $this->assertSame(1, $exitCode);
        $this->assertSame('Sent', $first->getStatus());
        $this->assertSame('ToSend', $second->getStatus());
    }

    private function createBroadcastMessage(Newsletter $newsletter): BroadcastMessage
    {
        $receiver = $this->createStub(Member::class);
        $receiver->method('getStatus')->willReturn(MemberStatusType::ACTIVE);

        $message = new BroadcastMessage();
        $message->setNewsletter($newsletter);
        $message->setReceiver($receiver);
        $message->setStatus('ToSend');

        return $message;
    }
}
