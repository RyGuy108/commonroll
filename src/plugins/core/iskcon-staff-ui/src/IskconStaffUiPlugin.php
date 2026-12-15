<?php

namespace ChurchCRM\Plugins\IskconStaffUi;

use ChurchCRM\Config\Menu\MenuItem;
use ChurchCRM\dto\SystemURLs;
use ChurchCRM\Plugin\AbstractPlugin;
use ChurchCRM\Plugin\Hook\HookManager;
use ChurchCRM\Plugin\Hooks;
use ChurchCRM\Utils\InputUtils;

/**
 * The temple's staff look and sidebar. Turning the plugin off restores the stock ChurchCRM interface.
 */
class IskconStaffUiPlugin extends AbstractPlugin
{
    private const STYLESHEET = '/plugins/core/iskcon-staff-ui/assets/staff-ui.css';

    /** Sidebar entries for one group or class; the section dashboards already list them. */
    private const SINGLE_RECORD_ROUTES = '#/groups/(view|sundayschool/class)/\d+$#';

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
    }

    public function activate(): void
    {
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

        return $menus;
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
