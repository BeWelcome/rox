<?php

namespace App\Form;

use App\Entity\Language;
use App\Form\ChoiceLoader\LanguageChoiceLoader;
use App\Service\LanguageNames;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\ChoiceList\ChoiceList;
use Symfony\Component\Form\ChoiceList\Loader\ChoiceLoaderInterface;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\OptionsResolver\Options;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Validator\Constraints\NotNull;
use Symfony\Contracts\Translation\TranslatorInterface;

class LanguageType extends AbstractType
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly LanguageNames $languageNames,
        private readonly TranslatorInterface $translator,
    ) {
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        // the languages in the language the site is read in
        $choiceLoader = function (Options $options): ChoiceLoaderInterface {
            $display = $this->translator->getLocale();

            return ChoiceList::loader(
                $this,
                new LanguageChoiceLoader($options, $this->entityManager, $this->languageNames, $display),
                [$display, $options['written'], $options['spoken'], $options['signed']],
            );
        };

        $resolver->setDefaults([
            'choice_loader' => $choiceLoader,
            // the name in the site's language with the language's own name after it (intl: "Chinois (中文)"), not
            // language.Name, some of which are still HTML entities from the old site
            'choice_label' => fn (Language $language): string => $this->languageNames->listed(
                $language->getShortCode(),
                $this->translator->getLocale(),
            ),
            'choice_value' => 'shortcode',
            'label' => 'label.language',
            'label_translation_domain' => 'messages',
            'error_bubbling' => false,
            'multiple' => false,
            'autocomplete' => true,
            'help' => 'help.language',
            'required' => false,

            'constraints' => [
                new NotNull(message: 'error.language'),
            ],
            'written' => false,
            'spoken' => false,
            'signed' => false,
        ]);

        $resolver->setAllowedTypes('written', 'bool');
        $resolver->setAllowedTypes('spoken', 'bool');
        $resolver->setAllowedTypes('signed', 'bool');
    }

    public function getParent(): string
    {
        return ChoiceType::class;
    }
}
