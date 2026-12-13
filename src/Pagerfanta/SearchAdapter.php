<?php

namespace App\Pagerfanta;

use App\Doctrine\CommentQualityType;
use App\Doctrine\MemberStatusType;
use App\Dto\MemberSearchResult;
use App\Entity\Location;
use App\Entity\Member;
use App\Entity\MemberPhoto;
use App\Entity\MemberTranslation;
use App\Entity\Message;
use App\Form\CustomDataClass\SearchFormRequest;
use App\Repository\MemberRepository;
use App\Repository\MessageRepository;
use App\Repository\PlacesInRectangle;
use DateTimeImmutable;
use DateTimeZone;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\QueryBuilder;
use Pagerfanta\Adapter\AdapterInterface;
use Psr\Clock\ClockInterface;

class SearchAdapter implements AdapterInterface
{
    /**
     * The hosting interest bands of the recommended order (the slider goes from 1 to 10): 8 to 10, 4 to 7, then the
     * rest with the members who did not set it. Provisional until the spread of the slider is known (#902).
     */
    private const int HOSTING_INTEREST_HIGH = 8;
    private const int HOSTING_INTEREST_MEDIUM = 4;

    /**
     * The last visit groups of the recommended order, in days (months differ in length): within 30 days, within 180,
     * then longer ago or never.
     */
    private const int RECENT_VISIT_DAYS = 30;
    private const int LAPSED_VISIT_DAYS = 180;

    /** @var list<int>|null */
    private ?array $placesInRectangle = null;

    /**
     * The ISO week the recommended order is shuffled for, read once: a page runs the sorting twice (the ids, then
     * the members), and both must use the same week.
     */
    private readonly string $week;

    /**
     * Monday 00:00 UTC of that week: the last visits are counted back from it, so nobody changes group mid-week.
     */
    private readonly DateTimeImmutable $weekStart;

    public function __construct(
        private readonly SearchFormRequest $searchRequest,
        private readonly EntityManagerInterface $entityManager,
        private readonly Member $currentUser,
        ClockInterface $clock,
    ) {
        $now = DateTimeImmutable::createFromInterface($clock->now())->setTimezone(new DateTimeZone('UTC'));
        $this->week = $now->format('o-\\WW');
        $this->weekStart = $now->setISODate((int) $now->format('o'), (int) $now->format('W'))->setTime(0, 0);
    }

    public function getNbResults(): int
    {
        $isDistanceSearch = $this->searchRequest->distance > 0 && $this->searchRequest->location_latitude && $this->searchRequest->location_longitude;

        $qb = $this->entityManager->createQueryBuilder();

        if ($isDistanceSearch) {
            $qb->select('COUNT(DISTINCT m.id)')
                ->from(Location::class, 'l')
                ->join('App\Entity\Address', 'a', 'WITH', 'a.location = l.geonameId AND a.active = 1')
                ->join('a.member', 'm');
        } else {
            $qb->select('COUNT(DISTINCT m.id)')
                ->from(Member::class, 'm');
        }

        $this->applySearchFilters($qb);

        return (int) $qb->getQuery()->getSingleScalarResult();
    }

    public function getSlice(int $offset, int $length): iterable
    {
        $isDistanceSearch = $this->searchRequest->distance > 0 && $this->searchRequest->location_latitude && $this->searchRequest->location_longitude;

        // 1. Fetch only IDs to avoid running expensive subqueries and fetching all columns for discarded rows
        $idQb = $this->entityManager->createQueryBuilder();
        $idQb->select('DISTINCT m.id');

        if ($isDistanceSearch) {
            $idQb->from(Location::class, 'l')
                ->join('App\Entity\Address', 'a', 'WITH', 'a.location = l.geonameId AND a.active = 1')
                ->join('a.member', 'm');
        } else {
            $idQb->from(Member::class, 'm');
        }

        $this->applySearchFilters($idQb);
        $this->applySorting($idQb);

        $idQb->setFirstResult($offset)
            ->setMaxResults($length);

        $memberIds = array_column($idQb->getQuery()->getScalarResult(), 'id');

        if (empty($memberIds)) {
            return [];
        }

        // 2. Fetch full data for the matched IDs
        $qb = $this->entityManager->createQueryBuilder();
        $qb->from(Member::class, 'm')
            ->where('m.id IN (:memberIds)')
            ->setParameter('memberIds', $memberIds);

        if ($this->currentUser) {
            $senderCountQueryBuilder = $this->entityManager->createQueryBuilder()
                ->select('COUNT(msgS.id)')
                ->from('App\Entity\Message', 'msgS')
                ->where('msgS.sender = m.id AND msgS.receiver = :currentUserId');

            $receiverCountQueryBuilder = $this->entityManager->createQueryBuilder()
                ->select('COUNT(msgR.id)')
                ->from('App\Entity\Message', 'msgR')
                ->where('msgR.sender = :currentUserId AND msgR.receiver = m.id');

            // Only the comments the profile shows (CommentRepository::getCommentsCountMemberByQuality)
            $commentCountQueryBuilder = $this->entityManager->createQueryBuilder()
                ->select('COUNT(commentCountTable.id)')
                ->from('App\Entity\Comment', 'commentCountTable')
                ->join('commentCountTable.fromMember', 'commentCountAuthor')
                ->where('commentCountTable.toMember = m.id AND commentCountTable.showToOtherMembers = 1')
                ->andWhere('commentCountAuthor.status IN (' . $this->commentAuthorStatuses() . ')');

            // The comments by quality too, for the positive / neutral / negative pill of the card
            $qualityCount = fn (string $quality): string => $this->entityManager->createQueryBuilder()
                ->select('COUNT(cq' . $quality . '.id)')
                ->from('App\Entity\Comment', 'cq' . $quality)
                ->join('cq' . $quality . '.fromMember', 'cqa' . $quality)
                ->where('cq' . $quality . '.toMember = m.id AND cq' . $quality . ".quality = '" . $quality . "'")
                ->andWhere('cq' . $quality . '.showToOtherMembers = 1')
                ->andWhere('cqa' . $quality . '.status IN (' . $this->commentAuthorStatuses() . ')')
                ->getDQL();

            $qb->select(
                \sprintf(
                    'NEW %s(m, (%s), (%s), (%s), (%s), (%s), (%s))',
                    MemberSearchResult::class,
                    $senderCountQueryBuilder->getDQL(),
                    $receiverCountQueryBuilder->getDQL(),
                    $commentCountQueryBuilder->getDQL(),
                    $qualityCount(CommentQualityType::POSITIVE),
                    $qualityCount(CommentQualityType::NEUTRAL),
                    $qualityCount(CommentQualityType::NEGATIVE)
                )
            )->setParameter('currentUserId', $this->currentUser->getId());
        } else {
            $qb->select(\sprintf('NEW %s(m, 0, 0, 0, 0, 0, 0)', MemberSearchResult::class));
        }

        // Re-apply sorting to the second query to ensure the order is preserved
        $this->applySorting($qb);

        $results = $qb->getQuery()->getResult();

        // The reply rate of the whole page in one query (shown on the cards)
        /** @var MessageRepository $messageRepository */
        $messageRepository = $this->entityManager->getRepository(Message::class);
        $replyRates = $messageRepository->getReplyRates($memberIds, new DateTimeImmutable('-12 months'));

        return array_map(
            static fn (MemberSearchResult $result): MemberSearchResult => $result->withReplyRate(
                ($replyRates[$result->member->getId()] ?? null)?->getShownPercentage()
            ),
            $results
        );
    }

    /**
     * Every member found (up to $limit), for the markers of the map: the username and where
     * they live, their own point rounded to about 1 km as on the profile, else the centre of
     * their town. Much lighter than a page of results: two small queries, no entities.
     *
     * @return array<int, array{username: string, latitude: float, longitude: float}>
     */
    public function getMapPoints(int $limit): array
    {
        $isDistanceSearch = $this->searchRequest->distance > 0 && $this->searchRequest->location_latitude && $this->searchRequest->location_longitude;

        $idQb = $this->entityManager->createQueryBuilder();
        $idQb->select('DISTINCT m.id');
        if ($isDistanceSearch) {
            $idQb->from(Location::class, 'l')
                ->join('App\Entity\Address', 'a', 'WITH', 'a.location = l.geonameId AND a.active = 1')
                ->join('a.member', 'm');
        } else {
            $idQb->from(Member::class, 'm');
        }
        $this->applySearchFilters($idQb);
        $idQb->setMaxResults($limit);

        $memberIds = array_column($idQb->getQuery()->getScalarResult(), 'id');
        if (empty($memberIds)) {
            return [];
        }

        $rows = $this->entityManager->createQueryBuilder()
            ->select('m.username, m.accommodation, a.latitude AS ownLatitude, a.longitude AS ownLongitude, ST_Y(l.coordinates) AS townLatitude, ST_X(l.coordinates) AS townLongitude')
            ->from(Member::class, 'm')
            ->join('m.addresses', 'a', 'WITH', 'a.active = 1')
            ->leftJoin('a.location', 'l')
            ->where('m.id IN (:memberIds)')
            ->setParameter('memberIds', $memberIds)
            ->getQuery()
            ->getArrayResult();

        $points = [];
        foreach ($rows as $row) {
            if (isset($points[$row['username']])) {
                continue;
            }
            if (null !== $row['ownLatitude'] && null !== $row['ownLongitude']) {
                $latitude = round((float) $row['ownLatitude'], 2);
                $longitude = round((float) $row['ownLongitude'], 2);
            } elseif (null !== $row['townLatitude'] && null !== $row['townLongitude']) {
                $latitude = (float) $row['townLatitude'];
                $longitude = (float) $row['townLongitude'];
            } else {
                continue;
            }
            $points[$row['username']] = [
                'username' => $row['username'],
                'latitude' => $latitude,
                'longitude' => $longitude,
                // yes / no: the ring around the picture on the map
                'hosting' => \in_array($row['accommodation'], ['yes', 'no'], true) ? $row['accommodation'] : null,
            ];
        }

        return array_values($points);
    }

    /**
     * The places with members in the rectangle around the searched point, found once for the count, the page and
     * the map.
     *
     * @return list<int>
     */
    private function placesInRectangle(): array
    {
        return $this->placesInRectangle ??= new PlacesInRectangle($this->entityManager->getConnection())->withMembers(
            (float) $this->searchRequest->location_latitude,
            (float) $this->searchRequest->location_longitude,
            (float) $this->searchRequest->distance,
        );
    }

    private function applySearchFilters(QueryBuilder $qb): void
    {
        /** @var MemberRepository $memberRepository */
        $memberRepository = $this->entityManager->getRepository(Member::class);

        $adminUnit = $this->getAdminUnit();
        if (null !== $adminUnit) {
            // A country or a region: everybody living in it, whatever the distance.
            if (!\in_array('a', $qb->getAllAliases(), true)) {
                $qb->join('m.addresses', 'a', 'WITH', 'a.active = 1');
            }
            if (!\in_array('l', $qb->getAllAliases(), true)) {
                $qb->join('a.location', 'l');
            }
            $qb->andWhere('l.countryId = :admin_country')
                ->setParameter('admin_country', $adminUnit->getCountryId());
            if ('ADM1' === $adminUnit->getFeatureCode()) {
                $qb->andWhere('l.admin1Id = :admin_region')
                    ->setParameter('admin_region', $adminUnit->getAdmin1Id());
            }
        } elseif ($this->searchRequest->distance > 0 && $this->searchRequest->location_latitude && $this->searchRequest->location_longitude) {
            // Ensure joins are present if not already added by root entity change
            if (!\in_array('a', $qb->getAllAliases(), true)) {
                $qb->join('m.addresses', 'a', 'WITH', 'a.active = 1');
            }
            if (!\in_array('l', $qb->getAllAliases(), true)) {
                $qb->join('a.location', 'l');
            }

            // the places in the rectangle around the point first (see PlacesInRectangle), then the exact distance
            PlacesInRectangle::restrict($qb, 'l.geonameId', $this->placesInRectangle(), 'placesInRectangle');
            $qb->andWhere('ST_Distance_Sphere(l.coordinates, ST_GeomFromText(:centerPoint, 0)) <= :distanceInMeters')
                ->setParameter('centerPoint', \sprintf('POINT(%F %F)', $this->searchRequest->location_longitude, $this->searchRequest->location_latitude))
                ->setParameter('distanceInMeters', $this->searchRequest->distance * 1000); // ST_Distance_Sphere uses meters
        } elseif ($this->searchRequest->location_geoname_id) {
            if (!\in_array('a', $qb->getAllAliases(), true)) {
                $qb->join('m.addresses', 'a', 'WITH', 'a.active = 1 AND a.location = :location_id');
            } else {
                $qb->andWhere('a.location = :location_id');
            }
            $qb->setParameter('location_id', $this->searchRequest->location_geoname_id);
        }

        $memberRepository->applySearchFilters($qb, $this->searchRequest);
    }

    /**
     * The country or first-level region picked as search place, if that is what was picked.
     */
    private function getAdminUnit(): ?Location
    {
        $geonameId = $this->searchRequest->location_geoname_id ?? null;
        if (empty($this->searchRequest->location_admin_unit ?? false) || empty($geonameId)) {
            return null;
        }

        $location = $this->entityManager->getRepository(Location::class)->find((int) $geonameId);
        if (null === $location) {
            return null;
        }
        $featureCode = (string) $location->getFeatureCode();

        return str_starts_with($featureCode, 'PCL') || 'ADM1' === $featureCode ? $location : null;
    }

    /**
     * The statuses of the members whose comments count, as a DQL list of literals.
     */
    private function commentAuthorStatuses(): string
    {
        return implode(', ', array_map(
            static fn (string $status): string => "'" . $status . "'",
            MemberStatusType::MEMBER_COMMENTS_ARRAY
        ));
    }

    /**
     * 1 for a profile picture, 2 for an about me text: 3 is a complete profile.
     */
    private function profileCompletenessDql(): string
    {
        $picture = $this->entityManager->createQueryBuilder()
            ->select('orderPhoto.id')
            ->from(MemberPhoto::class, 'orderPhoto')
            ->where('orderPhoto.member = m')
            ->getDQL();
        $aboutMe = $this->entityManager->createQueryBuilder()
            ->select('orderAbout.id')
            ->from(MemberTranslation::class, 'orderAbout')
            ->where("orderAbout.object = m AND orderAbout.field = 'aboutMe' AND orderAbout.content <> ''")
            ->getDQL();

        return \sprintf(
            '(CASE WHEN EXISTS (%s) THEN 1 ELSE 0 END) + (CASE WHEN EXISTS (%s) THEN 2 ELSE 0 END)',
            $picture,
            $aboutMe
        );
    }

    private function applySorting(QueryBuilder $qb): void
    {
        $direction = (MemberRepository::DIRECTION_ASCENDING === $this->searchRequest->direction) ? 'ASC' : 'DESC';

        switch ($this->searchRequest->order) {
            case MemberRepository::ORDER_RECOMMENDED:
                // Hosts first, then the fuller profiles, then the most willing to host, then the
                // most recently active; within each of those groups, an order of its own for
                // each searcher, the same all week.
                $qb->orderBy("CASE WHEN m.accommodation = 'yes' THEN 1 ELSE 0 END", 'DESC')
                    ->addOrderBy($this->profileCompletenessDql(), 'DESC')
                    ->addOrderBy(\sprintf(
                        'CASE WHEN m.hostingInterest >= %d THEN 2 WHEN m.hostingInterest >= %d THEN 1 ELSE 0 END',
                        self::HOSTING_INTEREST_HIGH,
                        self::HOSTING_INTEREST_MEDIUM
                    ), 'DESC')
                    ->addOrderBy('CASE WHEN m.lastActive >= :recentVisit THEN 2 WHEN m.lastActive >= :lapsedVisit THEN 1 ELSE 0 END', 'DESC')
                    ->addOrderBy("MD5(CONCAT(m.id, ':', :recommendedSeed))", 'ASC')
                    ->addOrderBy('m.id', 'ASC')
                    ->setParameter('recommendedSeed', $this->currentUser->getId() . ':' . $this->week)
                    ->setParameter('recentVisit', $this->weekStart->modify('-' . self::RECENT_VISIT_DAYS . ' days'))
                    ->setParameter('lapsedVisit', $this->weekStart->modify('-' . self::LAPSED_VISIT_DAYS . ' days'));
                break;
            case MemberRepository::ORDER_USERNAME:
                $qb->orderBy('m.username', $direction);
                break;
            case MemberRepository::ORDER_ACCOMMODATION:
                // As on main: hosts first, then the fuller profiles (picture, about me), then
                // the most willing to host, then the most recently active.
                $qb->orderBy('m.accommodation', $direction)
                    ->addOrderBy($this->profileCompletenessDql(), $direction)
                    ->addOrderBy('m.hostingInterest', $direction)
                    ->addOrderBy('m.lastActive', $direction);
                break;
            case MemberRepository::ORDER_LOGIN:
                $qb->orderBy('m.lastActive', 'ASC' === $direction ? 'DESC' : 'ASC');
                break;
            case MemberRepository::ORDER_MEMBERSHIP:
                $qb->orderBy('m.created', $direction);
                break;
            case MemberRepository::ORDER_COMMENTS:
                if ($this->currentUser) {
                    $commentOrderQb = $this->entityManager->createQueryBuilder()
                        ->select('COUNT(commentOrder.id)')
                        ->from('App\Entity\Comment', 'commentOrder')
                        ->where('commentOrder.toMember = m.id');
                    $qb->orderBy('(' . $commentOrderQb->getDQL() . ')', $direction);
                } else {
                    $qb->orderBy('m.lastActive', 'DESC');
                }
                break;
            case MemberRepository::ORDER_DISTANCE:
                if ($this->searchRequest->location_latitude && $this->searchRequest->location_longitude) {
                    $centerPointWkt = \sprintf('POINT(%F %F)', $this->searchRequest->location_longitude, $this->searchRequest->location_latitude);
                    if (!\in_array('a', $qb->getAllAliases(), true)) {
                        $qb->join('m.addresses', 'a', 'WITH', 'a.active = 1');
                    }
                    if (!\in_array('l', $qb->getAllAliases(), true)) {
                        $qb->join('a.location', 'l');
                    }
                    $qb->addSelect('ST_Distance_Sphere(l.coordinates, ST_GeomFromText(:centerPoint, 0)) AS HIDDEN distance')
                        ->setParameter('centerPoint', $centerPointWkt)
                        ->orderBy('distance', $direction)
                        ->addOrderBy('m.hostingInterest', 'DESC')
                        ->addOrderBy('m.lastActive', 'DESC');
                } else {
                    $qb->orderBy('m.lastActive', 'DESC');
                }
                break;
            default:
                $qb->orderBy('m.lastActive', $direction);
        }
    }
}
