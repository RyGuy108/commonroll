<?php

declare(strict_types=1);

namespace ChurchCRM\Service;

use ChurchCRM\model\ChurchCRM\PersonCustomMasterQuery;
use InvalidArgumentException;
use Propel\Runtime\Connection\ConnectionInterface;
use RuntimeException;

/**
 * Writes data-driven person custom fields without exposing raw column names to
 * callers. ChurchCRM custom columns are created at runtime, so generated
 * Propel setters do not exist for them.
 */
final class PersonCustomFieldService
{
    /**
     * @param array<string, string> $valuesByName Custom-field label => value
     */
    public function upsertByName(int $personId, array $valuesByName, ConnectionInterface $connection): void
    {
        if ($personId < 1) {
            throw new InvalidArgumentException('A valid person ID is required.');
        }
        if ($valuesByName === []) {
            return;
        }

        $definitions = PersonCustomMasterQuery::create()
            ->filterByName(array_keys($valuesByName))
            ->find($connection);
        $byName = [];
        foreach ($definitions as $definition) {
            $name = (string) $definition->getName();
            if (isset($byName[$name])) {
                throw new RuntimeException("Required person custom field is ambiguous: {$name}");
            }
            $byName[$name] = [
                'field' => (string) $definition->getId(),
                'typeId' => (int) $definition->getTypeId(),
            ];
        }

        $columns = [];
        $values = [];
        foreach ($valuesByName as $name => $value) {
            $definition = $byName[$name] ?? null;
            if ($definition === null) {
                throw new RuntimeException("Required person custom field is missing: {$name}");
            }
            $field = $definition['field'];
            if (preg_match('/^c\d+$/', $field) !== 1) {
                throw new RuntimeException("Person custom field has an unsafe column identifier: {$name}");
            }
            $columns[] = $field;
            $values[] = $this->formatValue($definition['typeId'], $value);
        }

        $columnList = '`per_ID`, ' . implode(', ', array_map(
            static fn (string $column): string => '`' . $column . '`',
            $columns
        ));
        $placeholders = '?' . str_repeat(', ?', count($columns));
        $updates = implode(', ', array_map(
            static fn (string $column): string => '`' . $column . '` = VALUES(`' . $column . '`)',
            $columns
        ));
        $statement = $connection->prepare(
            "INSERT INTO `person_custom` ({$columnList}) VALUES ({$placeholders}) "
            . "ON DUPLICATE KEY UPDATE {$updates}"
        );
        $statement->execute(array_merge([$personId], $values));
    }

    private function formatValue(int $typeId, string $value): ?string
    {
        $value = trim($value);
        if ($value === '') {
            return null;
        }
        $maximumLength = match ($typeId) {
            3 => 50,
            4 => 100,
            5 => 65_535,
            default => throw new InvalidArgumentException('The contact importer supports text custom fields only.'),
        };
        if (mb_strlen($value) > $maximumLength) {
            throw new InvalidArgumentException('A person custom-field value is too long.');
        }
        return $value;
    }
}
