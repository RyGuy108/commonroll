<?php

use ChurchCRM\Authentication\AuthenticationManager;
use ChurchCRM\dto\SystemURLs;
use ChurchCRM\Service\DashboardLandingService;
use ChurchCRM\Utils\InputUtils;

$dashboardUser = AuthenticationManager::getCurrentUser();
$dashboardTabs = DashboardLandingService::tabsFor($dashboardUser);
if (count($dashboardTabs) < 2) {
    return;
}
$dashboardRoot = SystemURLs::getRootPath();
$dashboardLanding = DashboardLandingService::keyFor($dashboardUser);
?>
<div class="d-flex align-items-start gap-2 mb-3">
    <ul class="nav nav-pills flex-nowrap overflow-auto flex-grow-1" id="dashboardSwitch" aria-label="<?= gettext('Dashboard') ?>">
        <?php foreach ($dashboardTabs as $key => [$path, $label, $icon]) : ?>
            <li class="nav-item flex-shrink-0">
                <a class="nav-link<?= $dashboardSwitchActive === $key ? ' active' : '' ?>" href="<?= $dashboardRoot . $path ?>"<?= $dashboardSwitchActive === $key ? ' aria-current="page"' : '' ?>>
                    <i class="fa-solid <?= $icon ?> me-2"></i><?= InputUtils::escapeHTML($label) ?>
                </a>
            </li>
        <?php endforeach; ?>
    </ul>
    <?php $landingLabel = $dashboardLanding === $dashboardSwitchActive ? gettext('Your main dashboard') : gettext('Set as my main dashboard'); ?>
    <button type="button" class="btn btn-sm btn-outline-secondary flex-shrink-0" id="setLandingPage" data-landing="<?= $dashboardSwitchActive ?>" title="<?= InputUtils::escapeAttribute($landingLabel) ?>" aria-label="<?= InputUtils::escapeAttribute($landingLabel) ?>"<?= $dashboardLanding === $dashboardSwitchActive ? ' disabled' : '' ?>>
        <i class="fa-solid fa-thumbtack me-1" aria-hidden="true"></i><span class="landing-label d-none d-md-inline"><?= InputUtils::escapeHTML($landingLabel) ?></span>
    </button>
</div>
