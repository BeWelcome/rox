<?php

namespace App\Service;

use App\Entity\Leg;
use App\Entity\Member;
use App\Model\TripModel;
use App\Repository\LegRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\ItemInterface;
use Twig\Attribute\AsTwigFunction;

/**
 * The number of stops of travellers coming near a member, as the Visitors page lists them (within the member's
 * trips radius), for the count next to Visitors in the member menu. The menu is on every page, so the number is
 * kept a few minutes; hiding a stop or changing the radius forgets it (forget()).
 */
final class VisitorsCount
{
    private const int LIFETIME = 600;

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly TripModel $tripModel,
        private readonly CacheInterface $cache,
    ) {
    }

    #[AsTwigFunction('visitors_count')]
    public function count(Member $member): int
    {
        return $this->cache->get($this->key($member), function (ItemInterface $item) use ($member): int {
            $item->expiresAfter(self::LIFETIME);

            /** @var LegRepository $legs */
            $legs = $this->entityManager->getRepository(Leg::class);

            return $legs->countLegsInArea($member, $this->tripModel->getTripsRadius($member));
        });
    }

    public function forget(Member $member): void
    {
        $this->cache->delete($this->key($member));
    }

    private function key(Member $member): string
    {
        return 'visitors_count_' . $member->getId();
    }
}
