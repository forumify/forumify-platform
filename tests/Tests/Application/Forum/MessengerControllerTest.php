<?php

declare(strict_types=1);

namespace Tests\Tests\Application\Forum;

use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Forumify\Core\Entity\User;
use Forumify\Core\Repository\NotificationRepository;
use Forumify\Forum\Entity\Message;
use Forumify\Forum\Entity\MessageThread;
use Forumify\Forum\Entity\Subscription;
use Forumify\Forum\Notification\MessageReplyNotificationType;
use Forumify\Forum\Repository\MessageRepository;
use Forumify\Forum\Repository\MessageThreadRepository;
use Forumify\Forum\Repository\SubscriptionRepository;
use Forumify\Testing\Factories\Core\UserFactory;
use Forumify\Testing\Traits\UserTrait;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Zenstruck\Foundry\Test\Factories;

class MessengerControllerTest extends WebTestCase
{
    use UserTrait;
    use Factories;

    public function testSendMessage(): void
    {
        $client = static::createClient();
        $client->followRedirects();

        $client->loginUser($this->createAdmin());
        $recipient = UserFactory::createOne();

        $c = $client->request('GET', '/messenger');
        self::assertResponseIsSuccessful();

        $c = $c->filter('a[href="/messenger/create"]')->link();
        $client->click($c);
        self::assertResponseIsSuccessful();

        $this->submitFormWithoutValidation($client, 'Send message', [
            'new_message_thread[title]' => 'test',
            'new_message_thread[participants]' => [$recipient->getId()],
            'new_message_thread[message]' => '<p>This is a test message</p>',
        ]);
        self::assertResponseIsSuccessful();
        self::assertAnySelectorTextContains('p', 'This is a test message');
    }

    public function testCreateThreadSubscribesAllParticipants(): void
    {
        $client = static::createClient();
        $client->followRedirects();

        $sender = $this->createAdmin();
        $client->loginUser($sender);
        $recipient = UserFactory::createOne();

        $this->createThread($client, $recipient->getId());

        $thread = $this->getThreadRepository()->findOneBy(['title' => 'test']);
        self::assertNotNull($thread);

        self::assertNotNull($this->findSubscription($sender->getId(), $thread->getId()));
        self::assertNotNull($this->findSubscription($recipient->getId(), $thread->getId()));
    }

    public function testUnsubscribedParticipantIsNotNotified(): void
    {
        $client = static::createClient();
        $client->followRedirects();

        $sender = $this->createAdmin();
        $client->loginUser($sender);
        $recipient = UserFactory::createOne();

        $this->createThread($client, $recipient->getId());
        $thread = $this->getThreadRepository()->findOneBy(['title' => 'test']);
        self::assertNotNull($thread);

        $subscription = $this->findSubscription($recipient->getId(), $thread->getId());
        self::assertNotNull($subscription);
        $this->getSubscriptionRepository()->remove($subscription);

        $notificationsBefore = $this->countMessageReplyNotifications($recipient->getId());
        $client->submitForm('Reply', ['message_reply[content]' => '<p>Second message</p>']);
        self::assertResponseIsSuccessful();

        self::assertSame($notificationsBefore, $this->countMessageReplyNotifications($recipient->getId()));
    }

    public function testSubscribedParticipantIsNotified(): void
    {
        $client = static::createClient();
        $client->followRedirects();

        $sender = $this->createAdmin();
        $client->loginUser($sender);
        $recipient = UserFactory::createOne();

        $this->createThread($client, $recipient->getId());
        $thread = $this->getThreadRepository()->findOneBy(['title' => 'test']);
        self::assertNotNull($thread);

        $notificationsBefore = $this->countMessageReplyNotifications($recipient->getId());
        $client->submitForm('Reply', ['message_reply[content]' => '<p>Second message</p>']);
        self::assertResponseIsSuccessful();

        self::assertSame($notificationsBefore + 1, $this->countMessageReplyNotifications($recipient->getId()));
    }

    public function testAddParticipantSubscribesNewParticipant(): void
    {
        $client = static::createClient();
        $client->followRedirects();

        $client->loginUser($this->createAdmin());
        $recipient = UserFactory::createOne();
        $newParticipant = UserFactory::createOne();

        $this->createThread($client, $recipient->getId());
        $thread = $this->getThreadRepository()->findOneBy(['title' => 'test']);
        self::assertNotNull($thread);

        $client->request('GET', "/messenger/{$thread->getId()}/add-participant");
        $this->submitFormWithoutValidation($client, 'Save', ['form[participants]' => [$newParticipant->getId()]]);
        self::assertResponseIsSuccessful();

        self::assertNotNull($this->findSubscription($newParticipant->getId(), $thread->getId()));
    }

    public function testNonParticipantCannotAddThemselvesToThread(): void
    {
        $client = static::createClient();

        $attacker = UserFactory::createOne();
        $client->loginUser($attacker);

        $ownThread = $this->saveThread('own thread', $attacker, UserFactory::createOne());
        $targetThread = $this->saveThread('target thread', UserFactory::createOne(), UserFactory::createOne());

        $crawler = $client->request('GET', "/messenger/{$ownThread->getId()}/add-participant");
        self::assertResponseIsSuccessful();
        $form = $crawler->selectButton('Save')->form();
        $form->disableValidation();
        $form->setValues(['form[participants]' => [$attacker->getId()]]);

        $client->request('POST', "/messenger/{$targetThread->getId()}/add-participant", $form->getPhpValues());
        self::assertResponseStatusCodeSame(403);

        $targetThread = $this->getThreadRepository()->find($targetThread->getId());
        self::assertNotNull($targetThread);
        $participantIds = $targetThread->getParticipants()->map(fn (User $user) => $user->getId())->toArray();
        self::assertNotContains($attacker->getId(), $participantIds);
    }

    public function testParticipantCanOpenThread(): void
    {
        $client = static::createClient();

        $user = UserFactory::createOne();
        $client->loginUser($user);
        $thread = $this->saveThread('my thread', $user, UserFactory::createOne());

        $message = new Message();
        $message->setThread($thread);
        $message->setContent('<p>Hello there</p>');
        self::getContainer()->get(MessageRepository::class)->save($message);

        $client->request('GET', "/messenger/{$thread->getId()}");
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('.thread.thread-selected');
        self::assertAnySelectorTextContains('p', 'Hello there');
    }

    public function testNonParticipantCannotOpenThread(): void
    {
        $client = static::createClient();

        $client->loginUser(UserFactory::createOne());
        $thread = $this->saveThread('private thread', UserFactory::createOne(), UserFactory::createOne());

        $client->request('GET', "/messenger/{$thread->getId()}");
        self::assertResponseStatusCodeSame(403);
    }

    public function testOpenNonExistentThread(): void
    {
        $client = static::createClient();

        $client->loginUser(UserFactory::createOne());

        $client->request('GET', '/messenger/999999999');
        self::assertResponseStatusCodeSame(404);
    }

    public function testGuestCannotOpenThread(): void
    {
        $client = static::createClient();
        $thread = $this->saveThread('private thread', UserFactory::createOne(), UserFactory::createOne());

        $client->request('GET', "/messenger/{$thread->getId()}");
        self::assertResponseRedirects();
    }

    public function testNonParticipantCannotRemoveParticipant(): void
    {
        $client = static::createClient();

        $participant = UserFactory::createOne();
        $client->loginUser(UserFactory::createOne());
        $thread = $this->saveThread('private thread', UserFactory::createOne(), $participant);

        $client->request('GET', "/messenger/{$thread->getId()}/remove-participant/{$participant->getId()}");
        self::assertResponseStatusCodeSame(403);

        $thread = $this->getThreadRepository()->find($thread->getId());
        self::assertNotNull($thread);
        $participantIds = $thread->getParticipants()->map(fn (User $user) => $user->getId())->toArray();
        self::assertContains($participant->getId(), $participantIds);
    }

    public function testParticipantCanRemoveParticipant(): void
    {
        $client = static::createClient();

        $user = UserFactory::createOne();
        $participant = UserFactory::createOne();
        $client->loginUser($user);
        $thread = $this->saveThread('my thread', $user, $participant);

        $client->request('GET', "/messenger/{$thread->getId()}/remove-participant/{$participant->getId()}");
        self::assertResponseRedirects("/messenger/{$thread->getId()}");

        $thread = $this->getThreadRepository()->find($thread->getId());
        self::assertNotNull($thread);
        $participantIds = $thread->getParticipants()->map(fn (User $user) => $user->getId())->getValues();
        self::assertSame([$user->getId()], $participantIds);
    }

    private function saveThread(string $title, User ...$participants): MessageThread
    {
        $thread = new MessageThread();
        $thread->setTitle($title);
        foreach ($participants as $participant) {
            $thread->addParticipant($participant);
        }
        $this->getThreadRepository()->save($thread);

        return $thread;
    }

    private function createThread(KernelBrowser $client, int $recipientId): void
    {
        $client->request('GET', '/messenger/create');
        $this->submitFormWithoutValidation($client, 'Send message', [
            'new_message_thread[title]' => 'test',
            'new_message_thread[participants]' => [$recipientId],
            'new_message_thread[message]' => '<p>This is a test message</p>',
        ]);
    }

    /**
     * @param array<string, mixed> $values
     */
    private function submitFormWithoutValidation(KernelBrowser $client, string $button, array $values): void
    {
        $form = $client->getCrawler()->selectButton($button)->form();
        $form->disableValidation();
        $form->setValues($values);
        $client->submit($form);
    }

    private function findSubscription(int $userId, int $threadId): ?Subscription
    {
        return $this->getSubscriptionRepository()->findOneBy([
            'user' => $userId,
            'type' => MessageReplyNotificationType::TYPE,
            'subjectId' => $threadId,
        ]);
    }

    private function countMessageReplyNotifications(int $userId): int
    {
        return self::getContainer()
            ->get(NotificationRepository::class)
            ->count(['recipient' => $userId, 'type' => MessageReplyNotificationType::TYPE]);
    }

    private function getSubscriptionRepository(): SubscriptionRepository
    {
        return self::getContainer()->get(SubscriptionRepository::class);
    }

    private function getThreadRepository(): MessageThreadRepository
    {
        return self::getContainer()->get(MessageThreadRepository::class);
    }
}
