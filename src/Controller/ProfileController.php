<?php

namespace App\Controller;

use App\Doctrine\AccommodationType;
use App\Doctrine\HostRestrictionsType;
use App\Doctrine\StandardOffersType;
use App\Dto\AccommodationDto;
use App\Dto\MaxGuestsDto;
use App\Dto\OffersDto;
use App\Dto\RestrictionsDto;
use App\Entity\Comment;
use App\Entity\Friend;
use App\Entity\GalleryImage;
use App\Entity\Location;
use App\Entity\Member;
use App\Entity\MemberPhoto;
use App\Entity\Preference;
use App\Entity\ProfileNote;
use App\Entity\ProfileVisit;
use App\Form\AboutMeFormType;
use App\Form\AccommodationFormType;
use App\Form\AddLanguageFormType;
use App\Form\DeleteProfileFormType;
use App\Form\LanguageLevelsFormType;
use App\Form\MyInterestsFormType;
use App\Form\ProfileStatusFormType;
use App\Form\SetLocationType;
use App\Form\TravelExperiencesFormType;
use App\Model\ProfileModel;
use App\Repository\CommentRepository;
use App\Repository\FriendRepository;
use App\Repository\GalleryImageRepository;
use App\Repository\ProfileNoteRepository;
use App\Repository\ProfileVisitRepository;
use App\Security\MemberVoter;
use App\Utilities\AllowContactCheck;
use App\Utilities\ChangeProfilePictureGlobals;
use App\Utilities\ProfileSubmenu;
use App\Utilities\RedirectBackTrait;
use App\Utilities\TranslatedFlashTrait;
use DateTime;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\PasswordHasher\Hasher\PasswordHasherFactoryInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Http\Attribute\IsCsrfTokenValid;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 *
 * \todo Split into more focused controllers (e.g. one for viewing one for actions on profile)
 */
class ProfileController extends AbstractController
{
    use RedirectBackTrait;
    use TranslatedFlashTrait;

    private const int PROFILE_COMMENTS = 10;

    public function __construct(
        private readonly ChangeProfilePictureGlobals $globals,
        private readonly ProfileSubmenu $profileSubmenu,
        private readonly ProfileModel $profileModel,
        private readonly EntityManagerInterface $entityManager,
        private readonly TranslatorInterface $translator,
    ) {
    }

    #[Route(path: '/members/{username:member}/{language}', name: 'members_profile')]
    public function show(Member $member, ?string $language = null): Response
    {
        $this->denyAccessUnlessGranted(MemberVoter::MEMBER_VIEW, $member);

        /** @var Member $loggedInMember */
        $loggedInMember = $this->getUser();

        /** @var ProfileVisitRepository $visitRepository */
        $visitRepository = $this->entityManager->getRepository(ProfileVisit::class);
        $visitRepository->recordVisit($member, $loggedInMember);

        return $this->renderProfile($member, $loggedInMember, $language, false);
    }

    // before members_profile, which would take 'status' for a username
    #[Route(path: '/members/status/set', name: 'profile_set_status', methods: ['POST'], priority: 20)]
    public function setMemberStatus(Request $request, EntityManagerInterface $entityManager): Response
    {
        // the form is only shown to these (ProfileModel::getStatusForm)
        if (
            !$this->isGranted(Member::ROLE_ADMIN_ADMIN)
            && !$this->isGranted(Member::ROLE_ADMIN_SAFETYTEAM)
            && !$this->isGranted(Member::ROLE_ADMIN_PROFILE)
        ) {
            throw $this->createAccessDeniedException();
        }

        $statusForm = $this->createForm(ProfileStatusFormType::class);
        $statusForm->handleRequest($request);
        $member = null;

        if ($statusForm->isSubmitted() && $statusForm->isValid()) {
            $data = $statusForm->getData();
            $memberId = $data['member'];
            $status = $data['status'];
            $memberRepository = $entityManager->getRepository(Member::class);
            $member = $memberRepository->find($memberId);
            if (null !== $member) {
                $member->setStatus($status);
                $entityManager->persist($member);
                $entityManager->flush();
            }
        }

        return null === $member
            ? $this->redirectBack($request, 'homepage')
            : $this->redirectBack($request, 'members_profile', ['username' => $member->getUsername()]);
    }

    // before members_profile, which would take 'visitors' for a language
    #[Route(path: '/members/{username:member}/visitors/{page}', name: 'profile_visitors', priority: 11)]
    public function showMyVisitors(
        Member $member,
        EntityManagerInterface $entityManager,
        int $page = 1,
    ): Response {
        /** @var Member $loggedInMember */
        $loggedInMember = $this->getUser();

        if ($loggedInMember !== $member) {
            return $this->redirectToRoute('members_profile', ['username' => $member->getusername()]);
        }

        $preferenceRepository = $entityManager->getRepository(Preference::class);

        /** @var Preference $preference */
        $preference = $preferenceRepository->findOneBy(['codename' => Preference::SHOW_PROFILE_VISITORS]);
        $memberPreference = $loggedInMember->getMemberPreference($preference);

        if ('No' === $memberPreference->getValue()) {
            return $this->redirectToRoute('members_profile', ['username' => $member->getUsername()]);
        }

        /** @var ProfileVisitRepository $visitorRepository */
        $visitorRepository = $entityManager->getRepository(ProfileVisit::class);
        $visits = $visitorRepository->getProfileVisitorsMember($member, $page);

        return $this->render('profile/visits.html.twig', [
            'member' => $member,
            'visits' => $visits,
            'globals_js_json' => $this->globals->getGlobalsJsAsJson($loggedInMember, $member),
            'submenu' => $this->profileSubmenu->getSubmenu($loggedInMember, $member, ['active' => 'visitors']),
        ]);
    }

    #[Route(path: '/setlocation', name: 'profile_set_location_redirect')]
    public function redirectToSetLocation(): RedirectResponse
    {
        /** @var Member $member */
        $member = $this->getUser();

        return $this->redirectToRoute('profile_set_location', ['username' => $member->getUsername()]);
    }

    #[Route(
        path: '/editmyprofile{legacyPath}',
        name: 'legacy_edit_profile_redirect',
        requirements: ['legacyPath' => '(/.*)?'],
        defaults: ['legacyPath' => ''],
        priority: 100
    )]
    public function redirectLegacyEditProfile(): RedirectResponse
    {
        /** @var Member $member */
        $member = $this->getUser();

        return $this->redirectToRoute('profile_edit', ['username' => $member->getUsername()]);
    }

    /**
     * The legacy profile page of a trip leg's traveller (the leg has its own invitation link).
     */
    #[Route(
        path: '/members/{username}/leg/{id}',
        name: 'members_profile_invite',
        requirements: ['id' => '\d+'],
        priority: 11
    )]
    public function redirectLegacyLegProfile(string $username): RedirectResponse
    {
        return $this->redirectToRoute('members_profile', ['username' => $username], Response::HTTP_MOVED_PERMANENTLY);
    }

    #[Route(path: '/members/{username:member}/location', name: 'profile_set_location', priority: 11)]
    public function setLocation(
        Request $request,
        Member $member,
        EntityManagerInterface $entityManager,
    ): Response {
        /** @var Member $loggedInMember */
        $loggedInMember = $this->getUser();

        if ($loggedInMember !== $member) {
            return $this->redirectToRoute('members_profile', ['username' => $member->getusername()]);
        }

        $address = $member->getActiveAddress();

        $setLocationForm = $this->createForm(SetLocationType::class, $address ? [
            'fullname' => $address->getLocation()->getFullname(),
            'name' => $address->getLocation()->getName(),
            'geoname_id' => $address->getLocation()->getGeonameId(),
            'latitude' => $address->getLatitude(),
            'longitude' => $address->getLongitude(),
        ] : []);
        $setLocationForm->handleRequest($request);

        if ($setLocationForm->isSubmitted() && $setLocationForm->isValid()) {
            $data = $setLocationForm->getData();
            $locationRepository = $entityManager->getRepository(Location::class);

            /** @var Location $location */
            $location = $locationRepository->find($data['geoname_id']);
            if (null !== $location) {
                if (!$address) {
                    $address = new \App\Entity\Address();
                    $address->setMember($member);
                    $address->setActive(true);
                }
                $address->setLocation($location);
                $address->setLatitude($data['latitude']);
                $address->setLongitude($data['longitude']);

                $entityManager->persist($address);
                $entityManager->flush();

                return $this->redirectToRoute('members_profile', ['username' => $member->getUsername()]);
            }
            // Some data was wrong (attack?)
        }

        return $this->render('profile/set.location.html.twig', [
            'member' => $member,
            'form' => $setLocationForm->createView(),
            'globals_js_json' => $this->globals->getGlobalsJsAsJson($loggedInMember, $member),
            'submenu' => $this->profileSubmenu->getSubmenu($loggedInMember, $member),
        ]);
    }

    #[Route(path: '/deleteprofile', name: 'profile_delete_redirect')]
    public function deleteProfileNotLoggedIn(
        Request $request,
        TranslatorInterface $translator,
        PasswordHasherFactoryInterface $passwordHasherFactory,
    ): Response {
        /** @var Member $member */
        $member = $this->getUser();

        if (null !== $member) {
            return $this->redirectToRoute('profile_delete', ['username' => $member->getUsername()]);
        }

        $deleteProfileForm = $this->createForm(DeleteProfileFormType::class, null, [
            'loggedIn' => false,
        ]);
        $deleteProfileForm->handleRequest($request);

        if ($deleteProfileForm->isSubmitted() && $deleteProfileForm->isValid()) {
            $data = $deleteProfileForm->getData();
            $memberRepository = $this->entityManager->getRepository(Member::class);
            $member = $memberRepository->findOneBy(['username' => $data['username']]);

            $verified = false;
            if (null === $member || !$member->isBrowsable()) {
                $deleteProfileForm->addError(new FormError($translator->trans('profile.delete.credentials')));
            } else {
                $passwordHasher = $passwordHasherFactory->getPasswordHasher($member);
                $verified = $passwordHasher->verify($member->getPassword(), $data['password']);

                if (!$verified) {
                    $deleteProfileForm->addError(new FormError($translator->trans('profile.delete.credentials')));
                }
            }

            $success = false;
            if ($verified) {
                $success = $this->profileModel->retireProfile($member, $data);
            }

            if ($success) {
                return $this->redirectToRoute('homepage');
            }
        }

        return $this->render('profile/delete.not.logged.in.html.twig', [
            'form' => $deleteProfileForm->createView(),
        ]);
    }

    #[Route(path: '/members/{username:member}/delete', name: 'profile_delete', priority: 1)]
    public function deleteProfile(
        Request $request,
        TokenStorageInterface $tokenStorage,
        Member $member,
    ): Response {
        $loggedInMember = $this->getUser();
        if ($member !== $loggedInMember) {
            return $this->redirectToRoute('members_profile', ['username' => $member->getUsername()]);
        }

        $deleteProfileForm = $this->createForm(DeleteProfileFormType::class, null, [
            'loggedIn' => true,
        ]);
        $deleteProfileForm->handleRequest($request);

        if ($deleteProfileForm->isSubmitted() && $deleteProfileForm->isValid()) {
            $success = $this->profileModel->retireProfile($member, $deleteProfileForm->getData());

            if ($success) {
                // force logout
                $tokenStorage->setToken(null); // Force logout
                $request->getSession()->invalidate();

                return $this->redirectToRoute('homepage');
            }
        }

        return $this->render('profile/delete.html.twig', [
            'form' => $deleteProfileForm->createView(),
            'member' => $member,
            'globals_js_json' => $this->globals->getGlobalsJsAsJson($loggedInMember, $member),
            'submenu' => $this->profileSubmenu->getSubmenu($loggedInMember, $member, ['active' => 'profile']),
        ]);
    }

    #[Route(path: '/members/{username:member}/edit/{language}', name: 'profile_edit', priority: 1)]
    public function enableEditModeForProfile(
        Member $member,
        ?string $language = null,
    ): Response {
        /** @var Member $loggedInMember */
        $loggedInMember = $this->getUser();

        if (!$this->isGranted(MemberVoter::MEMBER_EDIT, $member)) {
            return $this->redirectToRoute('profile_edit', ['username' => $loggedInMember->getUsername()]);
        }

        return $this->renderProfile($member, $loggedInMember, $language, true);
    }

    #[Route(
        path: '/members/{username:member}/delete/language/{language}',
        name: 'profile_delete_language',
        methods: ['POST'],
    )]
    #[IsCsrfTokenValid('profile_delete_language')]
    public function deleteLanguage(Member $member, string $language): Response
    {
        /** @var Member $loggedInMember */
        $loggedInMember = $this->getUser();

        if (!$this->isGranted(MemberVoter::MEMBER_EDIT, $member)) {
            return $this->redirectToRoute('profile_edit', ['username' => $loggedInMember->getUsername()]);
        }

        if ('en' === $language) {
            $this->addTranslatedFlash('notice', 'profile.delete.english');
        } else {
            $this->profileModel->deleteProfileLanguage($member, $language);
            $this->addTranslatedFlash(
                'notice',
                'language.deleted.flash',
                [
                    'language' => $this->translator->trans(strtolower('lang_' . $language), locale: $language),
                ]
            );
        }

        return $this->redirectToRoute('profile_edit', [
            'username' => $member->getUsername(),
        ]);
    }

    #[Route(path: '/members/{username:member}/add/language', name: 'profile_add_language')]
    public function addLanguage(Request $request, Member $member): Response
    {
        /** @var Member $loggedInMember */
        $loggedInMember = $this->getUser();

        if (!$this->isGranted(MemberVoter::MEMBER_EDIT, $member)) {
            return $this->redirectToRoute('profile_edit', ['username' => $loggedInMember->getUsername()]);
        }

        $addLanguageForm = $this->createForm(AddLanguageFormType::class);
        $addLanguageForm->handleRequest($request);

        if ($addLanguageForm->isSubmitted() && $addLanguageForm->isValid()) {
            $language = $addLanguageForm->getData()['language'];
            $this->profileModel->addProfileLanguage($member, $language);

            return $this->redirectToRoute('profile_edit', [
                'username' => $member->getUsername(),
                'language' => $language->getShortCode(),
            ]);
        }

        return $this->render('profile/add.language.html.twig', [
            'form' => $addLanguageForm,
            'member' => $member,
            'status_form' => $this->profileModel->getStatusForm($loggedInMember, $member),
            'submenu' => $this->profileSubmenu->getSubmenu($loggedInMember, $member),
        ]);
    }

    #[Route(path: '/members/{username:member}/edit/avatar', name: 'profile_edit_avatar', priority: 10)]
    public function editPicture(Request $request, Member $member, AllowContactCheck $allowContactCheck): Response
    {
        /** @var Member $loggedInMember */
        $loggedInMember = $this->getUser();

        if (!$this->isGranted(MemberVoter::MEMBER_EDIT, $member)) {
            return $this->redirectToRoute('profile_edit_avatar', ['username' => $loggedInMember->getUsername()]);
        }

        /** @var GalleryImageRepository $galleryRepository */
        $galleryRepository = $this->entityManager->getRepository(GalleryImage::class);
        $pictures = $galleryRepository->getImagesForMember($member);

        return $this->render('profile/edit/avatar.html.twig', [
            'member' => $member,
            'pictures' => $pictures,
            'hasPicture' => $allowContactCheck->checkIfMemberHasProfilePicture($member),
            'status_form' => $this->profileModel->getStatusForm($loggedInMember, $member),
            'globals_js_json' => $this->globals->getGlobalsJsAsJson($loggedInMember, $member),
            'submenu' => $this->profileSubmenu->getSubmenu($loggedInMember, $member),
        ]);
    }

    #[Route(path: '/members/{username:member}/edit/{language}/languages', name: 'profile_edit_languages', priority: 2)]
    public function editLanguages(
        Request $request,
        Member $member,
        string $language,
    ): Response {
        /** @var Member $loggedInMember */
        $loggedInMember = $this->getUser();

        if (!$this->isGranted(MemberVoter::MEMBER_EDIT, $member)) {
            return $this->redirectToRoute('profile_edit_languages', [
                'username' => $loggedInMember->getUsername(),
                'language' => $language,
            ]);
        }

        $languageLevels = new ArrayCollection();

        // Create an ArrayCollection of the current Tag objects in the database
        foreach ($member->getLanguageLevels() as $languageLevel) {
            $languageLevels->add($languageLevel);
        }

        $languageLevelsForm = $this->createForm(LanguageLevelsFormType::class, [
            'language' => $language,
            'language_levels' => $member->getLanguageLevels(),
        ]);
        $languageLevelsForm->handleRequest($request);

        if ($languageLevelsForm->isSubmitted() && $languageLevelsForm->isValid()) {
            $submittedLanguageLevels = new ArrayCollection($languageLevelsForm->getData()['language_levels']);
            $duplicates = $this->profileModel->checkForDuplicates($member, $submittedLanguageLevels);
            $motherTongue = $this->profileModel->checkForMotherTongue($submittedLanguageLevels);
            if (!$duplicates && $motherTongue) {
                foreach ($languageLevels as $languageLevel) {
                    if (false === $submittedLanguageLevels->contains($languageLevel)) {
                        $member->removeLanguageLevel($languageLevel);
                        $this->entityManager->remove($languageLevel);
                    }
                }

                foreach ($submittedLanguageLevels as $submittedLanguageLevel) {
                    $member->addLanguageLevel($submittedLanguageLevel);
                }

                $this->entityManager->persist($member);
                $this->entityManager->flush();

                $added = $this->profileModel->addProfileLanguagesForExpertOrBetter($member, $submittedLanguageLevels);
                if ($added > 0) {
                    $this->addTranslatedFlash('notice', 'profile.added.new.languages');
                }

                return $this->redirectToRoute('profile_edit', [
                    'username' => $member->getUsername(),
                    'language' => $languageLevelsForm->getData()['language'],
                ]);
            }

            if ($duplicates) {
                $languageLevelsForm->addError(new FormError('languages.error.duplicates'));
            }

            if (!$motherTongue) {
                $languageLevelsForm->addError(new FormError('languages.error.no.mother.tongue'));
            }
        }

        return $this->render('profile/edit/languages.html.twig', [
            'form' => $languageLevelsForm,
            'member' => $member,
            'status_form' => $this->profileModel->getStatusForm($loggedInMember, $member),
            'globals_js_json' => $this->globals->getGlobalsJsAsJson($loggedInMember, $member),
            'submenu' => $this->profileSubmenu->getSubmenu($loggedInMember, $member),
        ]);
    }

    #[Route(path: '/members/{username:member}/edit/{language}/{section}', name: 'profile_edit_section')]
    public function editProfileInLanguage(Request $request, Member $member, string $language, string $section): Response
    {
        $section = strtolower($section);

        /** @var Member $loggedInMember */
        $loggedInMember = $this->getUser();
        if (!$this->isGranted(MemberVoter::MEMBER_EDIT, $member)) {
            return $this->redirectToRoute('members_profile', ['username' => $loggedInMember->getUsername()]);
        }

        $template = $this->getSectionTemplate($section);
        if (null === $template) {
            $section = 'AboutMe';
            $template = $this->getSectionTemplate($section);
        }

        $form = $this->getSectionForm($section, $member, $language);
        $form->handleRequest($request);
        if ($form->isSubmitted() && $form->isValid()) {
            $data = $form->getData();
            $errors = $this->profileModel->handleProfileEdit($section, $member, $data);
            if (empty($errors)) {
                return $this->redirectToRoute('profile_edit', [
                    'username' => $member->getUsername(),
                    'language' => $language,
                ]);
            }
        }

        return $this->render($template, [
            'form' => $form,
            'member' => $member,
            'language' => $language,
            'status_form' => $this->profileModel->getStatusForm($loggedInMember, $member),
            'globals_js_json' => $this->globals->getGlobalsJsAsJson($loggedInMember, $member),
            'submenu' => $this->profileSubmenu->getSubmenu($loggedInMember, $member),
        ]);
    }

    #[Route(path: '/members/update/field', name: 'profile_update_field', methods: ['POST'], priority: 20)]
    #[IsCsrfTokenValid('profile_update_field')]
    public function updateField(Request $request): Response
    {
        $form = $this->createFormBuilder(options: ['csrf_protection' => false])
            ->add('language', TextType::class)
            ->add('field', TextType::class)
            ->add('content', TextType::class)
            ->add('username', TextType::class)
            ->getForm();

        $form->submit($request->request->all());
        if ($form->isSubmitted() && $form->isValid()) {
            $loggedInMember = $this->getUser();
            $data = $form->getData();
            $memberRepository = $this->entityManager->getRepository(Member::class);
            $member = $memberRepository->findOneBy(['username' => $data['username']]);

            // the member themselves, or admins and the safety team editing their profile
            if (null !== $member && $this->isGranted(MemberVoter::MEMBER_EDIT, $member)) {
                $this->profileModel->handleField($member, $data['language'], $data['field'], $data['content']);
            }
        }

        return new Response();
    }

    #[Route(
        path: '/members/update/accommodation',
        name: 'profile_update_accommodation',
        methods: ['POST'],
        priority: 10,
    )]
    public function setAccommodation(#[MapRequestPayload(acceptFormat: 'json')] AccommodationDto $payload): Response
    {
        // Result of call will not be communicated to the requestor
        $response = new Response();

        $member = $this->editedMember($payload->username);
        if (null === $member) {
            return $response;
        }

        $accommodation = $payload->accommodation;
        $valid = (AccommodationType::YES === $accommodation) || (AccommodationType::NO === $accommodation);
        if ($valid) {
            $member->setAccommodation($accommodation);
        }

        $hostingInterest = $payload->hostingInterest;
        if (null !== $hostingInterest && $hostingInterest > 0) {
            $member->setHostingInterest($hostingInterest);
        }

        $member->setUpdated(new DateTime());
        $this->entityManager->persist($member);
        $this->entityManager->flush();

        return $response;
    }

    #[Route(path: '/members/update/offers', name: 'profile_update_offers', methods: ['POST'], priority: 10)]
    public function setOffers(#[MapRequestPayload(acceptFormat: 'json')] OffersDto $payload): Response
    {
        // Result of call will not be communicated to the requestor
        $response = new Response();

        $member = $this->editedMember($payload->username);
        if (null === $member) {
            return $response;
        }

        $dinner = $payload->dinner;
        $tour = $payload->tour;

        $offers = [];
        if (true === $dinner) {
            $offers[] = StandardOffersType::DINNER;
        }

        if (true === $tour) {
            $offers[] = StandardOffersType::GUIDED_TOUR;
        }

        $member->setStandardOffers($offers);
        $address = $member->getActiveAddress();
        $address->setIsWheelchairAccessible($payload->accessible);

        $this->entityManager->persist($address);
        $this->entityManager->persist($member);
        $this->entityManager->flush();

        return $response;
    }

    #[Route(path: '/members/update/restrictions', name: 'profile_update_restrictions', methods: ['POST'], priority: 10)]
    public function setRestrictions(#[MapRequestPayload(acceptFormat: 'json')] RestrictionsDto $payload): Response
    {
        // Result of call will not be communicated to the requestor
        $response = new Response();

        $member = $this->editedMember($payload->username);
        if (null === $member) {
            return $response;
        }

        $noAlcohol = $payload->noAlcohol;
        $noSmoking = $payload->noSmoking;
        $noDrugs = $payload->noDrugs;

        $restrictions = [];
        if (true === $noAlcohol) {
            $restrictions[] = HostRestrictionsType::NO_ALCOHOL;
        }
        if (true === $noSmoking) {
            $restrictions[] = HostRestrictionsType::NO_SMOKING;
        }
        if (true === $noDrugs) {
            $restrictions[] = HostRestrictionsType::NO_DRUGS;
        }

        $member->setRestrictions($restrictions);

        $this->entityManager->persist($member);
        $this->entityManager->flush();

        return $response;
    }

    #[Route(path: '/members/update/maxguests', name: 'profile_update_max_guests', methods: ['POST'], priority: 10)]
    public function setMaxGuests(#[MapRequestPayload(acceptFormat: 'json')] MaxGuestsDto $payload): Response
    {
        // Result of call will not be communicated to the requestor
        $response = new Response();

        $member = $this->editedMember($payload->username);
        $maxGuests = $payload->maxGuests;
        if (null === $member || null === $maxGuests || $maxGuests < 1) {
            return $response;
        }

        $member->setMaxGuests($payload->maxGuests);

        $this->entityManager->persist($member);
        $this->entityManager->flush();

        return $response;
    }

    /**
     * The old URL of the visitors of the own profile.
     */
    #[Route(path: '/myvisitors', name: 'profile_visitors_old', methods: ['GET'])]
    public function redirectLegacyVisitors(): RedirectResponse
    {
        /** @var Member $member */
        $member = $this->getUser();

        return $this->redirectToRoute('profile_visitors', ['username' => $member->getUsername()], Response::HTTP_MOVED_PERMANENTLY);
    }

    /**
     * The member whose profile the edit page's switches (hosting, offers, restrictions, guests) change: the logged-in
     * member, or the member of that username when the logged-in member may edit their profile (admins, safety team).
     * Null otherwise: nothing is saved.
     */
    private function editedMember(?string $username): ?Member
    {
        /** @var Member|null $loggedInMember */
        $loggedInMember = $this->getUser();
        if (null === $username || null === $loggedInMember || $username === $loggedInMember->getUsername()) {
            return $loggedInMember;
        }

        $member = $this->entityManager->getRepository(Member::class)->findOneBy(['username' => $username]);

        return null !== $member && $this->isGranted(MemberVoter::MEMBER_EDIT, $member) ? $member : null;
    }

    private function renderProfile(Member $member, Member $loggedInMember, ?string $language, bool $editMode): Response
    {
        /** @var CommentRepository $commentRepository */
        $commentRepository = $this->entityManager->getRepository(Comment::class);
        $commentCounts = $commentRepository->getCommentsCountMemberByQuality($member);
        // Show the 10 latest comments the member received (the ones they wrote are on the
        // other members' profiles); the "show all" link only appears when some are left out.
        $latestComments = array_filter(
            $commentRepository->getLatestCommentsMember($member, self::PROFILE_COMMENTS),
            static fn (array $comment) => isset($comment['from'])
        );
        $comments = \array_slice($latestComments, 0, self::PROFILE_COMMENTS, true);
        $hasMoreComments = $commentRepository->getCommentsForMemberCount($member) > \count($comments);
        $visibleComments = $commentRepository->getVisibleCommentsForMemberCount($member);

        /** @var FriendRepository $friendRepository */
        $friendRepository = $this->entityManager->getRepository(Friend::class);
        $friends = $friendRepository->findFriendsFor($member);

        /** @var GalleryImageRepository $galleryRepository */
        $galleryRepository = $this->entityManager->getRepository(GalleryImage::class);
        $pictures = $galleryRepository->getLatestImagesFor($member);

        // The private note of the member looking at the profile, shown in its own block
        /** @var ProfileNoteRepository $noteRepository */
        $noteRepository = $this->entityManager->getRepository(ProfileNote::class);
        $note = $member === $loggedInMember ? null : $noteRepository->getNoteForMemberPair($loggedInMember, $member);

        $template = $editMode ? 'profile/edit.html.twig' : 'profile/show.html.twig';

        $params = [
            'member' => $member,
            'comments' => $comments,
            'comments_count' => $commentCounts,
            'visibleComments' => $visibleComments,
            'has_more_comments' => $hasMoreComments,
            'friends' => $friends,
            'pictures' => $pictures,
            'note' => $note,
            'language' => $language,
            'status_form' => $this->profileModel->getStatusForm($loggedInMember, $member),
            'globals_js_json' => $this->globals->getGlobalsJsAsJson($loggedInMember, $member),
            'submenu' => $this->profileSubmenu->getSubmenu($loggedInMember, $member),
        ];

        $params['hide_sidebar'] = true;
        if ($editMode) {
            // No profile picture yet: the edit page asks for one (landing/widget/photo_alert.html.twig)
            $params['hasProfilePicture'] = $this->entityManager->getRepository(MemberPhoto::class)->count(['member' => $member]) > 0;
        }

        return $this->render($template, $params);
    }

    private function getSectionForm(?string $section, Member $member, string $language): ?FormInterface
    {
        $translations = $member->getTranslations();
        $activeAddress = $member->getActiveAddress();
        $wheelchairAccessible = false === $member->getActiveAddress() ? false : $activeAddress->isWheelchairAccessible();

        return match ($section) {
            'aboutme' => $this->createForm(AboutMeFormType::class, [
                'about_me' => $translations[$language]['AboutMe'] ?? '',
                'occupation' => $translations[$language]['Occupation'] ?? '',
                'offer_hosts' => $translations[$language]['OfferHosts'] ?? '',
                'language' => $language,
            ]),
            'interests' => $this->createForm(MyInterestsFormType::class, [
                'hobbies' => $translations[$language]['Hobbies'] ?? '',
                'books' => $translations[$language]['Books'] ?? '',
                'music' => $translations[$language]['Music'] ?? '',
                'movies' => $translations[$language]['Movies'] ?? '',
                'organizations' => $translations[$language]['Organizations'] ?? '',
                'language' => $language,
            ]),
            'travels' => $this->createForm(TravelExperiencesFormType::class, [
                'past' => $translations[$language]['PastTrips'] ?? '',
                'planned' => $translations[$language]['PlannedTrips'] ?? '',
                'language' => $language,
            ]),
            'accommodation' => $this->createForm(AccommodationFormType::class, [
                'max_guests' => $member->getMaxGuests(),
                'accommodation' => $member->getAccommodation(),
                'hosting_interest' => $member->getHostingInterest(),
                'length_of_stay' => $translations[$language]['MaxLengthOfStay'] ?? '',
                'i_live_with' => $translations[$language]['ILiveWith'] ?? '',
                'please_bring' => $translations[$language]['PleaseBring'] ?? '',
                'where_you_sleep' => $translations[$language]['WhereYouSleep'] ?? '',
                'offers' => $member->getStandardOffers(),
                'restrictions' => $member->getRestrictions(),
                'offer_guests' => $translations[$language]['OfferGuests'] ?? '',
                'additional_info' => $translations[$language]['AdditionalAccommodationInfo'] ?? $translations[$language]['AdditionalInfo'] ?? '',
                'transport' => $translations[$language]['PublicTransport'] ?? '',
                'house_rules' => $translations[$language]['HouseRules'] ?? $translations[$language]['Restrictions'] ?? '',
                'wheelchair_accessible' => $wheelchairAccessible,
                'language' => $language,
            ]),
            'languages' => $this->createForm(LanguageLevelsFormType::class, [
            ]),
            default => null,
        };
    }

    private function getSectionTemplate(?string $section): ?string
    {
        $template = match ($section) {
            'aboutme' => 'about_me',
            'interests' => 'my_interests',
            'travels' => 'travel_experiences',
            default => $section,
        };

        return 'profile/edit/' . $template . '.html.twig';
    }
}
