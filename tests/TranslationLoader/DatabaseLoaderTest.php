<?php

namespace App\Tests\TranslationLoader;

use App\Doctrine\TranslationAllowedType;
use App\Entity\Language;
use App\Entity\Word;
use App\Repository\WordRepository;
use App\TranslationLoader\DatabaseLoader;
use DateTime;
use Doctrine\DBAL\Driver\PDO\Exception as PdoDriverException;
use Doctrine\DBAL\Exception\ConnectionException;
use Doctrine\DBAL\Exception\TableNotFoundException;
use Doctrine\ORM\EntityManager;
use PDOException;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Translation\MessageCatalogue;

class DatabaseLoaderTest extends TestCase
{
    public function testEmptyResult(): void
    {
        // Create a stub for the Word repository class.
        $repositoryStub = $this->createStub(WordRepository::class);
        $repositoryStub
            ->method('getTranslationsForLocale')
            ->willReturn([]);

        $entityManagerStub = $this->createStub(EntityManager::class);
        $entityManagerStub
            ->method('getRepository')
            ->willReturn($repositoryStub)
        ;

        $loader = new DatabaseLoader($entityManagerStub);

        $result = $loader->load(null, 'en');

        $this->assertInstanceOf(MessageCatalogue::class, $result);
        $this->assertSame('en', $result->getLocale());

        // No translations in the message catalogue so get will return the same
        $translation = $result->get('english');
        $this->assertSame('english', $translation);
    }

    public function testMissingWordTableReturnsEmptyCatalogue(): void
    {
        $repositoryStub = $this->createStub(WordRepository::class);
        $repositoryStub
            ->method('getTranslationsForLocale')
            ->willThrowException(new TableNotFoundException(
                PdoDriverException::new(new PDOException("Table 'bewelcome.word' doesn't exist")),
                null,
            ));

        $entityManagerStub = $this->createStub(EntityManager::class);
        $entityManagerStub
            ->method('getRepository')
            ->willReturn($repositoryStub)
        ;

        $loader = new DatabaseLoader($entityManagerStub);

        $english = $loader->load(null, 'en');
        $this->assertSame('en', $english->getLocale());
        $this->assertSame([], $english->all());

        $german = $loader->load(null, 'de');
        $this->assertSame('de', $german->getLocale());
        $this->assertSame([], $german->all());
    }

    public function testOtherDatabaseErrorsAreNotSwallowed(): void
    {
        $repositoryStub = $this->createStub(WordRepository::class);
        $repositoryStub
            ->method('getTranslationsForLocale')
            ->willThrowException(new ConnectionException(
                PdoDriverException::new(new PDOException('Connection refused')),
                null,
            ));

        $entityManagerStub = $this->createStub(EntityManager::class);
        $entityManagerStub
            ->method('getRepository')
            ->willReturn($repositoryStub)
        ;

        $loader = new DatabaseLoader($entityManagerStub);

        $this->expectException(ConnectionException::class);
        $loader->load(null, 'en');
    }

    public function testEntitiesBecomeCharacters(): void
    {
        $this->assertSame("Langues\u{a0}", DatabaseLoader::withCharacters('Langues&nbsp;'));
        $this->assertSame("Note\u{a0}: «\u{a0}x\u{a0}» ’", DatabaseLoader::withCharacters('Note&nbsp: &laquo;&nbsp;x&nbsp;&raquo; &rsquo;'));
        // the markup characters and ICU's braces keep their entities
        $this->assertSame('&lt;b&gt; &amp; &quot; &#39; &#123;', DatabaseLoader::withCharacters('&lt;b&gt; &amp; &quot; &#39; &#123;'));
        $this->assertSame('&nbspx &unknown;', DatabaseLoader::withCharacters('&nbspx &unknown;'));
    }

    public function testCheckReturnedObjectTypeEnglish(): void
    {
        $english = new Word();
        $english->setCode('english');
        $english->setSentence('English');

        // Create a stub for the Word repository class.
        $repositoryStub = $this->createStub(WordRepository::class);
        $repositoryStub
            ->method('getTranslationsForLocale')
            ->willReturn(self::rows([$english]));

        $entityManagerStub = $this->createStub(EntityManager::class);
        $entityManagerStub
            ->method('getRepository')
            ->willReturn($repositoryStub)
        ;

        $loader = new DatabaseLoader($entityManagerStub);

        $result = $loader->load(null, 'en');

        $this->assertInstanceOf(MessageCatalogue::class, $result);
        $this->assertSame('en', $result->getLocale());

        $translation = $result->get('english');
        $this->assertSame('English', $translation);
    }

    public function testCheckReturnedObjectTypeGerman(): void
    {
        $english = new Word();
        $english->setCode('deutsch');
        $english->setSentence('Deutsch');

        // Create a stub for the Word repository class.
        $repositoryStub = $this->createStub(WordRepository::class);
        $repositoryStub
            ->method('getTranslationsForLocale')
            ->willReturn(self::rows([$english]));

        $entityManagerStub = $this->createStub(EntityManager::class);
        $entityManagerStub
            ->method('getRepository')
            ->willReturn($repositoryStub)
        ;

        $loader = new DatabaseLoader($entityManagerStub);

        $result = $loader->load(null, 'de');

        $this->assertInstanceOf(MessageCatalogue::class, $result);
        $this->assertSame('de', $result->getLocale());
    }

    public function testCheckMajorUpdate(): void
    {
        $englishEn = new Word()
            ->setCode('english')
            ->setLanguage(new Language()->setShortCode('en'))
            ->setSentence('English')
            ->setTranslationAllowed(TranslationAllowedType::TRANSLATION_ALLOWED)
            ->setMajorUpdate(new DateTime('2020-09-01 00:00'))
        ;

        $englishDe = new Word()
            ->setCode('english')
            ->setLanguage(new Language()->setShortCode('de'))
            ->setSentence('Englisch')
            ->setTranslationAllowed(TranslationAllowedType::TRANSLATION_ALLOWED)
            ->setUpdated(new DateTime('2020-08-31 00:00'))
        ;

        // Create a stub for the Word repository class.
        $repositoryStub = $this->createStub(WordRepository::class);
        $repositoryStub
            ->method('getTranslationsForLocale')
            ->willReturn(self::rows([$englishEn]), self::rows([$englishDe]))
        ;

        $entityManagerStub = $this->createStub(EntityManager::class);
        $entityManagerStub
            ->method('getRepository')
            ->willReturn($repositoryStub)
        ;

        $loader = new DatabaseLoader($entityManagerStub);

        $result = $loader->load(null, 'de');
        $translation = $result->get('english');

        $this->assertSame('English', $translation);
    }

    public function testCheckNoMajorUpdate(): void
    {
        $englishEn = new Word()
            ->setCode('english')
            ->setLanguage(new Language()->setShortCode('en'))
            ->setSentence('English')
            ->setTranslationAllowed(TranslationAllowedType::TRANSLATION_ALLOWED)
            ->setMajorUpdate(new DateTime('2020-09-01 00:00'))
        ;

        $englishDe = new Word()
            ->setCode('english')
            ->setLanguage(new Language()->setShortCode('de'))
            ->setSentence('Englisch')
            ->setTranslationAllowed(TranslationAllowedType::TRANSLATION_ALLOWED)
            ->setUpdated(new DateTime('2020-09-01 00:01'));

        // Create a stub for the Word repository class.
        $repositoryStub = $this->createStub(WordRepository::class);
        $repositoryStub
            ->method('getTranslationsForLocale')
            ->willReturn(self::rows([$englishEn]), self::rows([$englishDe]))
        ;

        $entityManagerStub = $this->createStub(EntityManager::class);
        $entityManagerStub
            ->method('getRepository')
            ->willReturn($repositoryStub)
        ;

        $loader = new DatabaseLoader($entityManagerStub);

        $result = $loader->load(null, 'de');
        $translation = $result->get('english');

        $this->assertSame('Englisch', $translation);
    }

    public function testCheckMajorUpdateComplex(): void
    {
        $englishEn = new Word();
        $englishEn->setCode('english');
        $englishEn->setLanguage(new Language()->setShortCode('en'));
        $englishEn->setSentence('English');
        $englishEn->setMajorUpdate(new DateTime('2020-09-01 00:00'));

        $englishDe = new Word();
        $englishDe->setCode('english');
        $englishDe->setLanguage(new Language()->setShortCode('de'));
        $englishDe->setSentence('Englisch');
        $englishDe->setUpdated(new DateTime('2020-09-01 00:01'));

        $germanEn = new Word();
        $germanEn->setCode('german');
        $germanEn->setLanguage(new Language()->setShortCode('en'));
        $germanEn->setSentence('German');
        $germanEn->setMajorUpdate(new DateTime('2020-09-01 00:01'));

        $germanDe = new Word();
        $germanDe->setCode('german');
        $germanDe->setLanguage(new Language()->setShortCode('de'));
        $germanDe->setSentence('Deutsch');
        $germanDe->setUpdated(new DateTime('2020-09-00 00:00'));

        // Create a stub for the Word repository class.
        $repositoryStub = $this->createStub(WordRepository::class);
        $repositoryStub
            ->method('getTranslationsForLocale')
            ->willReturn(self::rows([$englishEn, $germanEn]), self::rows([$englishDe, $germanDe]))
        ;

        $entityManagerStub = $this->createStub(EntityManager::class);
        $entityManagerStub
            ->method('getRepository')
            ->willReturn($repositoryStub)
        ;

        $loader = new DatabaseLoader($entityManagerStub);

        $result = $loader->load(null, 'de');

        $translation = $result->get('english');
        $this->assertSame('Englisch', $translation);

        $translation = $result->get('german');
        $this->assertSame('German', $translation);
    }

    public function testCheckTranslationAllowed(): void
    {
        $englishEn = new Word()
            ->setCode('english')
            ->setLanguage(new Language()->setShortCode('en'))
            ->setSentence('English')
            ->setTranslationAllowed(TranslationAllowedType::TRANSLATION_ALLOWED)
            ->setMajorUpdate(new DateTime('2020-09-01 00:00'))
        ;

        $englishDe = new Word()
            ->setCode('english')
            ->setLanguage(new Language()->setShortCode('de'))
            ->setSentence('Englisch')
            ->setTranslationAllowed(TranslationAllowedType::TRANSLATION_ALLOWED)
            ->setUpdated(new DateTime('2020-09-01 00:01'));

        // Create a stub for the Word repository class.
        $repositoryStub = $this->createStub(WordRepository::class);
        $repositoryStub
            ->method('getTranslationsForLocale')
            ->willReturn(self::rows([$englishEn]), self::rows([$englishDe]))
        ;

        $entityManagerStub = $this->createStub(EntityManager::class);
        $entityManagerStub
            ->method('getRepository')
            ->willReturn($repositoryStub)
        ;

        $loader = new DatabaseLoader($entityManagerStub);

        $result = $loader->load(null, 'de');
        $translation = $result->get('english');

        $this->assertSame('Englisch', $translation);
    }

    public function testCheckTranslationNotAllowed(): void
    {
        $englishEn = new Word()
            ->setCode('english')
            ->setLanguage(new Language()->setShortCode('en'))
            ->setSentence('English')
            ->setTranslationAllowed(TranslationAllowedType::TRANSLATION_NOT_ALLOWED)
            ->setMajorUpdate(new DateTime('2020-09-01 00:00'))
        ;

        $englishDe = new Word()
            ->setCode('english')
            ->setLanguage(new Language()->setShortCode('de'))
            ->setSentence('Englisch')
            ->setTranslationAllowed(TranslationAllowedType::TRANSLATION_ALLOWED)
            ->setUpdated(new DateTime('2020-09-01 00:01'));

        // Create a stub for the Word repository class.
        $repositoryStub = $this->createStub(WordRepository::class);
        $repositoryStub
            ->method('getTranslationsForLocale')
            ->willReturn(self::rows([$englishEn]), self::rows([$englishDe]))
        ;

        $entityManagerStub = $this->createStub(EntityManager::class);
        $entityManagerStub
            ->method('getRepository')
            ->willReturn($repositoryStub)
        ;

        $loader = new DatabaseLoader($entityManagerStub);

        $result = $loader->load(null, 'de');
        $translation = $result->get('english');

        $this->assertSame('English', $translation);
    }

    /**
     * The words as the repository gives them to the loader.
     *
     * @param list<Word> $words
     *
     * @return list<array<string, mixed>>
     */
    private static function rows(array $words): array
    {
        return array_map(static fn (Word $word): array => [
            'code' => $word->getCode(),
            'sentence' => $word->getSentence(),
            'updated' => $word->getUpdated(),
            'majorUpdate' => $word->getMajorUpdate(),
            'translationAllowed' => $word->getTranslationAllowed(),
        ], $words);
    }
}
