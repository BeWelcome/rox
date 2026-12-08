<?php

namespace App\TranslationLoader;

use App\Doctrine\TranslationAllowedType;
use App\Entity\Word;
use DateTimeInterface;
use Doctrine\DBAL\Exception\TableNotFoundException;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Translation\Loader\LoaderInterface;
use Symfony\Component\Translation\MessageCatalogue;

/**
 * DatabaseLoader loads translations from the words table (into the SQL cache).
 *
 * @author shevek <bla@blafaselblubb.abcde.biz>
 */
class DatabaseLoader implements LoaderInterface
{
    /** @var array MessageCatalogue */
    private $originals = [];

    public function __construct(private readonly EntityManagerInterface $em)
    {
    }

    /**
     * @SuppressWarnings("PHPMD.UnusedFormalParameter")
     */
    public function load($resource, $locale, $domain = 'messages'): MessageCatalogue
    {
        if ('en' === $locale) {
            return $this->loadEnglishOriginals($domain);
        }

        return $this->loadTranslationsForLocale($locale, $domain);
    }

    /**
     * The text a language shows for a code it has a translation of: the English one when the translation is older
     * than the last major change of the English text, or when the text isn't to be translated (except broadcasts).
     * Also used to update a single text in the cached catalogues (TranslationModel::updateCachedText()).
     */
    public static function shownText(
        string $code,
        string $english,
        ?DateTimeInterface $majorUpdate,
        ?string $translationAllowed,
        string $translation,
        ?DateTimeInterface $translationUpdated,
    ): string {
        // a translation without a date is as new as can be (Word::getUpdated())
        if (null !== $translationUpdated && null !== $majorUpdate && $translationUpdated < $majorUpdate) {
            return $english;
        }
        if (TranslationAllowedType::TRANSLATION_ALLOWED === $translationAllowed || str_starts_with($code, 'broadcast_')) {
            return $translation;
        }

        return $english;
    }

    /**
     * The text with its character entities as the characters themselves ("Langues&nbsp;" → "Langues" and a no-break
     * space): the translators write them (French puts a no-break space before : ! ? and inside « »), and a text shown
     * escaped, as most are ({{ 'x'|trans }}, |striptags, form labels), showed "&nbsp;" itself. The entities of the
     * markup characters (&lt; &gt; &amp; &quot; &#39;) and of ICU's braces stay, so a text shown as HTML (|raw) or
     * read as a message format means the same. "&nbsp" without its semicolon, a common slip, is one too.
     */
    public static function withCharacters(string $text): string
    {
        if (!str_contains($text, '&')) {
            return $text;
        }

        return preg_replace_callback(
            '/&(?:#[0-9]+|#x[0-9a-f]+|[a-z][a-z0-9]*);|&nbsp(?![a-z0-9;])/i',
            static function (array $match): string {
                $entity = str_ends_with($match[0], ';') ? $match[0] : $match[0] . ';';
                $character = html_entity_decode($entity, \ENT_QUOTES | \ENT_HTML5, 'UTF-8');
                if ($character === $entity || 1 === preg_match('/^[<>&"\'{}]$/', $character)) {
                    return $match[0];
                }

                return $character;
            },
            $text,
        ) ?? $text;
    }

    /**
     * @return list<array{code: string, sentence: string, updated: ?DateTimeInterface, majorUpdate: ?DateTimeInterface,
     *     translationAllowed: string}>
     */
    private function getTranslationsForLocale(string $locale, string $domain): array
    {
        try {
            return $this->em->getRepository(Word::class)->getTranslationsForLocale($locale, $domain);
        } catch (TableNotFoundException) {
            // Fresh database without a schema yet (e.g. the first bin/console call that is
            // about to create it builds the cache and warms the translations). Fall back to
            // the file based translations; the next cache:clear picks up the database ones.
            return [];
        }
    }

    private function loadTranslationsForLocale($locale, $domain): MessageCatalogue
    {
        if (!isset($this->originals[$domain])) {
            $this->loadEnglishOriginals($domain);
        }
        $originals = $this->originals[$domain];

        $catalogue = new MessageCatalogue($locale);

        foreach ($this->getTranslationsForLocale($locale, $domain) as $translation) {
            $code = $translation['code'];
            if ($originals->has($code, $domain)) {
                $metadata = $originals->getMetadata($code, $domain);
                $catalogue->set($code, self::withCharacters(self::shownText(
                    $code,
                    $originals->get($code, $domain),
                    $metadata['majorUpdate'],
                    $metadata['translationAllowed'],
                    $translation['sentence'],
                    $translation['updated'],
                )), $domain);
            }
        }

        return $catalogue;
    }

    private function loadEnglishOriginals($domain): MessageCatalogue
    {
        if (!isset($this->originals[$domain])) {
            $this->originals[$domain] = new MessageCatalogue('en');
        }
        $catalogue = $this->originals[$domain];

        foreach ($this->getTranslationsForLocale('en', $domain) as $translation) {
            $catalogue->set($translation['code'], self::withCharacters($translation['sentence']), $domain);
            $catalogue->setMetadata($translation['code'], [
                'majorUpdate' => $translation['majorUpdate'],
                'translationAllowed' => $translation['translationAllowed'],
            ], $domain);
        }

        return $catalogue;
    }
}
