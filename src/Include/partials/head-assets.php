<?php

/**
 * Page title, skin stylesheet, and core bundle, shared by every page shell.
 *
 * Required input: $localeInfo (LocaleInfo), $sPageTitle.
 */

use ChurchCRM\dto\ChurchMetaData;
use ChurchCRM\dto\SystemURLs;
use ChurchCRM\Plugin\PluginManager;
use ChurchCRM\Utils\InputUtils;

$skinStylesheet = $localeInfo->isRTL() ? '/skin/v2/churchcrm-rtl.min.css' : '/skin/v2/churchcrm.min.css';
?>
<?php
// With the temple plugin on, tabs read "People · ISKCON of Round Rock" instead of "ChurchCRM: People".
$templeName = PluginManager::isPluginActive('iskcon-staff-ui') ? trim(ChurchMetaData::getChurchName()) : '';
?>
<?php if ($templeName !== '') { ?>
<title><?= InputUtils::escapeHTML(str_contains((string) $sPageTitle, $templeName) ? $sPageTitle : $sPageTitle . ' · ' . $templeName) ?></title>
<?php } else { ?>
<title>ChurchCRM: <?= InputUtils::escapeHTML($sPageTitle) ?></title>
<?php } ?>
<link rel="stylesheet" href="<?= InputUtils::escapeAttribute(SystemURLs::assetVersioned($skinStylesheet)) ?>">
<!-- Core ChurchCRM bundle (includes jQuery) -->
<script src="<?= InputUtils::escapeAttribute(SystemURLs::assetVersioned('/skin/v2/churchcrm.min.js')) ?>"></script>
