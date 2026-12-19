<?php

/**
 * Today panel at the top of the People dashboard, shown with the temple staff UI plugin.
 *
 * Required input: $today from peopleDashboardTodayPanel(), $sRootPath.
 */

use ChurchCRM\Utils\InputUtils;

$todayDate = new DateTimeImmutable('today');
$whenLabel = static function (DateTimeInterface $start) use ($todayDate): string {
    $day = DateTimeImmutable::createFromInterface($start)->setTime(0, 0);
    $diff = (int) $todayDate->diff($day)->format('%r%a');
    $time = $start->format('g:i A');
    if ($diff === 0) {
        return sprintf(gettext('Today, %s'), $time);
    }
    if ($diff === 1) {
        return sprintf(gettext('Tomorrow, %s'), $time);
    }

    return $start->format('D, M j') . ', ' . $time;
};
?>
<section id="todayPanel" class="mb-4" aria-labelledby="todayPanelTitle">
    <div class="d-flex flex-wrap align-items-baseline gap-2 mb-3">
        <h2 class="h2 mb-0" id="todayPanelTitle"><?= gettext('Today') ?></h2>
        <span class="text-body-secondary"><?= InputUtils::escapeHTML($todayDate->format('l, F j')) ?></span>
    </div>

    <?php if ($today['actions'] !== []) : ?>
    <div class="row g-2 mb-3" id="todayActions">
        <?php foreach ($today['actions'] as $i => $action) : ?>
        <div class="col-6 col-md-3">
            <a href="<?= InputUtils::escapeAttribute($action['url']) ?>" class="btn <?= $i === 0 ? 'btn-primary' : 'btn-outline-primary' ?> w-100 today-action">
                <i class="fa-solid <?= InputUtils::escapeAttribute($action['icon']) ?> me-2" aria-hidden="true"></i><?= InputUtils::escapeHTML($action['label']) ?>
            </a>
        </div>
        <?php endforeach; ?>
    </div>
    <?php endif; ?>

    <div class="row g-3">
        <?php if ($today['programs'] !== null) : ?>
        <div class="<?= $today['attention'] !== null ? 'col-lg-7' : 'col-12' ?>">
            <div class="card h-100" id="todayPrograms">
                <div class="card-header">
                    <h3 class="card-title"><?= gettext('Later this week') ?></h3>
                    <div class="card-actions">
                        <a href="<?= $sRootPath ?>/event/dashboard" class="small"><?= gettext('All events') ?></a>
                    </div>
                </div>
                <?php if ($today['programs'] === []) : ?>
                <div class="card-body text-body-secondary"><?= gettext('No programs in the next 7 days after today.') ?></div>
                <?php else : ?>
                <div class="list-group list-group-flush">
                    <?php foreach ($today['programs'] as $program) : ?>
                    <div class="list-group-item d-flex align-items-center gap-3">
                        <div class="flex-grow-1 min-w-0">
                            <div class="fw-semibold text-truncate"><?= InputUtils::escapeHTML($program['title']) ?></div>
                            <div class="small text-body-secondary">
                                <?= InputUtils::escapeHTML($whenLabel($program['start'])) ?>
                                &middot; <?= InputUtils::escapeHTML(sprintf(ngettext('%d checked in', '%d checked in', $program['attendance']), $program['attendance'])) ?>
                            </div>
                        </div>
                        <?php if ($today['canCheckIn']) : ?>
                        <a href="<?= $sRootPath ?>/event/checkin/<?= (int) $program['id'] ?>" class="btn btn-sm btn-outline-primary flex-shrink-0">
                            <?= gettext('Check In') ?><span class="visually-hidden">: <?= InputUtils::escapeHTML($program['title']) ?></span>
                        </a>
                        <?php endif; ?>
                    </div>
                    <?php endforeach; ?>
                </div>
                <?php endif; ?>
            </div>
        </div>
        <?php endif; ?>

        <?php if ($today['attention'] !== null) : ?>
        <div class="<?= $today['programs'] !== null ? 'col-lg-5' : 'col-12' ?>">
            <div class="card h-100" id="todayAttention">
                <div class="card-header">
                    <h3 class="card-title"><?= gettext('Needs attention') ?></h3>
                </div>
                <?php if ($today['attention'] === []) : ?>
                <div class="card-body text-body-secondary"><?= gettext('Nothing needs attention right now.') ?></div>
                <?php else : ?>
                <div class="list-group list-group-flush">
                    <?php foreach ($today['attention'] as $item) : ?>
                    <a href="<?= InputUtils::escapeAttribute($item['url']) ?>" class="list-group-item list-group-item-action d-flex align-items-center">
                        <span class="flex-grow-1"><?= InputUtils::escapeHTML($item['label']) ?></span>
                        <i class="fa-solid fa-chevron-right text-body-secondary" aria-hidden="true"></i>
                    </a>
                    <?php endforeach; ?>
                </div>
                <?php endif; ?>
            </div>
        </div>
        <?php endif; ?>
    </div>
</section>
