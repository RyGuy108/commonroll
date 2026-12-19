<?php

namespace ChurchCRM\Service;

use ChurchCRM\dto\SystemURLs;
use ChurchCRM\model\ChurchCRM\PersonCustomQuery;
use ChurchCRM\Utils\ImageSupportUtils;
use Propel\Runtime\Propel;

/**
 * Loads, in a handful of queries, the per-person data the people list shows
 * for every row: person properties, group names, custom field values and
 * whether a photo was uploaded.
 *
 * Without it the list ran three queries and several file checks per person,
 * so its load time grew with the size of the directory.
 */
class PersonListPreloader
{
    /** @var array<int, string[]> */
    private array $properties = [];

    /** @var array<int, string[]> */
    private array $groups = [];

    /** @var array<int, array<string, mixed>> */
    private array $customColumns = [];

    /** @var array<int, true> */
    private array $photoIds = [];

    /**
     * @param int[] $personIds the people the list will show
     * @param iterable<\ChurchCRM\model\ChurchCRM\PersonCustomMaster> $allPersonCustomFields
     */
    public function __construct(array $personIds, iterable $allPersonCustomFields)
    {
        $personIds = array_values(array_unique(array_map('intval', $personIds)));
        if ($personIds === []) {
            return;
        }

        $this->loadProperties();
        $this->loadGroups();
        $this->loadCustomColumns($personIds, $allPersonCustomFields);
        $this->loadPhotoIds();
    }

    /** @return string[] the same names, in the same order, as Person::getPropertiesString() */
    public function properties(int $personId): array
    {
        return $this->properties[$personId] ?? [];
    }

    /** @return string[] the same names, in the same order, as Person::getGroups() */
    public function groups(int $personId): array
    {
        return $this->groups[$personId] ?? [];
    }

    /**
     * The person's visible custom field values, keyed like the virtual columns
     * Person::getCustomFieldsAll() reads, or null when the person has no row.
     *
     * @return array<string, mixed>|null
     */
    public function customColumns(int $personId): ?array
    {
        return $this->customColumns[$personId] ?? null;
    }

    public function hasUploadedPhoto(int $personId): bool
    {
        return isset($this->photoIds[$personId]);
    }

    private function loadProperties(): void
    {
        $sql = "SELECT r2p.r2p_record_ID, pro.pro_Name
                FROM property_pro pro
                JOIN record2property_r2p r2p ON r2p.r2p_pro_ID = pro.pro_ID
                WHERE pro.pro_Class = 'p'
                ORDER BY r2p.r2p_record_ID, pro.pro_ID";
        foreach (Propel::getConnection()->query($sql)->fetchAll(\PDO::FETCH_NUM) as [$personId, $name]) {
            $this->properties[(int) $personId][] = (string) $name;
        }
    }

    private function loadGroups(): void
    {
        $sql = 'SELECT p2g2r.p2g2r_per_ID, grp.grp_Name
                FROM person2group2role_p2g2r p2g2r
                JOIN group_grp grp ON grp.grp_ID = p2g2r.p2g2r_grp_ID
                ORDER BY p2g2r.p2g2r_per_ID, grp.grp_ID';
        foreach (Propel::getConnection()->query($sql)->fetchAll(\PDO::FETCH_NUM) as [$personId, $name]) {
            $this->groups[(int) $personId][] = (string) $name;
        }
    }

    /**
     * @param int[] $personIds
     * @param iterable<\ChurchCRM\model\ChurchCRM\PersonCustomMaster> $allPersonCustomFields
     */
    private function loadCustomColumns(array $personIds, iterable $allPersonCustomFields): void
    {
        $customFieldService = new CustomFieldService();
        $query = PersonCustomQuery::create();
        $hasColumns = false;
        foreach ($allPersonCustomFields as $customField) {
            if ($customFieldService->canView($customField->getFieldSecurity())) {
                $query->addAsColumn(str_replace(['.', '(', ')'], '', $customField->getId()), $customField->getId());
                $hasColumns = true;
            }
        }

        foreach ($query->filterByPerId($personIds)->find() as $row) {
            $this->customColumns[(int) $row->getPerId()] = $hasColumns ? $row->getVirtualColumns() : [];
        }
    }

    private function loadPhotoIds(): void
    {
        $dir = SystemURLs::getImagesRoot() . '/Person';
        $files = is_dir($dir) ? scandir($dir) : false;
        if ($files === false) {
            return;
        }

        $extensions = array_flip(ImageSupportUtils::ALLOWED_EXTENSIONS);
        foreach ($files as $file) {
            $dot = strrpos($file, '.');
            if ($dot === false) {
                continue;
            }
            $id = substr($file, 0, $dot);
            if (ctype_digit($id) && isset($extensions[substr($file, $dot + 1)]) && is_file($dir . '/' . $file)) {
                $this->photoIds[(int) $id] = true;
            }
        }
    }
}
