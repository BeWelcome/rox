<?php

namespace App\Model\Admin;

use App\Doctrine\MemberStatusType;
use App\Entity\Member;
use Carbon\Carbon;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Pagerfanta\Adapter\CallbackAdapter;
use Pagerfanta\Pagerfanta;

/**
 * The members who signed up in the last 90 days, for the volunteers who greet them.
 *
 * member.bewelcomed holds which greetings were sent: 1 the local one, 2 the global one. The entity maps the column
 * as a boolean, so it is read and written here directly.
 */
class NewMembersModel
{
    public const int LOCAL_GREETING = 1;
    public const int GLOBAL_GREETING = 2;

    /** The profile filter: everybody, a photo and a text, a photo only, a text only, neither */
    public const string PROFILE_ALL = 'all';
    public const string PROFILE_COMPLETE = 'complete';
    public const string PROFILE_PHOTO = 'photo';
    public const string PROFILE_TEXT = 'text';
    public const string PROFILE_EMPTY = 'empty';
    public const array PROFILES = [self::PROFILE_ALL, self::PROFILE_COMPLETE, self::PROFILE_PHOTO, self::PROFILE_TEXT, self::PROFILE_EMPTY];

    /** The levels at which a member speaks a language of the language filter: a greeting in it can be understood */
    public const array LANGUAGE_LEVELS = ['mother.tongue', 'expert', 'fluent', 'intermediate'];

    private const int DAYS = 90;
    /** a profile picture */
    private const string HAS_PHOTO = 'EXISTS (SELECT 1 FROM member_photo p WHERE p.member_id = m.id)';
    /**
     * an "About me" in one of the profile's languages: the profile keeps it in member_translation (some rows have the
     * field as "aboutMe", the lookup ignores case), the AboutMe column only holds what old profiles had there
     */
    private const string HAS_TEXT = "(EXISTS (SELECT 1 FROM member_translation mt WHERE mt.object_id = m.id AND mt.field = 'AboutMe'
            AND TRIM(REGEXP_REPLACE(mt.content, '<[^>]*>|&nbsp;', '')) <> '')
        OR TRIM(COALESCE(m.AboutMe, '')) <> '')";
    /** the members each profile filter shows */
    private const array PROFILE_CONDITIONS = [
        self::PROFILE_COMPLETE => self::HAS_PHOTO . ' AND ' . self::HAS_TEXT,
        self::PROFILE_PHOTO => self::HAS_PHOTO . ' AND NOT ' . self::HAS_TEXT,
        self::PROFILE_TEXT => 'NOT ' . self::HAS_PHOTO . ' AND ' . self::HAS_TEXT,
        self::PROFILE_EMPTY => 'NOT ' . self::HAS_PHOTO . ' AND NOT ' . self::HAS_TEXT,
    ];
    /** the member's country, from the active address */
    private const string FROM = 'member m
            LEFT JOIN address a ON a.member_id = m.id AND a.active = 1
            LEFT JOIN location g ON g.geoname_id = a.location
            LEFT JOIN location c ON c.geoname_id = g.country';
    private const int SUMMARY_WORDS = 70;
    /**
     * The search: the username, any text of the profile (About me, occupation, ...: member_translation), the old
     * AboutMe column, the place and the country; the email too for the safety team and checkers (they see it)
     */
    private const string SEARCH = 'm.Username LIKE :search
        OR EXISTS (SELECT 1 FROM member_translation st WHERE st.object_id = m.id AND st.content LIKE :search)
        OR m.AboutMe LIKE :search OR g.name LIKE :search OR c.name LIKE :search';

    public function __construct(private readonly Connection $connection)
    {
    }

    /**
     * With $all (the safety team and checkers) the unfinished signups and the members greeted twice as well.
     * Newest first. Only from the countries (geoname ids; none: everywhere), speaking one of
     * the languages (codes, at one of LANGUAGE_LEVELS; none: any), with the profile (PROFILES) and with $search
     * somewhere in the profile (see SEARCH).
     *
     * @param list<int>    $countries
     * @param list<string> $languages
     */
    public function getPager(bool $all, string $locale, int $page, int $perPage, array $countries = [], string $profile = self::PROFILE_ALL, array $languages = [], string $search = ''): Pagerfanta
    {
        $pager = new Pagerfanta(new CallbackAdapter(
            fn (): int => (int) $this->connection->fetchOne('SELECT COUNT(*) FROM ' . self::FROM . ' WHERE ' . $this->where($all, $countries, $profile, $languages, $search), $this->parameters($all, $countries, $languages, $search), $this->types()),
            fn (int $offset, int $length): array => $this->members($all, $locale, $offset, $length, $countries, $profile, $languages, $search),
        ));
        $pager->setMaxPerPage($perPage);
        $pager->setCurrentPage(max(1, min($page, $pager->getNbPages())));

        return $pager;
    }

    /**
     * The usernames of every member of the list with these filters (all pages), newest first, at most $max.
     *
     * @param list<int>    $countries
     * @param list<string> $languages
     *
     * @return list<string>
     */
    public function getUsernames(bool $all, int $max, array $countries = [], string $profile = self::PROFILE_ALL, array $languages = [], string $search = ''): array
    {
        return array_map('strval', $this->connection->fetchFirstColumn(
            'SELECT m.Username FROM ' . self::FROM . '
            WHERE ' . $this->where($all, $countries, $profile, $languages, $search) . '
            ORDER BY m.created DESC
            LIMIT ' . max(0, $max),
            $this->parameters($all, $countries, $languages, $search),
            $this->types(),
        ));
    }

    /**
     * The countries the members of the list live in, with how many each (whatever the country filter), by name.
     *
     * @return list<array{id: int, name: string, count: int}>
     */
    public function getCountries(bool $all, string $locale, string $profile = self::PROFILE_ALL): array
    {
        $rows = $this->connection->fetchAllAssociative(
            'SELECT c.geoname_id AS id, ' . $this->placeName('c') . ' AS name, COUNT(*) AS count
            FROM ' . self::FROM . '
            WHERE c.geoname_id IS NOT NULL AND ' . $this->where($all, [], $profile) . '
            GROUP BY c.geoname_id, c.name
            ORDER BY name',
            $this->parameters($all, []) + ['locale' => $locale],
            $this->types(),
        );

        return array_map(static fn (array $row): array => ['id' => (int) $row['id'], 'name' => (string) $row['name'], 'count' => (int) $row['count']], $rows);
    }

    /**
     * The languages the members of the list speak at one of LANGUAGE_LEVELS, with how many each, in the countries
     * (the two filters go together) and whatever the language filter.
     *
     * @param list<int> $countries
     *
     * @return array<string, int> members by language code
     */
    public function getLanguages(bool $all, array $countries, string $profile = self::PROFILE_ALL): array
    {
        $rows = $this->connection->fetchAllAssociative(
            'SELECT l.language AS code, COUNT(DISTINCT m.id) AS count
            FROM ' . self::FROM . '
            JOIN member_language_level l ON l.member_id = m.id AND l.level IN (:levels)
            WHERE ' . $this->where($all, $countries, $profile) . '
            GROUP BY l.language',
            $this->parameters($all, $countries) + ['levels' => self::LANGUAGE_LEVELS],
            $this->types(),
        );

        return array_column(array_map(static fn (array $row): array => ['code' => (string) $row['code'], 'count' => (int) $row['count']], $rows), 'count', 'code');
    }

    /**
     * How many members each profile filter shows (in the countries, speaking the languages, matching the search).
     *
     * @param list<int>    $countries
     * @param list<string> $languages
     *
     * @return array<string, int> by PROFILES
     */
    public function getProfileCounts(bool $all, array $countries, array $languages = [], string $search = ''): array
    {
        // "all" is a reserved word: the columns are profile_<filter>
        $sums = '';
        foreach (self::PROFILE_CONDITIONS as $profile => $condition) {
            $sums .= ', SUM(' . $condition . ') AS profile_' . $profile;
        }
        $row = $this->connection->fetchAssociative(
            'SELECT COUNT(*) AS profile_' . self::PROFILE_ALL . $sums . ' FROM ' . self::FROM . ' WHERE ' . $this->where($all, $countries, self::PROFILE_ALL, $languages, $search),
            $this->parameters($all, $countries, $languages, $search),
            $this->types(),
        ) ?: [];

        return array_combine(self::PROFILES, array_map(static fn (string $profile): int => (int) ($row['profile_' . $profile] ?? 0), self::PROFILES));
    }

    /**
     * How many members still wait for a greeting (one of the two isn't sent).
     */
    public function countWaiting(): int
    {
        return (int) $this->connection->fetchOne('SELECT COUNT(*) FROM member m WHERE ' . $this->where(false, [], self::PROFILE_ALL), $this->parameters(false, []), $this->types());
    }

    public function markGreetingSent(Member $member, int $greeting): void
    {
        $this->connection->executeStatement(
            'UPDATE member SET bewelcomed = bewelcomed | ? WHERE id = ?',
            [$greeting, $member->getId()],
        );
    }

    /**
     * @return list<array<string, mixed>>
     */
    /**
     * @param list<int>    $countries
     * @param list<string> $languages
     */
    private function members(bool $all, string $locale, int $offset, int $length, array $countries, string $profile, array $languages, string $search): array
    {
        $rows = $this->connection->fetchAllAssociative(
            'SELECT m.id, m.Username AS username, m.created, m.Status AS status, m.Email AS email,
                m.bewelcomed, ' . self::HAS_PHOTO . ' AS has_photo, ' . self::HAS_TEXT . ' AS has_text,
                COALESCE((SELECT mt.content FROM member_translation mt WHERE mt.object_id = m.id AND mt.field = \'AboutMe\'
                    AND TRIM(mt.content) <> \'\' ORDER BY mt.locale = :locale DESC, mt.locale = \'en\' DESC LIMIT 1), m.AboutMe) AS about_me,
                ' . $this->placeName('g') . ' AS place, ' . $this->placeName('c') . ' AS country
            FROM ' . self::FROM . '
            WHERE ' . $this->where($all, $countries, $profile, $languages, $search) . '
            ORDER BY m.created DESC
            LIMIT ' . $length . ' OFFSET ' . $offset,
            $this->parameters($all, $countries, $languages, $search) + ['locale' => $locale],
            $this->types(),
        );

        $languages = $this->languages(array_map(static fn (array $row): int => (int) $row['id'], $rows));

        return array_map(fn (array $row): array => $row + [
            'summary' => $this->summary((string) $row['about_me']),
            'local_greeting_sent' => 0 !== ((int) $row['bewelcomed'] & self::LOCAL_GREETING),
            'global_greeting_sent' => 0 !== ((int) $row['bewelcomed'] & self::GLOBAL_GREETING),
            'languages' => $languages[(int) $row['id']] ?? [],
            'signed_up' => new Carbon((string) $row['created']),
            'has_photo' => (bool) $row['has_photo'],
            'has_text' => (bool) $row['has_text'],
        ], $rows);
    }

    /**
     * @param list<int> $ids
     *
     * @return array<int, list<array{language: string, level: string}>>
     */
    private function languages(array $ids): array
    {
        if ([] === $ids) {
            return [];
        }

        $rows = $this->connection->fetchAllAssociative(
            "SELECT member_id, language, level FROM member_language_level WHERE member_id IN (:ids)
            ORDER BY FIELD(level, 'mother.tongue', 'expert', 'fluent', 'intermediate', 'beginner', 'hello.only')",
            ['ids' => $ids],
            ['ids' => ArrayParameterType::INTEGER],
        );
        $languages = [];
        foreach ($rows as $row) {
            $languages[(int) $row['member_id']][] = ['language' => (string) $row['language'], 'level' => (string) $row['level']];
        }

        return $languages;
    }

    /** place and country in the viewer's language, else in English, else as GeoNames names them */
    private function placeName(string $alias): string
    {
        return "COALESCE(
            (SELECT t.content FROM location_translation t WHERE t.object_id = {$alias}.geoname_id AND t.field = 'name'
                AND t.locale IN (:locale, 'en') ORDER BY t.locale = :locale DESC LIMIT 1),
            {$alias}.name)";
    }

    /**
     * @param list<int>    $countries
     * @param list<string> $languages
     */
    private function where(bool $all, array $countries = [], string $profile = self::PROFILE_ALL, array $languages = [], string $search = ''): string
    {
        return 'm.Status IN (:statuses) AND m.created > NOW() - INTERVAL ' . self::DAYS . ' DAY'
            . ($all ? '' : ' AND m.bewelcomed < ' . (self::LOCAL_GREETING | self::GLOBAL_GREETING))
            . ([] === $countries ? '' : ' AND c.geoname_id IN (:countries)')
            . ([] === $languages ? '' : ' AND EXISTS (SELECT 1 FROM member_language_level fl WHERE fl.member_id = m.id AND fl.language IN (:languages) AND fl.level IN (:levels))')
            . (isset(self::PROFILE_CONDITIONS[$profile]) ? ' AND ' . self::PROFILE_CONDITIONS[$profile] : '')
            . ('' === trim($search) ? '' : ' AND (' . self::SEARCH . ($all ? ' OR m.Email LIKE :search' : '') . ')');
    }

    /**
     * @param list<int>    $countries
     * @param list<string> $languages
     *
     * @return array<string, mixed>
     */
    private function parameters(bool $all, array $countries = [], array $languages = [], string $search = ''): array
    {
        return ['statuses' => $all
            ? [MemberStatusType::ACTIVE, ...MemberStatusType::SIGNUP_UNFINISHED]
            : [MemberStatusType::ACTIVE]]
            + ([] === $countries ? [] : ['countries' => $countries])
            + ([] === $languages ? [] : ['languages' => $languages, 'levels' => self::LANGUAGE_LEVELS])
            + ('' === trim($search) ? [] : ['search' => '%' . addcslashes(trim($search), '%_\\') . '%']);
    }

    /**
     * @return array<string, ArrayParameterType>
     */
    private function types(): array
    {
        return [
            'statuses' => ArrayParameterType::STRING,
            'countries' => ArrayParameterType::INTEGER,
            'languages' => ArrayParameterType::STRING,
            'levels' => ArrayParameterType::STRING,
        ];
    }

    private function summary(string $aboutMe): string
    {
        $words = preg_split('/\s+/u', trim(html_entity_decode(strip_tags($aboutMe), \ENT_QUOTES, 'UTF-8')), -1, \PREG_SPLIT_NO_EMPTY) ?: [];

        return implode(' ', \array_slice($words, 0, self::SUMMARY_WORDS)) . (\count($words) > self::SUMMARY_WORDS ? ' …' : '');
    }
}
