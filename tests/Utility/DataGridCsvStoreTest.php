<?php

declare(strict_types=1);

namespace Utility;

use FilesystemIterator;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use TypeRocket\Utility\DataGridCsvStore;

class DataGridCsvStoreTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        $this->directory = realpath(sys_get_temp_dir()) . '/tr-grid-csv-' . bin2hex(random_bytes(8));
        $this->assertTrue(mkdir($this->directory, 0700));
    }

    protected function tearDown(): void
    {
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($this->directory, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach($iterator as $item) {
            if($item->isDir() && !$item->isLink()) {
                rmdir($item->getPathname());
            } else {
                unlink($item->getPathname());
            }
        }
        rmdir($this->directory);
    }

    public function testRoundTripsRawCsvAndKeepsSchemaOutOfItsBytes(): void
    {
        $store = new DataGridCsvStore($this->directory . '/private');
        $grid = [
            'columns' => ['Name', 'Price', 'Notes'],
            'rows' => [
                ['Café, West', '9007199254740993.09', "Spare \"parts\"\nand \\ labels"],
                ['00', '', ''],
            ],
            'column_types' => ['text', 'money:USD', 'text'],
        ];
        $file = $store->newFile(' February / Inventory.csv ');
        $this->assertMatchesRegularExpression('/\Afebruary-inventory-[0-9a-f-]{36}\.csv\z/', $file);
        $this->assertNull($store->hash($file));
        $saved = $store->save($grid, 'Inventory', $file);
        $raw = "Name,Price,Notes\n\"Café, West\",9007199254740993.09,\"Spare \"\"parts\"\"\nand \\ labels\"\n00,,\n";

        $this->assertSame($raw, file_get_contents($store->path($file)));
        $this->assertSame(hash('sha256', $raw), $saved['hash']);
        $this->assertSame($grid, $store->load($file)['grid']);
        $this->assertSame([], $store->revisions($file));
    }

    public function testExternalEditsAreReadAndStaleSavesKeepTheCurrentFile(): void
    {
        $store = new DataGridCsvStore($this->directory . '/private');
        $grid = ['columns' => ['Item', 'Price'], 'rows' => [['Pens', '2.00']], 'column_types' => ['text', 'money:USD']];
        ['file' => $file, 'hash' => $hash] = $store->save($grid, 'Stock');
        $path = $store->path($file);
        $external = "\xEF\xBB\xBFItem,Price\r\nPens,3.25\r\n";
        file_put_contents($path, $external);
        $this->assertSame(['text', 'money:USD'], $store->load($file)['grid']['column_types']);
        $this->assertSame([['Pens', '3.25']], $store->load($file)['grid']['rows']);

        try {
            $store->save($grid, 'Stock', $file, $hash);
            $this->fail('An external modification must invalidate the earlier hash.');
        } catch(RuntimeException $error) {
            $this->assertSame(409, $error->getCode());
        }
        $this->assertSame($external, file_get_contents($path));
        $this->assertSame([], $store->revisions($file));

        file_put_contents($path, "Item,Comments\rPens,More\r");
        $this->assertSame(['columns' => ['Item', 'Comments'], 'rows' => [['Pens', 'More']]], $store->load($file)['grid']);

        file_put_contents($path, "Item,Price\nPens,3.25,Extra\n");
        $this->assertSame(['columns' => ['Item', 'Price'], 'rows' => [['Pens', '3.25', 'Extra']]], $store->load($file)['grid']);

        file_put_contents($path, "Item,Price\n\"unclosed,3.25\n");
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('invalid record');
        $store->load($file);
    }

    public function testRevisionsKeepPreviousBytesAndTypesWithBoundedRetention(): void
    {
        $store = new DataGridCsvStore($this->directory . '/private', [], 2);
        $grid = ['columns' => ['Item', 'Price'], 'rows' => [['Pens', '2.00']], 'column_types' => ['text', 'money:USD']];
        ['file' => $file, 'hash' => $firstHash, 'version' => $firstVersion] = $store->save($grid, 'Stock');
        $path = $store->path($file);
        $second = $grid;
        $second['column_types'][1] = 'money:EUR';
        $changed = $store->save($second, 'Ignored label', $file, $firstVersion);
        $this->assertSame($firstHash, $changed['hash']);
        $this->assertSame($changed['version'], $store->version($file));
        $this->assertNotSame($firstVersion, $changed['version']);
        try {
            $store->save($grid, 'Stale types', $file, $firstVersion);
            $this->fail('A type-only modification must invalidate the earlier version.');
        } catch(RuntimeException $error) {
            $this->assertSame(409, $error->getCode());
        }
        [$firstRevision] = $store->revisions($file);
        $this->assertSame($grid, $store->load($file, $firstRevision['id'])['grid']);
        $this->assertSame("Item,Price\nPens,2.00\n", file_get_contents($store->path($file, $firstRevision['id'])));
        $this->assertSame($second, $store->load($file)['grid']);

        $third = $second;
        $third['rows'][0][1] = '3.00';
        ['hash' => $thirdHash] = $store->save($third, 'Stock', $file, $firstHash);
        $fourth = $third;
        $fourth['rows'][0][1] = '4.00';
        $store->save($fourth, 'Stock', $file, $thirdHash);
        $revisions = $store->revisions($file);
        $this->assertCount(2, $revisions);
        $this->assertSame($third, $store->load($file, $revisions[0]['id'])['grid']);
        $this->assertSame($second, $store->load($file, $revisions[1]['id'])['grid']);
        $this->assertSame($path, $store->path($file));

        $this->expectExceptionCode(404);
        $store->path($file, $firstRevision['id']);
    }

    public function testRefusesPublicStorageWithoutCreatingADirectory(): void
    {
        $public = $this->directory . '/public';
        $this->assertTrue(mkdir($public));
        $target = $public . '/must-not-exist';
        try {
            new DataGridCsvStore($target, [$public]);
            $this->fail('Private storage must not be created under the web root.');
        } catch(RuntimeException $error) {
            $this->assertStringContainsString('web-served', $error->getMessage());
        }
        $this->assertDirectoryDoesNotExist($target);
    }

    public function testGridCanUseBothRowAndColumnLimitsWithoutASeparateCellLimit(): void
    {
        $store = new DataGridCsvStore($this->directory . '/private');
        $grid = [
            'columns' => array_fill(0, 150, 'Heading'),
            'rows' => array_fill(0, 150, array_fill(0, 150, 'Value')),
        ];

        ['file' => $file] = $store->save($grid, 'Wide inventory');

        $this->assertSame($grid, $store->load($file)['grid']);
    }

    public function testRefusesStorageReachedThroughAPublicSymlink(): void
    {
        $public = $this->directory . '/public';
        $outside = $this->directory . '/outside';
        $this->assertTrue(mkdir($public));
        $this->assertTrue(mkdir($outside));
        if(!@symlink($outside, $public . '/alias')) {
            $this->markTestSkipped('Symbolic links are unavailable.');
        }

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('web-served');
        new DataGridCsvStore($public . '//alias/grid', [$public]);
    }

    public function testZeroRetentionDisablesHistoryAndLimitsAlsoApplyToExternalFiles(): void
    {
        $store = new DataGridCsvStore($this->directory . '/private', [], 0, ['columns' => 2]);
        $grid = ['columns' => ['Name', 'Quantity'], 'rows' => [['Pen', '2']]];
        ['file' => $file, 'hash' => $hash] = $store->save($grid, 'Stock.csv');
        $grid['rows'][0][1] = '3';
        $store->save($grid, 'Stock.csv', $file, $hash);
        $this->assertSame($grid, $store->load($file)['grid']);
        $this->assertSame([], $store->revisions($file));
        $this->assertDirectoryDoesNotExist($this->directory . '/private/.revisions');

        file_put_contents($store->path($file), "Name,Quantity\nPen,2,Notes\n");
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('row or column limit');
        $store->load($file);
    }

    public function testRefusesTraversalAndSymlinkedFiles(): void
    {
        $base = $this->directory . '/private';
        $store = new DataGridCsvStore($base);
        $file = $store->newFile('Test');
        try {
            $store->path('../' . $file);
            $this->fail('A path cannot be used as a CSV locator.');
        } catch(RuntimeException $error) {
            $this->assertSame(404, $error->getCode());
        }

        $outside = $this->directory . '/outside.csv';
        file_put_contents($outside, "Outside\n");
        if(!@symlink($outside, $base . '/' . $file)) {
            $this->markTestSkipped('Symbolic links are unavailable.');
        }

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('regular, private files');
        $store->path($file);
    }
}
