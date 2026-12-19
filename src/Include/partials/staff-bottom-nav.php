<?php

/**
 * Phone bottom bar for staff pages (temple plugin only): Today, People, Add, Events, More.
 * Each entry shows only when the signed-in user can use it.
 */

use ChurchCRM\Authentication\AuthenticationManager;
use ChurchCRM\dto\SystemConfig;
use ChurchCRM\dto\SystemURLs;
use ChurchCRM\Service\DashboardLandingService;
use ChurchCRM\Utils\InputUtils;

$navUser = AuthenticationManager::getCurrentUser();
$navRoot = SystemURLs::getRootPath();
$navPath = (string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH);
$navHome = DashboardLandingService::pathFor($navUser);
$navEventsOn = SystemConfig::getBooleanValue('bEnabledEvents') && $navUser->canViewEvents();

$navLinks = [
    ['id' => 'bottomNavToday', 'label' => $navHome === '/people/dashboard' ? gettext('Today') : gettext('Home'), 'icon' => 'fa-sun', 'path' => $navHome],
    ['id' => 'bottomNavPeople', 'label' => gettext('People'), 'icon' => 'fa-user-group', 'path' => '/people/list'],
];

$navAdd = [];
if ($navUser->isAddRecordsEnabled()) {
    $navAdd[] = ['label' => gettext('Add person'), 'icon' => 'fa-user-plus', 'path' => '/PersonEditor.php'];
    $navAdd[] = ['label' => gettext('Add family'), 'icon' => 'fa-house-chimney-user', 'path' => '/FamilyEditor.php'];
}
if ($navEventsOn && $navUser->canWriteEvents()) {
    $navAdd[] = ['label' => gettext('Create Event'), 'icon' => 'fa-calendar-plus', 'path' => '/event/editor'];
}
if ($navUser->isManageGroupsEnabled()) {
    $navAdd[] = ['label' => gettext('Add Group'), 'icon' => 'fa-users', 'path' => '/groups/dashboard'];
}
if ($navUser->isFinanceEnabled()) {
    $navAdd[] = ['label' => gettext('Add Payment'), 'icon' => 'fa-hand-holding-dollar', 'path' => '/finance/'];
}

$navCurrent = static function (string $path) use ($navRoot, $navPath): bool {
    $target = rtrim($navRoot . $path, '/');

    return $target !== '' && rtrim($navPath, '/') === $target;
};
?>
<nav class="staff-bottom-nav d-print-none" id="staffBottomNav" aria-label="<?= InputUtils::escapeAttribute(gettext('Quick navigation')) ?>">
  <?php foreach ($navLinks as $link): ?>
  <a href="<?= InputUtils::escapeAttribute($navRoot . $link['path']) ?>" id="<?= $link['id'] ?>" class="staff-bottom-nav-item"<?= $navCurrent($link['path']) ? ' aria-current="page"' : '' ?>>
    <i class="fa-solid <?= $link['icon'] ?>" aria-hidden="true"></i>
    <span><?= InputUtils::escapeHTML($link['label']) ?></span>
  </a>
  <?php endforeach; ?>
  <?php if ($navAdd !== []): ?>
  <button type="button" id="bottomNavAdd" class="staff-bottom-nav-item staff-bottom-nav-add"
          data-bs-toggle="offcanvas" data-bs-target="#staffAddSheet" aria-controls="staffAddSheet">
    <i class="fa-solid fa-plus" aria-hidden="true"></i>
    <span><?= InputUtils::escapeHTML(gettext('Add')) ?></span>
  </button>
  <?php endif; ?>
  <?php if ($navEventsOn): ?>
  <a href="<?= InputUtils::escapeAttribute($navRoot . '/event/dashboard') ?>" id="bottomNavEvents" class="staff-bottom-nav-item"<?= $navCurrent('/event/dashboard') ? ' aria-current="page"' : '' ?>>
    <i class="fa-solid fa-calendar-days" aria-hidden="true"></i>
    <span><?= InputUtils::escapeHTML(gettext('Events')) ?></span>
  </a>
  <?php endif; ?>
  <button type="button" id="bottomNavMore" class="staff-bottom-nav-item"
          data-bs-toggle="collapse" data-bs-target="#sidebar-menu" aria-controls="sidebar-menu" aria-expanded="false">
    <i class="fa-solid fa-bars" aria-hidden="true"></i>
    <span><?= InputUtils::escapeHTML(gettext('More')) ?></span>
  </button>
</nav>
<?php if ($navAdd !== []): ?>
<div class="offcanvas offcanvas-bottom staff-add-sheet d-print-none" tabindex="-1" id="staffAddSheet" aria-labelledby="staffAddSheetTitle">
  <div class="offcanvas-header">
    <h2 class="offcanvas-title h3" id="staffAddSheetTitle"><?= InputUtils::escapeHTML(gettext('Add')) ?></h2>
    <button type="button" class="btn-close" data-bs-dismiss="offcanvas" aria-label="<?= InputUtils::escapeAttribute(gettext('Close')) ?>"></button>
  </div>
  <div class="offcanvas-body pt-0">
    <div class="list-group list-group-flush">
      <?php foreach ($navAdd as $item): ?>
      <a href="<?= InputUtils::escapeAttribute($navRoot . $item['path']) ?>" class="list-group-item list-group-item-action d-flex align-items-center gap-3">
        <i class="fa-solid <?= $item['icon'] ?> fa-fw" aria-hidden="true"></i>
        <span><?= InputUtils::escapeHTML($item['label']) ?></span>
      </a>
      <?php endforeach; ?>
    </div>
  </div>
</div>
<?php endif; ?>
