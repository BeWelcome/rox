<?php

namespace App\Dto;

/**
 * How many hosting requests and invitations a member received and how many of them they answered. Only the
 * first message of a conversation counts; a request is answered when the member wrote any message in it or
 * accepted, maybe-accepted or declined it (see MessageRepository::getReplyRates()).
 */
readonly class ReplyRate
{
    /**
     * Below this many requests one unanswered request would say too much: the rate is not shown.
     */
    public const int SHOWN_FROM = 3;

    /**
     * An unanswered request younger than this many days doesn't count yet: the member still has time.
     */
    public const int GRACE_DAYS = 7;

    /**
     * What members see instead of a percentage: the lowest percentage of each level, from the highest level.
     */
    public const array LEVELS = [
        'almost' => 90,
        'usually' => 80,
        'often' => 50,
        'sometimes' => 20,
        'rarely' => 0,
    ];

    public function __construct(
        public int $received,
        public int $answered,
    ) {
    }

    /**
     * Share of answered requests between 0 and 1, null when the member never received a request.
     */
    public function getRate(): ?float
    {
        return 0 === $this->received ? null : $this->answered / $this->received;
    }

    /**
     * Share of answered requests in whole percent, null when the member never received a request.
     */
    public function getPercentage(): ?int
    {
        $rate = $this->getRate();

        return null === $rate ? null : (int) round($rate * 100);
    }

    /**
     * The percentage to show to members (profile, search), null under SHOWN_FROM requests received.
     */
    public function getShownPercentage(): ?int
    {
        return $this->received < self::SHOWN_FROM ? null : $this->getPercentage();
    }

    /**
     * The level shown to members (almost always, usually, often, sometimes or rarely responds), null under SHOWN_FROM
     * requests received.
     */
    public function getShownLevel(): ?string
    {
        $percentage = $this->getShownPercentage();

        return null === $percentage ? null : self::levelOf($percentage);
    }

    public static function levelOf(int $percentage): string
    {
        foreach (self::LEVELS as $level => $from) {
            if ($percentage >= $from) {
                return $level;
            }
        }

        return 'rarely';
    }
}
