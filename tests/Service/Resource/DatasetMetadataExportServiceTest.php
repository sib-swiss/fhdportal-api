<?php

namespace App\Tests\Service\Resource;

use App\Service\Resource\DatasetMetadataExportService;
use MeekroDB;
use PHPUnit\Framework\TestCase;
use ZipArchive;

/** The metadata of a dataset is exported as TSV files, in a ZIP archive, for the requesters whose request was approved. */
class DatasetMetadataExportServiceTest extends TestCase
{
    public function testFileNamesFollowTheTablesOfASubmissionBundle(): void
    {
        $this->assertSame('studies.tsv', DatasetMetadataExportService::fileName('Study'));
        $this->assertSame('samples.tsv', DatasetMetadataExportService::fileName('Sample'));
        $this->assertSame('datasets.tsv', DatasetMetadataExportService::fileName('Dataset'));
        $this->assertSame('molecular_experiments.tsv', DatasetMetadataExportService::fileName('MolecularExperiment'));
        $this->assertSame('molecular_runs.tsv', DatasetMetadataExportService::fileName('MolecularRun'));
        $this->assertSame('molecular_analyses.tsv', DatasetMetadataExportService::fileName('MolecularAnalysis'));
        $this->assertSame('image_analyses.tsv', DatasetMetadataExportService::fileName('ImageAnalysis'));
        $this->assertSame('image_datasets.tsv', DatasetMetadataExportService::fileName('ImageDataset'));
        $this->assertSame('files.tsv', DatasetMetadataExportService::fileName('SdaFile'));
    }

    public function testTheColumnsAreThoseOfAllTheRowsWithThePublicIdFirst(): void
    {
        $tsv = DatasetMetadataExportService::toTsv([
            ['title' => 'S1', 'public_id' => 'CHFEGAN00000000001', 'age' => 54],
            ['public_id' => 'CHFEGAN00000000002', 'title' => 'S2', 'sex' => 'female'],
        ]);

        $this->assertSame(
            "public_id\ttitle\tage\tsex\n"
            . "CHFEGAN00000000001\tS1\t54\t\n"
            . "CHFEGAN00000000002\tS2\t\tfemale\n",
            $tsv
        );
    }

    public function testListsAndObjects(): void
    {
        $tsv = DatasetMetadataExportService::toTsv([[
            'public_id' => 'R1',
            'sdafile_public_ids' => ['F1', 'F2'],
            'dimension_extents' => ['x' => 10, 'y' => 20],
            'qc' => true,
            'empty' => null,
        ]]);

        $this->assertSame(
            "public_id\tsdafile_public_ids\tdimension_extents\tqc\tempty\n"
            . "R1\tF1;F2\t{\"x\":10,\"y\":20}\ttrue\t\n",
            $tsv
        );
    }

    public function testEveryExtraAttributeHasItsOwnColumnWithItsUnit(): void
    {
        $tsv = DatasetMetadataExportService::toTsv([
            ['public_id' => 'N1', 'title' => 'S1', 'extra_attributes' => [['tag' => 'weight', 'value' => 5, 'unit' => 'mg'], ['tag' => 'site', 'value' => 'left']]],
            ['public_id' => 'N2', 'title' => 'S2', 'extra_attributes' => [['tag' => 'weight', 'value' => 7.5, 'unit' => 'g']]],
            ['public_id' => 'N3', 'title' => 'S3'],
            ['public_id' => 'N4', 'title' => 'S4', 'extra_attributes' => []],
        ]);

        $this->assertSame(
            "public_id\ttitle\tweight\tweight.unit\tsite\n"
            . "N1\tS1\t5\tmg\tleft\n"
            . "N2\tS2\t7.5\tg\t\n"
            . "N3\tS3\t\t\t\n"
            . "N4\tS4\t\t\t\n",
            $tsv
        );
    }

    public function testAnExtraAttributeNamedAsAPropertyDoesNotReplaceIt(): void
    {
        $tsv = DatasetMetadataExportService::toTsv([
            ['public_id' => 'N1', 'title' => 'S1', 'extra_attributes' => [['tag' => 'title', 'value' => 'other']]],
        ]);

        $this->assertSame("public_id\ttitle\textra.title\nN1\tS1\tother\n", $tsv);
    }

    public function testNoUnitColumnWhenNoAttributeHasAUnit(): void
    {
        $tsv = DatasetMetadataExportService::toTsv([['public_id' => 'N1', 'extra_attributes' => [['tag' => 'site', 'value' => 'left', 'unit' => '']]]]);

        $this->assertSame("public_id\tsite\nN1\tleft\n", $tsv);
    }

    public function testTheSubmitterIsNotInTheExtraAttributes(): void
    {
        $tsv = DatasetMetadataExportService::toTsv([[
            'public_id' => 'S1',
            'extra_attributes' => [['tag' => 'creator_name', 'value' => 'someone@example.org'], ['tag' => 'status', 'value' => 'draft']],
        ]]);

        $this->assertSame("public_id\tstatus\nS1\tdraft\n", $tsv);
    }

    public function testNoTabNoLineBreakAndNoFormulaInACell(): void
    {
        $tsv = DatasetMetadataExportService::toTsv([[
            'public_id' => 'R1',
            'description' => "two\nlines\tand a tab",
            'title' => '=HYPERLINK("http://example.org")',
            'delta' => '-5',
            'note' => '@user',
        ]]);

        $lines = explode("\n", rtrim($tsv, "\n"));
        $this->assertCount(2, $lines, 'one header and one row');
        $this->assertSame(
            ['R1', 'two lines and a tab', "'=HYPERLINK(\"http://example.org\")", '-5', "'@user"],
            explode("\t", $lines[1])
        );
    }

    public function testTheInternalIdsAreNotExported(): void
    {
        $tsv = DatasetMetadataExportService::toTsv([['public_id' => 'D1', 'id' => 'uuid', 'policy_id' => 'uuid', 'policy_public_id' => 'P1']]);

        $this->assertSame("public_id\tpolicy_public_id\nD1\tP1\n", $tsv);
    }

    public function testTheArchiveHoldsOneTsvPerTypeOfResource(): void
    {
        $db = $this->createMock(MeekroDB::class);
        $db->method('queryFirstRow')->willReturn(['properties' => json_encode(['public_id' => 'CHFEGAS00000000001', 'title' => 'Colorectal study'])]);
        // first the run of the dataset, then what the run refers to (a deleted or unknown resource is not returned)
        $answers = [
            [['id' => 'r1', 'status' => 'PUB', 'type' => 'MolecularRun', 'properties' => json_encode(['public_id' => 'CHFEGAR00000000001', 'sample_public_id' => 'CHFEGAN00000000001', 'sdafile_public_ids' => ['CHFEGAF00000000001', 'CHFEGAF00000000002']])]],
            [
                ['id' => 's1', 'status' => 'PUB', 'type' => 'Sample', 'properties' => json_encode(['public_id' => 'CHFEGAN00000000001', 'title' => 'P1-tumour'])],
                ['id' => 'f2', 'status' => 'PUB', 'type' => 'SdaFile', 'properties' => json_encode(['public_id' => 'CHFEGAF00000000002', 'title' => 'counts.txt', 'filesize' => 5])],
                ['id' => 'f1', 'status' => 'PUB', 'type' => 'SdaFile', 'properties' => json_encode(['public_id' => 'CHFEGAF00000000001', 'title' => 'p1.fastq.c4gh', 'filepath' => 'user@eduid.ch/p1.fastq.c4gh', 'encrypted_checksums' => [['type' => 'sha256', 'value' => 'abc']], 'filesize' => 12])],
                ['id' => 's2', 'status' => 'PUB', 'type' => 'Sample', 'properties' => null],
                ['id' => 'p1', 'status' => 'PUB', 'type' => 'Policy', 'properties' => json_encode(['public_id' => 'CHFEGAP00000000001'])],
            ],
        ];
        $db->method('query')->willReturnCallback(function () use (&$answers) {
            return array_shift($answers) ?? [];
        });
        $service = new DatasetMetadataExportService($db);

        $path = $service->build([
            'id' => 'uuid-dataset',
            'public_id' => 'CHFEGAD00000000001',
            'type' => 'Dataset',
            'properties' => ['public_id' => 'CHFEGAD00000000001', 'title' => 'Tumour sequencing', 'molecularrun_public_ids' => ['CHFEGAR00000000001'], 'policy_public_id' => 'CHFEGAP00000000001'],
        ]);
        try {
            $zip = new ZipArchive();
            $this->assertTrue($zip->open($path));
            $names = [];
            for ($i = 0; $i < $zip->numFiles; ++$i) {
                $names[] = $zip->getNameIndex($i);
            }
            sort($names);
            $this->assertSame(['README.txt', 'datasets.tsv', 'files.tsv', 'molecular_runs.tsv', 'samples.tsv', 'studies.tsv'], $names);
            $this->assertSame("public_id\ttitle\nCHFEGAN00000000001\tP1-tumour\n", $zip->getFromName('samples.tsv'));
            $this->assertSame("public_id\tfile_name\ttitle\tfilesize\nCHFEGAF00000000001\tp1.fastq.c4gh\tp1.fastq.c4gh\t12\nCHFEGAF00000000002\tcounts.txt.c4gh\tcounts.txt\t5\n", $zip->getFromName('files.tsv'), 'no filepath, no checksum, the name in the bucket');
            $this->assertSame("public_id\tsample_public_id\tfiles\nCHFEGAR00000000001\tCHFEGAN00000000001\tp1.fastq.c4gh;counts.txt.c4gh\n", $zip->getFromName('molecular_runs.tsv'), 'the files of a run are named as in the bucket');
            $this->assertStringContainsString('CHFEGAD00000000001', $zip->getFromName('README.txt'));
            $zip->close();
        } finally {
            unlink($path);
        }
    }
}
