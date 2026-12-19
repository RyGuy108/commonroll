<?php

use ChurchCRM\Authentication\AuthenticationManager;
use ChurchCRM\dto\ChurchMetaData;
use ChurchCRM\dto\SystemConfig;
use ChurchCRM\dto\SystemURLs;
use ChurchCRM\model\ChurchCRM\EventAttendQuery;
use ChurchCRM\model\ChurchCRM\EventQuery;
use ChurchCRM\model\ChurchCRM\FamilyQuery;
use ChurchCRM\model\ChurchCRM\Person;
use ChurchCRM\Plugin\PluginManager;
use ChurchCRM\Portal\Auth\MemberSignInRule;
use ChurchCRM\Service\DashboardService;
use ChurchCRM\Service\NoteService;
use ChurchCRM\Service\PersonService;
use ChurchCRM\view\PageHeader;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Slim\Views\PhpRenderer;

// Redirect /people root to /people/dashboard
$app->get('/', function (Request $request, Response $response): Response {
    return $response
        ->withHeader('Location', SystemURLs::getRootPath() . '/people/dashboard')
        ->withStatus(302);
});

// People Dashboard (replaces PeopleDashboard.php)
$app->get('/dashboard', function (Request $request, Response $response): Response {
    $renderer = new PhpRenderer(__DIR__ . '/../views/');

    $dashboardService = new DashboardService();
    $dashboardStats   = $dashboardService->getDashboardStats();

    $personCount         = $dashboardStats['personCount'];
    $classificationStats = $dashboardStats['classificationStats'];
    $genderStats         = $dashboardStats['genderStats'];
    $simpleGenderStats   = $dashboardStats['simpleGenderStats'];
    $ageGroupStats       = $dashboardStats['ageGroupStats'];
    $familyRoleStats     = $dashboardStats['familyRoleStats'];

    $currentUser = AuthenticationManager::getCurrentUser();
    $isAdmin     = $currentUser->isAdmin();

    $canFixSignInEmail = $currentUser->isEditRecordsEnabled()
        && MemberSignInRule::idList(SystemConfig::getValue('sMemberSignInClassifications')) !== [];

    $dashboardCounts = $dashboardService->getOverviewCounts();
    if ($isAdmin && $dashboardCounts['People'] === 1) {
        return $response->withStatus(302)->withHeader('Location', SystemURLs::getRootPath() . '/admin');
    }

    $savedDays = (int) $currentUser->getSettingValue('ui.dashboard.people.days');
    $peopleDays = in_array($savedDays, [7, 14, 30, 60, 90, 180], true) ? $savedDays : 30;

    $pageArgs = [
        'sRootPath'          => SystemURLs::getRootPath(),
        'sPageTitle'         => gettext('Welcome to') . ' ' . ChurchMetaData::getChurchName(),
        'sPageSubtitle'      => gettext('Manage families, people, and demographic information'),
        'aBreadcrumbs'       => PageHeader::breadcrumbs([
            [gettext('People')],
        ]),
        'sPageHeaderButtons' => PageHeader::buttons(array_values(array_filter([
            $canFixSignInEmail ? ['label' => gettext('Email needs attention'), 'url' => '/people/sign-in-email', 'icon' => 'fa-envelope-circle-check', 'adminOnly' => false, 'id' => 'signInEmailAttentionLink', 'class' => 'btn-outline-warning'] : null,
            ['label' => gettext('Verify People'), 'url' => '/people/verify', 'icon' => 'fa-clipboard-check', 'adminOnly' => false, 'editRecords' => true],
            $currentUser->isEmailEnabled() ? ['label' => gettext('Email All'), 'js' => true, 'id' => 'emailAllPeople', 'icon' => 'fa-envelope', 'adminOnly' => false, 'data' => ['email-composer' => '', 'email-endpoint' => 'people/emails', 'email-title' => gettext('Email All Members')]] : null,
            ['label' => gettext('People Reports'), 'url' => '/people/reports', 'icon' => 'fa-file-lines', 'adminOnly' => false],
            ['label' => gettext('Admin Dashboard'), 'url' => '/admin/', 'icon' => 'fa-screwdriver-wrench'],
            PageHeader::peopleSettingsLink(),
        ]))),
        'dashboardCounts'    => $dashboardCounts,
        'sundaySchoolEnabled' => SystemConfig::getBooleanValue('bEnabledSundaySchool'),
        'eventsEnabled'      => SystemConfig::getBooleanValue('bEnabledEvents'),
        'canViewEvents'      => $currentUser->canViewEvents(),
        // The Groups and Sunday School pages need Manage Groups; check-in actions need AddEvent.
        'canManageGroups'    => $currentUser->isManageGroupsEnabled(),
        'canCheckIn'         => $currentUser->canManageEvents(),
        'canReviewSelfRegistrations' => $currentUser->isEditRecordsEnabled(),
        'notesEnabled'       => $currentUser->canReadNotes(),
        'peopleDays'         => $peopleDays,
        'latestNotes'        => (new NoteService())->latestNotesFor($currentUser, 200, $peopleDays),
        'personCount'        => $personCount,
        'classificationStats' => $classificationStats,
        'simpleGenderStats'  => $simpleGenderStats,
        'ageGroupStats'      => $ageGroupStats,
        'familyRoleStats'    => $familyRoleStats,
        'isAdmin'            => $isAdmin,
        'canEmail'           => $currentUser->isEmailEnabled(),
        'canEdit'            => $currentUser->isEditRecordsEnabled(),
    ];

    // With the temple staff UI on, the dashboard opens on Today: what to do, what needs
    // attention and the next programs. The stock dashboard below it is unchanged.
    $pageArgs['today'] = PluginManager::isPluginActive('iskcon-staff-ui') ? peopleDashboardTodayPanel($currentUser) : null;

    return $renderer->render($response, 'dashboard.php', $pageArgs);
});

/**
 * Data for the Today panel. Each part is left out when the user cannot act on it.
 *
 * @return array{actions: list<array{label: string, url: string, icon: string}>, attention: list<array{label: string, url: string}>|null, programs: list<array{id: int, title: string, start: \DateTimeInterface, attendance: int}>|null, canCheckIn: bool}
 */
function peopleDashboardTodayPanel($user): array
{
    $root = SystemURLs::getRootPath();
    $eventsOn = SystemConfig::getBooleanValue('bEnabledEvents');

    $actions = [];
    if ($user->isAddRecordsEnabled()) {
        $actions[] = ['label' => gettext('Add person'), 'url' => $root . '/PersonEditor.php', 'icon' => 'fa-user-plus'];
        $actions[] = ['label' => gettext('Add family'), 'url' => $root . '/FamilyEditor.php', 'icon' => 'fa-house-chimney-user'];
    }
    if ($eventsOn && $user->canManageEvents()) {
        $actions[] = ['label' => gettext('Check In'), 'url' => $root . '/event/checkin', 'icon' => 'fa-clipboard-check'];
        $actions[] = ['label' => gettext('Create Event'), 'url' => $root . '/event/editor', 'icon' => 'fa-calendar-plus'];
    }

    $attention = null;
    if ($user->isEditRecordsEnabled()) {
        $attention = [];
        $pending = FamilyQuery::create()->filterByEnteredBy(Person::SELF_REGISTER)->filterByNeedsReview(true)->count()
            + PersonService::selfRegisteredPersonQuery()->filterByNeedsReview(true)->count();
        if ($pending > 0) {
            $attention[] = ['label' => sprintf(ngettext('%d self-registration to review', '%d self-registrations to review', $pending), $pending), 'url' => $root . '/people/self-register'];
        }
        $personService = new PersonService();
        $noClass = $personService->getMissingClassificationDataCount();
        if ($noClass > 0) {
            $attention[] = ['label' => sprintf(ngettext('%d person without a classification', '%d people without a classification', $noClass), $noClass), 'url' => $root . '/people/list?Classification=0'];
        }
        $noGender = $personService->getMissingGenderDataCount();
        if ($noGender > 0) {
            $attention[] = ['label' => sprintf(ngettext('%d person without a gender', '%d people without a gender', $noGender), $noGender), 'url' => $root . '/people/list?Gender=0'];
        }
    }

    $programs = null;
    if ($eventsOn && $user->canViewEvents()) {
        // Today's own events stay in the Today's Events card below, so this lists the rest of the week.
        $from = new \DateTimeImmutable('tomorrow');
        $events = EventQuery::create()
            ->filterByInActive(0)
            ->filterByStart(['min' => $from->format('Y-m-d H:i:s'), 'max' => $from->modify('+7 days')->format('Y-m-d H:i:s')])
            ->orderByStart()
            ->limit(5)
            ->find();
        $programs = [];
        foreach ($events as $event) {
            $programs[] = [
                'id' => (int) $event->getId(),
                'title' => (string) $event->getTitle(),
                'start' => $event->getStart(),
                'attendance' => EventAttendQuery::create()->filterByEventId($event->getId())->count(),
            ];
        }
    }

    return ['actions' => $actions, 'attention' => $attention, 'programs' => $programs, 'canCheckIn' => $eventsOn && $user->canManageEvents()];
}
