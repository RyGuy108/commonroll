<?php

use ChurchCRM\Authentication\AuthenticationManager;
use ChurchCRM\dto\SystemConfig;
use ChurchCRM\dto\SystemURLs;
use ChurchCRM\model\ChurchCRM\EventAttendQuery;
use ChurchCRM\model\ChurchCRM\EventQuery;
use ChurchCRM\model\ChurchCRM\EventTypeQuery;
use ChurchCRM\model\ChurchCRM\PersonQuery;
use ChurchCRM\Utils\InputUtils;
use ChurchCRM\view\PageHeader;
use Propel\Runtime\ActiveQuery\Criteria;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Slim\Views\PhpRenderer;

// GET /event/checkin — display the check-in page
$app->get('/checkin[/{eventId}]', function (Request $request, Response $response, array $args) {
    $params = $request->getQueryParams();

    $eventId = (int) ($args['eventId'] ?? 0);
    $eventTypeId = (int) ($params['typeId'] ?? 0);
    $directEventAccess = $eventId > 0;
    $addedCount = (int) ($params['addedCount'] ?? 0);

    // Get all active event types for the filter
    $eventTypes = EventTypeQuery::create()
        ->filterByActive(true)
        ->orderByName()
        ->find();

    // Build active events query with optional type filter
    $activeEventsQuery = EventQuery::create()
        ->filterByInActive(1, Criteria::NOT_EQUAL)
        ->orderByStart(Criteria::DESC);

    if ($eventTypeId > 0 && !$directEventAccess) {
        $eventType = EventTypeQuery::create()->findOneById($eventTypeId);
        if ($eventType) {
            $activeEventsQuery->filterByEventType($eventType);
        }
    }

    $activeEvents = $activeEventsQuery->find();

    $event = null;
    $attendees = [];
    $eventInactive = false;
    $eventStartsLater = null;
    if ($eventId > 0) {
        $event = EventQuery::create()->findOneById($eventId);
        if ($event !== null) {
            $eventInactive = (int) $event->getInActive() === 1;
            // Check-ins are dated when they happen, so say so when the event is on a later day.
            $eventStart = $event->getStart();
            if ($eventStart !== null && $eventStart->format('Y-m-d') > date('Y-m-d')) {
                $eventStartsLater = $eventStart->format(SystemConfig::getValue('sDateFormatLong'));
            }
            $eventAttendees = EventAttendQuery::create()
                ->filterByEventId($eventId)
                ->find();

            // Load every attendee and every check-in/check-out person in one query
            // instead of up to three queries per attendee.
            $peopleIds = [];
            foreach ($eventAttendees as $att) {
                $peopleIds[] = (int) $att->getPersonId();
                if ($att->getCheckinId()) {
                    $peopleIds[] = (int) $att->getCheckinId();
                }
                if ($att->getCheckoutId()) {
                    $peopleIds[] = (int) $att->getCheckoutId();
                }
            }
            $peopleById = [];
            if ($peopleIds !== []) {
                foreach (PersonQuery::create()->filterById(array_values(array_unique($peopleIds)), Criteria::IN)->find() as $p) {
                    $peopleById[(int) $p->getId()] = $p;
                }
            }

            foreach ($eventAttendees as $att) {
                $person = $peopleById[(int) $att->getPersonId()] ?? null;
                if ($person === null) {
                    continue;
                }

                $checkinByName = '';
                if ($att->getCheckinId()) {
                    $checkinBy = $peopleById[(int) $att->getCheckinId()] ?? null;
                    $checkinByName = $checkinBy ? $checkinBy->getFullName() : '';
                }

                $checkoutByName = '';
                if ($att->getCheckoutId()) {
                    $checkoutBy = $peopleById[(int) $att->getCheckoutId()] ?? null;
                    $checkoutByName = $checkoutBy ? $checkoutBy->getFullName() : '';
                }

                $attendees[] = [
                    'personId'       => $att->getPersonId(),
                    'fullName'       => $person->getFullName(),
                    'familyId'       => $person->getFamId(),
                    'checkinDate'    => $att->getCheckinDate() ? date_format($att->getCheckinDate(), SystemConfig::getValue('sDateTimeFormat')) : null,
                    'checkinId'      => $att->getCheckinId() ? (int) $att->getCheckinId() : null,
                    'checkinBy'      => $checkinByName,
                    'checkoutDate'   => $att->getCheckoutDate() ? date_format($att->getCheckoutDate(), SystemConfig::getValue('sDateTimeFormat')) : null,
                    'checkoutBy'     => $checkoutByName,
                    'isCheckedOut'   => $att->getCheckoutDate() !== null,
                    'inCart'         => isset($_SESSION['aPeopleCart']) && in_array($att->getPersonId(), $_SESSION['aPeopleCart'], false),
                ];
            }
        }
    }

    $renderer = new PhpRenderer(__DIR__ . '/../views/');

    return $renderer->render($response, 'checkin.php', [
        'sRootPath'         => SystemURLs::getRootPath(),
        'sPageTitle'        => gettext('Event Check-in'),
        'sPageSubtitle'     => gettext('Check in attendees for events and activities'),
        'aBreadcrumbs'      => PageHeader::breadcrumbs([
            [gettext('Events'), '/event/dashboard'],
            [gettext('Check-in')],
        ]),
        'eventId'           => $eventId,
        'event'             => $event,
        'eventInactive'     => $eventInactive,
        'eventStartsLater'  => $eventStartsLater,
        'eventTypeId'       => $eventTypeId,
        'eventTypes'        => $eventTypes,
        'activeEvents'      => $activeEvents,
        'attendees'         => $attendees,
        'directEventAccess' => $directEventAccess,
        'addedCount'        => $addedCount,
    ]);
});
