<?php

namespace ChurchCRM\view;

use ChurchCRM\dto\ChurchMetaData;
use ChurchCRM\dto\SystemURLs;
use ChurchCRM\Plugin\PluginManager;
use ChurchCRM\Service\ChurchLogoService;
use ChurchCRM\Utils\InputUtils;

class ChurchLogo
{
    /** The ISKCON staff UI's temple mark, shown until an admin uploads a logo. */
    private const TEMPLE_MARK = '/plugins/core/iskcon-staff-ui/assets/temple-mark-ink.svg';

    /**
     * The church logo <img> (the uploaded logo, else the ISKCON staff UI's
     * temple mark when that plugin is on, else the bundled ChurchCRM logo)
     * for every page that shows it.
     *
     * @param array<string, string> $attributes extra attributes, e.g. ['class' => 'navbar-brand-image']
     */
    public static function img(array $attributes = []): string
    {
        $templeMark = self::usesTempleMark();
        if ($templeMark) {
            // A square mark, not a wide banner: the sign-in pages cap its size by this class.
            $attributes['class'] = trim(($attributes['class'] ?? '') . ' crm-temple-mark');
        }
        $attributes = [
            'src' => $templeMark ? SystemURLs::getRootPath() . self::TEMPLE_MARK : ChurchMetaData::getChurchLogoPath(),
            'alt' => ChurchMetaData::getChurchName() ?: 'ChurchCRM',
        ] + $attributes;

        $html = '<img';
        foreach ($attributes as $name => $value) {
            $html .= ' ' . $name . '="' . InputUtils::escapeAttribute($value) . '"';
        }

        return $html . '>';
    }

    private static function usesTempleMark(): bool
    {
        return !ChurchLogoService::hasCustomLogo() && PluginManager::isPluginActive('iskcon-staff-ui');
    }
}
