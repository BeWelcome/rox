<?php

namespace App\Repository;

use App\Doctrine\LegOptionsType;
use App\Doctrine\MemberStatusType;
use App\Entity\Leg;
use App\Entity\Member;
use App\Entity\MemberLegHidden;
use App\Entity\Preference;
use Carbon\CarbonImmutable;
use Doctrine\ORM\EntityRepository;
use Doctrine\ORM\Query;
use Doctrine\ORM\Query\Expr\Join;
use Doctrine\ORM\QueryBuilder;

/**
 * This custom Doctrine repository contains some methods which are useful when
 * querying for blog post information.
 * See http://symfony.com/doc/current/book/doctrine.html#custom-repository-classes.
 *
 * @author Ryan Weaver <weaverryan@gmail.com>
 * @author Javier Eguiluz <javier.eguiluz@gmail.com>
 */
class LegRepository extends EntityRepository
{
    public function getVisitorsCount(Member $member, int $distance = 20, int $duration = 3): int
    {
        $queryBuilder = $this->getLegsInAreaQueryBuilder($member, $distance, $duration);
        $queryBuilder
            ->select('count(s.id)')
            ->andWhere('t.countOfTravellers <= :maxguest')
            ->setParameter('maxguest', $member->getMaxGuests())
        ;

        return
            $queryBuilder
                ->getQuery()
                ->getSingleScalarResult()
        ;
    }

    /**
     * The number of stops the Visitors page lists (getLegsInAreaQuery()), for the count next to Visitors in the
     * member menu.
     */
    public function countLegsInArea(Member $member, int $radius = 20, int $duration = 3): int
    {
        $queryBuilder = $this->getLegsInAreaQueryBuilder($member, $radius, $duration);

        return (int) $queryBuilder
            ->select('count(s.id)')
            ->resetDQLPart('orderBy')
            ->getQuery()
            ->getSingleScalarResult()
        ;
    }

    public function getLegsInAreaMaxGuests(Member $member, int $distance = 20, int $duration = 3): array
    {
        $queryBuilder = $this->getLegsInAreaQueryBuilder($member, $distance, $duration);
        $queryBuilder
            ->andWhere('t.countOfTravellers <= :maxguest')
            ->setParameter('maxguest', $member->getMaxGuests())
            ->setMaxResults(5)
        ;

        return
            $queryBuilder
                ->getQuery()
                ->getResult()
        ;
    }

    public function getLegsInAreaQuery(Member $member, int $radius = 20, int $duration = 3): Query
    {
        return
            $this
                ->getLegsInAreaQueryBuilder($member, $radius, $duration)
                ->getQuery();
    }

    public function getMembersToNotifyAboutLeg(
        Leg $leg,
        array $notificationValues = [
            Preference::TRIP_NOTIFICATIONS_IMMEDIATELY,
        ],
        int $duration = 3,
    ): array {
        $trip = $leg->getTrip();
        $preferenceRepository = $this->getEntityManager()->getRepository(Preference::class);
        $tripNotificationPreference = $preferenceRepository->findOneBy([
            'codename' => Preference::TRIP_NOTIFICATIONS,
        ]);
        $radiusPreference = $preferenceRepository->findOneBy([
            'codename' => Preference::TRIPS_VICINITY_RADIUS,
        ]);

        if (null === $trip || null === $tripNotificationPreference || null === $radiusPreference) {
            return [];
        }

        if (null !== $trip->getDeleted()) {
            return [];
        }

        $activeStatuses = [MemberStatusType::ACTIVE, MemberStatusType::OUT_OF_REMIND];
        if (!\in_array($trip->getCreator()->getStatus(), $activeStatuses, true)) {
            return [];
        }

        $now = CarbonImmutable::today();
        $durationMonthsAhead = $now->addMonths($duration);
        $arrival = $leg->getArrival();
        $location = $leg->getLocation();
        $options = $leg->getOptions();

        if (
            null === $arrival
            || null === $location
            || $arrival < $now
            || $arrival > $durationMonthsAhead
            || \in_array(LegOptionsType::PRIVATE, $options, true)
        ) {
            return [];
        }

        $qb = $this->getEntityManager()->createQueryBuilder();
        $qb
            ->select('DISTINCT host')
            ->from(Member::class, 'host')
            ->join('host.addresses', 'a', Join::WITH, 'a.active = true')
            ->join('a.location', 'hostLocation')
            ->leftJoin(
                'host.preferences',
                'tripNotifications',
                Join::WITH,
                'tripNotifications.preference = :tripNotificationPreference'
            )
            ->leftJoin(
                'host.preferences',
                'radiusPreference',
                Join::WITH,
                'radiusPreference.preference = :radiusPreference'
            )
            ->where($qb->expr()->in('host.status', ':activeStatuses'))
            ->andWhere('host <> :creator')
            ->andWhere('host.maxGuests >= :travellers')
            ->andWhere('COALESCE(tripNotifications.value, :defaultNotification) IN (:tripNotificationValues)')
            ->andWhere(
                'ST_Distance_Sphere(hostLocation.coordinates, ST_GeomFromText(:centerPoint, 0)) <= 1000 * COALESCE(radiusPreference.value, :defaultRadius)'
            )
            ->setParameter('activeStatuses', $activeStatuses)
            ->setParameter('creator', $trip->getCreator())
            ->setParameter('travellers', $trip->getCountOfTravellers())
            ->setParameter('tripNotificationPreference', $tripNotificationPreference)
            ->setParameter('radiusPreference', $radiusPreference)
            ->setParameter('defaultNotification', Preference::TRIP_NOTIFICATIONS_NEVER)
            ->setParameter(
                'tripNotificationValues',
                $notificationValues
            )
            ->setParameter('defaultRadius', $radiusPreference->getDefaultValue())
            ->setParameter('centerPoint', \sprintf('POINT(%F %F)', $location->getLongitude(), $location->getLatitude()))
        ;

        if (null !== $leg->getInvitedBy() && !\in_array(LegOptionsType::MEET_LOCALS, $options, true)) {
            $qb
                ->andWhere('host = :invitedBy')
                ->setParameter('invitedBy', $leg->getInvitedBy())
            ;
        }

        if (0 === $trip->getInvitationRadius()) {
            $qb
                ->andWhere('a.location = :location')
                ->setParameter('location', $location)
            ;
        } else {
            // the places with members in the rectangle first (see PlacesInRectangle), then the exact distance
            $places = new PlacesInRectangle($this->getEntityManager()->getConnection())->withMembers(
                (float) $location->getLatitude(),
                (float) $location->getLongitude(),
                (float) $trip->getInvitationRadius(),
            );
            PlacesInRectangle::restrict($qb, 'hostLocation.geonameId', $places, 'placesInRectangle');
            $qb
                ->andWhere('ST_Distance_Sphere(hostLocation.coordinates, ST_GeomFromText(:centerPoint, 0)) <= :invitationRadiusMeters')
                ->setParameter('invitationRadiusMeters', $trip->getInvitationRadius() * 1000)
            ;
        }

        return $qb->getQuery()->getResult();
    }

    private function getLegsInAreaQueryBuilder(Member $member, int $distance, int $duration): QueryBuilder
    {
        $address = $member->getActiveAddress();
        $location = false === $address ? null : $address->getLocation();
        $latitude = false === $address ? null : $address->getLatitude();
        $longitude = false === $address ? null : $address->getLongitude();

        $now = CarbonImmutable::today();
        $durationMonthsAhead = $now->addMonths($duration);

        $qb = $this->createQueryBuilder('s');
        $qb
            ->join('s.location', 'l')
            ->join('s.trip', 't')
            ->join('t.creator', 'm')
            ->leftJoin(MemberLegHidden::class, 'hiddenLeg', Join::WITH, 'hiddenLeg.leg = s AND hiddenLeg.member = :member')
            ->where($qb->expr()->notLike('s.options', $qb->expr()->literal('%' . LegOptionsType::PRIVATE . '%')))
            ->andWhere(
                $qb->expr()->orX(
                    $qb->expr()->isNull('s.invitedBy'),
                    $qb->expr()->eq('s.invitedBy', $member->getId()),
                    $qb->expr()->in('s.options', [LegOptionsType::MEET_LOCALS])
                )
            )
            ->andWhere('s.arrival >= :now')
            ->andWhere('s.arrival <= :durationMonthsAhead')
            ->andWhere($qb->expr()->in('m.status', ['Active', 'OutOfRemind']))
            ->andWhere('t.creator <> :member')
            ->andWhere($qb->expr()->isNull('t.deleted'))
            ->andWhere($qb->expr()->isNull('s.removed'))
            ->andWhere($qb->expr()->isNull('hiddenLeg.id'))
            ->andWhere('GeoDistance(:latitude, :longitude, ST_Y(l.coordinates), ST_X(l.coordinates)) <= :distance')
            ->andWhere(
                $qb->expr()->orX(
                    $qb->expr()->lte('GeoDistance(:latitude, :longitude, ST_Y(l.coordinates), ST_X(l.coordinates))', 't.invitationRadius'),
                    $qb->expr()->eq('s.location', ':location')
                )
            )
            ->setParameter('distance', $distance)
            ->setParameter('member', $member)
            ->setParameter('location', $location)
            ->setParameter('latitude', $latitude)
            ->setParameter('longitude', $longitude)
            ->setParameter('now', $now)
            ->setParameter('durationMonthsAhead', $durationMonthsAhead)
            // by arrival, then as planned: without the second, the pages of a list overlap for stops of one day
            ->orderBy('s.arrival', 'ASC')
            ->addOrderBy('s.id', 'ASC')
            ->addSelect('t')
        ;

        // Only the legs to places in the rectangle around the member (see PlacesInRectangle), so the
        // haversine GeoDistance only runs on legs that can be in range instead of on every leg.
        // Without an address latitude/longitude are null and GeoDistance already matches nothing.
        if (null !== $latitude && null !== $longitude) {
            $places = new PlacesInRectangle($this->getEntityManager()->getConnection())
                ->withLegs((float) $latitude, (float) $longitude, (float) $distance);
            PlacesInRectangle::restrict($qb, 'l.geonameId', $places, 'placesInRectangle');
        }

        return $qb;
    }
}
