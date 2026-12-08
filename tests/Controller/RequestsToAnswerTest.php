<?php

namespace App\Tests\Controller;

use App\Doctrine\DeleteRequestType;
use App\Doctrine\InFolderType;
use App\Doctrine\MessageStatusType;
use App\Entity\HostingRequest;
use App\Entity\Member;
use App\Entity\Message;
use App\Entity\Subject;
use App\Repository\RequestRepository;
use DateTime;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The home's "stay request to answer" counts the same requests as the requests list:
 * not one the member put in spam or deleted.
 */
#[Group('integration')]
class RequestsToAnswerTest extends KernelTestCase
{
    public function testSpamAndDeletedRequestsAreNotToAnswer(): void
    {
        self::bootKernel();
        $entityManager = static::getContainer()->get(EntityManagerInterface::class);
        $members = $entityManager->getRepository(Member::class);
        $host = $members->findOneBy(['username' => 'member-3']);
        $guest = $members->findOneBy(['username' => 'member-6']);
        /** @var RequestRepository $requests */
        $requests = $entityManager->getRepository(HostingRequest::class);
        $before = $requests->getRequestsToAnswerCount($host);

        $request = new HostingRequest()
            ->setArrival(new DateTime('+20 days'))
            ->setDeparture(new DateTime('+22 days'));
        $subject = new Subject()->setSubject('zztest to answer subject');
        $message = new Message()
            ->setSender($guest)
            ->setReceiver($host)
            ->setInitiator($guest)
            ->setSubject($subject)
            ->setRequest($request)
            ->setMessage('zztest to answer')
            ->setStatus(MessageStatusType::SENT)
            ->setFolder(InFolderType::NORMAL);
        $entityManager->persist($request);
        $entityManager->persist($subject);
        $entityManager->persist($message);
        $entityManager->flush();

        self::assertSame($before + 1, $requests->getRequestsToAnswerCount($host));

        $connection = static::getContainer()->get(Connection::class);
        $connection->executeStatement('UPDATE message SET folder = ? WHERE id = ?', [InFolderType::SPAM, $message->getId()]);
        self::assertSame($before, $requests->getRequestsToAnswerCount($host));

        $connection->executeStatement('UPDATE message SET folder = ?, delete_request = ? WHERE id = ?', [InFolderType::NORMAL, DeleteRequestType::RECEIVER_DELETED, $message->getId()]);
        self::assertSame($before, $requests->getRequestsToAnswerCount($host));
    }
}
