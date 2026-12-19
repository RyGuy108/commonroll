<?php

namespace ChurchCRM\Plugins\IskconStaffUi;

use ChurchCRM\Config\Menu\MenuItem;
use ChurchCRM\dto\SystemURLs;
use ChurchCRM\Plugin\AbstractPlugin;
use ChurchCRM\Plugin\Hook\HookManager;
use ChurchCRM\Plugin\Hooks;
use ChurchCRM\model\ChurchCRM\Property;
use ChurchCRM\model\ChurchCRM\PropertyQuery;
use ChurchCRM\model\ChurchCRM\PropertyType;
use ChurchCRM\model\ChurchCRM\PropertyTypeQuery;
use ChurchCRM\Utils\InputUtils;
use ChurchCRM\Utils\LoggerUtils;

/**
 * The temple's staff look and sidebar. Turning the plugin off restores the stock ChurchCRM interface.
 */
class IskconStaffUiPlugin extends AbstractPlugin
{
    private const STYLESHEET = '/plugins/core/iskcon-staff-ui/assets/staff-ui.css';

    /**
     * Per-person consent, recorded as prompt-less person properties so the CSV import can map a
     * yes/no column to each one. A person without the property has not given that consent.
     */
    private const CONSENT_TYPE = 'Consent';
    private const CONSENT_PROPERTIES = [
        'Email OK' => 'Agreed to receive email from the temple',
        'Text OK'  => 'Agreed to receive text messages from the temple',
        'Photo OK' => 'Agreed to appear in temple photos',
    ];

    /** Sidebar entries for one group or class; the section dashboards already list them. */
    private const SINGLE_RECORD_ROUTES = '#/groups/(view|sundayschool/class)/\d+$#';

    /**
     * Sidebar sections, in order, with the top-level menu keys each one holds. Menus that other
     * plugins add join Operations, so nothing they add is lost.
     */
    private const SECTIONS = [
        'Home'           => ['Dashboard', 'Calendar'],
        'Community'      => ['People', 'Groups'],
        'Programs'       => ['Events', 'SundaySchool', 'Ministries'],
        'Operations'     => ['Deposits', 'Fundraiser', 'Communication'],
        'Insights'       => ['Reports'],
        'Administration' => ['Admin'],
    ];
    private const SECTION_FOR_OTHER_MENUS = 'Operations';
    private const TODAY_ROUTE = 'people/dashboard';

    public function getId(): string
    {
        return 'iskcon-staff-ui';
    }

    public function getName(): string
    {
        return gettext('ISKCON Staff UI');
    }

    public function getDescription(): string
    {
        return gettext('Temple colours, clearer focus and form outlines, and a shorter sidebar for staff pages.');
    }

    public function getAuthor(): string
    {
        return 'ISKCON of Round Rock';
    }

    public function boot(): void
    {
        HookManager::addFilter(Hooks::MENU_BUILDING, [$this, 'tidyMenu'], 20);

        // Installs that turned the plugin on before consent existed get it the first time
        // someone opens the contact import (the page or its API). Match the path only, so a
        // query string elsewhere can't trigger it.
        $path = (string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH);
        if (str_contains($path, '/admin/import/csv') || str_contains($path, '/admin/api/import/csv')) {
            $this->ensureConsentProperties();
        }
    }

    public function activate(): void
    {
        $this->ensureConsentProperties();
    }

    /** Create the Consent property type and its properties when missing. Never changes existing ones. */
    private function ensureConsentProperties(): void
    {
        try {
            $type = PropertyTypeQuery::create()->filterByPrtClass('p')->filterByPrtName(self::CONSENT_TYPE)->findOne();
            if ($type === null) {
                $type = new PropertyType();
                $type->setPrtClass('p');
                $type->setPrtName(self::CONSENT_TYPE);
                $type->setPrtDescription('What each person has agreed to');
                $type->save();
            }
            foreach (self::CONSENT_PROPERTIES as $name => $description) {
                $exists = PropertyQuery::create()->filterByProClass('p')->filterByProName($name)->exists();
                if (!$exists) {
                    $property = new Property();
                    $property->setProClass('p');
                    $property->setProPrtId($type->getPrtId());
                    $property->setProName($name);
                    $property->setProDescription($description);
                    $property->setProPrompt('');
                    $property->save();
                }
            }
        } catch (\Throwable $e) {
            LoggerUtils::getAppLogger()->warning('ISKCON staff UI: could not create consent properties', [
                'error' => $e->getMessage(),
            ]);
        }
    }

    public function deactivate(): void
    {
    }

    public function uninstall(): void
    {
    }

    public function isConfigured(): bool
    {
        return true;
    }

    public function getConfigurationError(): ?string
    {
        return null;
    }

    public function getHeadContent(): string
    {
        // The meta tag lets page scripts adjust behaviour (Today's Events opens on the dashboard).
        return '<meta name="iskcon-staff-ui" content="on">' . "\n"
            . '<link rel="stylesheet" href="' . InputUtils::escapeAttribute(SystemURLs::assetVersioned(self::STYLESHEET)) . '">' . "\n";
    }

    /**
     * @param array<string, MenuItem> $menus
     * @return array<string, MenuItem>
     */
    public function tidyMenu(array $menus): array
    {
        if (!$this->isEnabled()) {
            return $menus;
        }

        foreach ($menus as $key => $menu) {
            if ($menu instanceof MenuItem && $menu->isMenu()) {
                $menus[$key] = self::tidySection($menu);
            }
        }

        // The People dashboard holds the Today panel. When it is also the user's home page, the
        // home link is named Today and the People section drops its copy, so one link is active.
        $home = $menus['Dashboard'] ?? null;
        if ($home instanceof MenuItem && !$home->isMenu() && self::routeOf($home) === self::TODAY_ROUTE) {
            $menus['Dashboard'] = new MenuItem(gettext('Today'), self::TODAY_ROUTE, $home->isVisible(), 'fa-sun');
            if (isset($menus['People']) && $menus['People'] instanceof MenuItem) {
                $menus['People'] = self::withoutRoute($menus['People'], self::TODAY_ROUTE);
            }
        }

        return self::groupIntoSections($menus);
    }

    /**
     * @param array<string, MenuItem> $menus
     * @return array<string, MenuItem>
     */
    private static function groupIntoSections(array $menus): array
    {
        $labels = [
            'Home'           => gettext('Home'),
            'Community'      => gettext('Community'),
            'Programs'       => gettext('Programs'),
            'Operations'     => gettext('Operations'),
            'Insights'       => gettext('Insights'),
            'Administration' => gettext('Administration'),
        ];
        $known = array_merge(...array_values(self::SECTIONS));
        $grouped = [];
        foreach (self::SECTIONS as $section => $keys) {
            foreach ($keys as $key) {
                if (isset($menus[$key]) && $menus[$key] instanceof MenuItem) {
                    $menus[$key]->setSection($labels[$section]);
                    $grouped[$key] = $menus[$key];
                }
            }
            if ($section === self::SECTION_FOR_OTHER_MENUS) {
                foreach ($menus as $key => $menu) {
                    if (!in_array($key, $known, true) && $menu instanceof MenuItem) {
                        $menu->setSection($labels[$section]);
                        $grouped[$key] = $menu;
                    }
                }
            }
        }

        return $grouped;
    }

    /**
     * Drops per-group and per-class entries and names each section's dashboard after its section,
     * so a screen reader's link list does not hold several identical "Dashboard" links.
     */
    private static function tidySection(MenuItem $section): MenuItem
    {
        $items = [];
        $changed = false;
        foreach ($section->getSubItems() as $item) {
            if (self::onlyLinksToSingleRecords($item)) {
                $changed = true;
                continue;
            }
            if (!$item->isMenu() && $item->getName() === gettext('Dashboard')) {
                $item = new MenuItem(
                    sprintf(gettext('%s dashboard'), $section->getName()),
                    self::routeOf($item),
                    $item->isVisible(),
                    $item->getIcon()
                );
                $changed = true;
            }
            $items[] = $item;
        }

        if (!$changed) {
            return $section;
        }

        $tidy = new MenuItem($section->getName(), self::routeOf($section), $section->isVisible(), $section->getIcon());
        foreach ($section->getCounters() as $counter) {
            $tidy->addCounter($counter);
        }
        foreach ($items as $item) {
            $tidy->addSubMenu($item);
        }

        return $tidy;
    }

    private static function withoutRoute(MenuItem $section, string $route): MenuItem
    {
        $copy = new MenuItem($section->getName(), self::routeOf($section), $section->isVisible(), $section->getIcon());
        foreach ($section->getCounters() as $counter) {
            $copy->addCounter($counter);
        }
        foreach ($section->getSubItems() as $item) {
            if (!$item->isMenu() && self::routeOf($item) === $route) {
                continue;
            }
            $copy->addSubMenu($item);
        }

        return $copy;
    }

    private static function onlyLinksToSingleRecords(MenuItem $item): bool
    {
        if (!$item->isMenu()) {
            return preg_match(self::SINGLE_RECORD_ROUTES, (string) parse_url($item->getURI(), PHP_URL_PATH)) === 1;
        }
        foreach ($item->getSubItems() as $child) {
            if (!self::onlyLinksToSingleRecords($child)) {
                return false;
            }
        }

        return true;
    }

    /** MenuItem prefixes the install path to its route; a rebuilt item needs the bare route. */
    private static function routeOf(MenuItem $item): string
    {
        $uri = $item->getURI();
        $root = SystemURLs::getRootPath();
        if ($root !== '' && str_starts_with($uri, $root . '/')) {
            $uri = substr($uri, strlen($root));
        }

        return ltrim($uri, '/');
    }
}
