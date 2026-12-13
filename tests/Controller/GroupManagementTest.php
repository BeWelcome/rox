<?php

namespace App\Tests\Controller;

use App\Doctrine\GroupMembershipStatusType;
use App\Entity\Group as GroupEntity;
use App\Entity\GroupCategory;
use App\Entity\GroupMembership;
use App\Entity\Member;
use App\Entity\RelatedGroup;
use App\Model\GroupModel;
use App\Service\MailLinkSigner;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Field\ChoiceFormField;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * What members and admins do with a group, now in src: member settings, leaving, member administration, admins,
 * group settings, related groups.
 */
#[Group('integration')]
final class GroupManagementTest extends WebTestCase
{
    private const int BERLIN = 2950159;

    private KernelBrowser $client;
    private EntityManagerInterface $entityManager;
    private GroupEntity $group;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        // one container for the test and its requests, so the entities stay in one entity manager
        $this->client->disableReboot();
        $this->entityManager = static::getContainer()->get(EntityManagerInterface::class);
        $this->group = $this->entityManager->getRepository(GroupEntity::class)->findOneBy(['name' => 'Hiking Enthusiasts']);
        foreach (['member-1', 'member-2', 'member-4'] as $username) {
            $this->join($this->member($username), $this->group);
        }
        $this->groupModel()->addAdministrator($this->group, $this->member('member-1'));
        $this->entityManager->clear();
        $this->group = $this->entityManager->find(GroupEntity::class, $this->group->getId());
    }

    public function testAMemberChangesTheirSettings(): void
    {
        $this->client->loginUser($this->member('member-2'));
        $crawler = $this->client->request('GET', $this->url('/membersettings'));
        self::assertResponseIsSuccessful();

        $form = $crawler->filter('form[name="membership_settings"]')->form();
        $form['membership_settings[comment]'] = 'I love mountains';
        $notifications = $form['membership_settings[notificationsEnabled]'];
        self::assertInstanceOf(ChoiceFormField::class, $notifications);
        $notifications->untick();
        $this->client->submit($form);

        self::assertResponseRedirects($this->url('/membersettings'));
        $membership = $this->membership('member-2');
        self::assertSame('I love mountains', $membership->getComment());
        self::assertFalse($membership->isNotificationsEnabled());
    }

    public function testAMemberLeavesTheGroup(): void
    {
        $this->client->loginUser($this->member('member-2'));
        $crawler = $this->client->request('GET', $this->url('/leave'));
        self::assertResponseIsSuccessful();

        $this->client->submit($crawler->filter('form[action$="/leave/true"]')->form());

        self::assertResponseRedirects($this->url(''));
        self::assertNull($this->membership('member-2'));
    }

    public function testAnAdminCantLeaveBeforeSteppingDown(): void
    {
        $this->client->loginUser($this->member('member-1'));

        $this->client->request('GET', $this->url('/leave'));

        self::assertResponseRedirects($this->url(''));
        self::assertNotNull($this->membership('member-1'));
    }

    public function testOnlyAdminsSeeTheMemberAdministration(): void
    {
        $this->client->loginUser($this->member('member-2'));
        $this->client->request('GET', $this->url('/memberadministration'));
        self::assertResponseStatusCodeSame(403);

        $this->client->loginUser($this->member('member-1'));
        $this->client->request('GET', $this->url('/memberadministration'));
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.p-gmembers__list', 'member-2');
    }

    public function testTheAdministrationListsRequestsMembersAndInvitations(): void
    {
        $this->join($this->member('member-5'), $this->group, GroupMembershipStatusType::APPLIED_FOR_MEMBERSHIP);
        $this->join($this->member('member-3'), $this->group, GroupMembershipStatusType::INVITED_INTO_GROUP);
        $this->entityManager->clear();
        $this->client->loginUser($this->member('member-1'));

        $crawler = $this->client->request('GET', $this->url('/memberadministration'));

        self::assertResponseIsSuccessful();
        // inviting: the username suggests members, picking one only fills the field
        self::assertCount(1, $crawler->filter('.p-gmembers__invite input#p-gmembers-username[name="username"][required][data-member-suggest="fill"]'));
        self::assertCount(1, $crawler->filter('ul#p-gmembers-username_list.c-member-suggest'));
        $request = $crawler->filter('.p-gmembers__requests .p-gmembers__row');
        self::assertCount(1, $request);
        self::assertSame('member-5', $request->filter('.p-gmembers__name')->text());
        $applicant = $this->member('member-5')->getId();
        self::assertCount(1, $request->filter('form[action$="/acceptmember/' . $applicant . '"]'));
        // declining asks first, in the site's dialog
        self::assertNotEmpty($request->filter('form[action$="/declinemember/' . $applicant . '"] button')->attr('data-confirm'));

        $members = $crawler->filter('#p-gmembers-members')->closest('section')->filter('.p-gmembers__row');
        $admin = $members->reduce(static fn ($row) => 'member-1' === $row->filter('.p-gmembers__name')->text());
        self::assertCount(1, $admin->filter('.p-gmembers__admin'));
        self::assertCount(0, $admin->filter('form'));
        $member = $members->reduce(static fn ($row) => 'member-2' === $row->filter('.p-gmembers__name')->text());
        self::assertSame(
            ['/addAdmin/', '/kickmember/', '/banmember/'],
            $member->filter('form')->each(static fn ($form) => preg_replace('~^.*(/[a-zA-Z]+/)\d+$~', '$1', (string) $form->attr('action'))),
        );

        self::assertSame('member-3', $crawler->filter('#p-gmembers-invited')->closest('section')->filter('.p-gmembers__name')->text());
    }

    /**
     * The admins see who asked to join on the group's overview and in the top bar's bell, other members don't.
     */
    public function testTheAdminsSeeTheRequestsToJoin(): void
    {
        $this->join($this->member('member-5'), $this->group, GroupMembershipStatusType::APPLIED_FOR_MEMBERSHIP);
        $this->entityManager->clear();
        $this->client->loginUser($this->member('member-1'));

        $crawler = $this->client->request('GET', '/group/' . $this->group->getId());

        self::assertResponseIsSuccessful();
        $band = $crawler->filter('a.p-group-applicants');
        self::assertCount(1, $band);
        self::assertStringEndsWith($this->url('/memberadministration') . '#requests', (string) $band->attr('href'));
        self::assertStringContainsString('member-5', $band->text());
        self::assertCount(1, $crawler->filter('.c-topbar-notices a[href$="/memberadministration#requests"]'));

        $this->client->loginUser($this->member('member-2'));
        $crawler = $this->client->request('GET', '/group/' . $this->group->getId());
        self::assertCount(0, $crawler->filter('a.p-group-applicants'));
        self::assertCount(0, $crawler->filter('.c-topbar-notices a[href$="/memberadministration#requests"]'));
    }

    public function testAnAdminKicksBansAndPromotesMembers(): void
    {
        $this->client->loginUser($this->member('member-1'));

        $this->adminAction('/kickmember/', 'member-2');
        self::assertNull($this->membership('member-2'));

        $this->adminAction('/banmember/', 'member-4');
        self::assertSame(GroupMembershipStatusType::KICKED_FROM_GROUP, $this->membership('member-4')->getStatus());

        $this->join($this->member('member-2'), $this->group);
        $this->adminAction('/addAdmin/', 'member-2');
        self::assertTrue($this->groupModel()->isAdministrator($this->group, $this->member('member-2')));
    }

    public function testAnAdminCantBeKicked(): void
    {
        $this->groupModel()->addAdministrator($this->group, $this->member('member-2'));
        $this->client->loginUser($this->member('member-1'));

        $crawler = $this->client->request('GET', $this->url('/memberadministration'));

        self::assertCount(0, $crawler->filter('form[action$="/kickmember/' . $this->member('member-2')->getId() . '"]'));
        self::assertFalse($this->groupModel()->removeMember($this->group, $this->member('member-2'), false));
        self::assertNotNull($this->membership('member-2'));
    }

    public function testOnlyMembersWithoutAMembershipAreInvited(): void
    {
        $this->join($this->member('member-5'), $this->group, GroupMembershipStatusType::APPLIED_FOR_MEMBERSHIP);
        $this->join($this->member('member-3'), $this->group, GroupMembershipStatusType::INVITED_INTO_GROUP);
        $this->entityManager->clear();
        $this->client->loginUser($this->member('member-1'));

        // the admin themselves, a member, invited, asking to join, a name that isn't a member's (a banned member is
        // invited: testABanIsLifted)
        $refusals = [
            'member-1' => 'group.invite.refused.member',
            'member-2' => 'group.invite.refused.member',
            'member-3' => 'group.invite.refused.invited',
            'member-5' => 'group.invite.refused.applied',
            '<b>nobody</b>' => 'group.invite.refused.unknown',
        ];
        foreach ($refusals as $username => $refusal) {
            $crawler = $this->client->request('GET', $this->url('/memberadministration'));
            $this->client->submit($crawler->filter('form[action$="/invite"]')->form(), ['username' => $username]);

            self::assertResponseRedirects($this->url('/memberadministration'), null, $username);
            $crawler = $this->client->followRedirect();
            $expected = static::getContainer()->get(TranslatorInterface::class)->trans($refusal, ['username' => htmlspecialchars($username)]);
            self::assertSame($expected, $crawler->filter('.bw-toast--error .bw-toast__body')->html(), $username);
        }
        // the memberships stay as they were
        self::assertSame(GroupMembershipStatusType::APPLIED_FOR_MEMBERSHIP, $this->membership('member-5')->getStatus());
    }

    /**
     * A member banned by mistake (or whose request was declined): Unban, or an invitation, lifts the ban.
     */
    public function testABanIsLifted(): void
    {
        $this->join($this->member('member-5'), $this->group, GroupMembershipStatusType::KICKED_FROM_GROUP);
        $this->join($this->member('member-6'), $this->group, GroupMembershipStatusType::KICKED_FROM_GROUP);
        $this->entityManager->clear();
        $this->client->loginUser($this->member('member-1'));

        $crawler = $this->client->request('GET', $this->url('/memberadministration'));
        self::assertCount(2, $crawler->filter('#banned .p-gmembers__row'));

        $this->adminAction('/unbanmember/', 'member-5');
        self::assertSame(GroupMembershipStatusType::CURRENT_MEMBER, $this->membership('member-5')->getStatus());

        $crawler = $this->client->request('GET', $this->url('/memberadministration'));
        $this->client->submit($crawler->filter('form[action$="/invite"]')->form(), ['username' => 'member-6']);
        self::assertResponseRedirects($this->url('/memberadministration'));
        self::assertSame(GroupMembershipStatusType::INVITED_INTO_GROUP, $this->membership('member-6')->getStatus());
        // the confirmation names the member (the test database may not have the text: compare with the translator)
        $sent = static::getContainer()->get('translator')->trans('group.invite.sent', ['username' => 'member-6']);
        self::assertStringContainsString($sent, $this->client->followRedirect()->filter('.bw-toast__body')->text());
    }

    public function testActionsNeedTheirToken(): void
    {
        $this->client->loginUser($this->member('member-1'));

        $this->client->request('POST', $this->url('/kickmember/' . $this->member('member-2')->getId()), ['_token' => 'wrong']);

        self::assertResponseStatusCodeSame(403);
        self::assertNotNull($this->membership('member-2'));
    }

    public function testAnAdminAcceptsAnApplicant(): void
    {
        $applicant = $this->member('member-5');
        $this->join($applicant, $this->group, GroupMembershipStatusType::APPLIED_FOR_MEMBERSHIP);
        $this->client->loginUser($this->member('member-1'));

        $this->adminAction('/acceptmember/', 'member-5');

        self::assertSame(GroupMembershipStatusType::CURRENT_MEMBER, $this->membership('member-5')->getStatus());
    }

    public function testTheLastAdminCantStepDown(): void
    {
        $this->client->loginUser($this->member('member-1'));

        $crawler = $this->client->request('GET', $this->url(''));
        // asks first in the site's dialog (confirm.js), not the browser's
        self::assertNotEmpty($crawler->filter('form[action$="/resignAdmin"] button')->attr('data-confirm'));
        self::assertNull($crawler->filter('form[action$="/resignAdmin"]')->attr('onsubmit'));
        $this->client->submit($crawler->filter('form[action$="/resignAdmin"]')->form());

        self::assertResponseRedirects($this->url(''));
        self::assertTrue($this->groupModel()->isAdministrator($this->group, $this->member('member-1')));

        $this->groupModel()->addAdministrator($this->group, $this->member('member-2'));
        $crawler = $this->client->request('GET', $this->url(''));
        $this->client->submit($crawler->filter('form[action$="/resignAdmin"]')->form());
        self::assertFalse($this->groupModel()->isAdministrator($this->group, $this->member('member-1')));
    }

    public function testAnAdminChangesTheGroupSettings(): void
    {
        $category = new GroupCategory()->setName('en', 'Outdoors');
        $this->entityManager->persist($category);
        $this->entityManager->flush();
        $this->client->loginUser($this->member('member-1'));

        $crawler = $this->client->request('GET', $this->url('/groupsettings'));
        self::assertResponseIsSuccessful();
        $form = $crawler->filter('form[name="group_settings"]')->form();
        $form['group_settings[description]'] = 'We walk a lot.';
        $form['group_settings[visiblePosts]'] = 'No';
        $form['group_settings[categories]'][0]->tick();
        $form['group_settings[location]'] = (string) self::BERLIN;
        $this->client->submit($form);

        self::assertResponseRedirects($this->url(''));
        $this->entityManager->clear();
        $group = $this->entityManager->find(GroupEntity::class, $this->group->getId());
        self::assertSame('We walk a lot.', $group->getDescription('en'));
        self::assertTrue($group->isMembersOnly());
        self::assertSame(['Outdoors'], array_map(static fn (GroupCategory $c) => $c->getName(), $group->getCategories()));
        self::assertSame(self::BERLIN, $group->getLocation()?->getGeonameId());
    }

    public function testAGroupHasAtMostThreeCategories(): void
    {
        foreach (['Outdoors', 'Travel', 'Food', 'Music'] as $name) {
            $this->entityManager->persist(new GroupCategory()->setName('en', $name));
        }
        $this->entityManager->flush();
        $this->client->loginUser($this->member('member-1'));

        $crawler = $this->client->request('GET', $this->url('/groupsettings'));
        $form = $crawler->filter('form[name="group_settings"]')->form();
        $form['group_settings[description]'] = 'We walk a lot.';
        foreach ($form['group_settings[categories]'] as $choice) {
            self::assertInstanceOf(ChoiceFormField::class, $choice);
            $choice->tick();
        }
        $this->client->submit($form);

        self::assertResponseStatusCodeSame(422);
        $this->entityManager->clear();
        self::assertSame([], $this->entityManager->find(GroupEntity::class, $this->group->getId())->getCategories());
    }

    public function testTheGroupAdminTeamChangesTheCategoriesOfAnyGroupAndItIsLogged(): void
    {
        $category = new GroupCategory()->setName('en', 'Outdoors');
        $this->entityManager->persist($category);
        $this->entityManager->flush();
        $logs = $this->countGroupLogs('%categories changed to Outdoors by member-3%');
        // member-3 has the group right, but isn't an admin of the group
        $this->client->loginUser($this->member('member-3'));

        $crawler = $this->client->request('GET', $this->url('/groupsettings'));
        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('.p-gedit__team'));
        $form = $crawler->filter('form[name="group_settings"]')->form();
        $form['group_settings[description]'] = 'We walk a lot.';
        $outdoors = $form['group_settings[categories]'][0];
        self::assertInstanceOf(ChoiceFormField::class, $outdoors);
        $outdoors->tick();
        $this->client->submit($form);

        self::assertResponseRedirects($this->url(''));
        $this->entityManager->clear();
        self::assertCount(1, $this->entityManager->find(GroupEntity::class, $this->group->getId())->getCategories());
        self::assertSame($logs + 1, $this->countGroupLogs('%categories changed to Outdoors by member-3%'));

        // the group's own admin: no note, no such log entry
        $this->client->loginUser($this->member('member-1'));
        $crawler = $this->client->request('GET', $this->url('/groupsettings'));
        self::assertCount(0, $crawler->filter('.p-gedit__team'));
    }

    public function testAGroupsAdminCantEditOtherGroups(): void
    {
        $other = $this->entityManager->getRepository(GroupEntity::class)->findOneBy(['name' => 'Vegan Travelers']);
        self::assertInstanceOf(GroupEntity::class, $other);
        $this->client->loginUser($this->member('member-1'));

        $this->client->request('GET', '/group/' . $other->getId() . '/groupsettings');

        self::assertResponseStatusCodeSame(403);
    }

    public function testCategoriesAreSuggestedFromTheirKeywords(): void
    {
        $hiking = new GroupCategory()->setName('en', 'Outdoors')->setKeywords(['Hike', 'mountains']);
        $food = new GroupCategory()->setName('en', 'Food');
        $this->entityManager->persist($hiking);
        $this->entityManager->persist($food);
        $this->entityManager->flush();
        $this->client->loginUser($this->member('member-2'));

        $suggest = function (string $text, array $selected = []): array {
            $this->client->request('POST', '/groups/categories/suggest', server: ['CONTENT_TYPE' => 'application/json'], content: json_encode(['text' => $text, 'selected' => $selected]));
            self::assertResponseIsSuccessful();

            return array_column(json_decode((string) $this->client->getResponse()->getContent(), true), 'name');
        };

        // keywords and names, whole words only, not the ones picked already
        self::assertSame(['Outdoors'], $suggest('We <b>hike</b> in the Mountains.'));
        self::assertSame(['Food'], $suggest('Food while hiking'));
        self::assertSame([], $suggest('We hike', [$hiking->getId()]));
    }

    public function testOtherMembersCantChangeTheGroupSettings(): void
    {
        $this->client->loginUser($this->member('member-2'));

        $this->client->request('GET', $this->url('/groupsettings'));

        self::assertResponseStatusCodeSame(403);
    }

    public function testOnlyTheInvitedMemberAnswersAnInvitation(): void
    {
        $this->join($this->member('member-5'), $this->group, GroupMembershipStatusType::INVITED_INTO_GROUP);
        $this->client->loginUser($this->member('member-2'));

        // the signed link of member-5's mail
        $link = static::getContainer()->get(MailLinkSigner::class)->signedUrl('accept_invite_to_group', [
            'groupId' => $this->group->getId(),
            'memberId' => $this->member('member-5')->getId(),
        ]);
        $this->client->request('GET', $link);

        self::assertResponseStatusCodeSame(403);
        self::assertSame(GroupMembershipStatusType::INVITED_INTO_GROUP, $this->membership('member-5')->getStatus());
    }

    public function testAnAdminWithdrawsAnInvitation(): void
    {
        $invited = $this->member('member-5');
        $this->join($invited, $this->group, GroupMembershipStatusType::INVITED_INTO_GROUP);

        $this->client->loginUser($this->member('member-2'));
        $this->client->request('POST', '/group/' . $this->group->getId() . '/withdraw/' . $invited->getId());
        self::assertResponseStatusCodeSame(403);

        $this->client->loginUser($this->member('member-1'));
        $crawler = $this->client->request('GET', $this->url('/memberadministration'));
        $this->client->submit($crawler->filter('form[action$="/withdraw/' . $invited->getId() . '"]')->form());

        self::assertNull($this->membership('member-5'));
    }

    public function testAMemberLinksAndUnlinksARelatedGroup(): void
    {
        $other = $this->entityManager->getRepository(GroupEntity::class)->findOneBy(['name' => 'Language Exchange']);
        $this->join($this->member('member-2'), $other);
        $this->client->loginUser($this->member('member-2'));

        $crawler = $this->client->request('GET', $this->url('/selectrelatedgroup'));
        $this->client->submit($crawler->filter('form[action$="/addrelatedgroup/' . $other->getId() . '"]')->form());
        self::assertResponseRedirects($this->url('/relatedgroupsettings'));
        self::assertNotNull($this->link($other));

        $crawler = $this->client->request('GET', $this->url('/selectdeleterelatedgroup'));
        $this->client->submit($crawler->filter('form[action$="/deleterelatedgroup/' . $other->getId() . '"]')->form());
        self::assertResponseRedirects($this->url('/relatedgroupsettings'));
        self::assertNull($this->link($other));

        $crawler = $this->client->request('GET', $this->url('/relatedgroupsettings'));
        self::assertResponseIsSuccessful();
        // added and removed again
        self::assertCount(1, $crawler->filter('#related-group-log li'));
        self::assertStringContainsString('Language Exchange', $crawler->filter('#related-group-log')->text());
    }

    private function adminAction(string $path, string $username): void
    {
        $crawler = $this->client->request('GET', $this->url('/memberadministration'));
        $form = $crawler->filter('form[action$="' . $path . $this->member($username)->getId() . '"]');
        self::assertCount(1, $form, "the member administration has a form for {$path}{$username}");

        $this->client->submit($form->form());

        self::assertResponseRedirects($this->url('/memberadministration'));
    }

    private function link(GroupEntity $related): ?RelatedGroup
    {
        $this->entityManager->clear();

        return $this->entityManager->getRepository(RelatedGroup::class)->findOneBy([
            'group' => $this->group->getId(),
            'relatedGroup' => $related->getId(),
            'deletedBy' => null,
        ]);
    }

    private function url(string $path): string
    {
        return '/group/' . $this->group->getId() . $path;
    }

    private function membership(string $username): ?GroupMembership
    {
        $this->entityManager->clear();

        return $this->entityManager->getRepository(GroupMembership::class)->findOneBy([
            'group' => $this->group->getId(),
            'member' => $this->member($username)->getId(),
        ]);
    }

    private function join(Member $member, GroupEntity $group, string $status = GroupMembershipStatusType::CURRENT_MEMBER): void
    {
        $this->entityManager->getConnection()->executeStatement(
            'INSERT INTO group_membership (member_id, group_id, status, notifications_enabled, created, updated)'
            . ' VALUES (?, ?, ?, 1, NOW(), NOW()) ON DUPLICATE KEY UPDATE status = VALUES(status)',
            [$member->getId(), $group->getId(), $status],
        );
    }

    private function groupModel(): GroupModel
    {
        return static::getContainer()->get(GroupModel::class);
    }

    private function member(string $username): Member
    {
        $member = $this->entityManager->getRepository(Member::class)->findOneBy(['username' => $username]);
        self::assertInstanceOf(Member::class, $member);

        return $member;
    }

    private function countGroupLogs(string $like): int
    {
        return (int) $this->entityManager->getConnection()->fetchOne(
            "SELECT COUNT(*) FROM log WHERE type = 'Group' AND message LIKE ?",
            [$like],
        );
    }
}
