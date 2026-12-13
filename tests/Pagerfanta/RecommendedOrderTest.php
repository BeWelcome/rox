<?php

namespace App\Tests\Pagerfanta;

use App\Entity\Member;
use App\Form\CustomDataClass\SearchFormRequest;
use App\Pagerfanta\SearchAdapter;
use App\Repository\MemberRepository;
use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\MockClock;

/**
 * The recommended order of a member search: hosts first, then fuller and more recently active profiles, shuffled
 * within each group so each searcher sees their own order, which stays the same for a week.
 *
 * Every test builds its own members in a place where nobody else lives, so the fixtures' random values play no part.
 */
#[Group('integration')]
final class RecommendedOrderTest extends KernelTestCase
{
    private EntityManagerInterface $entityManager;
    private Connection $connection;
    private int $place;
    private int $template;
    private int $created = 0;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->entityManager = static::getContainer()->get(EntityManagerInterface::class);
        $this->connection = $this->entityManager->getConnection();
        $this->place = (int) $this->connection->fetchOne(
            'SELECT l.geoname_id FROM location l
             WHERE NOT EXISTS (SELECT 1 FROM address a WHERE a.location = l.geoname_id)
             ORDER BY l.geoname_id LIMIT 1'
        );
        self::assertGreaterThan(0, $this->place, 'the fixtures have a place where nobody lives');
        $this->template = (int) $this->connection->fetchOne(
            "SELECT m.id FROM member m JOIN address a ON a.member_id = m.id AND a.active = 1
             WHERE m.Status = 'Active' ORDER BY m.id LIMIT 1"
        );
        self::assertGreaterThan(0, $this->template, 'the fixtures have an active member with an address');
    }

    public function testHostsComeFirst(): void
    {
        $guest1 = $this->member(hosting: 'no');
        $host1 = $this->member(hosting: 'yes');
        $guest2 = $this->member(hosting: 'no');
        $host2 = $this->member(hosting: 'yes');

        $order = $this->search($this->searcher(), $this->monday());

        self::assertEqualsCanonicalizing([$host1, $host2], \array_slice($order, 0, 2));
        self::assertEqualsCanonicalizing([$guest1, $guest2], \array_slice($order, 2, 2));
    }

    public function testTwoSearchersSeeTheirOwnOrderWithinATier(): void
    {
        $hosts = $this->tier(12);

        $first = $this->search($this->searcher(0), $this->monday());
        $second = $this->search($this->searcher(1), $this->monday());

        self::assertEqualsCanonicalizing($hosts, $first);
        self::assertEqualsCanonicalizing($hosts, $second);
        self::assertNotSame($first, $second, 'the chance of two equal orders of 12 is 1 in 479 million');
    }

    public function testPagesFollowOneAnotherWithoutRepeatsOrGaps(): void
    {
        $this->tier(12);
        $searcher = $this->searcher();
        $whole = $this->search($searcher, $this->monday());

        $paged = [
            ...$this->search($searcher, $this->monday(), 0, 5),
            ...$this->search($searcher, $this->monday(), 5, 5),
            ...$this->search($searcher, $this->monday(), 10, 5),
        ];

        self::assertSame($whole, $paged);
    }

    public function testTheOrderStaysTheSameAllWeek(): void
    {
        $this->tier(12);
        $searcher = $this->searcher();

        self::assertSame(
            $this->search($searcher, $this->monday()),
            $this->search($searcher, $this->monday()->modify('+6 days 23:59:59'))
        );
    }

    public function testTheOrderChangesOnMondayAtMidnightUtc(): void
    {
        $this->tier(12);
        $searcher = $this->searcher();
        $sunday = $this->monday()->modify('+6 days 23:59:59');

        self::assertNotSame(
            $this->search($searcher, $sunday),
            $this->search($searcher, $sunday->modify('+1 second'))
        );
    }

    public function testTheOrderGoesByUtcNotTheServersTimezone(): void
    {
        $this->tier(12);
        $searcher = $this->searcher();

        // Monday 00:30 in Berlin is still Sunday 23:30 in UTC
        self::assertSame(
            $this->search($searcher, $this->monday()->modify('-1 hour')),
            $this->search($searcher, new DateTimeImmutable('2026-11-23 00:30:00', new DateTimeZone('Europe/Berlin')))
        );
    }

    public function testAWeekAcrossNewYearKeepsOneOrder(): void
    {
        $this->tier(12);
        $searcher = $this->searcher();

        // Thursday 2026-12-31 and Friday 2027-01-01 are both in ISO week 2026-W53
        self::assertSame(
            $this->search($searcher, new DateTimeImmutable('2026-12-31 12:00:00', new DateTimeZone('UTC'))),
            $this->search($searcher, new DateTimeImmutable('2027-01-01 12:00:00', new DateTimeZone('UTC')))
        );
    }

    public function testNotSayingTiesWithNotHosting(): void
    {
        $notSaying = $this->member(hosting: null);
        $notHosting = $this->member(hosting: 'no');
        $host = $this->member(hosting: 'yes');
        $orders = $this->ordersOverSearchersAndWeeks();

        foreach ($orders as $order) {
            self::assertSame($host, $order[0]);
        }
        self::assertTrue($this->bothWaysRound($orders, $notSaying, $notHosting));
    }

    public function testFullerProfilesComeFirstAmongHosts(): void
    {
        $empty = $this->member();
        $both = $this->member(picture: true, aboutMe: true);
        $picture = $this->member(picture: true);
        $aboutMe = $this->member(aboutMe: true);
        $guestWithBoth = $this->member(hosting: 'no', picture: true, aboutMe: true);

        self::assertSame(
            [$both, $aboutMe, $picture, $empty, $guestWithBoth],
            $this->search($this->searcher(), $this->monday())
        );
    }

    public function testHostingInterestCountsInBands(): void
    {
        $low = [$this->member(interest: null), $this->member(interest: 1), $this->member(interest: 3)];
        $medium = [$this->member(interest: 4), $this->member(interest: 7)];
        $high = [$this->member(interest: 8), $this->member(interest: 10)];
        $orders = $this->ordersOverSearchersAndWeeks();

        foreach ($orders as $order) {
            self::assertEqualsCanonicalizing($high, \array_slice($order, 0, 2));
            self::assertEqualsCanonicalizing($medium, \array_slice($order, 2, 2));
            self::assertEqualsCanonicalizing($low, \array_slice($order, 4, 3));
        }
        self::assertTrue($this->bothWaysRound($orders, $high[0], $high[1]), 'interest 8 and 10 tie');
        self::assertTrue($this->bothWaysRound($orders, $low[0], $low[1]), 'no interest and interest 1 tie');
    }

    public function testRecentVisitorsComeFirstCountedFromTheStartOfTheWeek(): void
    {
        $recent = [$this->member(lastVisit: '-1 day'), $this->member(lastVisit: '-29 days')];
        $lapsed = [$this->member(lastVisit: '-31 days'), $this->member(lastVisit: '-179 days')];
        $old = [$this->member(lastVisit: '-181 days'), $this->member(lastVisit: '-3 years'), $this->member(lastVisit: null)];
        $wednesday = $this->monday()->modify('+2 days 12:00');

        $order = $this->search($this->searcher(), $wednesday);

        self::assertEqualsCanonicalizing($recent, \array_slice($order, 0, 2));
        self::assertEqualsCanonicalizing($lapsed, \array_slice($order, 2, 2));
        self::assertEqualsCanonicalizing($old, \array_slice($order, 4, 3));
    }

    public function testTheAccommodationOrderStaysStrict(): void
    {
        $guest = $this->member(hosting: 'no', interest: 10);
        $keen = $this->member(interest: 10);
        $willing = $this->member(interest: 9);
        $able = $this->member(interest: 8);

        foreach ([0, 1] as $searcher) {
            self::assertSame(
                [$keen, $willing, $able, $guest],
                $this->search($this->searcher($searcher), $this->monday(), order: MemberRepository::ORDER_ACCOMMODATION)
            );
        }
    }

    /**
     * The orders two searchers see over ten weeks.
     *
     * @return list<list<string>>
     */
    private function ordersOverSearchersAndWeeks(): array
    {
        $orders = [];
        for ($searcher = 0; $searcher < 2; ++$searcher) {
            for ($week = 0; $week < 10; ++$week) {
                $orders[] = $this->search($this->searcher($searcher), $this->monday()->modify("+{$week} weeks"));
            }
        }

        return $orders;
    }

    /**
     * Whether one member comes before the other in some orders and after it in others.
     *
     * @param list<list<string>> $orders
     */
    private function bothWaysRound(array $orders, string $one, string $other): bool
    {
        $oneFirst = \count(array_filter(
            $orders,
            static fn (array $order): bool => array_search($one, $order, true) < array_search($other, $order, true)
        ));

        return $oneFirst > 0 && $oneFirst < \count($orders);
    }

    /**
     * Members alike in everything the tiers look at.
     *
     * @return list<string>
     */
    private function tier(int $count): array
    {
        $members = [];
        for ($i = 0; $i < $count; ++$i) {
            $members[] = $this->member();
        }

        return $members;
    }

    /**
     * The usernames found, in order.
     *
     * @return list<string>
     */
    private function search(Member $searcher, DateTimeImmutable $now, int $offset = 0, int $length = 100, ?int $order = null): array
    {
        $request = new SearchFormRequest();
        $request->location_geoname_id = (string) $this->place;
        $request->distance = 0;
        $request->last_active = 0;
        $request->can_host = 0;
        $request->accommodation_yes = false;
        $request->accommodation_no = false;
        if (null !== $order) {
            $request->order = $order;
        }

        $adapter = new SearchAdapter($request, $this->entityManager, $searcher, new MockClock($now));

        return array_map(
            static fn ($result): string => $result->member->getUsername(),
            [...$adapter->getSlice($offset, $length)]
        );
    }

    /**
     * A member living in the test place, made from a copy of a fixture member.
     *
     * @param string|null $hosting   'yes', 'no' or null (not said)
     * @param bool        $picture   has a profile picture
     * @param bool        $aboutMe   has an About Me text
     * @param int|null    $interest  hosting interest, 1 to 10
     * @param string|null $lastVisit last visit relative to the test week's Monday, null for never
     */
    private function member(
        ?string $hosting = 'yes',
        bool $picture = false,
        bool $aboutMe = false,
        ?int $interest = 5,
        ?string $lastVisit = '-10 days',
    ): string {
        $username = 'rec-' . (++$this->created);
        $columns = array_values(array_filter(
            $this->connection->fetchFirstColumn(
                "SELECT COLUMN_NAME FROM information_schema.COLUMNS
                 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'member' ORDER BY ORDINAL_POSITION"
            ),
            static fn (string $column): bool => 'id' !== $column
        ));
        $overrides = [
            'Username' => ':username',
            'Status' => "'Active'",
            'Accommodation' => ':hosting',
            'HostingInterest' => ':interest',
            'LastActive' => ':lastVisit',
            'MaxGuests' => '1',
        ];
        $select = array_map(
            static fn (string $column): string => $overrides[$column] ?? '`' . $column . '`',
            $columns
        );
        $this->connection->executeStatement(
            \sprintf(
                'INSERT INTO member (%s) SELECT %s FROM member WHERE id = :template',
                implode(', ', array_map(static fn (string $column): string => '`' . $column . '`', $columns)),
                implode(', ', $select)
            ),
            [
                'username' => $username,
                'hosting' => $hosting,
                'interest' => $interest,
                'lastVisit' => null === $lastVisit ? null : $this->monday()->modify($lastVisit)->format('Y-m-d H:i:s'),
                'template' => $this->template,
            ]
        );
        $id = (int) $this->connection->lastInsertId();
        $this->connection->executeStatement(
            'INSERT INTO address (member_id, location, active) VALUES (?, ?, 1)',
            [$id, $this->place]
        );
        if ($picture) {
            $this->connection->executeStatement(
                "INSERT INTO member_photo (member_id, FilePath, created) VALUES (?, 'photo.jpg', NOW())",
                [$id]
            );
        }
        if ($aboutMe) {
            $this->connection->executeStatement(
                "INSERT INTO member_translation (object_id, locale, field, content) VALUES (?, 'en', 'aboutMe', 'Hello')",
                [$id]
            );
        }

        return $username;
    }

    private function searcher(int $which = 0): Member
    {
        $ids = $this->connection->fetchFirstColumn("SELECT id FROM member WHERE Status = 'Active' ORDER BY id LIMIT 2");

        return $this->entityManager->getRepository(Member::class)->find($ids[$which]);
    }

    /**
     * Monday 2026-11-23 00:00 UTC, the start of ISO week 2026-W48.
     */
    private function monday(): DateTimeImmutable
    {
        return new DateTimeImmutable('2026-11-23 00:00:00', new DateTimeZone('UTC'));
    }
}
