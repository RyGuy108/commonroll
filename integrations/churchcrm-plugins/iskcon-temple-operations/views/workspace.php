<?php

declare(strict_types=1);

use ChurchCRM\dto\SystemURLs;

require SystemURLs::getDocumentRoot() . '/Include/Header.php';
?>
<?= $content ?>
<?php require SystemURLs::getDocumentRoot() . '/Include/Footer.php'; ?>
