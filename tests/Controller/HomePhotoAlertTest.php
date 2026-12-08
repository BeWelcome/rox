<?php

namespace App\Tests\Controller;

use App\Entity\Member;
use App\Entity\MemberPhoto;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * The home asks members without a profile picture to add one, and only them.
 */
#[Group('integration')]
class HomePhotoAlertTest extends WebTestCase
{
    public function testOnlyMembersWithoutAPictureAreAskedForOne(): void
    {
        $client = static::createClient();
        $entityManager = static::getContainer()->get(EntityManagerInterface::class);
        $photos = $entityManager->getRepository(MemberPhoto::class);

        $checked = [];
        foreach ($entityManager->getRepository(Member::class)->findBy([], ['id' => 'ASC'], 30) as $member) {
            $hasPicture = [] !== $photos->findBy(['member' => $member]);
            if (isset($checked[(int) $hasPicture])) {
                continue;
            }
            $client->loginUser($member);
            $crawler = $client->request('GET', '/');
            if (!$client->getResponse()->isSuccessful()) {
                continue;
            }
            self::assertCount($hasPicture ? 0 : 1, $crawler->filter('.l-hello-alert--photo'), $member->getUsername());
            $checked[(int) $hasPicture] = true;
        }

        self::assertNotEmpty($checked);
    }
}
