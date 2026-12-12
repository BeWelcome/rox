<?php

namespace App\Tests\Controller;

use App\Entity\ForumThread;
use App\Entity\Group as GroupEntity;
use App\Entity\GroupCategory;
use App\Entity\Location;
use App\Entity\Member;
use App\Model\ForumModel;
use DateTime;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The group pages that moved from the legacy code: search, my groups, a group's page and members, the pictures.
 */
#[Group('integration')]
final class GroupPagesTest extends WebTestCase
{
    private const int GERMANY = 2921044;
    private const int BERLIN = 2950159;
    private const int INDONESIA = 1643084;

    private KernelBrowser $client;
    private EntityManagerInterface $entityManager;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->entityManager = static::getContainer()->get(EntityManagerInterface::class);
        $this->client->loginUser($this->getMember('member-2'));
    }

    public function testTheSearchListsTheApprovedGroups(): void
    {
        $this->entityManager->getConnection()->executeStatement(
            "UPDATE `group` SET approved = 0 WHERE name = 'Vegan Travelers'"
        );

        $crawler = $this->client->request('GET', '/groups/search');

        self::assertResponseIsSuccessful();
        $names = $crawler->filter('.p-group-card__name')->each(static fn ($link) => $link->text());
        self::assertContains('Hiking Enthusiasts', $names);
        self::assertContains('Language Exchange', $names);
        self::assertNotContains('Vegan Travelers', $names, 'groups waiting for approval are left out');
        // the agora is pinned first, apart from the groups found
        self::assertNotContains('BeWelcome Agora', $names);
        self::assertSelectorTextContains('.p-groups__list > .p-group-card--pinned:first-child', 'BeWelcome Agora');
    }

    public function testArchivedGroupsHaveTheirOwnTab(): void
    {
        $this->entityManager->getConnection()->executeStatement(
            "UPDATE `group` SET name = '[Archived] Vegan Travelers', approved = 1 WHERE name = 'Vegan Travelers'"
        );

        $all = $this->client->request('GET', '/groups/search');
        self::assertNotContains('Vegan Travelers', $all->filter('.p-group-card__name')->each(static fn ($link) => $link->text()));
        self::assertCount(1, $all->filter('.p-groups__tab--archived'));

        $archived = $this->client->request('GET', '/groups/search', ['archived' => 1]);
        self::assertResponseIsSuccessful();
        self::assertSame(['Vegan Travelers'], $archived->filter('.p-group-card__name')->each(static fn ($link) => $link->text()));
        self::assertCount(1, $archived->filter('.p-group-card__archived'));
        self::assertCount(1, $archived->filter('.p-groups__tab--archived.is-active'));
    }

    public function testTheSearchFiltersByName(): void
    {
        $crawler = $this->client->request('GET', '/groups/search', ['name' => 'hiking']);

        self::assertSame(['Hiking Enthusiasts'], $crawler->filter('.p-group-card__name')->each(static fn ($link) => $link->text()));
    }

    public function testTheSearchFiltersByCategory(): void
    {
        $category = new GroupCategory()->setName('en', 'Languages');
        $this->entityManager->persist($category);
        $this->getGroup('Language Exchange')->addCategory($category);
        $this->entityManager->flush();

        $crawler = $this->client->request('GET', '/groups/search', ['category' => $category->getId()]);

        self::assertSame(['Language Exchange'], $crawler->filter('.p-group-card__name')->each(static fn ($link) => $link->text()));
    }

    public function testTheLocationFilterFindsTheGroupsInPlacesWithinIt(): void
    {
        $this->getGroup('Hiking Enthusiasts')->setLocation($this->entityManager->find(Location::class, self::BERLIN));
        $this->entityManager->flush();

        $inGermany = $this->client->request('GET', '/groups/search', ['location' => self::GERMANY]);
        self::assertSame(['Hiking Enthusiasts'], $inGermany->filter('.p-group-card__name')->each(static fn ($link) => $link->text()));

        $inIndonesia = $this->client->request('GET', '/groups/search', ['location' => self::INDONESIA]);
        self::assertCount(0, $inIndonesia->filter('.p-group-card__name'));
    }

    /**
     * A place with a distance finds the groups of the places around it too (Seyssins the group of Grenoble), not those
     * further away; without one only the place's own groups.
     */
    public function testAPlaceWithADistanceFindsTheGroupsAroundIt(): void
    {
        $germany = $this->entityManager->find(Location::class, self::GERMANY);
        $place = static fn (int $id, string $name, float $latitude, float $longitude): Location => new Location()
            ->setGeonameId($id)->setName($name)->setLatitude($latitude)->setLongitude($longitude)
            ->setFeatureClass('P')->setFeatureCode('PPL')->setCountry($germany);
        // Potsdam, about 27 km from Berlin; Hamburg, about 255 km
        $potsdam = $place(2852458, 'Potsdam', 52.39886, 13.06566);
        $hamburg = $place(2911298, 'Hamburg', 53.55073, 9.99302);
        foreach ([$potsdam, $hamburg] as $location) {
            if (null === $this->entityManager->find(Location::class, $location->getGeonameId())) {
                $this->entityManager->persist($location);
            }
        }
        $this->getGroup('Hiking Enthusiasts')->setLocation($this->entityManager->find(Location::class, self::BERLIN));
        $this->entityManager->flush();

        $placeOnly = $this->client->request('GET', '/groups/search', ['location' => 2852458, 'locationName' => 'Potsdam, Germany']);
        self::assertCount(0, $placeOnly->filter('.p-group-card__name'));
        self::assertSame(['+0 km Potsdam', '+10 km', '+25 km', '+50 km', '+100 km'], $placeOnly->filter('.p-groups__dist .dropdown-menu a')->each(static fn ($pill) => $pill->text()));

        // +50 km in the distance menu searches again around the place
        $nearby = $this->client->click($placeOnly->filter('.p-groups__dist .dropdown-menu a')->eq(3)->link());
        self::assertSame(['Hiking Enthusiasts'], $nearby->filter('.p-group-card__name')->each(static fn ($link) => $link->text()));

        $far = $this->client->request('GET', '/groups/search', ['location' => 2911298, 'distance' => 100]);
        self::assertCount(0, $far->filter('.p-group-card__name'));
    }

    public function testTheSearchOrdersByNumberOfMembers(): void
    {
        $crawler = $this->client->request('GET', '/groups/search', ['order' => 'membersdesc']);

        $names = $crawler->filter('.p-group-card__name')->each(static fn ($link) => $link->text());
        $counts = $crawler->filter('[data-member-count]')->each(static fn ($count) => (int) $count->attr('data-member-count'));
        self::assertNotEmpty($names);
        $sorted = $counts;
        rsort($sorted);
        self::assertSame($sorted, $counts);
    }

    public function testAnUnknownOrderIsABadRequest(): void
    {
        $this->client->request('GET', '/groups/search', ['order' => 'random']);

        self::assertResponseStatusCodeSame(400);
    }

    public function testFeaturedGroupsGoToTheSearch(): void
    {
        $this->client->request('GET', '/groups/featured');

        self::assertResponseRedirects('/groups/search', 301);
    }

    public function testMyGroupsListsTheGroupsTheMemberIsIn(): void
    {
        $member = $this->getMember('member-2');
        $this->join($member, GroupEntity::BEWELCOME);
        $this->join($member, $this->getGroup('Hiking Enthusiasts')->getId());

        $crawler = $this->client->request('GET', '/groups/mygroups');

        self::assertResponseIsSuccessful();
        $names = $crawler->filter('.p-group-card__name')->each(static fn ($link) => $link->text());
        self::assertNotContains('BeWelcome Agora', $names, 'the agora is pinned above the list');
        self::assertContains('Hiking Enthusiasts', $names);
        // the count leaves the agora out too
        self::assertSame((string) \count($names), $crawler->filter('.p-groups__tab.is-active .p-groups__count')->text());
    }

    public function testTheGroupPageShowsTheGroupAndItsLatestThreads(): void
    {
        $group = $this->getGroup('Hiking Enthusiasts');
        $group->setLocation($this->entityManager->find(Location::class, self::BERLIN));
        $this->entityManager->flush();

        $crawler = $this->client->request('GET', '/group/' . $group->getId());

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('h1', 'Hiking Enthusiasts');
        self::assertStringContainsString('Weekend hiking meetup - who is in?', $crawler->text());
        self::assertStringContainsString('Berlin, Germany', $crawler->text());
    }

    public function testTheGroupsMenuIsAboveThePageAndJoinIsForThoseWhoMay(): void
    {
        $group = $this->getGroup('Hiking Enthusiasts');
        $groupUrl = '/group/' . $group->getId();

        // member-2 is in the group: the menu's tabs, the discussions next to the members, a button for a topic
        $crawler = $this->client->request('GET', $groupUrl);
        self::assertCount(0, $crawler->filter('#sidebar'));
        self::assertSame($groupUrl, $crawler->filter('.p-group-head .p-hero__tab--active')->attr('href'));
        // no description in the fixtures: no description text, the discussions in the main column
        self::assertCount(0, $crawler->filter('.p-group-layout .p-group-description'));
        self::assertGreaterThan(0, $crawler->filter('.p-group-main .c-home-item')->count());
        self::assertCount(1, $crawler->filter('.p-group-side a[href="' . $groupUrl . '/members"]'));
        self::assertCount(1, $crawler->filter('.p-group-head__actions a[href="' . $groupUrl . '/new"]'));
        self::assertCount(0, $crawler->filter('.p-group-head__actions a[href$="/join"]'));
        // the member's settings and Leave are in the "…" menu, Delete only for the admins
        self::assertCount(1, $crawler->filter('.p-group-head__actions .p-group-head__menu a[href="' . $groupUrl . '/membersettings"]'));
        self::assertCount(1, $crawler->filter('.p-group-head__actions .p-group-head__menu a[href="' . $groupUrl . '/leave"]'));
        self::assertCount(0, $crawler->filter('.p-group-head__actions .p-group-head__menu a[href="' . $groupUrl . '/delete"]'));
        self::assertSame(
            [$groupUrl, $groupUrl . '/forum', $groupUrl . '/rules', $groupUrl . '/wiki', $groupUrl . '/members'],
            $crawler->filter('.p-group-head .p-hero__tab')->each(static fn ($tab): string => (string) $tab->attr('href')),
        );
        // the threads in the group's page don't name the group again
        self::assertGreaterThan(0, $crawler->filter('.c-home-item')->count());
        self::assertCount(0, $crawler->filter('.c-home-item a[href="' . $groupUrl . '"]'));

        $connection = $this->entityManager->getConnection();
        $memberId = $this->getMember('member-2')->getId();
        $connection->executeStatement(
            'DELETE FROM group_membership WHERE group_id = ? AND member_id = ?',
            [$group->getId(), $memberId],
        );
        $crawler = $this->client->request('GET', $groupUrl);
        self::assertCount(1, $crawler->filter('.p-group-head__actions a[href="' . $groupUrl . '/join"]'));
        self::assertCount(0, $crawler->filter('.p-group-head__actions .p-group-head__menu a[href="' . $groupUrl . '/leave"]'));

        // waiting to be let in: no Join
        $connection->executeStatement(
            "INSERT INTO group_membership (group_id, member_id, status, created, updated)
             VALUES (?, ?, 'WantToBeIn', NOW(), NOW())",
            [$group->getId(), $memberId],
        );
        $this->entityManager->clear();
        $crawler = $this->client->request('GET', $groupUrl);
        self::assertCount(0, $crawler->filter('.p-group-head__actions a'));
    }

    public function testMembersOnlyGroupsHideTheirThreadsFromOtherMembers(): void
    {
        $group = $this->getGroup('Hiking Enthusiasts');
        $group->setMembersOnly(true);
        $this->entityManager->flush();
        $this->entityManager->getConnection()->executeStatement(
            'DELETE FROM group_membership WHERE group_id = ? AND member_id = ?',
            [$group->getId(), $this->getMember('member-2')->getId()],
        );

        $crawler = $this->client->request('GET', '/group/' . $group->getId());

        self::assertResponseIsSuccessful();
        self::assertStringNotContainsString('Weekend hiking meetup - who is in?', $crawler->text());
    }

    /**
     * The group's page lists its latest topics by the rule its forum page has: a topic for the group only is for its
     * members, one for the moderators for them.
     */
    public function testTheGroupPageLeavesOutTheTopicsTheReaderMayNotRead(): void
    {
        $title = 'Weekend hiking meetup - who is in?';
        $group = $this->getGroup('Hiking Enthusiasts');
        $connection = $this->entityManager->getConnection();
        $latestTopics = function (string $username) use ($group): string {
            $this->client->loginUser($this->getMember($username));

            return $this->client->request('GET', '/group/' . $group->getId())->filter('main')->text();
        };
        $connection->executeStatement(
            'DELETE FROM group_membership WHERE group_id = ? AND member_id = ?',
            [$group->getId(), $this->getMember('member-2')->getId()],
        );
        self::assertStringContainsString($title, $latestTopics('member-2'), 'a topic for all members');

        $connection->executeStatement("UPDATE forum_thread SET ThreadVisibility = 'GroupOnly' WHERE title = ?", [$title]);
        self::assertStringNotContainsString($title, $latestTopics('member-2'), 'for the group only, a member outside');
        $this->join($this->getMember('member-2'), $group->getId());
        self::assertStringContainsString($title, $latestTopics('member-2'), 'for the group only, a member of the group');

        $connection->executeStatement("UPDATE forum_thread SET ThreadVisibility = 'ModeratorOnly' WHERE title = ?", [$title]);
        self::assertStringNotContainsString($title, $latestTopics('member-2'), 'for the moderators, a member of the group');
        // bwadmin is a forum moderator in the fixtures
        self::assertStringContainsString($title, $latestTopics('bwadmin'), 'for the moderators, a moderator');
    }

    public function testTheAgoraCardNamesNoTopicTheReaderMayNotRead(): void
    {
        $connection = $this->entityManager->getConnection();
        $latest = $connection->fetchAssociative(
            "SELECT t.id, t.title FROM forum_thread t JOIN forum_post p ON p.id = t.last_postid
             WHERE t.IdGroup = 0 AND t.ThreadDeleted = 'NotDeleted' ORDER BY p.create_time DESC LIMIT 1",
        );
        self::assertNotFalse($latest, 'the fixtures have a topic in the Agora');

        $card = $this->client->request('GET', '/groups/search')->filter('.p-group-card--pinned');
        self::assertStringContainsString($latest['title'], $card->text());

        $connection->executeStatement("UPDATE forum_thread SET ThreadVisibility = 'ModeratorOnly' WHERE id = ?", [$latest['id']]);
        $card = $this->client->request('GET', '/groups/search')->filter('.p-group-card--pinned');
        self::assertCount(1, $card);
        self::assertStringNotContainsString($latest['title'], $card->text());
    }

    public function testAGroupWaitingForApprovalSendsOtherMembersBackToTheSearch(): void
    {
        $group = $this->getGroup('Vegan Travelers');
        $group->setApproved(GroupEntity::NOT_APPROVED);
        $this->entityManager->flush();

        $this->client->request('GET', '/group/' . $group->getId());

        self::assertResponseRedirects('/groups/search');
    }

    public function testTheMembersPageListsTheCurrentMembers(): void
    {
        $group = $this->getGroup('Hiking Enthusiasts');
        $usernames = $this->entityManager->getConnection()->fetchFirstColumn(
            "SELECT m.Username FROM group_membership gm JOIN member m ON m.id = gm.member_id
             WHERE gm.group_id = ? AND gm.status = 'In'",
            [$group->getId()],
        );
        self::assertNotEmpty($usernames);

        $crawler = $this->client->request('GET', '/group/' . $group->getId() . '/members');

        self::assertResponseIsSuccessful();
        $listed = $crawler->filter('a.username')->each(static fn ($link) => $link->text());
        foreach ($usernames as $username) {
            self::assertContains($username, $listed);
        }
    }

    public function testThePicturesAreServed(): void
    {
        $group = $this->getGroup('Hiking Enthusiasts');

        $this->client->request('GET', '/group/realimg/' . $group->getId());
        self::assertResponseIsSuccessful();
        $this->client->request('GET', '/group/thumbimg/' . $group->getId());
        self::assertResponseIsSuccessful();

        // the BeWelcome group has no picture
        $this->client->request('GET', '/group/thumbimg/' . GroupEntity::BEWELCOME);
        self::assertResponseStatusCodeSame(404);
    }

    public function testASearchFindsTheAgoraLikeAnyGroup(): void
    {
        $crawler = $this->client->request('GET', '/groups/search', ['name' => 'Agora']);

        self::assertSame(['BeWelcome Agora'], $crawler->filter('.p-group-card__name')->each(static fn ($link) => $link->text()));
        self::assertSelectorNotExists('.p-group-card--pinned', 'a search shows no pinned agora');
    }

    public function testTheGroupsNearTheMembersPlaceAreShown(): void
    {
        // member-2 lives in Berlin (fixtures/address.yml)
        $this->getGroup('Hiking Enthusiasts')->setLocation($this->entityManager->find(Location::class, self::BERLIN));
        $this->entityManager->flush();

        $crawler = $this->client->request('GET', '/groups/search');

        self::assertResponseIsSuccessful();
        // the place picker offers the groups near the member's place
        self::assertSelectorTextContains('.p-groups__near', $this->trans('group.list.near', ['place' => 'Berlin']));
        self::assertStringContainsString('location=' . self::BERLIN, (string) $crawler->filter('.p-groups__near')->attr('href'));
    }

    public function testNoGroupsNearAreShownWithoutAny(): void
    {
        $this->client->request('GET', '/groups/search');

        self::assertSelectorNotExists('.p-groups__near');
    }

    public function testTheCategoriesAreInTheDropdownAndTheSheet(): void
    {
        $category = new GroupCategory()->setName('en', 'Outdoors')->setIcon('person-hiking');
        $this->entityManager->persist($category);
        $hiking = $this->getGroup('Hiking Enthusiasts');
        $hiking->addCategory($category);
        $hiking->setLocation($this->entityManager->find(Location::class, self::BERLIN));
        $this->entityManager->flush();

        $crawler = $this->client->request('GET', '/groups/search');

        // the category dropdown links to the groups in it, with their number
        $item = $crawler->filter('.p-groups__cat .p-groups__menu a')->reduce(static fn ($node) => str_contains($node->text(), 'Outdoors'));
        self::assertCount(1, $item);
        self::assertStringContainsString('category=' . $category->getId(), (string) $item->attr('href'));
        self::assertSame('1', $item->filter('span')->text());
        // the filters sheet of the phones has it as a chip
        self::assertCount(1, $crawler->filter('.p-groups-sheet input[name="category"][value="' . $category->getId() . '"]'));
    }

    public function testTheSubscriptionsTabListsTheFollowedTopicsUnreadFirst(): void
    {
        $member = $this->getMember('member-2');
        $forumModel = static::getContainer()->get(ForumModel::class);
        $thread = $this->entityManager->getRepository(ForumThread::class)->findOneBy(['deleted' => 'NotDeleted'], ['id' => 'ASC']);
        self::assertInstanceOf(ForumThread::class, $thread);
        $forumModel->subscribe($thread, $member)->setSubscribed(new DateTime('-10 years'));
        $this->entityManager->flush();

        $crawler = $this->client->request('GET', '/groups/subscriptions');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.p-groups__tab.is-active', $this->trans('group.list.subscriptions'));
        $row = $crawler->filter('.p-groups-subs__row')->first();
        self::assertStringContainsString('is-unread', (string) $row->attr('class'), 'a post newer than the subscription is unread');
        self::assertSelectorTextContains('.p-groups__count--new', $this->trans('group.list.subscriptions.new', ['count' => 1]));

        // opening the thread reads it
        $this->client->request('GET', $row->filter('a.c-home-item__title')->attr('href'));
        $crawler = $this->client->request('GET', '/groups/subscriptions');
        self::assertStringNotContainsString('is-unread', (string) $crawler->filter('.p-groups-subs__row')->first()->attr('class'));
        self::assertSelectorNotExists('.p-groups__count--new');
    }

    private function join(Member $member, int $groupId): void
    {
        $this->entityManager->getConnection()->executeStatement(
            'INSERT IGNORE INTO group_membership (member_id, group_id, status, notifications_enabled, created, updated)'
            . " VALUES (?, ?, 'In', 1, NOW(), NOW())",
            [$member->getId(), $groupId],
        );
    }

    private function getGroup(string $name): GroupEntity
    {
        $group = $this->entityManager->getRepository(GroupEntity::class)->findOneBy(['name' => $name]);
        self::assertInstanceOf(GroupEntity::class, $group);

        return $group;
    }

    private function getMember(string $username): Member
    {
        $member = static::getContainer()->get(EntityManagerInterface::class)
            ->getRepository(Member::class)->findOneBy(['username' => $username]);
        self::assertInstanceOf(Member::class, $member);

        return $member;
    }

    /**
     * A text as the page shows it: the test database may have no translations (CI), then the key.
     *
     * @param array<string, int|string> $parameters
     */
    private function trans(string $id, array $parameters = []): string
    {
        return static::getContainer()->get(TranslatorInterface::class)->trans($id, $parameters);
    }
}
