<?php

namespace App\Model;

use App\Doctrine\GroupMembershipStatusType;
use App\Doctrine\MemberStatusType;
use App\Entity\Group;
use App\Entity\GroupMembership;
use App\Entity\Member;
use App\Entity\Privilege;
use App\Entity\Role;
use Doctrine\ORM\EntityManagerInterface;
use Twig\Attribute\AsTwigFunction;

/**
 * The members who asked to join a group that needs the admins' approval, for its admins: on the group's overview
 * and as a notice in the top bar's bell (templates/layout/_notices_nav.html.twig).
 */
class GroupApplicantsModel
{
    /** @var array<int, list<array{group: Group, count: int}>> by admin */
    private array $waiting = [];

    public function __construct(private readonly EntityManagerInterface $entityManager)
    {
    }

    /**
     * @return list<GroupMembership> the applications to the group, the newest first
     */
    #[AsTwigFunction('group_applicants')]
    public function getApplicants(Group $group): array
    {
        return $this->entityManager->createQueryBuilder()
            ->select('gm', 'm')
            ->from(GroupMembership::class, 'gm')
            ->join('gm.member', 'm')
            ->where('gm.group = :group')
            ->andWhere('gm.status = :applied')
            ->andWhere('m.status IN (:statuses)')
            ->setParameter('group', $group)
            ->setParameter('applied', GroupMembershipStatusType::APPLIED_FOR_MEMBERSHIP)
            ->setParameter('statuses', [MemberStatusType::ACTIVE, MemberStatusType::OUT_OF_REMIND, MemberStatusType::PENDING])
            ->orderBy('gm.created', 'DESC')
            ->getQuery()
            ->getResult();
    }

    /**
     * The groups the member administers in which members wait for approval, with how many each.
     *
     * @return list<array{group: Group, count: int}>
     */
    #[AsTwigFunction('group_applications_waiting')]
    public function getWaiting(Member $admin): array
    {
        $id = (int) $admin->getId();
        if (!isset($this->waiting[$id])) {
            $rows = $this->entityManager->getConnection()->fetchAllAssociative(
                'SELECT gm.group_id AS id, COUNT(*) AS count
                FROM group_membership gm
                JOIN member m ON m.id = gm.member_id AND m.Status IN (' . MemberStatusType::ACTIVE_WITH_MESSAGES . ')
                JOIN privilegescopes s ON s.IdType = CAST(gm.group_id AS CHAR) AND s.IdMember = ?
                JOIN roles r ON r.id = s.IdRole AND r.name = ?
                JOIN privileges p ON p.id = s.IdPrivilege AND p.controller = ?
                WHERE gm.status = ?
                GROUP BY gm.group_id
                ORDER BY MAX(gm.created) DESC',
                [$id, Role::GROUP_OWNER, Privilege::GROUP_CONTROLLER, GroupMembershipStatusType::APPLIED_FOR_MEMBERSHIP],
            );
            $groups = [];
            foreach ($this->entityManager->getRepository(Group::class)->findBy(['id' => array_column($rows, 'id')]) as $group) {
                $groups[$group->getId()] = $group;
            }
            $this->waiting[$id] = array_values(array_filter(array_map(
                static fn (array $row): ?array => isset($groups[(int) $row['id']]) ? ['group' => $groups[(int) $row['id']], 'count' => (int) $row['count']] : null,
                $rows,
            )));
        }

        return $this->waiting[$id];
    }
}
