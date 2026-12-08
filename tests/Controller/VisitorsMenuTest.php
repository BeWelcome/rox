<?php

namespace App\Tests\Controller;

use App\Entity\Leg;
use App\Entity\Member;
use App\Model\TripModel;
use App\Repository\LegRepository;
use App\Service\VisitorsCount;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * My trips and Visitors are two pages: no tabs on My trips, Visitors in the member menu with the number of stops
 * its page lists.
 */
#[Group('integration')]
class VisitorsMenuTest extends WebTestCase
{
    public function testMyTripsHasNoTabsAndTheMenuLinksVisitors(): void
    {
        $client = static::createClient();
        $entityManager = static::getContainer()->get(EntityManagerInterface::class);
        $member = $entityManager->getRepository(Member::class)->findOneBy(['username' => 'member-2']);
        $client->loginUser($member);

        $crawler = $client->request('GET', '/trips');

        $this->assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter('.p-trips__tabs'));
        $visitors = $crawler->filter('#member_menu a.member-menu__item[href$="/visitors"]');
        self::assertCount(1, $visitors);

        /** @var LegRepository $legs */
        $legs = $entityManager->getRepository(Leg::class);
        $expected = $legs->countLegsInArea($member, static::getContainer()->get(TripModel::class)->getTripsRadius($member));
        $count = $visitors->filter('.member-menu__count');
        if (0 === $expected) {
            self::assertCount(0, $count);
        } else {
            self::assertSame($expected > 99 ? '99+' : (string) $expected, trim($count->text()));
        }
    }

    public function testTheCountIsForgotten(): void
    {
        static::createClient();
        $entityManager = static::getContainer()->get(EntityManagerInterface::class);
        $member = $entityManager->getRepository(Member::class)->findOneBy(['username' => 'member-2']);
        $visitorsCount = static::getContainer()->get(VisitorsCount::class);

        $first = $visitorsCount->count($member);
        $visitorsCount->forget($member);

        self::assertSame($first, $visitorsCount->count($member));
    }
}
