<?php

declare(strict_types=1);

namespace Forumify\Forum\Controller;

use Doctrine\Common\Collections\ArrayCollection;
use Forumify\Core\Entity\User;
use Forumify\Core\Form\UserSelectType;
use Forumify\Core\Notification\NotificationService;
use Forumify\Core\Repository\ReadMarkerRepository;
use Forumify\Core\Repository\UserRepository;
use Forumify\Core\Security\VoterAttribute;
use Forumify\Core\Service\HTMLSanitizer;
use Forumify\Forum\Entity\Message;
use Forumify\Forum\Entity\MessageThread;
use Forumify\Forum\Form\MessageReplyType;
use Forumify\Forum\Form\NewMessageThread;
use Forumify\Forum\Form\NewMessageThreadType;
use Forumify\Forum\Notification\MessageReplyNotificationType;
use Forumify\Forum\Notification\MessageUserAddedNotificationType;
use Forumify\Forum\Repository\MessageRepository;
use Forumify\Forum\Repository\MessageThreadRepository;
use Forumify\Forum\Service\MessageService;
use Forumify\Forum\Service\QuoteService;
use Forumify\Forum\Service\SubscriptionService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\RateLimiter\Exception\RateLimitExceededException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Translation\TranslatableMessage;

#[Route('/messenger', 'messenger')]
class MessengerController extends AbstractController
{
    public function __construct(
        private readonly MessageThreadRepository $messageThreadRepository,
        private readonly MessageService $messageService,
        private readonly UserRepository $userRepository,
    ) {
    }

    #[Route('/', '')]
    public function __invoke(): Response
    {
        return $this->render('@Forumify/frontend/messenger/messenger.html.twig');
    }

    #[Route('/create', '_thread_create')]
    public function createThread(Request $request): Response
    {
        $this->denyAccessUnlessGranted(VoterAttribute::MessageThreadCreate->value);

        $data = new NewMessageThread();
        if ($recipientId = $request->query->get('recipient')) {
            $recipient = $this->userRepository->find($recipientId);
            if ($recipient !== null) {
                $data->setParticipants(new ArrayCollection([$recipient]));
            }
        }

        $form = $this->createForm(NewMessageThreadType::class, $data);
        $form->handleRequest($request);
        if ($form->isSubmitted() && $form->isValid()) {
            try {
                $thread = $this->messageService->createThread($form->getData());
                return $this->redirectToRoute('forumify_forum_messenger_thread', ['id' => $thread->getId()]);
            } catch (RateLimitExceededException $ex) {
                $this->addFlash('error', new TranslatableMessage('rate_limited', [
                    'retryafter' => $ex->getRetryAfter()->getTimestamp() - time(),
                ]));
            }
        }

        return $this->render('@Forumify/frontend/forum/message_thread_create.html.twig', [
            'form' => $form->createView(),
        ]);
    }

    #[Route('/{id}', '_thread')]
    public function thread(MessageThread $thread, ReadMarkerRepository $readMarkerRepository): Response
    {
        $this->denyAccessUnlessGranted(VoterAttribute::MessageThreadView->value, $thread);

        /** @var User $user */
        $user = $this->getUser();
        $readMarkerRepository->read($user, MessageThread::class, $thread->getId());

        return $this->render('@Forumify/frontend/messenger/messenger.html.twig', [
            'initialThreadId' => $thread->getId(),
        ]);
    }

    #[Route('/{id}/reply', '_reply')]
    public function reply(Request $request, MessageThread $thread): Response
    {
        $this->denyAccessUnlessGranted(VoterAttribute::MessageThreadReply->value, $thread);

        $form = $this->createForm(MessageReplyType::class);
        $form->handleRequest($request);
        if ($form->isSubmitted() && $form->isValid() && !empty($form->getData())) {
            try {
                $this->messageService->replyToThread($thread, $form->getData());
            } catch (RateLimitExceededException $ex) {
                $this->addFlash('error', new TranslatableMessage('rate_limited', [
                    'retryafter' => $ex->getRetryAfter()->getTimestamp() - time(),
                ]));
            }
        }

        return $this->redirectToRoute('forumify_forum_messenger_thread', ['id' => $thread->getId()]);
    }

    #[Route('/{id}/add-participant', '_add_participant')]
    public function addParticipant(
        Request $request,
        MessageThread $thread,
        NotificationService $notificationService,
        SubscriptionService $subscriptionService,
    ): Response {
        $this->denyAccessUnlessGranted(VoterAttribute::MessageThreadAddParticipant->value, $thread);

        $user = $this->getUser();
        if (!$user instanceof User) {
            throw $this->createAccessDeniedException();
        }

        $form = $this->createFormBuilder()
            ->add('participants', UserSelectType::class, [
                'multiple' => true,
                'extra_options' => [
                    'exclude_users' => $thread->getParticipants()->map(fn (User $participant) => $participant->getId())->getValues(),
                ],
            ])
            ->getForm();

        $form->handleRequest($request);
        if (!($form->isSubmitted() && $form->isValid())) {
            return $this->render('@Forumify/form/simple_form_page.html.twig', [
                'title' => 'messenger.add_participant',
                'form' => $form->createView(),
                'cancelPath' => $this->generateUrl('forumify_forum_messenger_thread', ['id' => $thread->getId()]),
            ]);
        }

        $newParticipants = $form->get('participants')->getData();
        $notifications = [];
        foreach ($newParticipants as $newParticipant) {
            $thread->addParticipant($newParticipant);
            $notifications[] = MessageUserAddedNotificationType::createNotification($newParticipant, $thread, $user);
        }

        $this->messageThreadRepository->save($thread);

        foreach ($newParticipants as $newParticipant) {
            $subscriptionService->subscribe($newParticipant, MessageReplyNotificationType::TYPE, $thread->getId());
        }

        $notificationService->sendNotification($notifications);

        $this->addFlash('success', 'flashes.messenger_participants_added');
        return $this->redirectToRoute('forumify_forum_messenger_thread', ['id' => $thread->getId()]);
    }

    #[Route('/{id}/remove-participant/{participantId}', '_remove_participant')]
    public function removeParticipant(MessageThread $thread, int $participantId): Response
    {
        $this->denyAccessUnlessGranted(VoterAttribute::MessageThreadAddParticipant->value, $thread);

        $participants = $thread->getParticipants();
        /** @var User $participant */
        foreach ($participants as $key => $participant) {
            if ($participant->getId() === $participantId) {
                $participants->remove($key);
                break;
            }
        }
        $this->messageThreadRepository->save($thread);

        $this->addFlash('success', 'flashes.messenger_participants_removed');
        return $this->redirectToRoute('forumify_forum_messenger_thread', ['id' => $thread->getId()]);
    }

    #[Route('/message/{id}/edit', '_message_edit', methods: ['POST'])]
    public function editMessage(
        Message $message,
        Request $request,
        MessageRepository $messageRepository,
        HTMLSanitizer $sanitizer,
    ): Response {
        if ($this->getUser()?->getUserIdentifier() !== $message->getCreatedBy()?->getUserIdentifier()) {
            throw $this->createAccessDeniedException();
        }

        $message->setContent($request->getContent());
        $messageRepository->save($message);

        return new Response($sanitizer->sanitize($message->getContent()));
    }

    #[Route('/message/{id}/quote', '_message_quote', methods: ['GET'])]
    public function quoteMessage(Message $message, QuoteService $quoteService): Response
    {
        $this->denyAccessUnlessGranted(VoterAttribute::MessageThreadView->value, $message->getThread());

        return new Response($quoteService->createQuote(
            $message->getContent(),
            $message->getCreatedBy(),
            $message->getCreatedAt(),
        ));
    }
}
