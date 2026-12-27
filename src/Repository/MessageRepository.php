<?php

namespace App\Repository;

use App\Doctrine\DeleteRequestType;
use App\Doctrine\InFolderType;
use App\Doctrine\MemberStatusType;
use App\Doctrine\MessageResultSetMapping;
use App\Doctrine\MessageStatusType;
use App\Doctrine\SpamInfoType;
use App\Dto\ReplyRate;
use App\Entity\HostingRequest;
use App\Entity\Member;
use App\Entity\Message;
use App\Service\MessageSearchIndex;
use DateTimeImmutable;
use DateTimeInterface;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Doctrine\ORM\EntityRepository;
use Doctrine\ORM\Query\Expr\Join;
use Doctrine\ORM\QueryBuilder;
use Pagerfanta\Adapter\CallbackAdapter;
use Pagerfanta\Doctrine\ORM\QueryAdapter;
use Pagerfanta\Pagerfanta;

class MessageRepository extends EntityRepository
{
    /**
     * Banned or rejected members updated during the last 90 days and the number of messages they sent, last
     * updated first (volunteer tool "top spammer").
     *
     * @return list<array{MessagesSent: int, Username: string, Status: string, Updated: ?DateTimeInterface}>
     */
    public function findTopSpammers(int $limit = 100): array
    {
        return $this->createQueryBuilder('msg')
            ->select('COUNT(msg.id) AS MessagesSent, s.username AS Username, s.status AS Status, s.updated AS Updated')
            ->innerJoin('msg.sender', 's')
            ->where('s.status IN (:spammers)')
            ->andWhere('s.updated > :since')
            ->setParameter('spammers', [MemberStatusType::BANNED, MemberStatusType::REJECTED])
            ->setParameter('since', new DateTimeImmutable('-91 days'))
            ->groupBy('s.id')
            ->orderBy('s.updated', 'DESC')
            ->setMaxResults($limit)
            ->getQuery()
            ->getArrayResult();
    }

    /**
     * Messages of banned or rejected members to members who then left (volunteer tool "damage done"): the spammers
     * updated last first.
     *
     * The spammers are read in batches, newest first, until there are enough messages: joining all messages of all
     * members who left and sorting them took a minute on the production data.
     *
     * @return list<array{Receiver: string, ReceiverStatus: string, LastUpdated: ?DateTimeInterface, Sender: string, SenderStatus: string}>
     */
    public function findDamageDone(int $limit = 40, int $batch = 500): array
    {
        $rows = [];
        for ($offset = 0; \count($rows) < $limit; $offset += $batch) {
            $spammers = $this->getEntityManager()->createQueryBuilder()
                ->select('m.id')
                ->from(Member::class, 'm')
                ->where('m.status IN (:spammers)')
                ->setParameter('spammers', [MemberStatusType::BANNED, MemberStatusType::REJECTED])
                ->orderBy('m.updated', 'DESC')
                ->addOrderBy('m.id', 'ASC')
                ->setFirstResult($offset)
                ->setMaxResults($batch)
                ->getQuery()
                ->getSingleColumnResult();
            if ([] === $spammers) {
                break;
            }

            $rows = array_merge($rows, $this->createQueryBuilder('msg')
                ->select('r.username AS Receiver, r.status AS ReceiverStatus, r.updated AS LastUpdated')
                ->addSelect('s.username AS Sender, s.status AS SenderStatus')
                ->innerJoin('msg.sender', 's')
                ->innerJoin('msg.receiver', 'r')
                ->where('s.id IN (:spammers)')
                ->andWhere('r.status IN (:left)')
                ->setParameter('spammers', $spammers)
                ->setParameter('left', [MemberStatusType::TAKEN_OUT, MemberStatusType::ASKED_TO_LEAVE])
                ->orderBy('s.updated', 'DESC')
                ->addOrderBy('s.id')
                ->addOrderBy('r.updated', 'DESC')
                ->addOrderBy('r.id')
                ->setMaxResults($limit - \count($rows))
                ->getQuery()
                ->getArrayResult());
        }

        return $rows;
    }

    /**
     * Members who sent more than $moreThan messages (or only hosting requests and replies to them) during the last
     * $days days, with the place and country code of their active address (volunteer tools "messages sent" and
     * "requests sent"), the most first.
     *
     * The messages are counted per sender first, and only those senders get their place: joining every message with
     * the sender's address took seconds for a week of messages.
     *
     * @return list<array{Username: string, City: ?string, Country: ?string, Count: int}>
     */
    public function findFrequentSenders(int $days, bool $requestsOnly, int $moreThan = 9): array
    {
        $counts = $this->createQueryBuilder('msg')
            ->select('IDENTITY(msg.sender) AS sender', 'COUNT(msg.id) AS messages')
            ->where('msg.created > :since')
            ->setParameter('since', new DateTimeImmutable('-' . $days . ' days'))
            ->groupBy('msg.sender')
            ->having('COUNT(msg.id) > :moreThan')
            ->setParameter('moreThan', $moreThan);
        if ($requestsOnly) {
            $counts->andWhere('msg.request IS NOT NULL');
        }
        $counts = array_column($counts->getQuery()->getArrayResult(), 'messages', 'sender');
        if ([] === $counts) {
            return [];
        }

        // a row per active address, as before
        $senders = $this->getEntityManager()->createQueryBuilder()
            ->select('s.id AS id, s.username AS Username, l.name AS City, l.countryId AS Country')
            ->from(Member::class, 's')
            ->leftJoin('s.addresses', 'a', Join::WITH, 'a.active = true')
            ->leftJoin('a.location', 'l')
            ->where('s.id IN (:senders)')
            ->setParameter('senders', array_keys($counts))
            ->getQuery()
            ->getArrayResult();
        $rows = array_map(static fn (array $sender): array => [
            'Username' => $sender['Username'],
            'City' => $sender['City'],
            'Country' => $sender['Country'],
            'Count' => (int) $counts[$sender['id']],
        ], $senders);
        usort($rows, static fn (array $a, array $b): int => [$b['Count'], $a['Username']] <=> [$a['Count'], $b['Username']]);

        return $rows;
    }

    /**
     * Messages (first messages of a conversation, no replies) or hosting requests and their replies that
     * the member sent since the given time and that went out or will go out.
     */
    public function countSentSince(Member $sender, DateTimeInterface $since, bool $requests): int
    {
        $qb = $this->createQueryBuilder('m')
            ->select('COUNT(m.id)')
            ->where('m.sender = :sender')
            ->andWhere('m.status IN (:sent)')
            ->andWhere('m.created > :since')
            ->setParameter('sender', $sender)
            ->setParameter('sent', [MessageStatusType::SEND, MessageStatusType::SENT])
            ->setParameter('since', $since);
        if ($requests) {
            $qb->andWhere('m.request IS NOT NULL');
        } else {
            $qb->andWhere('m.request IS NULL')->andWhere('m.parent IS NULL');
        }

        return (int) $qb->getQuery()->getSingleScalarResult();
    }

    /**
     * Hosting requests and invitations the member received (the first message of each conversation, no spam,
     * drafts or messages still held back) and how many of them the member answered. With $since only requests
     * sent after that time count.
     *
     * A request is answered when the member wrote any later message in that conversation or set its status
     * (accepted, maybe, declined: a decline needs no message). An unanswered request doesn't count at all when
     * the sender cancelled it, when it is younger than ReplyRate::GRACE_DAYS (the member still has time) or when
     * its sender has been banned or suspended since.
     */
    public function getReplyRate(Member $member, ?DateTimeInterface $since = null): ReplyRate
    {
        return $this->getReplyRates([$member->getId()], $since)[$member->getId()];
    }

    /**
     * The reply rate (see getReplyRate()) of several members in one query, for a page of search results.
     *
     * @param int[] $memberIds
     *
     * @return array<int, ReplyRate> by member id, one for each member asked for
     */
    public function getReplyRates(array $memberIds, ?DateTimeInterface $since = null): array
    {
        $memberIds = array_values(array_unique(array_map('intval', $memberIds)));
        $rates = array_fill_keys($memberIds, new ReplyRate(0, 0));
        if ([] === $memberIds) {
            return $rates;
        }

        $sinceCondition = null === $since ? '' : 'AND m.created >= :since';
        $sql = <<<SQL
                WITH RECURSIVE chain (member_id, root_id, id) AS (
                    SELECT m.receiver_id, m.id, m.id
                    FROM message m
                    JOIN member s ON s.id = m.sender_id
                    WHERE m.receiver_id IN (:members)
                        AND m.parent_id IS NULL
                        AND m.request_id IS NOT NULL
                        AND m.folder NOT IN (:hiddenFolders)
                        AND m.status NOT IN (:notDelivered)
                        AND s.Status NOT IN (:excludedSenders)
                        {$sinceCondition}
                    UNION
                    SELECT c.member_id, c.root_id, r.id
                    FROM message r
                    JOIN chain c ON r.parent_id = c.id
                ),
                written (member_id, root_id, wrote) AS (
                    SELECT c.member_id, c.root_id,
                        MAX(CASE WHEN m.sender_id = c.member_id AND m.id <> c.root_id AND m.status <> :draft THEN 1 ELSE 0 END)
                    FROM chain c
                    JOIN message m ON m.id = c.id
                    GROUP BY c.member_id, c.root_id
                ),
                requests (member_id, answered, status, created) AS (
                    SELECT w.member_id,
                        CASE WHEN w.wrote = 1 OR rq.status IN (:answeredStatuses) THEN 1 ELSE 0 END,
                        rq.status,
                        root.created
                    FROM written w
                    JOIN message root ON root.id = w.root_id
                    JOIN request rq ON rq.id = root.request_id
                )
                SELECT member_id, COUNT(*) AS received, SUM(answered) AS answered
                FROM requests
                WHERE answered = 1 OR (status <> :cancelled AND created <= :graceEnd)
                GROUP BY member_id
            SQL;

        $parameters = [
            'members' => $memberIds,
            'hiddenFolders' => [InFolderType::SPAM, InFolderType::DRAFT],
            'notDelivered' => [MessageStatusType::DRAFT, MessageStatusType::CHECK, MessageStatusType::FROZEN],
            'excludedSenders' => [MemberStatusType::BANNED, MemberStatusType::SUSPENDED],
            'draft' => MessageStatusType::DRAFT,
            'answeredStatuses' => [
                HostingRequest::REQUEST_DECLINED,
                HostingRequest::REQUEST_TENTATIVELY_ACCEPTED,
                HostingRequest::REQUEST_ACCEPTED,
            ],
            'cancelled' => HostingRequest::REQUEST_CANCELLED,
            'graceEnd' => new DateTimeImmutable('-' . ReplyRate::GRACE_DAYS . ' days')->format('Y-m-d H:i:s'),
        ];
        $types = [
            'members' => ArrayParameterType::INTEGER,
            'hiddenFolders' => ArrayParameterType::STRING,
            'notDelivered' => ArrayParameterType::STRING,
            'excludedSenders' => ArrayParameterType::STRING,
            'answeredStatuses' => ArrayParameterType::INTEGER,
        ];
        if (null !== $since) {
            $parameters['since'] = $since->format('Y-m-d H:i:s');
        }

        $rows = $this->getEntityManager()->getConnection()->fetchAllAssociative($sql, $parameters, $types);
        foreach ($rows as $row) {
            $rates[(int) $row['member_id']] = new ReplyRate((int) $row['received'], (int) $row['answered']);
        }

        return $rates;
    }

    public function getUnreadConversationsCount(Member $member): int
    {
        $sql = $this->getSql(true);

        $sql = str_replace('SELECT * FROM (', 'SELECT count(*) AS count FROM (', $sql);

        $result = $this->getEntityManager()->getConnection()->executeQuery($sql, [
            'memberId' => $member->getId(),
        ]);

        $unread = $result->fetchOne();

        return (int) $unread;
    }

    public function getMessagesBetweenCount(Member $loggedInMember, Member $member): int
    {
        /** @var Connection $connection */
        $connection = $this->getEntityManager()->getConnection();
        $count = $connection->fetchOne(
            'SELECT count(*) AS cnt FROM (SELECT `m`.*
            FROM `message` m
            WHERE
				NOT m.subject_id IS NULL
				AND m.id IN (
					SELECT max(m.id)
					FROM message m
                    WHERE
						((m.receiver_id = :loggedIn AND m.sender_id = :member) OR
						(m.receiver_id = :member AND m.sender_id = :loggedIn))
					GROUP BY m.subject_id
				)
			UNION
            SELECT `m`.*
            FROM `message` m
            WHERE
				m.subject_id is null
				AND	((m.receiver_id = :loggedIn AND m.sender_id = :member) OR
						(m.receiver_id = :member AND m.sender_id = :loggedIn))) AS a',
            [
                'loggedIn' => $loggedInMember->getId(),
                'member' => $member->getId(),
            ]
        );

        return $count;
    }

    public function getConversations(Member $member, bool $unreadOnly, int $limit = 5)
    {
        $sql = $this->getSql($unreadOnly);

        $sql .= ' ORDER BY `m`.`created` DESC LIMIT ' . $limit . ' OFFSET 0';

        $query = $this->getEntityManager()->createNativeQuery($sql, new MessageResultSetMapping())
            ->setParameter('memberId', $member->getId())
        ;

        return $query->getResult();
    }

    public function getReportedMessagesCount(): int
    {
        $q = $this->createQueryBuilder('m')
            ->select('count(m.id)')
            ->where('m.status = :status')
            ->setParameter('status', MessageStatusType::CHECK)
            ->andWhere('m.spamInfo LIKE :spamInfo')
            ->setParameter('spamInfo', SpamInfoType::MEMBER_SAYS_SPAM)
            ->getQuery();

        $result = $q->getSingleScalarResult();

        return $result;
    }

    public function findReportedMessages(int $page = 1, int $items = 10): Pagerfanta
    {
        $queryBuilder = $this->queryReportedMessages();
        $adapter = new QueryAdapter($queryBuilder);
        $paginator = new Pagerfanta($adapter);
        $paginator->setMaxPerPage($items);
        $paginator->setCurrentPage($page);

        return $paginator;
    }

    /**
     * Returns a Pagerfanta object encapsulating the matching paginated processed reported messages.
     */
    public function findProcessedReportedMessages($page = 1, $items = 10): Pagerfanta
    {
        $queryBuilder = $this->queryProcessedReportedMessages();
        $adapter = new QueryAdapter($queryBuilder);
        $paginator = new Pagerfanta($adapter);
        $paginator->setMaxPerPage($items);
        $paginator->setCurrentPage($page);

        return $paginator;
    }

    /**
     * Returns a Pagerfanta object encapsulating the matching paginated processed reported messages.
     */
    public function findBlockWordsMessages($page = 1, $items = 10): Pagerfanta
    {
        $queryBuilder = $this->queryBlockWordsMessages();
        $adapter = new QueryAdapter($queryBuilder);
        $paginator = new Pagerfanta($adapter);
        $paginator->setMaxPerPage($items);
        $paginator->setCurrentPage($page);

        return $paginator;
    }

    /**
     * The block word messages the checkers are done with, the newest first: decided (checked), or of a sender who
     * was banned meanwhile.
     *
     * Their ids are read in one go and the page is cut from them. With a LIMIT the database walks the messages from
     * the newest backwards until it has a page full, and these are few and mostly old: 26 seconds with 2.6 million
     * messages, against half a second for all the ids.
     */
    public function findProcessedBlockWordsMessages($page = 1, $items = 10): Pagerfanta
    {
        $ids = $this->findProcessedBlockWordsMessageIds();
        $adapter = new CallbackAdapter(
            static fn (): int => \count($ids),
            fn (int $offset, int $length): array => $this->findInOrder(\array_slice($ids, $offset, $length)),
        );
        $paginator = new Pagerfanta($adapter);
        $paginator->setMaxPerPage($items);
        $paginator->setCurrentPage($page);

        return $paginator;
    }

    public function findAllMessagesBetween(
        Member $loggedInUser,
        Member $member,
        string $sort,
        string $sortDirection,
        int $page = 1,
        int $items = 10,
    ): Pagerfanta {
        $paginator = new Pagerfanta(
            new QueryAdapter(
                $this->queryAllMessagesBetween($loggedInUser, $member, $sort, $sortDirection),
                false
            )
        );
        $paginator->setMaxPerPage($items);
        $paginator->setCurrentPage($page);

        return $paginator;
    }

    /**
     * @return Message[]
     */
    public function findAllMessagesWithMember(Member $member): array
    {
        $qb = $this->createQueryBuilder('m');
        $qb
            ->where(
                $qb
                    ->expr()->orX(
                        $qb->expr()->eq('m.sender', ':member'),
                        $qb->expr()->eq('m.receiver', ':member')
                    )
            )
            ->setParameter('member', $member)
            ->orderBy('m.created', 'DESC')
            ->setMaxResults(500)
        ;

        return $qb->getQuery()->getResult();
    }

    /**
     * @return Message[]
     */
    public function getMessagesSentBy(Member $member): array
    {
        return $this->createQueryBuilder('m')
            ->where('NOT(m.deleteRequest LIKE :deleted)')
            ->setParameter('deleted', '%' . DeleteRequestType::SENDER_DELETED . '%')
            ->andWhere('NOT(m.deleteRequest LIKE :purged)')
            ->setParameter('purged', '%' . DeleteRequestType::SENDER_PURGED . '%')
            ->andWhere('m.sender = :member')
            ->setParameter('member', $member)
            ->andWhere('m.folder = :folder')
            ->setParameter('folder', InFolderType::NORMAL)
            ->andWhere('m.request IS NULL')
            ->orderBy('m.created', 'ASC')
            ->getQuery()
            ->getResult();
    }

    /**
     * @return Message[]
     */
    public function getMessagesReceivedBy(Member $member): array
    {
        return $this->createQueryBuilder('m')
            ->where('NOT(m.deleteRequest LIKE :deleted)')
            ->setParameter('deleted', '%' . DeleteRequestType::RECEIVER_DELETED . '%')
            ->andWhere('NOT(m.deleteRequest LIKE :purged)')
            ->setParameter('purged', '%' . DeleteRequestType::RECEIVER_PURGED . '%')
            ->andWhere('m.receiver = :member')
            ->setParameter('member', $member)
            ->andWhere('m.folder = :folder')
            ->setParameter('folder', InFolderType::NORMAL)
            ->andWhere('m.request IS NULL')
            ->orderBy('m.created', 'ASC')
            ->getQuery()
            ->getResult();
    }

    /**
     * @return Message[]
     */
    public function getRequestsSentBy(Member $member): array
    {
        $qb = $this->createQueryBuilder('m');

        return $qb
            ->join('m.request', 'r')
            ->where('NOT(m.deleteRequest LIKE :deleted)')
            ->setParameter('deleted', '%' . DeleteRequestType::SENDER_DELETED . '%')
            ->andWhere('NOT(m.deleteRequest LIKE :purged)')
            ->setParameter('purged', '%' . DeleteRequestType::SENDER_PURGED . '%')
            ->andWhere('m.sender = :member')
            ->setParameter('member', $member)
            ->andWhere('m.folder = :folder')
            ->setParameter('folder', InFolderType::NORMAL)
            ->andWhere($qb->expr()->isNull('r.inviteForLeg'))
            ->orderBy('m.created', 'ASC')
            ->getQuery()
            ->getResult();
    }

    /**
     * @return Message[]
     */
    public function getRequestsReceivedBy(Member $member): array
    {
        $qb = $this->createQueryBuilder('m');

        return $qb
            ->join('m.request', 'r')
            ->where('NOT(m.deleteRequest LIKE :deleted)')
            ->setParameter('deleted', '%' . DeleteRequestType::RECEIVER_DELETED . '%')
            ->andWhere('NOT(m.deleteRequest LIKE :purged)')
            ->setParameter('purged', '%' . DeleteRequestType::RECEIVER_PURGED . '%')
            ->andWhere('m.receiver = :member')
            ->setParameter('member', $member)
            ->andWhere('m.folder = :folder')
            ->setParameter('folder', InFolderType::NORMAL)
            ->andWhere($qb->expr()->isNull('r.inviteForLeg'))
            ->orderBy('m.created', 'ASC')
            ->getQuery()
            ->getResult();
    }

    /**
     * @return Message[]
     */
    public function getInvitationsSentBy(Member $member): array
    {
        $qb = $this->createQueryBuilder('m');

        return $qb
            ->join('m.request', 'r')
            ->where('NOT(m.deleteRequest LIKE :deleted)')
            ->setParameter('deleted', '%' . DeleteRequestType::SENDER_DELETED . '%')
            ->andWhere('NOT(m.deleteRequest LIKE :purged)')
            ->setParameter('purged', '%' . DeleteRequestType::SENDER_PURGED . '%')
            ->andWhere('m.sender = :member')
            ->setParameter('member', $member)
            ->andWhere('m.folder = :folder')
            ->setParameter('folder', InFolderType::NORMAL)
            ->andWhere($qb->expr()->isNotNull('r.inviteForLeg'))
            ->orderBy('m.created', 'ASC')
            ->getQuery()
            ->getResult();
    }

    /**
     * @return Message[]
     */
    public function getInvitationsReceivedBy(Member $member): array
    {
        $qb = $this->createQueryBuilder('m');

        return $qb
            ->join('m.request', 'r')
            ->where('NOT(m.deleteRequest LIKE :deleted)')
            ->setParameter('deleted', '%' . DeleteRequestType::RECEIVER_DELETED . '%')
            ->andWhere('NOT(m.deleteRequest LIKE :purged)')
            ->setParameter('purged', '%' . DeleteRequestType::RECEIVER_PURGED . '%')
            ->andWhere('m.receiver = :member')
            ->setParameter('member', $member)
            ->andWhere('m.folder = :folder')
            ->setParameter('folder', InFolderType::NORMAL)
            ->andWhere($qb->expr()->isNotNull('r.inviteForLeg'))
            ->orderBy('m.created', 'ASC')
            ->getQuery()
            ->getResult();
    }

    /**
     * Documents for the message_rt search index (see MessageSearchIndex::document()), by id from $afterId on.
     *
     * @return list<array{id: int, subject_id: int, sender: int, receiver: int, content: string}>
     */
    public function getSearchIndexDocuments(int $afterId, int $limit): array
    {
        $rows = $this->getEntityManager()->getConnection()->fetchAllAssociative(
            <<<'SQL'
                SELECT m.id, m.subject_id, m.sender_id, m.receiver_id, s.subject, m.message
                FROM message m
                LEFT JOIN subject s ON s.id = m.subject_id
                WHERE m.id > :afterId
                ORDER BY m.id
                LIMIT :limit
                SQL,
            ['afterId' => $afterId, 'limit' => $limit],
            ['afterId' => ParameterType::INTEGER, 'limit' => ParameterType::INTEGER]
        );

        return array_map(
            static fn (array $row): array => ['id' => (int) $row['id']] + MessageSearchIndex::document(
                null === $row['subject_id'] ? null : (int) $row['subject_id'],
                (int) $row['sender_id'],
                (int) $row['receiver_id'],
                $row['subject'],
                $row['message'],
            ),
            $rows
        );
    }

    public function countSearchIndexDocuments(): int
    {
        return (int) $this->getEntityManager()->getConnection()->fetchOne('SELECT COUNT(*) FROM message');
    }

    /**
     * @return list<int> newest first
     */
    private function findProcessedBlockWordsMessageIds(): array
    {
        $connection = $this->getEntityManager()->getConnection();
        // spam_info is a list (SpamBlkWord,SpamSayChecker), so "has a block word" is a LIKE '%...%', which no index
        // serves. It has a handful of distinct values, which the index gives at once: the ones with the marker, then
        // the messages with exactly these.
        $spamInfos = $connection->fetchFirstColumn(
            'SELECT DISTINCT spam_info FROM message WHERE spam_info LIKE ?',
            ['%' . SpamInfoType::SPAM_BLOCKED_WORD . '%'],
        );
        if ([] === $spamInfos) {
            return [];
        }

        return array_map('intval', $connection->fetchFirstColumn(
            'SELECT m.id FROM message m JOIN member mb ON mb.id = m.sender_id
             WHERE m.spam_info IN (:spamInfos) AND (m.status = :checked OR mb.Status = :banned)
             ORDER BY m.created DESC, m.id DESC',
            ['spamInfos' => $spamInfos, 'checked' => MessageStatusType::CHECKED, 'banned' => MemberStatusType::BANNED],
            ['spamInfos' => ArrayParameterType::STRING],
        ));
    }

    /**
     * @param list<int> $ids
     *
     * @return list<Message> in the order of the ids
     */
    private function findInOrder(array $ids): array
    {
        $messages = [];
        foreach ($this->findBy(['id' => $ids]) as $message) {
            $messages[$message->getId()] = $message;
        }

        return array_values(array_filter(array_map(static fn (int $id): ?Message => $messages[$id] ?? null, $ids)));
    }

    private function queryReportedMessages(): QueryBuilder
    {
        $qb = $this->createQueryBuilder('m');
        $qb
            ->where('m.status = :status')
            ->setParameter('status', MessageStatusType::CHECK)
            ->andWhere('m.spamInfo LIKE :spamInfo')
            ->setParameter('spamInfo', '%' . SpamInfoType::MEMBER_SAYS_SPAM . '%')
            ->orderBy('m.created', 'DESC')
        ;

        return $qb;
    }

    /**
     * The messages a checker decided: the ones a member reported, whether the checker called them spam or not (a
     * wrong "ok" left the list and could not be found again), and the ones a checker called spam.
     */
    private function queryProcessedReportedMessages(): QueryBuilder
    {
        $qb = $this->createQueryBuilder('m');
        $qb
            ->where('m.status = :status')
            ->setParameter('status', MessageStatusType::CHECKED)
            ->andWhere('m.spamInfo LIKE :reported OR m.spamInfo LIKE :spam')
            ->setParameter('reported', '%' . SpamInfoType::MEMBER_SAYS_SPAM . '%')
            ->setParameter('spam', '%' . SpamInfoType::CHECKER_SAYS_SPAM . '%')
            ->orderBy('m.created', 'DESC')
        ;

        return $qb;
    }

    private function queryBlockWordsMessages(): QueryBuilder
    {
        $qb = $this->createQueryBuilder('m');
        $qb
            ->join(Member::class, 'mb', Join::WITH, 'm.sender = mb.id')
            ->where('m.status = :status')
            ->setParameter('status', MessageStatusType::CHECK)
            ->andWhere('m.spamInfo LIKE :spamInfo')
            ->setParameter('spamInfo', '%' . SpamInfoType::SPAM_BLOCKED_WORD . '%')
            ->andWhere($qb->expr()->eq('mb.status', ':active'))
            ->setParameter('active', MemberStatusType::ACTIVE)
            ->orderBy('m.created', 'DESC')
        ;

        return $qb;
    }

    private function queryAllMessagesBetween(
        Member $loggedInUser,
        Member $member,
        string $sort,
        string $sortDirection,
    ): QueryBuilder {
        if ('date' === $sort) {
            $sort = 'created';
        }
        $qb = $this->createQueryBuilder('m');
        $qb
            ->where('NOT(m.deleteRequest LIKE :deleted)')
            ->setParameter('deleted', '%' . DeleteRequestType::RECEIVER_DELETED . '%')
            ->andWhere('NOT(m.deleteRequest LIKE :purged)')
            ->setParameter('purged', '%' . DeleteRequestType::RECEIVER_PURGED . '%')
            ->andWhere(
                $qb
                    ->expr()->orX(
                        $qb->expr()->andX(
                            $qb->expr()->eq('m.sender', ':loggedin'),
                            $qb->expr()->eq('m.receiver', ':member')
                        ),
                        $qb->expr()->andX(
                            $qb->expr()->eq('m.sender', ':member'),
                            $qb->expr()->eq('m.receiver', ':loggedin')
                        )
                    )
            )
            ->setParameter('loggedin', $loggedInUser)
            ->setParameter('member', $member)
            ->orderBy('m.' . $sort, $sortDirection);

        return $qb;
    }

    private function getSql(bool $unreadOnly): string
    {
        if ($unreadOnly) {
            $unreadCondition = '(m.receiver_id = :memberId) '
                . 'AND (`m`.first_read IS NULL OR `m`.first_read = \'0000-00-00 00:00:00\')';
        } else {
            $unreadCondition = '(m.receiver_id = :memberId)';
        }

        $sql = '
            SELECT * FROM (
                    SELECT *
                    FROM `message` m
                    WHERE ' . $unreadCondition . '
                    AND `m`.`id` IN (
                        SELECT max(`m`.`id`)
                        FROM `message` m
                        WHERE m.receiver_id = :memberId AND m.folder = \'Normal\' AND (
                            m.delete_request NOT LIKE \'%' . DeleteRequestType::RECEIVER_DELETED . '%\'
                            AND m.delete_request NOT LIKE \'%' . DeleteRequestType::RECEIVER_PURGED . '%\'
                        )
                    GROUP BY `m`.`subject_id`
                    )
                UNION
                    SELECT *
                    FROM `message` m
                    WHERE ' . $unreadCondition . ' AND m.folder = \'Normal\'
                    AND `m`.`subject_id` IS NULL
                    AND (
                            m.delete_request NOT LIKE \'%' . DeleteRequestType::RECEIVER_DELETED . '%\'
                            AND m.delete_request NOT LIKE \'%' . DeleteRequestType::RECEIVER_PURGED . '%\'
                        )
             ) m
         ';

        return $sql;
    }
}
