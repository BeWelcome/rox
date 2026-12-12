<?php

namespace App\Dto;

use Symfony\Component\Validator\Constraints as Assert;

/**
 * The filters and order of the group search (/groups/search), from the query string.
 */
readonly class GroupSearch
{
    /** Archived groups are renamed with this prefix for now. */
    public const string ARCHIVED_PREFIX = '[Archived]';

    /** The distances a place can be widened by (km); 0: the place only */
    public const array DISTANCES = [0, 10, 25, 50, 100];

    public const array ORDERS = [
        'nameasc', 'namedesc', 'membersasc', 'membersdesc', 'actasc', 'actdesc', 'createdasc', 'createddesc',
    ];

    public function __construct(
        /** Words of the group's name; a group matches if its name contains any of them. */
        #[Assert\Length(max: 100)]
        public ?string $name = null,
        public ?int $category = null,
        /**
         * A geonames id: groups there or anywhere below it (a country finds the groups in its regions and places); a
         * place with a distance also finds those within it.
         */
        public ?int $location = null,
        /** The location's name as picked, to show it again. */
        #[Assert\Length(max: 200)]
        public ?string $locationName = null,
        #[Assert\Choice(choices: self::ORDERS)]
        public string $order = 'nameasc',
        #[Assert\Positive]
        public int $page = 1,
        /** Only the archived groups (their name starts with "[Archived]"); otherwise they are left out. */
        public bool $archived = false,
        /** km around a place (not a country or a region): its groups and those of the places around it; 0: the place only */
        #[Assert\Choice(choices: self::DISTANCES)]
        public int $distance = 0,
    ) {
    }

    /**
     * Whether the search narrows the list (a name, a category, a place, the archived groups): then the agora is
     * listed like the other groups instead of pinned above them.
     */
    public function isFiltered(): bool
    {
        return [] !== $this->getNameParts() || null !== $this->category || null !== $this->location || $this->archived;
    }

    /**
     * @return list<string>
     */
    public function getNameParts(): array
    {
        return array_values(array_filter(preg_split('/\s+/', trim((string) $this->name)) ?: [], static fn ($part) => '' !== $part));
    }

    /**
     * The query string for this search with another order or page.
     *
     * @return array<string, string|int>
     */
    public function toQuery(?string $order = null, ?int $page = null): array
    {
        return array_filter([
            'name' => $this->name,
            'category' => $this->category,
            'location' => $this->location,
            'locationName' => $this->locationName,
            'order' => $order ?? $this->order,
            'page' => $page ?? $this->page,
            'archived' => $this->archived ? 1 : null,
            'distance' => null !== $this->location && 0 < $this->distance ? $this->distance : null,
        ], static fn ($value) => null !== $value && '' !== $value);
    }
}
