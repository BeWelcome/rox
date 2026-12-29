<?php

namespace App\Tests\Controller;

use App\Controller\ConversationController;
use App\Security\ConversationVoter;
use Doctrine\Common\Annotations\AnnotationReader;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;
use Sensio\Bundle\FrameworkExtraBundle\Configuration\IsGranted;
use Symfony\Component\Routing\Annotation\Route;

class ConversationControllerTest extends TestCase
{
    /**
     * @dataProvider conversationRoutes
     */
    public function testOnlyParticipantsCanOpenAConversationRoute(ReflectionMethod $method): void
    {
        $isGranted = (new AnnotationReader())->getMethodAnnotation($method, IsGranted::class);

        self::assertInstanceOf(IsGranted::class, $isGranted, $method->getName() . ' has no access check');
        self::assertContains(
            $isGranted->getAttributes(),
            [ConversationVoter::CONVERSATION_VIEW, ConversationVoter::CONVERSATION_REPLY]
        );
        self::assertSame('message', $isGranted->getSubject());
    }

    public function conversationRoutes(): iterable
    {
        $reader = new AnnotationReader();
        foreach ((new ReflectionClass(ConversationController::class))->getMethods() as $method) {
            if (ConversationController::class !== $method->class) {
                continue;
            }

            $route = $reader->getMethodAnnotation($method, Route::class);
            if (null !== $route && 0 === strpos((string) $route->getPath(), '/conversation/{id}')) {
                yield $route->getPath() => [$method];
            }
        }
    }
}
