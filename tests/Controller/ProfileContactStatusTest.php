<?php

namespace App\Tests\Controller;

use App\Doctrine\InFolderType;
use App\Doctrine\MessageStatusType;
use App\Entity\HostingRequest;
use App\Entity\Member;
use App\Entity\Message;
use App\Entity\Subject;
use DateTime;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * The band under the profile head shows the request going on with the member, not one that
 * expired unanswered ("Expired" in the conversation, it would say "Pending" here).
 */
#[Group('integration')]
class ProfileContactStatusTest extends WebTestCase
{
    public function testAnUnansweredRequestWhoseArrivalPassedIsNotShown(): void
    {
        $client = static::createClient();
        $entityManager = static::getContainer()->get(EntityManagerInterface::class);
        $members = $entityManager->getRepository(Member::class);
        $host = $members->findOneBy(['username' => 'member-4']);
        $guest = $members->findOneBy(['username' => 'member-7']);

        $request = new HostingRequest()
            ->setArrival(new DateTime('+5 days'))
            ->setDeparture(new DateTime('+9 days'));
        $subject = new Subject()->setSubject('zztest contact status subject');
        $message = new Message()
            ->setSender($guest)
            ->setReceiver($host)
            ->setInitiator($guest)
            ->setSubject($subject)
            ->setRequest($request)
            ->setMessage('zztest contact status')
            ->setStatus(MessageStatusType::SENT)
            ->setFolder(InFolderType::NORMAL);
        $entityManager->persist($request);
        $entityManager->persist($subject);
        $entityManager->persist($message);
        $entityManager->flush();

        $client->loginUser($host);
        $crawler = $client->request('GET', '/members/member-7');
        $this->assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('.p-pro-contact-status--strip'));

        // The arrival has passed without an answer: expired, though the stay isn't over yet
        static::getContainer()->get(Connection::class)->executeStatement(
            'UPDATE request SET arrival = ? WHERE id = ?',
            [new DateTime('-2 days')->format('Y-m-d'), $request->getId()]
        );
        $crawler = $client->request('GET', '/members/member-7');
        $this->assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter('.p-pro-contact-status--strip'));
    }
}
