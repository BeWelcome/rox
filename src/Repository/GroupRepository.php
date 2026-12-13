<?php

namespace App\Repository;

use App\Doctrine\GroupMembershipStatusType;
use App\Doctrine\MemberStatusType;
use App\Dto\GroupSearch;
use App\Entity\ForumPost;
use App\Entity\ForumThread;
use App\Entity\Group;
use App\Entity\GroupCategory;
use App\Entity\GroupMembership;
use App\Entity\Location;
use App\Entity\Member;
use DateTimeImmutable;
use Doctrine\ORM\EntityRepository;
use Doctrine\ORM\Query\Expr\Join;
use Doctrine\ORM\QueryBuilder;
use Doctrine\ORM\Tools\Pagination\Paginator;

/**
 * @extends EntityRepository<Group>
 */
class GroupRepository extends EntityRepository
{
    private const array ORDERS = [
        'nameasc' => ['g.name', 'ASC'],
        'namedesc' => ['g.name', 'DESC'],
        'membersasc' => ['memberCount', 'ASC'],
        'membersdesc' => ['memberCount', 'DESC'],
        'actasc' => ['lastActivity', 'ASC'],
        'actdesc' => ['lastActivity', 'DESC'],
        'createdasc' => ['g.created', 'ASC'],
        'createddesc' => ['g.created', 'DESC'],
    ];

    /**
     * Approved groups matching the search, each row the group (key 0) with its number of members (memberCount),
     * of members who joined during the last two weeks (newMemberCount) and the time of its newest post (lastActivity).
     * Archived groups only come when the search asks for them.
     */
    public function createSearchQueryBuilder(GroupSearch $search): QueryBuilder
    {
        $queryBuilder = $this->createListQueryBuilder($search->order)
            ->andWhere('g.approved = :approved')
            ->setParameter('approved', Group::APPROVED)
            ->andWhere($search->archived ? 'g.name LIKE :archived' : 'g.name NOT LIKE :archived')
            ->setParameter('archived', addcslashes(GroupSearch::ARCHIVED_PREFIX, '%_') . '%');

        // the agora is pinned above the unfiltered list (group/_agora_banner.html.twig)
        if (!$search->isFiltered()) {
            $queryBuilder
                ->andWhere('g.id <> :agora')
                ->setParameter('agora', Group::BEWELCOME);
        }

        $nameParts = $search->getNameParts();
        if ([] !== $nameParts) {
            $orX = $queryBuilder->expr()->orX();
            foreach ($nameParts as $i => $part) {
                $orX->add('g.name LIKE :name' . $i);
                $queryBuilder->setParameter('name' . $i, '%' . addcslashes($part, '%_') . '%');
            }
            $queryBuilder->andWhere($orX);
        }

        if (null !== $search->category) {
            $queryBuilder
                ->andWhere(':category MEMBER OF g.categories')
                ->setParameter('category', $search->category);
        }

        if (null !== $search->location) {
            // the location itself or anything in it; for a place (not a country or a region) with a distance also the
            // groups around it: Seyssins finds the group of Grenoble
            $in = 'l.geonameId = :location OR IDENTITY(l.country) = :location OR IDENTITY(l.admin1) = :location'
                . ' OR IDENTITY(l.admin2) = :location OR IDENTITY(l.admin3) = :location OR IDENTITY(l.admin4) = :location';
            $place = $this->getEntityManager()->find(Location::class, $search->location);
            $queryBuilder
                ->join('g.location', 'l')
                ->setParameter('location', $search->location);
            if (0 < $search->distance && null !== $place && 'A' !== $place->getFeatureClass() && null !== $place->getLatitude()) {
                $queryBuilder
                    ->andWhere($in . ' OR ST_Distance_Sphere(l.coordinates, ST_GeomFromText(:centerPoint, 0)) <= :radius')
                    ->setParameter('centerPoint', \sprintf('POINT(%F %F)', $place->getLongitude(), $place->getLatitude()))
                    ->setParameter('radius', $search->distance * 1000);
            } else {
                $queryBuilder->andWhere($in);
            }
        }

        return $queryBuilder;
    }

    /**
     * The groups the member is in, rows as in createSearchQueryBuilder().
     */
    /**
     * The groups the member is in; the agora only with $withAgora (it is pinned above the lists, everyone is in it).
     */
    public function createMyGroupsQueryBuilder(Member $member, string $order = 'nameasc', bool $withAgora = true): QueryBuilder
    {
        $queryBuilder = $this->createListQueryBuilder($order)
            ->join('g.groupMemberships', 'mine', Join::WITH, 'mine.member = :member AND mine.status = :in')
            ->setParameter('member', $member)
            ->setParameter('in', GroupMembershipStatusType::CURRENT_MEMBER);
        if (!$withAgora) {
            $queryBuilder
                ->andWhere('g.id <> :agora')
                ->setParameter('agora', Group::BEWELCOME);
        }

        return $queryBuilder;
    }

    /**
     * Groups near a place for "Groups near you": in the place itself, else in its region (admin1), else in its
     * country; the most members first. Null when there are none in the country either.
     *
     * @return array{area: Location, groups: list<array<int|string, mixed>>, country: ?Location, countryCount: int}|null
     */
    public function findNear(Location $place, int $limit): ?array
    {
        $country = $place->getCountry();
        foreach (array_filter([$place, $place->getAdmin1(), $country]) as $area) {
            $groups = $this->createSearchQueryBuilder(new GroupSearch(location: $area->getGeonameId(), order: 'membersdesc'))
                ->setMaxResults($limit)
                ->getQuery()
                ->getResult();
            if ([] !== $groups) {
                $countryCount = null === $country ? 0 : \count(new Paginator(
                    $this->createSearchQueryBuilder(new GroupSearch(location: $country->getGeonameId()))->getQuery(),
                    false,
                ));

                return ['area' => $area, 'groups' => $groups, 'country' => $country, 'countryCount' => $countryCount];
            }
        }

        return null;
    }

    /**
     * The member's membership status in the group (GroupMembershipStatusType), null if they never had one.
     */
    public function findMembershipStatus(Group $group, Member $member): ?string
    {
        $status = $this->getEntityManager()->createQueryBuilder()
            ->select('gm.status')
            ->from(GroupMembership::class, 'gm')
            ->where('gm.group = :group')
            ->andWhere('gm.member = :member')
            ->setParameter('group', $group)
            ->setParameter('member', $member)
            ->getQuery()
            ->getOneOrNullResult();

        return null === $status ? null : $status['status'];
    }

    /**
     * The group's current members whose accounts are active, newest first, with their memberships.
     */
    public function createMembersQueryBuilder(Group $group): QueryBuilder
    {
        return $this->getEntityManager()->createQueryBuilder()
            ->select('gm', 'm')
            ->from(GroupMembership::class, 'gm')
            ->join('gm.member', 'm')
            ->where('gm.group = :group')
            ->andWhere('gm.status = :in')
            ->andWhere('m.status IN (:active)')
            ->setParameter('group', $group)
            ->setParameter('in', GroupMembershipStatusType::CURRENT_MEMBER)
            ->setParameter('active', MemberStatusType::ACTIVE_ALL_ARRAY)
            ->orderBy('gm.created', 'DESC');
    }

    public function countMembers(Group $group): int
    {
        return (int) $this->createMembersQueryBuilder($group)
            ->select('COUNT(gm.id)')
            ->resetDQLPart('orderBy')
            ->getQuery()
            ->getSingleScalarResult();
    }

    /**
     * Gets all groups which name uses any of the provided name parts.
     *
     * @return array
     */
    public function findByNameParts(array $nameParts)
    {
        $qb = $this->createQueryBuilder('g');
        for ($i = 0; $i < \count($nameParts); ++$i) {
            $qb->orWhere('g.name like :part' . $i)
                ->setParameter('part' . $i, '%' . $nameParts[$i] . '%');
        }
        $qb->setMaxResults(12);

        return $qb
            ->getQuery()
            ->getResult();
    }

    /**
     * The groups in a category, by name.
     *
     * @return list<Group>
     */
    public function findInCategory(GroupCategory $category): array
    {
        return $this->createQueryBuilder('g')
            ->join('g.categories', 'c')
            ->where('c = :category')
            ->setParameter('category', $category)
            ->orderBy('g.name', 'ASC')
            ->getQuery()
            ->getResult();
    }

    /**
     * The approved groups not in a category, by name, with their categories (to tell those that are full).
     *
     * @return list<Group>
     */
    public function findApprovedNotInCategory(GroupCategory $category): array
    {
        return $this->createQueryBuilder('g')
            ->select('g', 'c')
            ->leftJoin('g.categories', 'c')
            ->where('g.approved = :approved')
            ->andWhere(':category NOT MEMBER OF g.categories')
            ->setParameter('approved', Group::APPROVED)
            ->setParameter('category', $category)
            ->orderBy('g.name', 'ASC')
            ->getQuery()
            ->getResult();
    }

    /**
     * @param list<Group> $groups
     *
     * @return array<int, int> the number of current members of each group, by group id
     */
    public function countMembersOfGroups(array $groups): array
    {
        if ([] === $groups) {
            return [];
        }
        $rows = $this->getEntityManager()->createQueryBuilder()
            ->select('IDENTITY(gm.group) AS groupId', 'COUNT(gm.id) AS members')
            ->from(GroupMembership::class, 'gm')
            ->join('gm.member', 'm')
            ->where('gm.group IN (:groups)')
            ->andWhere('gm.status = :in')
            ->andWhere('m.status IN (:active)')
            ->setParameter('groups', $groups)
            ->setParameter('in', GroupMembershipStatusType::CURRENT_MEMBER)
            ->setParameter('active', MemberStatusType::ACTIVE_ALL_ARRAY)
            ->groupBy('gm.group')
            ->getQuery()
            ->getArrayResult();

        return array_column(array_map(static fn (array $row): array => [(int) $row['groupId'], (int) $row['members']], $rows), 1, 0);
    }

    private function createListQueryBuilder(string $order): QueryBuilder
    {
        $entityManager = $this->getEntityManager();
        $members = $entityManager->createQueryBuilder()
            ->select('COUNT(gm1.id)')
            ->from(GroupMembership::class, 'gm1')
            ->join('gm1.member', 'm1')
            ->where('gm1.group = g')
            ->andWhere('gm1.status = :in1')
            ->andWhere('m1.status IN (:active1)');
        $newMembers = $entityManager->createQueryBuilder()
            ->select('COUNT(gm2.id)')
            ->from(GroupMembership::class, 'gm2')
            ->join('gm2.member', 'm2')
            ->where('gm2.group = g')
            ->andWhere('gm2.status = :in1')
            ->andWhere('m2.status IN (:active1)')
            ->andWhere('gm2.created >= :newSince');
        $lastActivity = $entityManager->createQueryBuilder()
            ->select('MAX(p3.created)')
            ->from(ForumThread::class, 't3')
            ->join(ForumPost::class, 'p3', Join::WITH, 't3.lastPost = p3')
            ->where('t3.group = g')
            ->andWhere("t3.deleted = 'NotDeleted'");

        [$sort, $direction] = self::ORDERS[$order] ?? self::ORDERS['nameasc'];

        return $this->createQueryBuilder('g')
            ->addSelect('(' . $members->getDQL() . ') AS memberCount')
            ->addSelect('(' . $newMembers->getDQL() . ') AS newMemberCount')
            ->addSelect('(' . $lastActivity->getDQL() . ') AS lastActivity')
            ->setParameter('in1', GroupMembershipStatusType::CURRENT_MEMBER)
            ->setParameter('active1', MemberStatusType::ACTIVE_ALL_ARRAY)
            ->setParameter('newSince', new DateTimeImmutable('-2 weeks'))
            ->orderBy($sort, $direction)
            ->addOrderBy('g.name', 'ASC');
    }
}
