<?php

namespace App\Service\Resource;

use MeekroDB;
use RuntimeException;
use ZipArchive;

/**
 * Exports the metadata of a published dataset (and of everything it is made of) as a ZIP archive of TSV files:
 * one file per type of resource, named as the tables of a submission bundle (studies.tsv, samples.tsv,
 * molecular_runs.tsv, datasets.tsv...), plus files.tsv for the archived files.
 *
 * The caller decides who may download it (a requester whose request is approved, see DatasetRequestService).
 */
final class DatasetMetadataExportService
{
    /** A dataset can be requested once it is published (also when it was revised since). */
    private const DATASET_STATUSES = ['PUB', 'REV', 'RES'];

    /** Properties that are internal to the portal: they mean nothing to the reader of the export. */
    private const INTERNAL_PROPERTIES = ['id', 'policy_id'];

    /**
     * Properties that are not exported, by type of resource: the inbox path and the checksums are those of the file as the
     * submitter uploaded it, while the requester gets it re-encrypted with their own key.
     */
    private const PRIVATE_PROPERTIES = ['SdaFile' => ['filepath', 'encrypted_checksums']];

    /** Extra attributes that identify the submitter: the requester of a dataset does not receive them. */
    private const PRIVATE_EXTRA_ATTRIBUTES = ['creator_name'];

    public function __construct(private MeekroDB $db)
    {
    }

    /**
     * The dataset (by public id or id) with its type, or null when it is unknown or not published.
     *
     * @return array{id: string, public_id: string, type: string, properties: array<string, mixed>}|null
     */
    public function findDataset(string $datasetId): ?array
    {
        $row = $this->db->queryFirstRow(
            "SELECT resource.id, resource.properties, resource_type.name AS type
             FROM resource
             INNER JOIN resource_type ON resource_type.id = resource.resource_type_id
             WHERE resource_type.name IN ('Dataset', 'ImageDataset')
               AND resource.status_type_id IN %ls
               AND (resource.properties->>'public_id' = %s OR resource.id::text = %s)",
            self::DATASET_STATUSES,
            $datasetId,
            $datasetId
        );
        if (!$row) {
            return null;
        }
        $properties = json_decode($row['properties'], true) ?: [];

        return [
            'id' => $row['id'],
            'public_id' => (string) ($properties['public_id'] ?? $datasetId),
            'type' => $row['type'],
            'properties' => $properties,
        ];
    }

    /**
     * Builds the ZIP archive in a temporary file and returns its path (the caller removes it once sent).
     *
     * @param array{id: string, public_id: string, type: string, properties: array<string, mixed>} $dataset as found by findDataset()
     */
    public function build(array $dataset): string
    {
        $tables = $this->collectTables($dataset);

        $path = tempnam(sys_get_temp_dir(), 'fhd-metadata-');
        $zip = new ZipArchive();
        if ($path === false || $zip->open($path, ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException('Cannot create the metadata archive');
        }
        foreach ($tables as $file => $rows) {
            $zip->addFromString($file, self::toTsv($rows));
        }
        $zip->addFromString('README.txt', self::readme($dataset['public_id'], array_keys($tables)));
        $zip->close();

        return $path;
    }

    /**
     * The rows of each table, by file name: the study, the dataset and everything the dataset is made of.
     *
     * The resources are found by the ids that the dataset, then its runs and analyses list in their properties (the
     * relationships of the database are not complete for the older data). A dataset or a resource that is under
     * revision is shown as it was published, as on the page of the dataset.
     *
     * @param array{id: string, public_id: string, type: string, properties: array<string, mixed>} $dataset
     *
     * @return array<string, list<array<string, mixed>>>
     */
    private function collectTables(array $dataset): array
    {
        $tables = [];

        $study = $this->db->queryFirstRow(
            "SELECT study.properties
             FROM relationship
             INNER JOIN resource AS study ON study.id = relationship.range_resource_id
             INNER JOIN resource_type ON resource_type.id = study.resource_type_id AND resource_type.name = 'Study'
             WHERE relationship.domain_resource_id = %s AND relationship.is_active = true AND study.status_type_id <> 'DEL'
             LIMIT 1",
            $dataset['id']
        );
        if ($study) {
            $tables[self::fileName('Study')][] = json_decode((string) $study['properties'], true) ?: [];
        }
        $datasetProperties = $this->publishedProperties($dataset['id'], $dataset['properties']);
        $tables[self::fileName($dataset['type'])][] = $datasetProperties;

        // the runs and the analyses of the dataset, then the samples, experiments and files they refer to
        $seen = [$dataset['public_id'] => true];
        $wanted = self::referencedIds($datasetProperties, $seen);
        $children = [];
        $fileNames = [];
        while ($wanted) {
            $rows = $this->db->query(
                "SELECT resource.id, resource.status_type_id AS status, resource.properties, resource_type.name AS type
                 FROM resource
                 INNER JOIN resource_type ON resource_type.id = resource.resource_type_id
                 WHERE resource.properties->>'public_id' IN %ls AND resource.status_type_id <> 'DEL'",
                $wanted
            );
            $wanted = [];
            foreach ($rows as $row) {
                if (!preg_match('/(Sample|Experiment|Run|Analysis|SdaFile)$/', $row['type'])) {
                    continue;
                }
                $properties = json_decode((string) $row['properties'], true);
                if (!$properties) {
                    continue;
                }
                if (in_array($row['status'], ['REV', 'RES'], true)) {
                    $properties = $this->publishedProperties($row['id'], $properties);
                }
                if ($row['type'] === 'SdaFile') {
                    $name = self::bucketFileName($properties);
                    $fileNames[(string) ($properties['public_id'] ?? '')] = $name;
                    $properties = ['public_id' => $properties['public_id'] ?? '', 'file_name' => $name] + $properties;
                }
                $children[$row['type']][] = array_diff_key($properties, array_flip(self::PRIVATE_PROPERTIES[$row['type']] ?? []));
                $wanted = array_merge($wanted, self::referencedIds($properties, $seen));
            }
        }
        foreach ($children as $type => $list) {
            if (preg_match('/(Run|Analysis)$/', (string) $type)) {
                $list = array_map(fn (array $row) => self::withFileNames($row, $fileNames), $list);
            }
            usort($list, fn ($a, $b) => strcmp((string) ($a['public_id'] ?? ''), (string) ($b['public_id'] ?? '')));
            $tables[self::fileName($type)] = array_merge($tables[self::fileName($type)] ?? [], $list);
        }
        ksort($tables);

        return $tables;
    }

    /**
     * The properties of a resource as published: the last version kept in its log when it is being revised.
     *
     * @param array<string, mixed> $current
     *
     * @return array<string, mixed>
     */
    private function publishedProperties(string $resourceId, array $current): array
    {
        $status = $this->db->queryFirstField('SELECT status_type_id FROM resource WHERE id = %s', $resourceId);
        if (!in_array($status, ['REV', 'RES'], true)) {
            return $current;
        }
        $json = $this->db->queryFirstField(
            "SELECT properties FROM resource_log WHERE resource_id = %s AND version ~ '^[0-9]+$' ORDER BY version::int DESC, action_time DESC LIMIT 1",
            $resourceId
        );
        $published = $json ? json_decode((string) $json, true) : null;

        return is_array($published) && $published ? $published : $current;
    }

    /**
     * The public ids a resource refers to (sample_public_id, sdafile_public_ids, molecularrun_public_ids...) that were not
     * met yet. They are marked as met.
     *
     * @param array<string, mixed> $properties
     * @param array<string, true>  $seen
     *
     * @return list<string>
     */
    private static function referencedIds(array $properties, array &$seen): array
    {
        $ids = [];
        foreach ($properties as $key => $value) {
            if ($key === 'public_id' || $key === 'policy_public_id' || !preg_match('/_public_ids?$/', (string) $key)) {
                continue;
            }
            foreach ((array) $value as $id) {
                if (is_string($id) && $id !== '' && !isset($seen[$id])) {
                    $seen[$id] = true;
                    $ids[] = $id;
                }
            }
        }

        return $ids;
    }

    /**
     * The name of a file in the bucket of the requester: the name of the file as submitted, with the .c4gh of the encryption.
     *
     * @param array<string, mixed> $file
     */
    private static function bucketFileName(array $file): string
    {
        $name = (string) ($file['title'] ?? '');
        if ($name === '') {
            $name = basename((string) ($file['filepath'] ?? ''));
        }

        return $name === '' || str_ends_with($name, '.c4gh') ? $name : $name . '.c4gh';
    }

    /**
     * A run or an analysis names its files by their names in the bucket (column files), not by public ids that mean
     * nothing to the requester.
     *
     * @param array<string, mixed>  $row
     * @param array<string, string> $fileNames the name of each file, by public id
     *
     * @return array<string, mixed>
     */
    private static function withFileNames(array $row, array $fileNames): array
    {
        $out = [];
        foreach ($row as $key => $value) {
            if (str_ends_with((string) $key, 'sdafile_public_ids')) {
                $out['files'] = array_map(fn ($id) => $fileNames[$id] ?? $id, (array) $value);
            } else {
                $out[$key] = $value;
            }
        }

        return $out;
    }

    /** studies.tsv, samples.tsv, molecular_runs.tsv, image_datasets.tsv, files.tsv... */
    public static function fileName(string $resourceType): string
    {
        if ($resourceType === 'SdaFile') {
            return 'files.tsv';
        }
        $snake = strtolower(preg_replace('/(?<!^)[A-Z]/', '_$0', $resourceType));
        $plural = match (true) {
            str_ends_with($snake, 'y') => substr($snake, 0, -1) . 'ies',
            str_ends_with($snake, 'is') => substr($snake, 0, -2) . 'es', // analysis -> analyses
            default => $snake . 's',
        };

        return $plural . '.tsv';
    }

    /**
     * One TSV table: the columns are the properties of all the rows (the public id first), a row without a property
     * has an empty cell.
     *
     * @param list<array<string, mixed>> $rows
     */
    public static function toTsv(array $rows): string
    {
        $rows = self::withExtraAttributesAsColumns($rows);
        $columns = [];
        foreach ($rows as $row) {
            foreach (array_keys($row) as $key) {
                if (!in_array($key, self::INTERNAL_PROPERTIES, true)) {
                    $columns[$key] = true;
                }
            }
        }
        $columns = array_keys($columns);
        usort($columns, fn ($a, $b) => ($b === 'public_id') <=> ($a === 'public_id'));

        $lines = [implode("\t", array_map([self::class, 'text'], $columns))];
        foreach ($rows as $row) {
            $cells = [];
            foreach ($columns as $column) {
                $cells[] = self::cell($column, $row[$column] ?? null);
            }
            $lines[] = implode("\t", $cells);
        }

        return implode("\n", $lines) . "\n";
    }

    /**
     * Every extra attribute becomes a column named by its tag (and tag.unit for its unit when it has one), left empty for the
     * rows that do not have it. A tag that is also a property of the resource is written extra.<tag>.
     *
     * @param list<array<string, mixed>> $rows
     *
     * @return list<array<string, mixed>>
     */
    private static function withExtraAttributesAsColumns(array $rows): array
    {
        $properties = [];
        foreach ($rows as $row) {
            foreach (array_keys($row) as $key) {
                $properties[$key] = true;
            }
        }

        $expanded = [];
        foreach ($rows as $row) {
            $out = [];
            foreach ($row as $key => $value) {
                if ($key !== 'extra_attributes' || !is_array($value) || !array_is_list($value)) {
                    $out[$key] = $value;
                    continue;
                }
                $others = [];
                foreach ($value as $item) {
                    if (!is_array($item) || !isset($item['tag']) || !is_string($item['tag']) || !array_key_exists('value', $item)) {
                        $others[] = $item;
                        continue;
                    }
                    if (in_array($item['tag'], self::PRIVATE_EXTRA_ATTRIBUTES, true)) {
                        continue;
                    }
                    $column = isset($properties[$item['tag']]) ? 'extra.' . $item['tag'] : $item['tag'];
                    $out[$column] = $item['value'];
                    if (isset($item['unit']) && $item['unit'] !== '') {
                        $out[$column . '.unit'] = $item['unit'];
                    }
                }
                if ($others) {
                    $out['extra_attributes'] = $others;
                }
            }
            $expanded[] = $out;
        }

        return $expanded;
    }

    /**
     * The text of a cell. Several values are separated by ";" (as in the tables of a submission bundle), what is
     * structured otherwise is written as JSON.
     */
    private static function cell(string $column, mixed $value): string
    {
        if ($value === null || $value === '') {
            return '';
        }
        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }
        if (is_scalar($value)) {
            return self::text((string) $value);
        }
        if (!is_array($value)) {
            return '';
        }
        if (!array_is_list($value)) {
            return self::text(json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        }
        $items = [];
        foreach ($value as $item) {
            if (is_array($item)) {
                $items[] = json_encode($item, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            } elseif (is_bool($item)) {
                $items[] = $item ? 'true' : 'false';
            } else {
                $items[] = (string) $item;
            }
        }

        return self::text(implode(';', $items));
    }

    /**
     * A value that fits in a TSV cell (no tab, no line break) and that a spreadsheet does not run as a formula.
     */
    private static function text(string $value): string
    {
        $value = trim(preg_replace('/[\t\r\n]+/', ' ', $value));
        if ($value !== '' && preg_match('/^[=+\-@]/', $value) && !is_numeric($value)) {
            return "'" . $value;
        }

        return $value;
    }

    /** @param list<string> $files */
    private static function readme(string $datasetPublicId, array $files): string
    {
        return "Metadata of the dataset $datasetPublicId, exported from the FHDportal on " . gmdate('Y-m-d') . " (UTC).\n\n"
            . "One tab-separated file (UTF-8) per type of resource, with one column per property:\n"
            . '  ' . implode(', ', $files) . "\n\n"
            . "- The resources are linked by their public ids (CHFEGA...): a run lists its sample and its experiment.\n"
            . "- A run or an analysis lists its files (column files) by their names in the bucket of your download; files.tsv gives\n"
            . "  the public id and the name of each file.\n"
            . "- Several values in a cell are separated by \";\".\n"
            . "- Every extra attribute has its own column, named by its tag, and a column tag.unit for its unit: weight and weight.unit.\n"
            . "- A value that would be read as a formula by a spreadsheet starts with an apostrophe (').\n"
            . "- A cell is empty when the property is not set for that resource.\n";
    }
}
